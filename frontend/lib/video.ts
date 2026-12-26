// Video propio de la empresa (M-AUL SCR-AUL-20 a 22): tipos, medición de lo visto y subida directa del navegador al proveedor.

export type VideoWatch = { seconds: number; position: number; last: number };

/** RN-AUL-04: suma solo la reproducción continua (un salto adelante no cuenta) y guarda la posición máxima alcanzada viéndolo. */
export function countWatch(w: VideoWatch, now: number): void {
  const step = now - w.last;
  if (w.last >= 0 && step > 0 && step <= 2) {
    w.seconds += step;
    if (now <= w.position + 2) w.position = Math.max(w.position, now);
  }
  w.last = now;
}

export type Playback = { kind: "vimeo" | "playerjs" | "hls" | "file"; url: string; expires_at?: string };

export type VideoField = { key: string; label: string; hint: string | null; required: boolean | "signed" | "unsigned" };
export type VideoProvider = { code: string; name: string; signed: boolean; note: string | null; fields: VideoField[]; secrets: VideoField[] };
export type VideoConnection = {
  id: string; provider: string; provider_name: string; name: string; status: string; is_default: boolean; upload_max_mb: number | null;
  signed_playback_enabled?: boolean; token_ttl_seconds?: number; last_tested_at?: string | null; last_error?: string | null; fields?: Record<string, string | null>; secrets_set?: Record<string, string | null>;
};
export type VideoAsset = {
  id: string; title: string; provider: string; media_connection_id: string; processing_status: string; processing_error: string | null; duration_seconds: number | null; size_mb: string | number | null;
  plays_count: number; last_played_at: string | null; created_at: string; uploaded_by: string | null; minutes: number; courses: { id: string; title: string }[];
};
export type VideoLibraryData = {
  connections: VideoConnection[]; assets: VideoAsset[]; usage: { minutes: number; limit: number | null }; providers: VideoProvider[]; provider_default: string | null; ttl_default: number; max_mb: number | null;
  can: { connect: boolean; edit: boolean; disconnect: boolean; test: boolean; upload: boolean; rename: boolean; delete: boolean };
};
export type UploadPlan = { method: "tus" | "put" | "put_whole"; create: boolean; url: string; headers: Record<string, string>; metadata?: string; chunk: number };

export const videoTime = (s: number | null) => {
  if (!s) return "—";
  const h = Math.floor(s / 3600), m = Math.floor((s % 3600) / 60), x = String(Math.floor(s % 60)).padStart(2, "0");
  return h ? `${h}:${String(m).padStart(2, "0")}:${x}` : `${m}:${x}`;
};

const MIME: Record<string, string> = { mp4: "video/mp4", m4v: "video/mp4", webm: "video/webm", mov: "video/quicktime", mkv: "video/x-matroska", avi: "video/x-msvideo", mpg: "video/mpeg", mpeg: "video/mpeg" };
/** El navegador no siempre dice el tipo (o dice otro para .mkv y .avi): manda la extensión. */
export const videoMime = (f: { name: string; type: string }) => MIME[f.name.split(".").pop()?.toLowerCase() ?? ""] ?? f.type;

/** Trozo «desde-hasta/total» de la cabecera Content-Range. */
export const contentRange = (from: number, to: number, total: number) => `bytes ${from}-${to - 1}/${total}`;

/** Duración que lee el navegador; null si no entiende el formato. */
export function readDuration(file: File): Promise<number | null> {
  return new Promise((resolve) => {
    const v = document.createElement("video");
    const url = URL.createObjectURL(file);
    const end = (d: number | null) => { URL.revokeObjectURL(url); resolve(d); };
    const t = window.setTimeout(() => end(null), 8000);
    v.preload = "metadata";
    v.onloadedmetadata = () => { window.clearTimeout(t); end(Number.isFinite(v.duration) && v.duration > 0 ? Math.ceil(v.duration) : null); };
    v.onerror = () => { window.clearTimeout(t); end(null); };
    v.src = url;
  });
}

type Sent = { status: number; header: (k: string) => string | null };

function send(method: string, url: string, headers: Record<string, string>, body: Blob | null, signal: AbortSignal, onProgress?: (n: number) => void): Promise<Sent> {
  return new Promise((resolve, reject) => {
    if (signal.aborted) { reject(new DOMException("Cancelado", "AbortError")); return; }
    const x = new XMLHttpRequest();
    x.open(method, url);
    Object.entries(headers).forEach(([k, v]) => x.setRequestHeader(k, v));
    if (onProgress) x.upload.onprogress = (e) => onProgress(e.loaded);
    x.onload = () => resolve({ status: x.status, header: (k) => x.getResponseHeader(k) });
    x.onerror = () => reject(new Error("red"));
    signal.addEventListener("abort", () => { x.abort(); reject(new DOMException("Cancelado", "AbortError")); }, { once: true });
    x.send(body);
  });
}

const TUS = { "Tus-Resumable": "1.0.0" };
const wait = (ms: number) => new Promise((r) => setTimeout(r, ms));

/** Sube el archivo al proveedor en trozos; si la conexión se corta, pregunta hasta dónde llegó y sigue desde ahí. */
export async function uploadVideo(file: File, plan: UploadPlan, signal: AbortSignal, onProgress: (sent: number) => void): Promise<void> {
  const fail = () => new Error("El proveedor de video no aceptó el archivo. Inténtalo de nuevo; si se repite, revisa la conexión.");
  if (plan.method === "put_whole") {
    const r = await send("PUT", plan.url, plan.headers, file, signal, onProgress).catch((e) => { throw (e as Error).name === "AbortError" ? e : new Error("No se pudo subir al almacenamiento. Revisa tu conexión y que el bucket permita subidas (CORS) desde esta dirección."); });
    if (r.status < 200 || r.status > 299) throw fail();
    return;
  }
  let url = plan.url;
  if (plan.create) {
    const r = await send("POST", url, { ...TUS, "Upload-Length": String(file.size), ...(plan.metadata ? { "Upload-Metadata": plan.metadata } : {}), ...plan.headers }, null, signal);
    const location = r.header("Location");
    if (r.status !== 201 || !location) throw fail();
    url = new URL(location, url).toString();
  }
  let offset = 0;
  let failures = 0;
  while (offset < file.size) {
    const end = Math.min(offset + plan.chunk, file.size);
    const from = offset;
    try {
      const tus = plan.method === "tus";
      const r = await send(tus ? "PATCH" : "PUT", url,
        tus ? { ...TUS, "Upload-Offset": String(from), "Content-Type": "application/offset+octet-stream", ...plan.headers } : { "Content-Range": contentRange(from, end, file.size), ...plan.headers },
        file.slice(from, end), signal, (n) => onProgress(from + n));
      if (r.status >= 500 || r.status === 409 || r.status === 429) throw new Error("red");
      if (!(r.status >= 200 && r.status <= 299) && r.status !== 308) throw fail();
      offset = tus ? Number(r.header("Upload-Offset") ?? end) || end : end;
      failures = 0;
      onProgress(offset);
    } catch (e) {
      if ((e as Error).message !== "red") throw e;
      if (++failures > 5) throw new Error("Se cortó la conexión varias veces. Revisa tu internet y vuelve a subirlo.");
      await wait(1000 * 2 ** failures);
      offset = await resumeAt(url, plan, file.size, signal, from);
    }
  }
}

async function resumeAt(url: string, plan: UploadPlan, size: number, signal: AbortSignal, from: number): Promise<number> {
  try {
    if (plan.method === "tus") {
      const r = await send("HEAD", url, { ...TUS, ...plan.headers }, null, signal);
      const at = r.header("Upload-Offset");
      return at === null ? from : Number(at);
    }
    // Subidas por rangos: un envío vacío responde 308 con lo que ya recibió.
    const r = await send("PUT", url, { "Content-Range": `bytes */${size}`, ...plan.headers }, null, signal);
    if (r.status >= 200 && r.status <= 299) return size;
    const m = /-(\d+)$/.exec(r.header("Range") ?? "");
    return m ? Number(m[1]) + 1 : from;
  } catch (e) {
    if ((e as Error).name === "AbortError") throw e;
    return from;
  }
}
