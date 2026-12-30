import { API, MINI_PAGES, NOTICE_FALLBACK_COUNT, STORY_FALLBACK_COUNT, STATION } from "../config";
import { fetchIcyTitle, wowGet, wowPostRequest, youtubeLive, type YoutubeLive } from "./tauri";

export interface ProgramInfo {
  program: string;
  presenter: string;
  onair: boolean;
}

export interface RequestPost {
  /** 글 번호(wr_id). 공감(이모지)을 연결할 때 쓴다. 예비 목록(미니 페이지)에는 없다 */
  id?: number;
  name: string;
  content: string;
  day: string;
  clock: string;
  /** 와우씨씨엠 답글 (v2.4.0 서버 파일부터) */
  replies?: RequestReply[];
  /** 게시판 공지 (맨 위에 따로 보인다) */
  notice?: boolean;
}

export interface RequestReply {
  id: number;
  content: string;
  day: string;
  clock: string;
}

export interface RecastItem {
  program: string;
  date: string;
  audio: string;
}

export interface Notice {
  title: string;
  link: string;
  date: string; // MM-DD
  /** 올린 시각 (RSS의 dc:date) */
  at?: string;
  kind?: "notice" | "story" | "event";
}

export interface ScheduleItem {
  time: string;
  title: string;
  sub: string;
  /** 편성표에 📹(보이는 방송) 표시가 있는 프로그램 */
  visible: boolean;
  onair: boolean;
}

/** 미니 페이지 코드 주소들(플레이어 전용 → 시험용) 중 처음으로 응답하는 곳을 쓴다 */
async function miniGet(query: string, accept: (body: string) => boolean = () => true): Promise<string> {
  let lastError: unknown = null;
  for (const page of MINI_PAGES) {
    try {
      const body = await wowGet(page + query);
      if (accept(body)) return body;
    } catch (e) {
      lastError = e;
    }
  }
  throw lastError ?? new Error("응답이 없습니다");
}

const isJson = (body: string) => {
  try {
    JSON.parse(body);
    return true;
  } catch {
    return false;
  }
};

const parseHtml = (html: string) => new DOMParser().parseFromString(html, "text/html");
const clean = (s: string | null | undefined) => (s ?? "").replace(/\s+/g, " ").trim();

export async function getProgram(): Promise<ProgramInfo> {
  const d = JSON.parse(await miniGet(API.program, isJson));
  return { program: clean(d.program), presenter: clean(d.presenter), onair: Number(d.onair) === 1 };
}

/** 현재 곡. 방송이 멈췄으면 null */
export async function getSong(): Promise<string | null> {
  try {
    const d = JSON.parse(await wowGet(API.song));
    return d.status === 1 && d.song ? clean(d.song) : null;
  } catch {
    return fetchIcyTitle(STATION.metaUrl);
  }
}

export async function getDjImage(): Promise<string | null> {
  const d = JSON.parse(await wowGet(API.dj));
  return d.image ? new URL(d.image, STATION.site).href : null;
}

/** 줄바꿈(<br>)은 살리고 나머지 태그는 글자만 꺼낸다. innerHTML로 넣지 않으므로 안전하다. */
function textWithBreaks(el: Element | null): string {
  if (!el) return "";
  el.querySelectorAll("br").forEach((br) => br.replaceWith("\n"));
  return (el.textContent ?? "")
    .split("\n")
    .map((l) => l.replace(/\s+/g, " ").trim())
    .filter(Boolean)
    .join("\n");
}

export function parseRequests(html: string): RequestPost[] {
  return [...parseHtml(html).querySelectorAll(".request-item")].map((it) => ({
    name: clean(it.querySelector(".request-name")?.textContent),
    content: textWithBreaks(it.querySelector(".request-content")),
    day: clean(it.querySelector(".request-day")?.textContent),
    clock: clean(it.querySelector(".request-clock")?.textContent),
  }));
}

/** 앱 전용 목록(player_requests.php, JSON)을 해석한다. 형식이 맞지 않으면 null */
const postId = (v: unknown) => (Number.isSafeInteger(v) && (v as number) > 0 ? (v as number) : undefined);
const lines = (v: unknown) =>
  String(v ?? "")
    .split("\n")
    .map((l) => l.replace(/\s+/g, " ").trim())
    .filter(Boolean)
    .join("\n");

function parseItem(it: Record<string, unknown>, notice = false): RequestPost {
  const replies = Array.isArray(it.replies)
    ? (it.replies as Record<string, unknown>[]).flatMap((r) => {
        const id = postId(r?.id);
        const content = lines(r?.content);
        return id && content ? [{ id, content, day: clean(String(r.day ?? "")), clock: clean(String(r.clock ?? "")) }] : [];
      })
    : [];
  return {
    id: postId(it.id),
    name: clean(String(it.name ?? "")),
    content: lines(it.content),
    day: clean(String(it.day ?? "")),
    clock: clean(String(it.clock ?? "")),
    ...(replies.length ? { replies } : {}),
    ...(notice ? { notice } : {}),
  };
}

/**
 * 앱 전용 목록(player_requests.php, JSON)을 해석한다. 형식이 맞지 않으면 null.
 * 공지(notices)가 있으면 맨 앞에 두고, 일반 목록(items)에서 겹치는 글은 뺀다
 * (서버는 예전 와플을 위해 items 에 공지를 그대로 둔다).
 */
export function parsePlayerRequests(json: string): RequestPost[] | null {
  try {
    const d = JSON.parse(json);
    if (!d?.ok || !Array.isArray(d.items)) return null;
    const notices: RequestPost[] = Array.isArray(d.notices)
      ? (d.notices as Record<string, unknown>[]).map((it) => parseItem(it, true)).filter((p) => p.id).slice(0, 2)
      : [];
    const noticeIds = new Set(notices.map((p) => p.id));
    const items = (d.items as Record<string, unknown>[]).map((it) => parseItem(it)).filter((p) => !p.id || !noticeIds.has(p.id));
    return [...notices, ...items];
  } catch {
    return null;
  }
}

/** 사연 목록: 앱 전용 파일(7개)을 먼저 쓰고, 없으면 미니 페이지 목록(4개)을 쓴다 */
export async function getRequests(): Promise<RequestPost[]> {
  try {
    const posts = parsePlayerRequests(await wowGet(API.playerRequests));
    if (posts) return posts;
  } catch {
    /* 파일이 아직 없음 → 기존 목록 */
  }
  return parseRequests(await miniGet(API.requests, (b) => b.includes("request-item") || b.trim() === ""));
}

/** 이 글 번호보다 오래된 사연 7개. more = 더 오래된 글이 남았는지 (예전 서버 파일은 before를 모르므로 앱에서 중복으로 걸러 낸다) */
export async function getOlderRequests(before: number): Promise<{ posts: RequestPost[]; more: boolean }> {
  const body = await wowGet(`${API.playerRequests}&before=${Math.floor(before)}`);
  const posts = parsePlayerRequests(body);
  if (!posts) throw new Error("이전 글을 불러오지 못했습니다.");
  let more = posts.length > 0;
  try {
    const d = JSON.parse(body);
    if (typeof d.more === "boolean") more = d.more && posts.length > 0;
  } catch {
    /* 위에서 이미 해석됨 */
  }
  return { posts: posts.filter((p) => p.id !== undefined && p.id < before), more };
}

/**
 * 최신 목록과 지금까지 불러온 이전 글을 합친다: 공지가 맨 위, 나머지는 글 번호로 중복을 없애고 새 글부터.
 * 최신 목록의 글이 앞서므로 새로 달린 답글이 반영된다.
 */
export function mergeRequests(latest: RequestPost[], older: RequestPost[]): RequestPost[] {
  if (older.length === 0) return latest;
  const notices = latest.filter((p) => p.notice);
  const seen = new Set<number>(notices.flatMap((p) => (p.id ? [p.id] : [])));
  const out: RequestPost[] = [];
  for (const p of [...latest, ...older]) {
    if (p.id === undefined || p.notice) continue;
    if (seen.has(p.id)) continue;
    seen.add(p.id);
    out.push(p);
  }
  return [...notices, ...out.sort((a, b) => (b.id ?? 0) - (a.id ?? 0))];
}

export async function postRequest(name: string, content: string): Promise<{ ok: boolean; message: string }> {
  try {
    // 플레이어 전용 파일에 먼저 보내고, 그 파일이 없을 때(오류·JSON 아님)만 시험용 페이지로 보낸다.
    // 등록이 거절된 경우(ok:false)는 다른 곳에 다시 보내지 않는다 (두 번 올라가지 않게).
    let lastError: unknown = null;
    for (const page of MINI_PAGES) {
      try {
        const body = await wowPostRequest(page, name, content);
        if (!isJson(body)) continue;
        const d = JSON.parse(body);
        return { ok: !!d.ok, message: d.message ?? "" };
      } catch (e) {
        lastError = e;
      }
    }
    throw lastError ?? new Error("등록 결과를 확인하지 못했습니다.");
  } catch (e) {
    return { ok: false, message: e instanceof Error ? e.message : "등록 결과를 확인하지 못했습니다." };
  }
}

/** 편성표는 한국 시각 기준이다. 해외 청취자 PC의 시간대와 상관없이 한국 시각(분)을 구한다. */
export function kstMinutes(now: Date): number {
  const [h, m] = new Intl.DateTimeFormat("en-GB", {
    timeZone: "Asia/Seoul",
    hour: "2-digit",
    minute: "2-digit",
    hourCycle: "h23",
  })
    .format(now)
    .split(":")
    .map(Number);
  return h * 60 + m;
}

/** 편성 목록은 오늘부터 시간순이다. 시각이 줄어들면 다음 날로 넘어간 것으로 본다. */
export function markOnAir(items: Omit<ScheduleItem, "onair">[], now: Date): ScheduleItem[] {
  const nowMin = kstMinutes(now);
  let day = 0;
  let prev = -1;
  let active = -1;
  items.forEach((it, i) => {
    const m = /^(\d{1,2}):(\d{2})$/.exec(it.time);
    if (!m) return;
    const min = Number(m[1]) * 60 + Number(m[2]);
    if (min < prev) day += 1;
    prev = min;
    if (day === 0 && min <= nowMin) active = i;
  });
  return items.map((it, i) => ({ ...it, onair: i === active }));
}

export function parseMiniPage(html: string, now = new Date()) {
  const doc = parseHtml(html);
  const tpl = (id: string) =>
    (doc.getElementById(id) as HTMLTemplateElement | null)?.content ?? doc.createDocumentFragment();

  const recasts: RecastItem[] = [...tpl("recastTemplate").querySelectorAll(".recast-item")]
    .map((it) => ({
      program: clean(it.querySelector(".recast-program")?.textContent),
      date: clean(it.querySelector(".recast-date")?.textContent),
      audio: it.querySelector(".recast-play")?.getAttribute("data-audio") ?? "",
    }))
    .filter((r) => r.audio);

  const rows = [...tpl("scheduleTemplate").querySelectorAll(".title_item")].map((li) => {
    const visible = [...li.querySelectorAll("img")].some(
      (img) => /video\.png/.test(img.getAttribute("src") ?? "") || img.getAttribute("title") === "보이는 방송",
    );
    const sub = clean(li.querySelector("#guest_name")?.textContent).replace(/^┗\s*/, "");
    li.querySelector("#guest_name")?.remove();
    const text = clean(li.textContent).replace(/방송중|ON AIR/gi, "").trim();
    const tm = /(\d{1,2}:\d{2})/.exec(text);
    const time = tm ? tm[1].padStart(5, "0") : "";
    const title = clean(time ? text.replace(tm![1], "") : text);
    return { time, title, sub, visible };
  });

  return { recasts, schedule: markOnAir(rows, now) };
}

/** 앱 전용 다시듣기 목록 (server/player_lists.php) */
export function parsePlayerRecasts(body: string): RecastItem[] {
  const d = JSON.parse(body);
  if (!d?.ok || !Array.isArray(d.items)) throw new Error(d?.error ?? "bad_response");
  return d.items
    .map((r: Partial<RecastItem>) => ({ program: clean(r.program), date: clean(r.date), audio: clean(r.audio) }))
    .filter((r: RecastItem) => /^https?:\/\//.test(r.audio));
}

/**
 * 앱 전용 목록이 미니 페이지와 같은 회차를 가리키는지 확인한다.
 * 서버 파일이 게시판 칸을 잘못 읽었으면(음성 주소가 다르면) 쓰지 않는다.
 */
export function pickRecasts(fromPage: RecastItem[], fromApi: RecastItem[] | null): RecastItem[] {
  if (!fromApi || fromApi.length === 0) return fromPage;
  if (fromPage.length === 0) return fromApi;
  const apiAudios = new Set(fromApi.map((r) => r.audio));
  return apiAudios.has(fromPage[0].audio) && fromApi.length > fromPage.length ? fromApi : fromPage;
}

export async function getMiniPage() {
  const [page, more] = await Promise.all([
    miniGet(API.miniPage, (b) => b.includes("scheduleTemplate") || b.includes("recastTemplate")).then((x) =>
      parseMiniPage(x),
    ),
    wowGet(API.playerRecasts)
      .then(parsePlayerRecasts)
      .catch(() => null),
  ]);
  return { ...page, recasts: pickRecasts(page.recasts, more) };
}

/** 공지사항 RSS. 링크의 &amp;가 두 번 이스케이프되어 오므로 한 번 더 풀어 준다. */
export function parseNotices(xml: string, limit = 5): Notice[] {
  const doc = new DOMParser().parseFromString(xml, "text/xml");
  return [...doc.querySelectorAll("item")].slice(0, limit).map((it) => {
    const date = clean(it.getElementsByTagName("dc:date")[0]?.textContent);
    const m = /^\d{4}-(\d{2})-(\d{2})/.exec(date);
    return {
      title: clean(it.querySelector("title")?.textContent),
      link: clean(it.querySelector("link")?.textContent).replace(/&amp;/g, "&"),
      date: m ? `${m[1]}-${m[2]}` : "",
      at: date,
    };
  });
}

/** 끝난 이벤트 제목 앞머리: [종료], [당첨자발표], [당첨자 발표], [마감], [결과] */
const ENDED_EVENT = /^\s*[\[(【]\s*(종료|마감|결과|당첨자\s*발표)/;
/** 이 기간이 지난 글은 [종료] 표시가 없어도 진행 중으로 보지 않는다 */
const EVENT_MAX_AGE_DAYS = 60;

/** 이벤트 게시판에서 진행 중인 이벤트만 고른다 */
export function parseActiveEvents(xml: string, now = new Date(), limit = 3): Notice[] {
  return parseNotices(xml, 20)
    .filter((e) => !ENDED_EVENT.test(e.title))
    .filter((e) => {
      const t = e.at ? Date.parse(e.at) : NaN;
      return Number.isFinite(t) && now.getTime() - t <= EVENT_MAX_AGE_DAYS * 86_400_000;
    })
    .slice(0, limit)
    .map((e) => ({ ...e, kind: "event" as const }));
}

/** 두 목록을 번갈아 늘어놓는다: 가, 나, 가, 나… (한쪽이 모자라면 남은 쪽만). 종류 표시가 없으면 공지로 본다 */
export function interleave(notices: Notice[], events: Notice[]): Notice[] {
  const out: Notice[] = [];
  for (let i = 0; i < Math.max(notices.length, events.length); i++) {
    if (notices[i]) out.push({ ...notices[i], kind: notices[i].kind ?? "notice" });
    if (events[i]) out.push(events[i]);
  }
  return out;
}

/** 앱 전용 이벤트 목록 (server/player_lists.php). 서버가 이벤트 기간 안에 있는 글만 보내 준다 */
export function parsePlayerEvents(body: string, limit = 3): Notice[] {
  const d = JSON.parse(body);
  if (!d?.ok || !Array.isArray(d.items)) throw new Error(d?.error ?? "bad_response");
  return d.items
    .map((e: { title?: string; link?: string; date?: string }) => ({
      title: clean(e.title),
      link: clean(e.link),
      date: clean(e.date),
      kind: "event" as const,
    }))
    .filter((e: Notice) => e.title && /^https:\/\/wowccm\.net\//.test(e.link))
    .slice(0, limit);
}

/** 앱 전용 공지 목록 (server/player_lists.php). 몇 개를 보낼지는 서버가 정한다 */
export function parsePlayerNotices(body: string): Notice[] {
  const d = JSON.parse(body);
  if (!d?.ok || !Array.isArray(d.items)) throw new Error(d?.error ?? "bad_response");
  return d.items
    .map((n: { title?: string; link?: string; date?: string; at?: string }) => ({
      title: clean(n.title),
      link: clean(n.link),
      date: clean(n.date),
      at: clean(n.at),
    }))
    .filter((n: Notice) => n.title && /^https:\/\/wowccm\.net\//.test(n.link))
    .slice(0, 10);
}

/** 공지: 앱 전용 목록 → (없으면) 공지사항 게시판 RSS의 최근 글 몇 개 */
async function getNoticeList(): Promise<Notice[]> {
  try {
    return parsePlayerNotices(await wowGet(API.playerNotices));
  } catch {
    return parseNotices(await wowGet(API.notices), NOTICE_FALLBACK_COUNT);
  }
}

/** 진행 중인 이벤트: 앱 전용 목록 → (없으면) 이벤트 게시판 RSS */
async function getEvents(): Promise<Notice[]> {
  try {
    return parsePlayerEvents(await wowGet(API.playerEvents));
  } catch {
    return wowGet(API.events)
      .then((x) => parseActiveEvents(x))
      .catch(() => [] as Notice[]);
  }
}

/** 와우스토리: 앱 전용 목록 → (없으면) 와우스토리 게시판 RSS. 못 읽으면 빈 목록 */
async function getStoryList(): Promise<Notice[]> {
  try {
    return parsePlayerNotices(await wowGet(API.playerStories));
  } catch {
    return wowGet(API.stories)
      .then((x) => parseNotices(x, STORY_FALLBACK_COUNT))
      .catch(() => [] as Notice[]);
  }
}

/**
 * 맨 아래 한 줄에 돌아가며 보여 줄 공지·와우스토리·이벤트.
 * 공지와 와우스토리를 번갈아 놓고, 그 사이사이에 진행 중인 이벤트를 끼운다.
 * 어느 하나를 못 읽어도 나머지는 나온다.
 */
export async function getNotices(): Promise<Notice[]> {
  const [notices, stories, events] = await Promise.all([
    getNoticeList().catch(() => [] as Notice[]),
    getStoryList(),
    getEvents(),
  ]);
  const news = interleave(
    notices.map((n) => ({ ...n, kind: "notice" as const })),
    stories.map((s) => ({ ...s, kind: "story" as const })),
  );
  return interleave(news, events);
}

/**
 * 보이는 방송(유튜브 라이브) 여부.
 * 1순위: wowccm.net 서버가 YouTube API로 확인한 결과 (API 키는 서버에만 있다)
 * 2순위: 앱이 유튜브 채널 페이지를 직접 확인
 * 둘 다 실패하면 오류를 던지고, 화면은 편성표의 보이는 방송 표시로 대신 판단한다.
 */
export async function getYoutubeLive(): Promise<YoutubeLive> {
  try {
    const d = JSON.parse(await wowGet(API.youtubeLive));
    if (typeof d.live === "boolean" && !d.error) {
      return {
        live: d.live,
        url: d.url ?? null,
        videoId: d.videoId ?? null,
        channelId: d.channelId ?? null,
        title: d.title ?? "",
      };
    }
  } catch {
    /* 서버 파일이 아직 없거나 오류 → 다음 방법 */
  }
  return youtubeLive();
}

/** https://www.youtube.com/watch?v=XXXXXXXXXXX → XXXXXXXXXXX */
export function videoIdFromUrl(url: string | null | undefined): string | null {
  const m = /[?&]v=([A-Za-z0-9_-]{11})/.exec(url ?? "");
  return m ? m[1] : null;
}

/** wowccm.net에 영상 페이지(visible_embed.php)가 올라가 있는지 */
export async function hasEmbedPage(): Promise<boolean> {
  try {
    return (await wowGet(`${API.visibleEmbed}?check=1`)).trim() === "ok";
  } catch {
    return false;
  }
}

/**
 * 플레이어 안에 띄울 영상 주소.
 * wowccm.net 영상 페이지를 거치면 유튜브가 "wowccm.net에서 온 재생"으로 인식해 막히지 않는다.
 * 그 페이지가 없으면 유튜브 영상을 직접 불러온다.
 */
export function embedSrc(target: { videoId?: string | null; channelId?: string | null }, viaSite: boolean): string | null {
  const { videoId, channelId } = target;
  if (!videoId && !channelId) return null;
  if (viaSite) {
    const q = videoId ? `v=${encodeURIComponent(videoId)}` : `c=${encodeURIComponent(channelId!)}`;
    return `${STATION.site}${API.visibleEmbed}?${q}`;
  }
  const opts = "autoplay=1&playsinline=1&rel=0&modestbranding=1";
  return videoId
    ? `https://www.youtube.com/embed/${videoId}?${opts}`
    : `https://www.youtube.com/embed/live_stream?channel=${channelId}&${opts}`;
}
