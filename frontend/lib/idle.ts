// Actividad de la persona y cierre por inactividad (docs/10 §5). Aquí se anota cuándo se usó el sistema por última vez, en
// un dato común a todas las pestañas: usar una mantiene vivas las demás. El aviso y el cierre los hace components/IdleGuard.
//
// Cuenta como uso: teclado, clics, toques, rueda y mover el ratón; también un video o audio que se reproduce y un archivo
// que se está subiendo. No cuenta lo que la página pide sola: esas llamadas llevan X-Background: 1 (lib/session.ts) y el
// servidor no las toma como uso.

import { AULA_ACTIVITY } from "./scorm";

const LAST_KEY = "escudo.idle.last";
const PING_KEY = "escudo.idle.ping";
/** Una pestaña cerró la sesión por inactividad: las demás se cierran con ella. */
export const CLOSED_KEY = "escudo.idle.closed";

/** El aviso sale este tiempo antes del cierre. */
export const WARN_MS = 60_000;
/** Cada cuánto, como mucho, se avisa al servidor que la persona sigue trabajando. */
export const PING_MS = 30_000;
/** Una llamada hecha hasta este tiempo después de usar la página la pidió la persona. */
export const RECENT_MS = 10_000;

let limitMs = 0;   // 0 = aún no se sabe, o sin cierre por inactividad
let last = 0;
let ping = 0;
let written = 0;

function read(key: string): number {
  try {
    const n = Number(localStorage.getItem(key));
    // Un valor del futuro (se corrigió la hora del equipo) no sirve.
    return Number.isFinite(n) && n <= Date.now() + 5_000 ? n : 0;
  } catch {
    return 0;
  }
}

function write(key: string, value: number) {
  try {
    localStorage.setItem(key, String(value));
  } catch {
    /* sin almacenamiento: cada pestaña lleva su cuenta y el servidor desempata */
  }
}

export const isOffline = () => typeof navigator !== "undefined" && navigator.onLine === false;
export const lastActivity = () => Math.max(last, read(LAST_KEY));
/** Milisegundos hasta el cierre; null si no hay cierre por inactividad. */
export const idleLeft = (now = Date.now()) => (limitMs > 0 ? lastActivity() + limitMs - now : null);
export const setIdleMinutes = (minutes: number) => { limitMs = Math.max(0, minutes) * 60_000; };

/** Fija el momento del último uso (al abrir la página, con «Seguir trabajando» o con lo que dice el servidor). */
export function setActivity(at = Date.now()) {
  last = at;
  written = at;
  write(LAST_KEY, at);
}

/**
 * Anota uso. Con el aviso en pantalla, mover el ratón ya no basta: hay que elegir «Seguir trabajando»; así tampoco se
 * salva una sesión vencida al despertar el equipo. Un video en marcha o una subida («busy») sí cuentan siempre.
 */
export function noteActivity(kind: "human" | "busy" = "human"): boolean {
  const now = Date.now();
  if (now - last < 250) return true;
  const left = idleLeft(now);
  if (kind === "human" && left !== null && left <= WARN_MS && !isOffline()) return false;
  last = now;
  if (now - written >= 1_000) { written = now; write(LAST_KEY, now); }
  return true;
}

/** ¿La llamada la pidió la persona, o la hizo la página sola? */
export const isBackground = () => Date.now() - lastActivity() > RECENT_MS;

/** Hay uso que el servidor todavía no sabe (alguien escribiendo un formulario largo, un video, una subida). */
export const pingDue = (now = Date.now()) => {
  const sent = Math.max(ping, read(PING_KEY));
  return lastActivity() > sent && now - sent >= PING_MS;
};
export function markPing(at = Date.now()) {
  ping = at;
  write(PING_KEY, at);
}

/** Mientras dura una subida que pidió la persona, la sesión no se cierra. */
export function whileBusy<T>(work: Promise<T>): Promise<T> {
  const t = setInterval(() => noteActivity("busy"), 10_000);
  return work.finally(() => clearInterval(t));
}

let x = -1;
let y = -1;

/** Escucha el uso real de la página. Se llama una sola vez, al cargar. */
export function watchActivity() {
  if (typeof window === "undefined") return;
  const w = window as Window & { __escudoIdle?: boolean };
  if (w.__escudoIdle) return;
  w.__escudoIdle = true;
  setActivity();
  const human = () => { noteActivity(); };
  const opts = { passive: true, capture: true } as const;
  ["pointerdown", "keydown", "wheel", "touchstart", "touchmove", AULA_ACTIVITY].forEach((e) => window.addEventListener(e, human, opts));
  // El navegador repite el movimiento con el ratón quieto cuando algo cambia debajo: solo cuenta si cambió de lugar.
  window.addEventListener("pointermove", (e) => {
    if (e.screenX === x && e.screenY === y) return;
    x = e.screenX;
    y = e.screenY;
    human();
  }, opts);
  // Video o audio en marcha. No la cámara de la portería ni los videos de adorno que se repiten solos.
  document.addEventListener("timeupdate", (e) => {
    const m = e.target as HTMLMediaElement;
    if (m.paused === false && !m.loop && !m.srcObject) noteActivity("busy");
  }, true);
}
