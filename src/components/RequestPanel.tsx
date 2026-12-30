import { useCallback, useLayoutEffect, useMemo, useRef, useState } from "react";
import type { RequestPost } from "../lib/api";
import { getOlderRequests, mergeRequests, postRequest } from "../lib/api";
import { useReactions } from "../lib/reactions";
import { ReactionBar } from "./ReactionBar";

const NAME_KEY = "wowccm.name";
const savedName = () => {
  try {
    return localStorage.getItem(NAME_KEY) ?? "";
  } catch {
    return "";
  }
};

interface Props {
  posts: RequestPost[] | null;
  error: boolean;
  onPosted: () => void;
}

export function RequestPanel({ posts, error, onPosted }: Props) {
  const [name, setName] = useState(savedName);
  const [content, setContent] = useState("");
  const [sending, setSending] = useState(false);
  const [notice, setNotice] = useState("");

  // 이전 글 더 보기: 불러온 이전 글은 쌓아 두고 최신 목록과 합친다
  // (새 글이 올라와 최신 7개에서 밀려난 글도 빠지지 않도록 그때 보이던 최신 글도 함께 쌓는다)
  const [older, setOlder] = useState<RequestPost[]>([]);
  const [more, setMore] = useState(true);
  const [loadingOlder, setLoadingOlder] = useState(false);
  const shown = useMemo(() => (posts ? mergeRequests(posts, older) : null), [posts, older]);
  const canPage = !!posts && posts.length > 0 && posts.every((p) => p.id !== undefined);

  const loadOlder = async () => {
    if (!shown || loadingOlder) return;
    // 공지는 오래된 글일 수 있으므로 기준에서 뺀다
    const before = Math.min(...shown.filter((p) => !p.notice).map((p) => p.id ?? Infinity));
    if (!Number.isFinite(before)) return;
    setLoadingOlder(true);
    try {
      const r = await getOlderRequests(before);
      setOlder((o) => mergeRequests(shown, [...o, ...r.posts]).filter((p) => !p.notice));
      setMore(r.more && r.posts.length > 0);
    } catch {
      setNotice("이전 글을 불러오지 못했습니다. 잠시 후 다시 눌러 주세요.");
    } finally {
      setLoadingOlder(false);
    }
  };

  // 공감(이모지): 글 번호가 있는 글과 답글만. 예비 목록(번호 없음)으로 보일 때는 공감 줄을 숨긴다
  const ids = useMemo(
    () => (shown ?? []).flatMap((p) => [...(p.id ? [p.id] : []), ...(p.replies ?? []).map((r) => r.id)]),
    [shown],
  );

  // 새 글이 위에 붙어도 보던 글이 그 자리에 있도록: 보이는 맨 위 글을 기억했다가 그려진 뒤 맞춘다
  const listRef = useRef<HTMLDivElement>(null);
  const anchor = useRef<{ key: string; offset: number } | null>(null);
  const remember = () => {
    const box = listRef.current;
    if (!box || box.scrollTop <= 0) {
      anchor.current = null;
      return;
    }
    for (const el of box.querySelectorAll<HTMLElement>(".req[data-key]")) {
      if (el.offsetTop + el.offsetHeight > box.scrollTop) {
        anchor.current = { key: el.dataset.key!, offset: el.offsetTop - box.scrollTop };
        return;
      }
    }
  };
  useLayoutEffect(() => {
    const box = listRef.current;
    const a = anchor.current;
    if (!box || !a) return;
    const el = box.querySelector<HTMLElement>(`.req[data-key="${a.key}"]`);
    if (el) box.scrollTop = el.offsetTop - a.offset;
  }, [shown]);
  const reactions = useReactions(ids, useCallback((m: string) => setNotice(m), []));

  const submit = async () => {
    if (sending) return;
    if (!name.trim() || !content.trim()) {
      setNotice("이름과 내용을 입력해 주세요.");
      return;
    }
    setSending(true);
    setNotice("");
    const r = await postRequest(name, content);
    setSending(false);
    if (!r.ok) {
      setNotice(r.message || "등록하지 못했습니다. 잠시 후 다시 시도해 주세요.");
      return;
    }
    try {
      localStorage.setItem(NAME_KEY, name.trim());
    } catch {
      /* 무시 */
    }
    setContent("");
    onPosted();
  };

  return (
    <div className="panel panel--request">
      <div className="rows rows--scroll" ref={listRef} onScroll={remember}>
        {posts === null && !error && <p className="rows__empty">사연을 불러오는 중…</p>}
        {posts === null && error && <p className="rows__empty">사연을 불러오지 못했습니다.</p>}
        {posts?.length === 0 && <p className="rows__empty">첫 사연을 남겨 주세요.</p>}
        {shown?.map((p, i) => {
          const key = p.id ? String(p.id) : `${p.day}${p.clock}${p.name}${i}`;
          return (
            // 글과 답글은 모두 글자로만 넣는다 (태그가 실행되지 않음)
            <div className={`req ${p.notice ? "req--notice" : ""}`} key={key} data-key={key}>
              <div className="req__head">
                {p.notice ? <span className="req__badge">공지</span> : <span className="req__name">{p.name}</span>}
                <span className="req__date">{[p.day, p.clock].filter(Boolean).join(" ")}</span>
              </div>
              <div className="req__content">{p.content}</div>
              {p.id && reactions.state[p.id] && (
                <ReactionBar reaction={reactions.state[p.id]} onPick={(k) => reactions.pick(p.id!, k)} />
              )}
              {p.replies?.map((r) => (
                <div className="req__reply" key={r.id}>
                  <div className="req__head">
                    <span className="req__reply-name">와우씨씨엠</span>
                    <span className="req__date">{[r.day, r.clock].filter(Boolean).join(" ")}</span>
                  </div>
                  <div className="req__content">{r.content}</div>
                  {reactions.state[r.id] && (
                    <ReactionBar reaction={reactions.state[r.id]} onPick={(k) => reactions.pick(r.id, k)} />
                  )}
                </div>
              ))}
            </div>
          );
        })}
        {canPage &&
          (more ? (
            <button type="button" className="req-more" disabled={loadingOlder} onClick={() => void loadOlder()}>
              {loadingOlder ? "불러오는 중…" : "이전 글 더 보기"}
            </button>
          ) : (
            <p className="req-end">마지막 글입니다.</p>
          ))}
      </div>
      <div className="write-dock">
        <form
          className="write"
          onSubmit={(e) => {
            e.preventDefault();
            void submit();
          }}
        >
          <input
            className="write__name"
            value={name}
            maxLength={5}
            placeholder="이름"
            onChange={(e) => setName(e.target.value)}
          />
          <input
            className="write__msg"
            value={content}
            placeholder="사연 또는 신청곡을 입력해 주세요"
            onChange={(e) => setContent(e.target.value)}
          />
          <button className="write__send" disabled={sending}>
            {sending ? "등록중" : "등록"}
          </button>
        </form>
        {notice && <p className="write__notice">{notice}</p>}
      </div>
    </div>
  );
}
