import { useCallback, useEffect, useRef, useState } from "react";
import { LINKS, REFRESH, STATION } from "./config";
import {
  embedSrc,
  getDjImage,
  getMiniPage,
  getNotices,
  getProgram,
  getRequests,
  getSong,
  getYoutubeLive,
  hasEmbedPage,
  videoIdFromUrl,
} from "./lib/api";
import { usePlayer } from "./lib/usePlayer";
import { usePolling } from "./lib/usePolling";
import { useMediaSession } from "./lib/useMediaSession";
import { useSleepTimer, useTheme } from "./lib/settings";
import { hideToTray, onCloseRequested, onTrayToggle, openUrl, quitApp, setWindowMode } from "./lib/tauri";
import { Header } from "./components/Header";
import { Hero } from "./components/Hero";
import { PlayerControls } from "./components/PlayerControls";
import { StationExtras } from "./components/StationExtras";
import { RequestPanel } from "./components/RequestPanel";
import { RecastPanel } from "./components/RecastPanel";
import { SchedulePanel } from "./components/SchedulePanel";
import { MiniPlayer } from "./components/MiniPlayer";
import { UpdateBar } from "./components/UpdateBar";
import { CloseNotice } from "./components/CloseNotice";
import { SettingsMenu } from "./components/SettingsMenu";
import { useUpdater } from "./lib/useUpdater";

type Tab = "request" | "recast" | "schedule";

const CLOSE_NOTICE_KEY = "wowccm.closeNoticeSeen";
function closeNoticeSeen(): boolean {
  try {
    return localStorage.getItem(CLOSE_NOTICE_KEY) === "1";
  } catch {
    return false;
  }
}
function markCloseNoticeSeen() {
  try {
    localStorage.setItem(CLOSE_NOTICE_KEY, "1");
  } catch {
    /* 무시 */
  }
}

const SIDE_KEY = "wowccm.side";
function loadSideOpen(): boolean {
  try {
    return localStorage.getItem(SIDE_KEY) !== "0";
  } catch {
    return true;
  }
}
function saveSideOpen(open: boolean) {
  try {
    localStorage.setItem(SIDE_KEY, open ? "1" : "0");
  } catch {
    /* 무시 */
  }
}
const TABS: { key: Tab; label: string }[] = [
  { key: "request", label: "사연&신청곡" },
  { key: "recast", label: "다시듣기" },
  { key: "schedule", label: "방송시간표" },
];

const sameJson = (a: unknown, b: unknown) => JSON.stringify(a) === JSON.stringify(b);

export default function App() {
  const player = usePlayer(STATION.streamUrl);
  const program = usePolling(getProgram, REFRESH.program);
  const dj = usePolling(getDjImage, REFRESH.program);
  const song = usePolling(getSong, REFRESH.song);
  // 10초마다 확인하되 바뀐 때만(새 글·새 답글) 새로 그린다
  const requests = usePolling(getRequests, REFRESH.requests, sameJson);
  const page = usePolling(getMiniPage, REFRESH.miniPage);
  const notices = usePolling(getNotices, REFRESH.notices);
  const youtube = usePolling(getYoutubeLive, REFRESH.youtube);

  const [tab, setTab] = useState<Tab>("request");
  const [mini, setMini] = useState(false);
  const [pinned, setPinned] = useState(true);
  const [sideOpen, setSideOpen] = useState(loadSideOpen);
  const updater = useUpdater();
  const [closeNotice, setCloseNotice] = useState(false);
  const [settingsOpen, setSettingsOpen] = useState(false);
  const theme = useTheme();
  const sleep = useSleepTimer(player.sleepStop, player.setFade);

  // 켜자마자 방송 재생 (한 번만)
  const autoplayed = useRef(false);
  useEffect(() => {
    if (!STATION.autoplay || autoplayed.current) return;
    autoplayed.current = true;
    player.play();
  }, [player.play]);

  // 시작할 때 지난번 창 모양(오른쪽 창 펼침/접힘)으로 맞춘다
  useEffect(() => {
    setWindowMode(loadSideOpen() ? "wide" : "player");
  }, []);

  const toggleSide = () => {
    const next = !sideOpen;
    setSideOpen(next);
    saveSideOpen(next);
    setWindowMode(next ? "wide" : "player");
  };

  const programName = program.data?.program ?? "";
  const onAir = program.data?.onair ?? false;
  const songText = song.data ?? "";

  // 보이는 방송: 유튜브에서 직접 확인한다. 확인이 안 되면 편성표의 📹 표시로 대신 판단한다.
  const scheduleVisible = page.data?.schedule.some((s) => s.onair && s.visible) ?? false;
  const visibleLive = youtube.error || !youtube.data ? scheduleVisible : youtube.data.live;
  const liveVideo = !youtube.error && youtube.data?.live ? youtube.data : null;

  // 보이는 방송을 플레이어 안에서 본다. 라디오 소리는 멈췄다가 영상을 닫으면 다시 켠다.
  const [videoSrc, setVideoSrc] = useState<string | null>(null);
  const resumeRadio = useRef(false);

  const closeVideo = () => {
    setVideoSrc(null);
    if (resumeRadio.current) player.play();
    resumeRadio.current = false;
  };

  const onVisible = async () => {
    if (videoSrc) return closeVideo();
    const target = {
      videoId: liveVideo?.videoId ?? videoIdFromUrl(liveVideo?.url),
      channelId: youtube.data?.channelId ?? null,
    };
    // 라이브 중이 아니거나 영상 정보를 모르면 브라우저에서 유튜브 채널을 연다
    const src = visibleLive ? embedSrc(target, await hasEmbedPage()) : null;
    if (!src) return openUrl(liveVideo?.url ?? LINKS.visibleRadio);
    resumeRadio.current = player.pauseForVideo();
    setVideoSrc(src);
  };

  useMediaSession(
    songText || programName || "WOWCCM LIVE",
    programName ? `${programName} · WOWCCM` : "WOWCCM 24시간 찬양방송",
    dj.data ?? null,
    player.playing,
    player.play,
    player.stop,
  );

  // 트레이 메뉴 "재생 / 정지"
  useEffect(() => {
    const un = onTrayToggle(player.toggle);
    return () => void un.then((f) => f());
  }, [player.toggle]);

  // 스페이스바로 재생/정지 (입력창 밖에서만)
  useEffect(() => {
    const onKey = (e: KeyboardEvent) => {
      if (e.code !== "Space") return;
      const tag = (e.target as HTMLElement).tagName;
      if (tag === "INPUT" || tag === "TEXTAREA" || tag === "BUTTON") return;
      e.preventDefault();
      player.toggle();
    };
    window.addEventListener("keydown", onKey);
    return () => window.removeEventListener("keydown", onKey);
  }, [player.toggle]);

  useEffect(() => {
    if (player.status === "connecting" && videoSrc) {
      resumeRadio.current = false;
      setVideoSrc(null);
    }
  }, [player.status, videoSrc]);

  const closeSettings = useCallback(() => setSettingsOpen(false), []);

  const goMini = (m: boolean) => {
    if (m) setSettingsOpen(false);
    if (m && videoSrc) closeVideo();
    setMini(m);
    setWindowMode(m ? "mini" : sideOpen ? "wide" : "player", pinned);
  };

  // X 버튼·⌘W·Alt+F4: 처음 한 번은 "방송은 계속 나온다" 안내, 그다음부터는 바로 트레이로 숨김
  const requestClose = () => {
    if (closeNoticeSeen()) return hideToTray();
    if (mini) goMini(false); // 미니 모드는 안내 창을 띄우기에 너무 작다
    setCloseNotice(true);
  };
  const requestCloseRef = useRef(requestClose);
  requestCloseRef.current = requestClose;
  useEffect(() => {
    const un = onCloseRequested(() => requestCloseRef.current());
    return () => void un.then((f) => f());
  }, []);

  const vol = {
    volume: player.volume,
    onVolume: player.setVolume,
    muted: player.muted,
    onMute: player.toggleMute,
  };

  if (mini) {
    return (
      <MiniPlayer
        image={dj.data ?? null}
        program={programName || "WOWCCM"}
        song={songText || "24시간 찬양방송"}
        status={player.status}
        onToggle={player.toggle}
        {...vol}
        pinned={pinned}
        onPin={() => {
          setPinned(!pinned);
          setWindowMode("mini", !pinned);
        }}
        onExpand={() => goMini(false)}
      />
    );
  }

  return (
    <div className={`app ${sideOpen ? "app--wide" : ""}`}>
      <Header
        onAir={onAir}
        onMini={() => goMini(true)}
        sideOpen={sideOpen}
        onToggleSide={toggleSide}
        onClose={requestClose}
        settingsOpen={settingsOpen}
        onSettings={() => setSettingsOpen((o) => !o)}
        sleepLeft={sleep.minutesLeft}
      />
      {settingsOpen && (
        <SettingsMenu
          theme={theme.pref}
          onTheme={theme.setPref}
          sleepLeft={sleep.minutesLeft}
          sleepChosen={sleep.chosen}
          onSleep={(m) => (m === null ? sleep.cancel() : sleep.start(m))}
          onClose={closeSettings}
          version={updater.version}
          onCheckUpdate={updater.checkNow}
        />
      )}
      {closeNotice && (
        <CloseNotice
          onHide={() => {
            markCloseNoticeSeen();
            setCloseNotice(false);
            hideToTray();
          }}
          onQuit={() => {
            markCloseNoticeSeen();
            quitApp();
          }}
        />
      )}
      <UpdateBar state={updater.state} onInstall={() => void updater.install()} onDismiss={updater.dismiss} />
      <div className="body">
        <main className="player-col">
          <Hero
            image={dj.data ?? null}
            onAir={onAir}
            program={programName}
            song={song.data ?? null}
            video={
              videoSrc
                ? {
                    src: videoSrc,
                    onClose: closeVideo,
                    onBrowser: () => {
                      openUrl(liveVideo?.url ?? LINKS.visibleRadio);
                      closeVideo();
                    },
                  }
                : null
            }
          />
          <PlayerControls status={player.status} onToggle={player.toggle} message={player.message} {...vol} />
          <StationExtras
            notices={notices.data}
            visibleLive={visibleLive}
            watching={!!videoSrc}
            onVisible={() => void onVisible()}
          />
        </main>

        {sideOpen && (
          <aside className="side">
            <nav className="tabs" role="tablist">
              {TABS.map((t) => (
                <button
                  key={t.key}
                  role="tab"
                  aria-selected={tab === t.key}
                  className={`tab ${tab === t.key ? "is-active" : ""}`}
                  onClick={() => setTab(t.key)}
                >
                  {t.label}
                </button>
              ))}
            </nav>
            <div className="side__body">
              {tab === "request" && (
                <RequestPanel posts={requests.data} error={requests.error} onPosted={requests.refresh} />
              )}
              {tab === "recast" && (
                <RecastPanel
                  items={page.data?.recasts ?? (page.error ? [] : null)}
                  currentUrl={player.recastUrl}
                  playing={player.recastPlaying}
                  onToggle={player.toggleRecast}
                />
              )}
              {tab === "schedule" && <SchedulePanel items={page.data?.schedule ?? (page.error ? [] : null)} />}
            </div>
          </aside>
        )}
      </div>
    </div>
  );
}
