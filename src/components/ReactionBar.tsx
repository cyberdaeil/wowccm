import { useEffect, useLayoutEffect, useRef, useState } from "react";
import { createPortal } from "react-dom";
import { KINDS, type Reaction } from "../lib/reactions";

/** 회색 선으로 그린 "얼굴 + 더하기" (홈페이지와 같은 그림). 색 있는 이모지는 이미 누른 공감처럼 보여서 쓰지 않는다 */
function AddFaceIcon() {
  return (
    <svg
      viewBox="0 0 24 24"
      width="19"
      height="19"
      aria-hidden="true"
      fill="none"
      stroke="currentColor"
      strokeWidth="1.8"
      strokeLinecap="round"
    >
      <circle cx="10.5" cy="13" r="8" />
      <path d="M7.3 15.2a4 4 0 0 0 6.4 0M8 11v.2M13 11v.2M20 2.5v6M17 5.5h6" />
    </svg>
  );
}

interface Props {
  reaction: Reaction;
  onPick: (k: number) => void;
}

/** 사연 아래 공감 줄: 0보다 큰 공감만 "이모지 숫자"로, 그 옆에 고르기 단추 */
export function ReactionBar({ reaction, onPick }: Props) {
  const [open, setOpen] = useState(false);
  const addRef = useRef<HTMLButtonElement>(null);

  return (
    <div className="react">
      {KINDS.map(([emo, label], i) =>
        reaction.n[i] > 0 ? (
          <button
            key={i}
            type="button"
            className={`react__chip ${reaction.me === i + 1 ? "is-on" : ""}`}
            aria-pressed={reaction.me === i + 1}
            aria-label={`${label} ${reaction.n[i]}명`}
            title={label}
            onClick={() => onPick(i + 1)}
          >
            <span className="react__emo">{emo}</span>
            <span>{reaction.n[i]}</span>
          </button>
        ) : null,
      )}
      <button
        ref={addRef}
        type="button"
        className={`react__add ${open ? "is-open" : ""}`}
        aria-label="공감 고르기"
        aria-haspopup="true"
        aria-expanded={open}
        title="공감하기"
        onClick={() => setOpen((o) => !o)}
      >
        <AddFaceIcon />
      </button>
      {open && (
        <Picker
          anchor={addRef}
          me={reaction.me}
          onPick={(k) => {
            setOpen(false);
            onPick(k);
            addRef.current?.focus();
          }}
          onClose={(back) => {
            setOpen(false);
            if (back) addRef.current?.focus();
          }}
        />
      )}
    </div>
  );
}

const GAP = 6;

/** 이모지 6개와 이름. 단추 위쪽에, 자리가 없으면 아래쪽에 띄우고 창 밖으로 잘리지 않게 한다 */
function Picker({
  anchor,
  me,
  onPick,
  onClose,
}: {
  anchor: React.RefObject<HTMLButtonElement | null>;
  me: number;
  onPick: (k: number) => void;
  onClose: (back: boolean) => void;
}) {
  const box = useRef<HTMLDivElement>(null);
  const [pos, setPos] = useState<{ left: number; top: number } | null>(null);

  useLayoutEffect(() => {
    const a = anchor.current?.getBoundingClientRect();
    const b = box.current;
    if (!a || !b) return;
    const w = b.offsetWidth;
    const h = b.offsetHeight;
    const vw = document.documentElement.clientWidth;
    const vh = document.documentElement.clientHeight;
    const left = Math.max(GAP, Math.min(a.left - 8, vw - w - GAP));
    let top = a.top - h - GAP;
    if (top < GAP) top = a.bottom + GAP; // 위에 자리가 없으면 아래로
    top = Math.max(GAP, Math.min(top, vh - h - GAP)); // 그래도 창 안에
    setPos({ left, top });
    b.querySelector<HTMLButtonElement>("button")?.focus({ preventScroll: true });
  }, [anchor]);

  // 바깥을 누르거나, Esc, 목록을 굴리거나 창 크기가 바뀌면 닫는다
  useEffect(() => {
    const down = (e: MouseEvent) => {
      const t = e.target as Node;
      if (box.current?.contains(t) || anchor.current?.contains(t)) return;
      onClose(false);
    };
    const key = (e: KeyboardEvent) => e.key === "Escape" && onClose(true);
    const away = (e: Event) => {
      if (box.current?.contains(e.target as Node)) return;
      onClose(false);
    };
    window.addEventListener("mousedown", down);
    window.addEventListener("keydown", key);
    window.addEventListener("scroll", away, true);
    window.addEventListener("resize", away);
    return () => {
      window.removeEventListener("mousedown", down);
      window.removeEventListener("keydown", key);
      window.removeEventListener("scroll", away, true);
      window.removeEventListener("resize", away);
    };
  }, [anchor, onClose]);

  return createPortal(
    <div
      ref={box}
      className="react-picker"
      role="group"
      aria-label="공감 고르기"
      style={pos ? { left: pos.left, top: pos.top } : { visibility: "hidden", left: 0, top: 0 }}
    >
      {KINDS.map(([emo, label], i) => (
        <button
          key={i}
          type="button"
          className={me === i + 1 ? "is-on" : ""}
          aria-label={label}
          aria-pressed={me === i + 1}
          onClick={() => onPick(i + 1)}
        >
          <span className="react__emo">{emo}</span>
          <small>{label}</small>
        </button>
      ))}
    </div>,
    document.body,
  );
}
