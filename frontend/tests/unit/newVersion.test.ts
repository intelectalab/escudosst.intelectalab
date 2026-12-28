// Página abierta desde antes de una actualización: se recarga sola una vez, nunca sin fin ni sin conexión.
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { isMissingFile, loadNewVersion } from "@/lib/newVersion";

const missing = Object.assign(new Error("Loading chunk 6120 failed."), { name: "ChunkLoadError" });

describe("versión nueva", () => {
  beforeEach(() => window.sessionStorage.clear());
  afterEach(() => vi.restoreAllMocks());

  it("reconoce el archivo que falta y no confunde otros errores", () => {
    expect(isMissingFile(missing)).toBe(true);
    expect(isMissingFile(new Error("Cannot read properties of null"))).toBe(false);
    expect(isMissingFile(null)).toBe(false);
  });

  it("recarga una sola vez", async () => {
    const reload = vi.fn();
    expect(await loadNewVersion(missing, reload)).toBe(true);
    expect(await loadNewVersion(missing, reload)).toBe(false);
    expect(reload).toHaveBeenCalledOnce();
  });

  it("no recarga sin conexión ni por otro error", async () => {
    const reload = vi.fn();
    await loadNewVersion(new Error("otro"), reload);
    vi.spyOn(navigator, "onLine", "get").mockReturnValue(false);
    await loadNewVersion(missing, reload);
    expect(reload).not.toHaveBeenCalled();
  });
});
