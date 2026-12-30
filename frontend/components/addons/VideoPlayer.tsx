"use client";

// Reproductor de los videos de una lección: el marco de Vimeo o Bunny, o el video propio (HLS o archivo). En todos mide lo realmente visto.

import { type MutableRefObject, useCallback, useEffect, useRef, useState } from "react";
import { Button } from "@/components/ui/Button";
import { api, ApiError } from "@/lib/api";
import { noteActivity } from "@/lib/idle";
import { countWatch, type Playback, type VideoWatch } from "@/lib/video";

type Watch = MutableRefObject<VideoWatch>;

/** Marco del proveedor, con su API de mensajes (Vimeo la suya; Bunny, player.js). */
export function FramePlayer({ url, kind, title, watch }: { url: string; kind: "vimeo" | "playerjs"; title: string; watch?: Watch }) {
  const frame = useRef<HTMLIFrameElement>(null);
  useEffect(() => {
    const origin = new URL(url).origin;
    let at = -1;
    const send = (msg: object) => frame.current?.contentWindow?.postMessage(JSON.stringify(kind === "playerjs" ? { context: "player.js", version: "0.0.11", listener: "aula", ...msg } : msg), origin);
    const onMessage = (ev: MessageEvent) => {
      if (ev.origin !== origin || ev.source !== frame.current?.contentWindow) return;
      let d: { event?: string; data?: { seconds?: number }; value?: { seconds?: number } };
      try { d = typeof ev.data === "string" ? JSON.parse(ev.data) : ev.data; } catch { return; }
      if (d?.event === "ready") { send({ method: "addEventListener", value: "timeupdate" }); return; }
      const now = kind === "vimeo" ? d?.data?.seconds : d?.value?.seconds;
      if (d?.event !== "timeupdate" || typeof now !== "number") return;
      if (now !== at) noteActivity("busy");   // el video avanza: la sesión no se cierra
      at = now;
      if (watch) countWatch(watch.current, now);
    };
    window.addEventListener("message", onMessage);
    return () => window.removeEventListener("message", onMessage);
  }, [url, kind, watch]);
  return <iframe ref={frame} className="h-full w-full" src={url} title={title} allow="fullscreen; encrypted-media" />;
}

function NativePlayer({ play, title, watch, onError }: { play: Playback; title: string; watch?: Watch; onError: () => void }) {
  const ref = useRef<HTMLVideoElement>(null);
  const failed = useRef(onError);
  failed.current = onError;
  useEffect(() => {
    const v = ref.current;
    if (!v) return;
    // Safari y los iPhone leen HLS solos; los demás navegadores, con hls.js (se descarga solo cuando hace falta).
    if (play.kind === "file" || v.canPlayType("application/vnd.apple.mpegurl")) { v.src = play.url; return () => { v.removeAttribute("src"); v.load(); }; }
    let hls: { destroy: () => void } | null = null;
    let off = false;
    import("hls.js").then(({ default: Hls }) => {
      if (off) return;
      if (!Hls.isSupported()) { failed.current(); return; }
      const h = new Hls();
      hls = h;
      h.on(Hls.Events.ERROR, (_, d) => { if (d.fatal) failed.current(); });
      h.loadSource(play.url);
      h.attachMedia(v);
    }).catch(() => failed.current());
    return () => { off = true; hls?.destroy(); };
  }, [play]);
  return (
    <video ref={ref} className="h-full w-full" controls playsInline controlsList="nodownload" aria-label={title} onContextMenu={(e) => e.preventDefault()}
      onTimeUpdate={(e) => { if (watch && !e.currentTarget.seeking) countWatch(watch.current, e.currentTarget.currentTime); }} onError={() => failed.current()} />
  );
}

/** Baja el video cuando el curso o la empresa lo permiten: pide un enlace temporal y lo abre. */
export function VideoDownload({ path }: { path: string }) {
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const go = async () => {
    setBusy(true);
    setError(null);
    try {
      window.location.assign((await api<{ data: { url: string } }>(path, { withCompany: true })).data.url);
    } catch (e) {
      setError((e as ApiError).detail ?? "No se pudo descargar el video.");
    } finally {
      setBusy(false);
    }
  };
  return <div className="flex flex-wrap items-center gap-2 text-sm"><Button size="sm" icon="download" loading={busy} onClick={() => void go()}>Descargar video</Button>{error && <span role="alert" className="text-bad">{error}</span>}</div>;
}

/** Pide el permiso de reproducción en `path` y muestra el video. El permiso vence: si falla, se pide otro. */
export function OwnVideo({ path, title, watch }: { path: string; title: string; watch?: Watch }) {
  const [play, setPlay] = useState<Playback | null>(null);
  const [error, setError] = useState<string | null>(null);
  const load = useCallback(() => {
    setError(null);
    setPlay(null);
    api<{ data: Playback }>(path, { withCompany: true }).then((r) => setPlay(r.data)).catch((e) => setError((e as ApiError).detail ?? "No se pudo abrir el video."));
  }, [path]);
  useEffect(load, [load]);
  return (
    <div className="aspect-video overflow-hidden rounded-xl bg-black">
      {error ? (
        <div role="alert" className="flex h-full flex-col items-center justify-center gap-3 p-4 text-center text-sm text-white"><p>{error}</p><Button size="sm" onClick={load}>Volver a cargar</Button></div>
      ) : !play ? <p className="grid h-full place-items-center text-sm text-white">Abriendo el video…</p>
        : play.kind === "vimeo" || play.kind === "playerjs" ? <FramePlayer url={play.url} kind={play.kind} title={title} watch={watch} />
        : <NativePlayer play={play} title={title} watch={watch} onError={() => setError("El video se detuvo: puede haber vencido el permiso para verlo o fallado la conexión.")} />}
    </div>
  );
}
