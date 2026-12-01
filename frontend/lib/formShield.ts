"use client";

// Defensa de los formularios públicos contra robots (ver backend WEB/Services/FormShield):
//  - `_elapsed_ms`: milisegundos desde que se abrió la página (una persona tarda; un robot envía al instante).
//  - `cf_token`: captcha de Cloudflare Turnstile, solo si el equipo configuró su clave. Casi siempre es invisible;
//    si Cloudflare duda, muestra una casilla abajo a la derecha.
// Uso: `body: JSON.stringify({ ...datos, ...(await shieldFields()) })`.

const API = process.env.NEXT_PUBLIC_API_URL ?? "http://localhost:8000";

type Turnstile = {
  render: (el: HTMLElement, opts: Record<string, unknown>) => string;
  execute: (id: string) => void;
  reset: (id: string) => void;
};
declare global {
  interface Window {
    turnstile?: Turnstile;
  }
}

let siteKey: Promise<string | null> | null = null;
let script: Promise<void> | null = null;
let widget: { id: string; resolve: ((t: string | null) => void) | null } | null = null;

function loadKey(): Promise<string | null> {
  siteKey ??= fetch(`${API}/api/v1/public/form-shield`, { headers: { Accept: "application/json" } })
    .then((r) => (r.ok ? r.json() : null))
    .then((j) => (j?.data?.turnstile_site_key as string | null) ?? null)
    .catch(() => null);
  return siteKey;
}

function loadScript(): Promise<void> {
  script ??= new Promise((resolve, reject) => {
    const s = document.createElement("script");
    s.src = "https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit";
    s.async = true;
    s.onload = () => resolve();
    s.onerror = () => reject(new Error("captcha"));
    document.head.appendChild(s);
  });
  return script;
}

async function captchaToken(key: string): Promise<string | null> {
  try {
    await loadScript();
  } catch {
    return null; // Sin el captcha el servidor responde «Confirma que no eres un robot».
  }
  const ts = window.turnstile;
  if (!ts) return null;
  return new Promise((resolve) => {
    const done = (t: string | null) => {
      const w = widget;
      if (w) w.resolve = null;
      resolve(t);
    };
    if (!widget) {
      const box = document.createElement("div");
      box.style.cssText = "position:fixed;right:16px;bottom:16px;z-index:9999";
      document.body.appendChild(box);
      const w: { id: string; resolve: ((t: string | null) => void) | null } = { id: "", resolve: done };
      widget = w;
      w.id = ts.render(box, {
        sitekey: key,
        execution: "execute",
        appearance: "interaction-only",
        language: "es",
        callback: (t: string) => w.resolve?.(t),
        "error-callback": () => w.resolve?.(null),
        "expired-callback": () => w.resolve?.(null),
      });
    } else {
      widget.resolve = done;
      ts.reset(widget.id);
    }
    ts.execute(widget.id);
  });
}

/** Campos que se suman al cuerpo de cada formulario público. */
export async function shieldFields(): Promise<Record<string, string | number>> {
  const out: Record<string, string | number> = { _elapsed_ms: Math.round(typeof performance !== "undefined" ? performance.now() : 0) };
  const key = await loadKey();
  if (key) {
    const t = await captchaToken(key);
    if (t) out.cf_token = t;
  }
  return out;
}
