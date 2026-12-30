// @vitest-environment jsdom
import { describe, expect, it } from "vitest";
import { choose, KINDS, parseReact } from "./reactions";
import { parsePlayerRequests } from "./api";

describe("공감 종류", () => {
  it("순서가 서버 저장 번호와 같다 (바꾸면 안 됨)", () => {
    expect(KINDS.map((k) => k[1])).toEqual(["좋아요", "아멘", "최고예요", "웃겨요", "위로해요", "축하해요"]);
  });
});

describe("parseReact", () => {
  it("서버 응답을 읽는다", () => {
    const r = parseReact('{"ok":true,"items":{"75942":{"n":[0,0,2,0,0,0],"me":3},"75941":{"n":[1,0,0,0,0,0],"me":0}}}');
    expect(r).toEqual({
      ok: true,
      items: { 75942: { n: [0, 0, 2, 0, 0, 0], me: 3 }, 75941: { n: [1, 0, 0, 0, 0, 0], me: 0 } },
    });
  });
  it("실패하면 서버 메시지를 돌려준다", () => {
    expect(parseReact('{"ok":false,"message":"잠시 후 다시 눌러 주세요."}')).toEqual({
      ok: false,
      message: "잠시 후 다시 눌러 주세요.",
    });
    expect(parseReact("<html>")).toEqual({ ok: false, message: "" });
  });
  it("이상한 값은 바로잡거나 버린다", () => {
    const r = parseReact('{"ok":true,"items":{"x":{"n":[1]},"5":{"n":[-1,"2"],"me":9},"6":{"me":1}}}');
    expect(r).toEqual({ ok: true, items: { 5: { n: [0, 2, 0, 0, 0, 0], me: 0 } } });
  });
});

describe("choose", () => {
  const base = { n: [0, 0, 2, 0, 0, 0], me: 0 };
  it("새로 고르면 하나 늘어난다", () => {
    expect(choose(base, 1)).toEqual({ next: { n: [1, 0, 2, 0, 0, 0], me: 1 }, pick: 1 });
  });
  it("같은 것을 다시 누르면 취소", () => {
    expect(choose({ n: [1, 0, 2, 0, 0, 0], me: 1 }, 1)).toEqual({ next: { n: [0, 0, 2, 0, 0, 0], me: 0 }, pick: 0 });
  });
  it("다른 것을 누르면 바뀐다 (한 사람 하나)", () => {
    expect(choose({ n: [0, 0, 3, 0, 0, 0], me: 3 }, 6)).toEqual({ next: { n: [0, 0, 2, 0, 0, 1], me: 6 }, pick: 6 });
  });
});

describe("사연 목록의 글 번호", () => {
  it("id가 있으면 읽고, 없거나 이상하면 비워 둔다 (예전 서버 파일도 동작)", () => {
    const list = parsePlayerRequests(
      '{"ok":true,"items":[{"id":75942,"name":"샬롬","content":"a","day":"12-30","clock":"11:52"},{"name":"옛","content":"b","day":"","clock":""},{"id":"x","name":"c","content":"c","day":"","clock":""}]}',
    );
    expect(list?.map((p) => p.id)).toEqual([75942, undefined, undefined]);
  });
});

describe("이전 글 합치기", () => {
  const p = (id: number) => ({ id, name: `n${id}`, content: "c", day: "", clock: "" });
  it("중복 없이 새 글부터, 최신 목록에서 밀려난 글도 남는다", async () => {
    const { mergeRequests } = await import("./api");
    expect(mergeRequests([p(10), p(9)], []).map((x) => x.id)).toEqual([10, 9]);
    // 새 글 11이 올라와 9가 최신 목록에서 밀려나도, 쌓아 둔 9는 그대로 보인다
    expect(mergeRequests([p(11), p(10)], [p(9), p(8), p(10)]).map((x) => x.id)).toEqual([11, 10, 9, 8]);
  });
});
