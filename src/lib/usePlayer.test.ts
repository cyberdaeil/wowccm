// @vitest-environment jsdom
import { describe, expect, it } from "vitest";
import { LIVE_STUCK_MS, liveStuck } from "./usePlayer";

describe("liveStuck", () => {
  it("접속 직후나 소리가 나아가는 중이면 멈춘 게 아니다", () => {
    expect(liveStuck(1000, 1000)).toBe(false);
    expect(liveStuck(1000, 1000 + 3000)).toBe(false); // stalled가 오는 3초쯤
    expect(liveStuck(1000, 1000 + LIVE_STUCK_MS - 1)).toBe(false);
  });
  it("20초 동안 나아가지 않으면 멈춘 것", () => {
    expect(LIVE_STUCK_MS).toBe(20_000);
    expect(liveStuck(1000, 1000 + LIVE_STUCK_MS)).toBe(true);
  });
});
