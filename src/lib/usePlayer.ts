import { useCallback, useEffect, useRef, useState } from "react";

export type LiveStatus = "stopped" | "connecting" | "playing" | "reconnecting";

const VOLUME_KEY = "wowccm.volume";

/** 이 시간 동안 소리가 한 번도 나아가지 않으면 끊긴 것으로 보고 다시 접속한다 */
export const LIVE_STUCK_MS = 20_000;

/**
 * 생방송이 멈춰 있는지 판단한다.
 * 브라우저의 stalled 이벤트는 "3초쯤 데이터가 안 들어왔다"는 뜻일 뿐이라
 * 특히 Windows(WebView2)에서는 정상 접속 중에도 자주 온다. 그래서 그것 대신
 * 실제로 소리가 나아갔는지(마지막 진행 시각)를 보고 판단한다.
 */
export function liveStuck(lastProgressAt: number, now: number, limit = LIVE_STUCK_MS): boolean {
  return now - lastProgressAt >= limit;
}

function loadVolume(): number {
  try {
    const v = Number(localStorage.getItem(VOLUME_KEY));
    return Number.isFinite(v) && v > 0 && v <= 1 ? v : 0.8;
  } catch {
    return 0.8;
  }
}

/**
 * 생방송과 다시듣기 재생.
 * - 생방송은 일시정지가 아니라 접속을 끊는다. 다시 누르면 지금 방송부터 나온다.
 * - 생방송이 끊기면(error·ended, 또는 20초 동안 소리가 나아가지 않으면)
 *   1, 2, 4 … 최대 30초 간격으로 다시 접속한다.
 * - 둘 중 하나를 틀면 다른 하나는 멈춘다.
 */
export function usePlayer(streamUrl: string) {
  const live = useRef<HTMLAudioElement | null>(null);
  const recast = useRef<HTMLAudioElement | null>(null);
  const wantLive = useRef(false);
  const retry = useRef<{ timer?: number; delay: number }>({ delay: 1000 });
  /** 마지막으로 소리가 나아간 시각 (접속을 시작한 시각 포함) */
  const lastProgress = useRef(0);

  const [status, setStatus] = useState<LiveStatus>("stopped");
  const [recastUrl, setRecastUrl] = useState<string | null>(null);
  const [recastPlaying, setRecastPlaying] = useState(false);
  const [message, setMessage] = useState("재생 버튼을 눌러 방송을 들어보세요.");
  const [volume, setVolumeState] = useState(loadVolume);
  const [muted, setMuted] = useState(false);
  /** 취침 예약으로 소리를 줄일 때 쓰는 배율. 저장하는 볼륨은 바꾸지 않는다 */
  const [fade, setFade] = useState(1);

  const connect = useCallback(() => {
    const a = live.current;
    if (!a) return;
    retry.current.timer = undefined;
    lastProgress.current = Date.now();
    a.src = `${streamUrl}?_live=${Date.now()}`;
    a.play().catch((e: unknown) => {
      // 시스템이 자동 재생을 막은 경우: 연결 중 상태로 멈춰 있지 않고 재생 버튼을 기다린다.
      // (그 밖의 오류는 error 이벤트에서 다시 연결한다)
      if (e instanceof DOMException && e.name === "NotAllowedError") {
        wantLive.current = false;
        a.removeAttribute("src");
        a.load();
        setStatus("stopped");
        setMessage("재생 버튼을 눌러 방송을 들어보세요.");
      }
    });
  }, [streamUrl]);

  const scheduleReconnect = useCallback(() => {
    if (!wantLive.current || retry.current.timer !== undefined) return;
    setStatus("reconnecting");
    setMessage("방송에 다시 연결하는 중…");
    const delay = retry.current.delay;
    retry.current.delay = Math.min(delay * 2, 30_000);
    retry.current.timer = window.setTimeout(connect, delay);
  }, [connect]);

  const disconnectLive = () => {
    const a = live.current;
    if (!a) return;
    a.pause();
    a.removeAttribute("src");
    a.load();
  };

  const clearRecast = () => {
    const r = recast.current;
    if (r) {
      r.pause();
      r.removeAttribute("src");
      r.load();
    }
    setRecastUrl(null);
    setRecastPlaying(false);
  };

  useEffect(() => {
    const a = new Audio();
    a.preload = "none";
    live.current = a;
    const r = new Audio();
    r.preload = "none";
    recast.current = r;

    const onPlaying = () => {
      // 다시 접속을 기다리는 사이 소리가 나면, 잘 나오는 연결을 끊지 않는다
      window.clearTimeout(retry.current.timer);
      retry.current.timer = undefined;
      retry.current.delay = 1000;
      setStatus("playing");
      setMessage("WOWCCM 방송을 재생하고 있습니다.");
    };
    const onWaiting = () => wantLive.current && setStatus("connecting");
    const onProgress = () => {
      lastProgress.current = Date.now();
    };
    const onFail = () => {
      // src를 지운 뒤(정지) 생기는 오류는 무시한다
      if (a.getAttribute("src")) scheduleReconnect();
    };
    a.addEventListener("playing", onPlaying);
    a.addEventListener("playing", onProgress);
    a.addEventListener("timeupdate", onProgress);
    a.addEventListener("waiting", onWaiting);
    a.addEventListener("error", onFail);
    a.addEventListener("ended", onFail);
    // stalled는 다시 접속하지 않는다. 진짜로 멈췄으면 아래 감시가 잡는다.
    const watchdog = window.setInterval(() => {
      if (!wantLive.current || retry.current.timer !== undefined) return;
      if (liveStuck(lastProgress.current, Date.now())) scheduleReconnect();
    }, 5000);

    r.addEventListener("playing", () => {
      setRecastPlaying(true);
      setMessage("다시듣기를 재생하고 있습니다.");
    });
    r.addEventListener("pause", () => setRecastPlaying(false));
    r.addEventListener("ended", () => {
      setRecastUrl(null);
      setMessage("다시듣기 재생이 끝났습니다.");
    });
    r.addEventListener("error", () => {
      if (!r.getAttribute("src")) return;
      setRecastUrl(null);
      setRecastPlaying(false);
      setMessage("다시듣기 음원을 재생하지 못했습니다.");
    });

    return () => {
      window.clearInterval(watchdog);
      window.clearTimeout(retry.current.timer);
      retry.current.timer = undefined;
      [a, r].forEach((x) => {
        x.pause();
        x.removeAttribute("src");
        x.load();
      });
    };
  }, [scheduleReconnect]);

  useEffect(() => {
    [live.current, recast.current].forEach((x) => {
      if (x) {
        x.volume = Math.max(0, Math.min(1, volume * fade));
        x.muted = muted;
      }
    });
  }, [volume, muted, fade]);

  useEffect(() => {
    try {
      localStorage.setItem(VOLUME_KEY, String(volume));
    } catch {
      /* 저장 실패는 무시 */
    }
  }, [volume]);

  const play = useCallback(() => {
    clearRecast();
    wantLive.current = true;
    window.clearTimeout(retry.current.timer);
    retry.current.timer = undefined;
    retry.current.delay = 1000;
    setStatus("connecting");
    setMessage("방송 연결 중…");
    connect();
  }, [connect]);

  const stop = useCallback((msg = "방송이 정지되었습니다.") => {
    wantLive.current = false;
    window.clearTimeout(retry.current.timer);
    retry.current.timer = undefined;
    disconnectLive();
    setStatus("stopped");
    setMessage(msg);
  }, []);

  /** 보이는 방송을 볼 때 라디오·다시듣기 소리를 멈춘다. 생방송을 듣던 중이었는지 돌려준다. */
  const pauseForVideo = useCallback(() => {
    const wasLive = wantLive.current;
    if (wasLive) stop("보이는 방송을 보는 동안 라디오 소리를 잠시 멈췄습니다.");
    const r = recast.current;
    if (r && !r.paused) r.pause();
    return wasLive;
  }, [stop]);

  /** 취침 예약 시간이 되면 생방송·다시듣기를 모두 끈다 */
  const sleepStop = useCallback(() => {
    stop("취침 예약 시간이 되어 방송을 껐습니다. 편히 주무세요.");
    const r = recast.current;
    if (r && !r.paused) r.pause();
  }, [stop]);

  const toggle = useCallback(() => {
    if (wantLive.current) stop();
    else play();
  }, [play, stop]);

  /** 다시듣기: 같은 회차를 다시 누르면 일시정지/이어듣기 */
  const toggleRecast = useCallback(
    (url: string) => {
      const r = recast.current;
      if (!r) return;
      if (recastUrl === url && r.getAttribute("src")) {
        if (r.paused) void r.play();
        else {
          r.pause();
          setMessage("다시듣기가 일시정지되었습니다.");
        }
        return;
      }
      if (wantLive.current) stop();
      r.src = url;
      setRecastUrl(url);
      setMessage("다시듣기 불러오는 중…");
      r.play().catch(() => {
        /* error 이벤트에서 처리 */
      });
    },
    [recastUrl, stop],
  );

  return {
    status,
    playing: status !== "stopped",
    toggle,
    play,
    stop,
    pauseForVideo,
    sleepStop,
    setFade,
    recastUrl,
    recastPlaying,
    toggleRecast,
    message,
    volume,
    setVolume: (v: number) => {
      setVolumeState(v);
      if (v > 0) setMuted(false);
    },
    muted,
    toggleMute: () => setMuted((m) => !m),
  };
}
