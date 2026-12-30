// Sesión en el navegador (docs/10 §5 «Cookies HttpOnly, Secure, SameSite=Lax» y §6 «CSRF»).
// El token de la sesión lo guarda la API en una cookie protegida (escudo_session, HttpOnly): el código de la página
// nunca lo ve. Aquí solo queda una marca de «sesión iniciada» ("cookie") y la empresa activa, en la pestaña
// (sessionStorage). La cookie es de sesión: se borra al cerrar el navegador. La API además cierra la sesión tras
// escudo.auth.idle_minutes sin uso.
// Todas las llamadas a la API (api() y los fetch directos de descargas y subidas) pasan por apiFetchGuard: van con la
// cookie (credentials: include), llevan el token CSRF (X-XSRF-TOKEN) en las escrituras y no mandan la marca como token.

import { isBackground, watchActivity, whileBusy } from "./idle";

const TOKEN_KEY = "escudo.token";
const COMPANY_KEY = "escudo.companyId";
const EXPIRED_KEY = "escudo.expired";
// Copia del menú y del usuario para mostrar el panel al instante (app/(app)/layout.tsx); se borra con la sesión.
const SHELL_KEY = "escudo.shell";
// Identificador de la sesión, sin valor secreto: el service worker agrupa con él su copia sin señal (public/sw.js).
const SESSION_KEY = "escudo.sessionKey";
/** Marca de sesión en cookie (no es un token). */
export const COOKIE_SESSION = "cookie";
const API_PREFIX = `${(process.env.NEXT_PUBLIC_API_URL ?? "http://localhost:8000").replace(/\/$/, "")}/api/`;

function readCookie(name: string): string | null {
  if (typeof document === "undefined") return null;
  const hit = document.cookie.split("; ").find((c) => c.startsWith(`${name}=`));
  return hit ? decodeURIComponent(hit.slice(name.length + 1)) : null;
}

/** Envuelve fetch una sola vez: las llamadas a la API viajan con la cookie de sesión y el token CSRF. */
function apiFetchGuard() {
  if (typeof window === "undefined") return;
  const w = window as Window & { __escudoFetch?: boolean };
  if (w.__escudoFetch) return;
  w.__escudoFetch = true;
  const original = window.fetch.bind(window);
  window.fetch = (input: RequestInfo | URL, init?: RequestInit) => {
    const url = typeof input === "string" ? input : input instanceof URL ? input.href : null;
    if (!url || !url.startsWith(API_PREFIX)) return original(input, init);
    const headers = new Headers(init?.headers);
    const auth = headers.get("Authorization");
    if (auth && !auth.includes("|")) headers.delete("Authorization");   // la marca no es un token
    headers.set("X-Session-Cookie", "1");
    // Lo que la página pide sola (la campana, un tablero que se refresca) no cuenta como uso de la sesión.
    const background = isBackground();
    if (background && !headers.has("X-Background")) headers.set("X-Background", "1");
    const key = window.sessionStorage.getItem(SESSION_KEY);
    if (key) headers.set("X-Session-Key", key);
    const method = (init?.method ?? "GET").toUpperCase();
    if (!["GET", "HEAD", "OPTIONS"].includes(method)) {
      const xsrf = readCookie("XSRF-TOKEN");
      if (xsrf) headers.set("X-XSRF-TOKEN", xsrf);
    }
    const sent = original(input, { ...init, headers, credentials: "include" });
    const upload = !background && (init?.body instanceof FormData || init?.body instanceof Blob);
    return upload ? whileBusy(sent) : sent;
  };
}
apiFetchGuard();
watchActivity();

/** Ingreso que le toca a este equipo: la app del trabajador ya activada entra con DNI y PIN. */
function loginPath(): string {
  try {
    if (window.location.pathname.startsWith("/mi") && localStorage.getItem("escudo.worker_device")) return "/mi/ingresar";
  } catch {
    /* sin almacenamiento local */
  }
  return "/login";
}

function store(): Storage | null {
  if (typeof window === "undefined") return null;
  // Las sesiones antiguas guardadas de forma permanente se descartan: hay que volver a ingresar.
  window.localStorage.removeItem(TOKEN_KEY);
  window.localStorage.removeItem(COMPANY_KEY);
  return window.sessionStorage;
}

export const session = {
  getToken: () => store()?.getItem(TOKEN_KEY) ?? null,
  /** Sesión iniciada. Con la cookie de la API el token llega vacío y queda solo la marca. */
  setToken: (token?: string | null) => {
    store()?.setItem(TOKEN_KEY, token || COOKIE_SESSION);
    store()?.setItem(SESSION_KEY, crypto.randomUUID());
    store()?.removeItem(EXPIRED_KEY);
    store()?.removeItem(SHELL_KEY);
  },
  getCompanyId: () => store()?.getItem(COMPANY_KEY) ?? null,
  setCompanyId: (id: string) => {
    store()?.setItem(COMPANY_KEY, id);
    store()?.removeItem(SHELL_KEY);
  },
  clearCompany: () => {
    store()?.removeItem(COMPANY_KEY);
    store()?.removeItem(SHELL_KEY);
  },
  clear: () => {
    store()?.removeItem(TOKEN_KEY);
    store()?.removeItem(SESSION_KEY);
    store()?.removeItem(COMPANY_KEY);
    store()?.removeItem(SHELL_KEY);
    // M-OFF RN-OFF-04: el material de la llave local sale de la sesión y se va con ella (los datos quedan cifrados en el equipo).
    const s = store();
    for (let i = (s?.length ?? 0) - 1; i >= 0; i--) {
      const k = s?.key(i);
      if (k?.startsWith("escudo.off_key.")) s?.removeItem(k);
    }
    // Lista de la portería para operar sin señal (nombres, empresa, hash del documento): no queda en el equipo al salir.
    // La cola de ingresos sin conexión (escudo.garita.queue) sí se conserva para enviarse en la próxima sesión.
    try {
      const ls = typeof localStorage !== "undefined" ? localStorage : null;
      for (let i = (ls?.length ?? 0) - 1; i >= 0; i--) {
        const k = ls?.key(i);
        if (k?.startsWith("escudo.garita.roster.")) ls?.removeItem(k);
      }
    } catch {
      /* sin almacenamiento local */
    }
    // Las respuestas de la API guardadas por el service worker tampoco quedan para la próxima persona del equipo.
    if (typeof navigator !== "undefined") navigator.serviceWorker?.controller?.postMessage({ type: "clear-api" });
  },
  /** La API cerró la sesión (inactividad o vencimiento): se avisa en la pantalla de ingreso. */
  markExpired: () => store()?.setItem(EXPIRED_KEY, "1"),
  wasExpired: () => store()?.getItem(EXPIRED_KEY) === "1",
  /** La sesión ya se cerró en el servidor: limpia este equipo y va al ingreso con el aviso. Lo guardado sin conexión se queda, cifrado. */
  expire: () => {
    const path = loginPath();
    session.clear();
    session.markExpired();
    // «¿Salir sin guardar?» dejaría la pantalla abierta con los datos a la vista.
    window.addEventListener("beforeunload", (e) => e.stopImmediatePropagation(), { capture: true });
    window.location.assign(path);
  },
};
