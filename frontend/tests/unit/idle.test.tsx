// Cierre por inactividad: qué cuenta como uso, aviso de 60 segundos, pestañas, video, subidas y sin conexión.
import { act, cleanup, fireEvent, render, screen } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

type Call = { path: string; background: string | null; body: Record<string, unknown> | null };
let calls: Call[];
let server: { idle: number; last: number; alive: boolean; down: boolean };
let online: boolean;
let onLogout: ReturnType<typeof vi.fn<() => void>>;

const MIN = 60_000;

/** Un servidor de mentira con la misma regla del real: lo que llega con X-Background: 1 no cuenta como uso. */
function fakeFetch(input: RequestInfo | URL, init?: RequestInit): Promise<Response> {
  if (server.down) return Promise.reject(new TypeError("red"));
  const headers = new Headers(init?.headers);
  const background = headers.get("X-Background");
  const path = String(input).split("/api/v1")[1];
  const body = typeof init?.body === "string" ? JSON.parse(init.body) : null;
  calls.push({ path, background, body });
  const json = (status: number, data: unknown) => Promise.resolve(new Response(status === 204 ? null : JSON.stringify(data), { status }));
  if (Date.now() - server.last > server.idle * MIN) server.alive = false;
  if (!server.alive) return json(401, { type: "unauthenticated", title: "Sesión" });
  if (path === "/auth/logout") { server.alive = false; return json(204, null); }
  if (background !== "1") server.last = Date.now();
  if (path === "/auth/activity") return json(200, { data: { idle_minutes: server.idle, remaining_seconds: Math.round((server.idle * MIN - (Date.now() - server.last)) / 1000) } });
  return json(200, { data: [] });
}

async function load(idle = 5) {
  vi.resetModules();
  delete (window as unknown as Record<string, unknown>).__escudoFetch;
  delete (window as unknown as Record<string, unknown>).__escudoIdle;
  window.fetch = fakeFetch as typeof fetch;
  server = { idle, last: Date.now(), alive: true, down: false };
  const { session } = await import("@/lib/session");
  const { IdleGuard } = await import("@/components/IdleGuard");
  const idleLib = await import("@/lib/idle");
  const { api } = await import("@/lib/api");
  session.setToken(null);
  const expire = vi.spyOn(session, "expire").mockImplementation(() => session.clear());
  render(<IdleGuard onLogout={onLogout} />);
  await pass(0);
  return { session, idleLib, api, expire };
}
const pass = (ms: number) => act(() => vi.advanceTimersByTimeAsync(ms));
const dialog = () => screen.queryByRole("alertdialog");

beforeEach(() => {
  vi.useFakeTimers({ now: new Date("2026-12-30T15:00:00Z") });
  localStorage.clear();
  sessionStorage.clear();
  calls = [];
  online = true;
  onLogout = vi.fn<() => void>();
  vi.spyOn(navigator, "onLine", "get").mockImplementation(() => online);
});
afterEach(() => { cleanup(); vi.useRealTimers(); vi.restoreAllMocks(); });

describe("cierre por inactividad", () => {
  it("avisa 60 segundos antes y cierra al llegar a cero", async () => {
    const { expire } = await load();
    await pass(4 * MIN - 5_000);
    expect(dialog()).toBeNull();
    await pass(8_000);
    expect(dialog()).not.toBeNull();
    expect(Number(screen.getByRole("timer").textContent!.split(" ")[0])).toBeGreaterThan(54);
    expect(expire).not.toHaveBeenCalled();
    await pass(60_000);
    expect(calls.at(-1)!.path).toBe("/auth/logout");
    expect(expire).toHaveBeenCalledTimes(1);
    expect(localStorage.getItem("escudo.idle.closed")).not.toBeNull();
  });

  it("«Seguir trabajando» quita el aviso y renueva la sesión en el servidor", async () => {
    const { expire } = await load();
    await pass(4 * MIN + 20_000);
    fireEvent.click(screen.getByText("Seguir trabajando"));
    await pass(1_000);
    expect(dialog()).toBeNull();
    expect(calls.at(-1)).toMatchObject({ path: "/auth/activity", background: "0", body: { active: true } });
    await pass(3 * MIN);
    expect(dialog()).toBeNull();
    expect(expire).not.toHaveBeenCalled();
  });

  it("«Salir» usa la salida normal", async () => {
    await load();
    await pass(4 * MIN + 5_000);
    fireEvent.click(screen.getByText("Salir"));
    expect(onLogout).toHaveBeenCalledTimes(1);
  });

  it("con el aviso en pantalla, mover el ratón no basta", async () => {
    const { expire } = await load();
    await pass(4 * MIN + 10_000);
    fireEvent.keyDown(window, { key: "a" });
    await pass(1_000);
    expect(dialog()).not.toBeNull();
    await pass(MIN);
    expect(expire).toHaveBeenCalled();
  });

  it("las consultas automáticas van marcadas y no evitan el cierre", async () => {
    const { api, expire } = await load();
    const bell = setInterval(() => void api("/notifications").catch(() => undefined), 30_000);
    await pass(5 * MIN + 2_000);
    clearInterval(bell);
    const polls = calls.filter((c) => c.path === "/notifications");
    expect(polls.length).toBeGreaterThan(7);
    expect(polls.every((c) => c.background === "1")).toBe(true);
    expect(expire).toHaveBeenCalledTimes(1);
  });

  it("lo que pide la persona no va marcado como automático", async () => {
    const { api } = await load();
    await pass(2 * MIN);
    fireEvent.pointerDown(window);
    await api("/workers");
    expect(calls.at(-1)).toMatchObject({ path: "/workers", background: null });
  });

  it("quien escribe un formulario largo sin guardar sigue adentro, y el servidor se entera", async () => {
    const { expire } = await load();
    for (let i = 0; i < 40; i++) { fireEvent.keyDown(window, { key: "a" }); await pass(20_000); }
    expect(dialog()).toBeNull();
    expect(expire).not.toHaveBeenCalled();
    expect(Date.now() - server.last).toBeLessThan(61_000);
    expect(calls.filter((c) => c.path === "/auth/activity").length).toBeLessThan(30);   // no satura al servidor
  });

  it("usar otra pestaña mantiene viva esta y le quita el aviso", async () => {
    const { expire } = await load();
    await pass(4 * MIN + 10_000);
    expect(dialog()).not.toBeNull();
    localStorage.setItem("escudo.idle.last", String(Date.now()));   // lo escribe la otra pestaña
    server.last = Date.now();
    await pass(1_000);
    expect(dialog()).toBeNull();
    await pass(3 * MIN);
    expect(expire).not.toHaveBeenCalled();
  });

  it("si otra pestaña cerró por inactividad, esta se cierra al momento", async () => {
    const { expire } = await load();
    window.dispatchEvent(new StorageEvent("storage", { key: "escudo.idle.closed", newValue: String(Date.now()) }));
    expect(expire).toHaveBeenCalledTimes(1);
  });

  it("si el servidor sabe de un uso que esta pestaña no vio, no avisa ni cierra", async () => {
    const { expire } = await load();
    await pass(3 * MIN);
    server.last = Date.now();
    await pass(2 * MIN + 30_000);
    expect(dialog()).toBeNull();
    expect(expire).not.toHaveBeenCalled();
  });

  it("sin conexión no se cierra; al volver, sí", async () => {
    const { expire } = await load();
    online = false;
    await pass(20 * MIN);
    expect(dialog()).toBeNull();
    expect(expire).not.toHaveBeenCalled();
    online = true;
    await pass(3_000);
    expect(expire).toHaveBeenCalledTimes(1);
  });

  it("con señal pero sin respuesta del servidor tampoco se cierra", async () => {
    const { expire } = await load();
    await pass(4 * MIN + 10_000);
    server.down = true;
    await pass(3 * MIN);
    expect(dialog()).toBeNull();
    expect(expire).not.toHaveBeenCalled();
    server.down = false;
    await pass(15_000);
    expect(expire).toHaveBeenCalledTimes(1);
  });

  it("un video en marcha mantiene la sesión; en pausa, el tiempo corre", async () => {
    const { expire } = await load();
    const video = document.createElement("video");
    document.body.append(video);
    let paused = false;
    Object.defineProperty(video, "paused", { get: () => paused });
    for (let i = 0; i < 12 * 60; i += 5) { video.dispatchEvent(new Event("timeupdate")); await pass(5_000); }
    expect(dialog()).toBeNull();
    expect(expire).not.toHaveBeenCalled();
    expect(Date.now() - server.last).toBeLessThan(61_000);
    paused = true;
    for (let i = 0; i < 5 * 60 + 5; i += 5) { video.dispatchEvent(new Event("timeupdate")); await pass(5_000); }
    expect(expire).toHaveBeenCalledTimes(1);
    video.remove();
  });

  it("los videos de adorno que se repiten y la cámara no cuentan", async () => {
    const { expire } = await load();
    const video = document.createElement("video");
    video.loop = true;
    document.body.append(video);
    Object.defineProperty(video, "paused", { get: () => false });
    for (let i = 0; i < 5 * 60 + 5; i += 5) { video.dispatchEvent(new Event("timeupdate")); await pass(5_000); }
    expect(expire).toHaveBeenCalledTimes(1);
    video.remove();
  });

  it("una subida que tarda más que el límite no se corta", async () => {
    const { idleLib, expire } = await load();
    let done!: () => void;
    const up = idleLib.whileBusy(new Promise<void>((r) => { done = r; }));
    await pass(12 * MIN);
    expect(dialog()).toBeNull();
    expect(expire).not.toHaveBeenCalled();
    done();
    await act(() => up);
    await pass(5 * MIN + 15_000);
    expect(expire).toHaveBeenCalledTimes(1);
  });

  it("al despertar el equipo después de horas, mover el ratón no revive la sesión", async () => {
    const { expire } = await load();
    vi.setSystemTime(Date.now() + 3 * 60 * MIN);
    fireEvent.pointerMove(window, { screenX: 10, screenY: 10 });
    await pass(2_000);
    expect(server.alive).toBe(false);
    expect(expire).toHaveBeenCalled();
  });

  it("si la plataforma no cierra por inactividad (0), no avisa", async () => {
    const { expire } = await load(0);
    server.idle = 0;
    server.alive = true;
    server.last = Date.now() + 999 * MIN;
    await pass(60 * MIN);
    expect(dialog()).toBeNull();
    expect(expire).not.toHaveBeenCalled();
  });

  it("al cerrar no se borra lo guardado sin conexión", async () => {
    const { session } = await load();
    vi.restoreAllMocks();
    localStorage.setItem("escudo.garita.queue", "[1]");
    session.clear();
    expect(localStorage.getItem("escudo.garita.queue")).toBe("[1]");
  });
});

describe("reproductores del aula", () => {
  const frameWindow = (c: HTMLElement) => c.querySelector("iframe")!.contentWindow;

  it("el marco de Vimeo o Bunny cuenta mientras el video avanza, no si está detenido", async () => {
    const { idleLib } = await load();
    const { FramePlayer } = await import("@/components/addons/VideoPlayer");
    const { container } = render(<FramePlayer kind="vimeo" url="https://player.vimeo.com/video/1" title="Lección" />);
    const time = (seconds: number) => window.dispatchEvent(new MessageEvent("message", { origin: "https://player.vimeo.com", source: frameWindow(container), data: JSON.stringify({ event: "timeupdate", data: { seconds } }) }));
    await pass(MIN);
    time(10);
    expect(idleLib.lastActivity()).toBe(Date.now());
    const seen = Date.now();
    await pass(MIN);
    time(10);
    expect(idleLib.lastActivity()).toBe(seen);
  });

  it("un video dentro de un paquete SCORM también cuenta", async () => {
    const { idleLib } = await load();
    const { ScormFrame } = await import("@/components/addons/ScormPlayer");
    const launch = { url: "https://paquetes.test/_run.html", title: "Paquete", attempt: 1, cmi: {}, standard: "scorm_12", href: "index.html", run_token: "x" } as unknown as Parameters<typeof ScormFrame>[0]["launch"];
    const { container } = render(<ScormFrame launch={launch} onClose={() => undefined} />);
    await pass(MIN);
    window.dispatchEvent(new MessageEvent("message", { origin: "https://paquetes.test", source: frameWindow(container), data: { escudoScorm: 1, type: "playing" } }));
    expect(idleLib.lastActivity()).toBe(Date.now());
  });
});
