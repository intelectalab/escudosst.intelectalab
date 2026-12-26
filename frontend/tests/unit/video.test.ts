import { afterEach, describe, expect, it, vi } from "vitest";
import { contentRange, countWatch, type UploadPlan, uploadVideo, videoMime, videoTime } from "@/lib/video";

describe("lo visto de un video", () => {
  it("suma la reproducción continua y no los saltos", () => {
    const w = { seconds: 0, position: 0, last: -1 };
    [0, 1, 2, 3].forEach((t) => countWatch(w, t));
    countWatch(w, 90);
    [91, 92].forEach((t) => countWatch(w, t));
    expect(w).toEqual({ seconds: 5, position: 3, last: 92 });   // saltar al final no adelanta la posición vista
    countWatch(w, 1);
    expect(w.seconds).toBe(5);
  });
  it("muestra tiempos y tipos", () => {
    expect([videoTime(65), videoTime(3661), videoTime(null)]).toEqual(["1:05", "1:01:01", "—"]);
    expect(videoMime({ name: "Clase.MKV", type: "" })).toBe("video/x-matroska");
    expect(contentRange(0, 10, 25)).toBe("bytes 0-9/25");
  });
});

type Call = { method: string; url: string; headers: Record<string, string>; size: number };
/** Servidor de mentira: responde lo que diga `reply` a cada envío. */
type Reply = { status: number; headers?: Record<string, string | undefined> } | "corte";
function server(reply: (c: Call, n: number) => Reply) {
  const calls: Call[] = [];
  vi.stubGlobal("XMLHttpRequest", class {
    upload = {}; status = 0; onload = () => {}; onerror = () => {}; h: Record<string, string> = {}; r: Record<string, string | undefined> = {}; m = ""; u = "";
    open(m: string, u: string) { this.m = m; this.u = u; }
    setRequestHeader(k: string, v: string) { this.h[k] = v; }
    getResponseHeader(k: string) { return this.r[k] ?? null; }
    abort() {}
    send(b: Blob | null) {
      const c = { method: this.m, url: this.u, headers: this.h, size: b?.size ?? 0 };
      calls.push(c);
      const x = reply(c, calls.length);
      queueMicrotask(() => { if (x === "corte") this.onerror(); else { this.status = x.status; this.r = x.headers ?? {}; this.onload(); } });
    }
  });
  return calls;
}
const file = new File([new Uint8Array(25)], "a.mp4");
const plan = (p: Partial<UploadPlan>): UploadPlan => ({ method: "tus", create: false, url: "https://sube.example/1", headers: {}, chunk: 10, ...p });
const go = (p: UploadPlan) => uploadVideo(file, p, new AbortController().signal, () => undefined);

describe("subida directa", () => {
  afterEach(() => { vi.unstubAllGlobals(); vi.useRealTimers(); });
  it("crea la subida y envía los trozos en orden", async () => {
    const calls = server((c) => c.method === "POST" ? { status: 201, headers: { Location: "/tus/9" } } : { status: 204, headers: { "Upload-Offset": String(Number(c.headers["Upload-Offset"]) + c.size) } });
    await go(plan({ create: true, headers: { VideoId: "x" }, metadata: "title eA==" }));
    expect(calls.map((c) => [c.method, c.url, c.headers["Upload-Offset"], c.size])).toEqual([["POST", "https://sube.example/1", undefined, 0], ["PATCH", "https://sube.example/tus/9", "0", 10], ["PATCH", "https://sube.example/tus/9", "10", 10], ["PATCH", "https://sube.example/tus/9", "20", 5]]);
    expect(calls[1].headers.VideoId).toBe("x");
  });
  it("si se corta, sigue desde donde llegó", async () => {
    vi.useFakeTimers();
    const calls = server((c, n) => n === 2 ? "corte" : c.method === "HEAD" ? { status: 200, headers: { "Upload-Offset": "14" } } : { status: 204, headers: { "Upload-Offset": String(Number(c.headers["Upload-Offset"]) + c.size) } });
    const p = go(plan({}));
    await vi.runAllTimersAsync();
    await p;
    expect(calls.filter((c) => c.method === "PATCH").map((c) => c.headers["Upload-Offset"])).toEqual(["0", "10", "14", "24"]);
  });
  it("por rangos acepta el 308 y avisa si el proveedor rechaza", async () => {
    const calls = server((c) => ({ status: c.headers["Content-Range"].startsWith("bytes 20-") ? 200 : 308 }));
    await go(plan({ method: "put" }));
    expect(calls.map((c) => c.headers["Content-Range"])).toEqual(["bytes 0-9/25", "bytes 10-19/25", "bytes 20-24/25"]);
    server(() => ({ status: 403 }));
    await expect(go(plan({ method: "put" }))).rejects.toThrow("no aceptó");
  });
});
