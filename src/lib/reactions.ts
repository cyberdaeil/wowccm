import { useCallback, useEffect, useRef, useState } from "react";
import { reactGet, reactPost } from "./tauri";

/** 공감 종류. 순서가 곧 서버 저장 번호(1~6)라서 순서를 바꾸면 안 된다 (홈페이지 renew/js/react.js 와 같음) */
export const KINDS: readonly (readonly [string, string])[] = [
  ["❤️", "좋아요"],
  ["🙏", "아멘"],
  ["👍", "최고예요"],
  ["😂", "웃겨요"],
  ["😢", "위로해요"],
  ["🎉", "축하해요"],
];

/** 30초마다 숫자를 새로 읽는다 */
export const REACT_EVERY = 30_000;

/** 글 하나의 공감: n = 1~6번 숫자, me = 내가 고른 번호(0이면 없음) */
export interface Reaction {
  n: number[];
  me: number;
}

export type ReactResult = { ok: true; items: Record<number, Reaction> } | { ok: false; message: string };

/** react.php 응답 해석. 모양이 이상한 항목은 버린다 */
export function parseReact(body: string): ReactResult {
  let d: unknown;
  try {
    d = JSON.parse(body);
  } catch {
    return { ok: false, message: "" };
  }
  const o = d as { ok?: unknown; items?: unknown; message?: unknown };
  if (!o || o.ok !== true) return { ok: false, message: typeof o?.message === "string" ? o.message : "" };
  const items: Record<number, Reaction> = {};
  if (o.items && typeof o.items === "object") {
    for (const [k, v] of Object.entries(o.items as Record<string, unknown>)) {
      const id = Number(k);
      const r = v as { n?: unknown; me?: unknown };
      if (!Number.isSafeInteger(id) || id <= 0 || !r || !Array.isArray(r.n)) continue;
      const n = KINDS.map((_, i) => Math.max(0, Math.floor(Number((r.n as unknown[])[i]) || 0)));
      const me = Number(r.me);
      items[id] = { n, me: Number.isInteger(me) && me >= 0 && me <= KINDS.length ? me : 0 };
    }
  }
  return { ok: true, items };
}

/**
 * k번을 눌렀을 때의 새 상태. 같은 것을 다시 누르면 취소(0), 다른 것을 누르면 바꾼다.
 * 한 사람은 글 하나에 하나만 고를 수 있다.
 */
export function choose(s: Reaction, k: number): { next: Reaction; pick: number } {
  const pick = s.me === k ? 0 : k;
  const n = s.n.slice();
  if (s.me) n[s.me - 1] = Math.max(0, n[s.me - 1] - 1);
  if (pick) n[pick - 1] += 1;
  return { next: { n, me: pick }, pick };
}

const FAIL = "공감을 저장하지 못했습니다. 잠시 후 다시 눌러 주세요.";

/** 보이는 글들의 공감 숫자를 읽고(30초마다), 누르면 화면부터 바꾼 뒤 저장한다. 실패하면 되돌린다 */
export function useReactions(ids: number[], onError: (message: string) => void) {
  const [state, setState] = useState<Record<number, Reaction>>({});
  /** 저장 중인 글. 그 사이 읽어 온 숫자로 덮어쓰지 않는다 */
  const busy = useRef(new Set<number>());
  const key = ids.join(",");

  const apply = useCallback((items: Record<number, Reaction>) => {
    setState((s) => {
      const out = { ...s };
      for (const [k, v] of Object.entries(items)) if (!busy.current.has(Number(k))) out[Number(k)] = v;
      return out;
    });
  }, []);

  useEffect(() => {
    const list = key ? key.split(",").map(Number) : [];
    if (list.length === 0) return;
    let alive = true;
    const load = () => {
      void reactGet(list)
        .then((body) => {
          if (!alive || body === null) return;
          const r = parseReact(body);
          if (r.ok) apply(r.items);
        })
        .catch(() => {
          /* 읽기 실패는 다음 차례에 다시 */
        });
    };
    load();
    const t = window.setInterval(() => !document.hidden && load(), REACT_EVERY);
    const vis = () => !document.hidden && load();
    document.addEventListener("visibilitychange", vis);
    return () => {
      alive = false;
      window.clearInterval(t);
      document.removeEventListener("visibilitychange", vis);
    };
  }, [key, apply]);

  const pick = useCallback(
    (id: number, k: number) => {
      const old = state[id];
      if (!old || busy.current.has(id)) return;
      const { next, pick: e } = choose(old, k);
      setState((s) => ({ ...s, [id]: next })); // 화면은 바로 바꾸고
      busy.current.add(id); // 저장은 뒤에서
      reactPost(id, e)
        .then((body) => {
          busy.current.delete(id);
          const r = parseReact(body);
          if (r.ok) {
            apply(r.items);
            return;
          }
          setState((s) => ({ ...s, [id]: old }));
          onError(r.message || FAIL);
        })
        .catch(() => {
          // 인터넷이 끊기는 등 서버에 닿지 못한 경우
          busy.current.delete(id);
          setState((s) => ({ ...s, [id]: old }));
          onError(FAIL);
        });
    },
    [state, apply, onError],
  );

  return { state, pick };
}
