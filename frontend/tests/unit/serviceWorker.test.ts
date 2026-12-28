// @vitest-environment node
// Service worker (public/sw.js): una página o un archivo que llegó bien del servidor se entrega aunque no se pueda guardar la copia.
import { readFileSync } from "node:fs";
import path from "node:path";
import { describe, expect, it, vi } from "vitest";

type Handler = (e: { request: unknown; respondWith: (p: Promise<Response>) => void }) => void;

function boot(opts: { network: () => Promise<Response>; full?: boolean; saved?: string }) {
  const handlers: Record<string, Handler> = {};
  const put = vi.fn(async () => {
    if (opts.full) throw new Error("QuotaExceededError");
  });
  const cache = { put, match: async () => (opts.saved ? new Response(opts.saved) : undefined), add: async () => undefined };
  const self = { addEventListener: (n: string, h: Handler) => (handlers[n] = h), location: { origin: "https://escudo.test" }, clients: {}, skipWaiting: () => undefined };
  const code = readFileSync(path.resolve(__dirname, "../../public/sw.js"), "utf8");
  new Function("self", "caches", "fetch", code)(self, { open: async () => cache, keys: async () => [], delete: async () => true }, opts.network);
  const ask = async (url: string, mode = "navigate") => {
    let out: Promise<Response> | undefined;
    handlers.fetch({ request: { method: "GET", url: `https://escudo.test${url}`, mode, headers: new Headers() }, respondWith: (p) => (out = p) });
    return (await out!).text();
  };
  return { ask, put };
}
const ok = (t: string) => async () => {
  const r = new Response(t);
  Object.defineProperty(r, "type", { value: "basic" });
  return r;
};

describe("service worker", () => {
  it("sin espacio para guardar, entrega la página nueva y no la copia vieja", async () => {
    expect(await boot({ network: ok("nueva"), full: true, saved: "vieja" }).ask("/inicio")).toBe("nueva");
  });
  it("sin espacio para guardar, un archivo de la versión nueva también llega", async () => {
    expect(await boot({ network: ok("archivo"), full: true }).ask("/_next/static/chunks/a.js", "cors")).toBe("archivo");
  });
  it("guarda la copia cuando puede, y sin señal usa la última", async () => {
    const con = boot({ network: ok("nueva") });
    expect(await con.ask("/inicio")).toBe("nueva");
    expect(con.put).toHaveBeenCalledOnce();
    expect(await boot({ network: async () => { throw new TypeError("sin señal"); }, saved: "vieja" }).ask("/inicio")).toBe("vieja");
  });
});
