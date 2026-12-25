import { readdirSync, readFileSync, statSync } from "node:fs";
import { join } from "node:path";
import { afterEach, describe, expect, it, vi } from "vitest";
import { limaDay, limaMonth } from "@/lib/limaDay";

const files = (dir: string): string[] => readdirSync(dir).flatMap((n) => {
  const p = join(dir, n);
  return statSync(p).isDirectory() ? files(p) : /\.tsx?$/.test(n) ? [p] : [];
});

describe("hoy en Lima", () => {
  afterEach(() => vi.useRealTimers());

  it("a las 8:47 p. m. sigue siendo el mismo día y el mismo mes", () => {
    vi.useFakeTimers();
    vi.setSystemTime(new Date("2026-12-25T01:47:00Z"));
    expect(limaDay()).toBe("2026-12-24");
    expect(limaDay(30)).toBe("2027-01-23");
    vi.setSystemTime(new Date("2027-01-01T03:00:00Z"));
    expect(limaMonth()).toBe("2026-12");
  });

  it("ninguna pantalla calcula «hoy» con la hora universal", () => {
    const bad = ["app", "components", "lib"].flatMap(files).filter((f) => /new Date\((Date\.now\(\)[^)]*)?\)\.toISOString\(\)\.(slice\(0, ?(7|10)\)|split)/.test(readFileSync(f, "utf8")));
    expect(bad).toEqual([]);
  });
});
