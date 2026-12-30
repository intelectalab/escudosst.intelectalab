"use client";

// Abre un paquete SCORM en su dominio aislado (RN-AUL-47). El paquete vive en otro dominio y solo manda mensajes: esta pantalla comprueba
// de dónde vienen y guarda el avance con la sesión de la persona. Sin `save` es una prueba y no guarda nada.

import { useCallback, useEffect, useRef, useState } from "react";
import { Button } from "@/components/ui/Button";
import { api, ApiError } from "@/lib/api";
import { noteActivity } from "@/lib/idle";
import { AULA_ACTIVITY } from "@/lib/scorm";

export type ScormLaunch = { url: string; href: string; title: string; standard: string; part: string; attempt: number; cmi: Record<string, string>; run_token?: string };
type Committed = { part: string; status: string; lesson_done: boolean; missing: string | null; run_token: string };

export function ScormFrame({ launch, commitPath, onClose }: { launch: ScormLaunch; commitPath?: string; onClose: () => void }) {
  const frame = useRef<HTMLIFrameElement>(null);
  const token = useRef(launch.run_token ?? "");
  const queue = useRef<Promise<void>>(Promise.resolve());
  const box = useRef<HTMLDivElement>(null);
  const [note, setNote] = useState<{ ok: boolean; text: string } | null>(null);
  const [ready, setReady] = useState(false);
  const [slow, setSlow] = useState(false);
  const [closing, setClosing] = useState(false);
  const origin = new URL(launch.url).origin;

  // Los guardados van de uno en uno y en orden: cada respuesta trae el permiso del siguiente.
  const commit = useCallback((cmi: Record<string, string>, finish: boolean) => {
    if (!commitPath) return;
    queue.current = queue.current.then(async () => {
      try {
        const r = await api<{ data: Committed }>(commitPath, { method: "POST", withCompany: true, body: { run_token: token.current, cmi, finish } });
        token.current = r.data.run_token;
        setNote({ ok: true, text: r.data.lesson_done ? "Avance guardado. Lección completada." : `Avance guardado.${finish && r.data.missing ? ` ${r.data.missing}` : ""}` });
      } catch (e) {
        setNote({ ok: false, text: (e as ApiError).detail ?? "No se pudo guardar tu avance. Revisa tu conexión." });
      }
    });
  }, [commitPath]);

  useEffect(() => {
    const onMessage = (ev: MessageEvent) => {
      if (ev.origin !== origin || ev.source !== frame.current?.contentWindow || ev.data?.escudoScorm !== 1) return;
      const { type, data } = ev.data as { type: string; data: Record<string, string> | null };
      if (type === "ready") {
        setReady(true);
        frame.current?.contentWindow?.postMessage({ escudoScorm: 1, type: "init", cmi: launch.cmi, standard: launch.standard, href: launch.href, title: launch.title }, origin);
      } else if (type === "activity") {
        window.dispatchEvent(new Event(AULA_ACTIVITY));
      } else if (type === "playing") {
        noteActivity("busy");
      } else if ((type === "commit" || type === "finish") && data) {
        commit(data, type === "finish");
      }
    };
    window.addEventListener("message", onMessage);
    const t = window.setTimeout(() => setSlow(true), 12000);
    return () => { window.removeEventListener("message", onMessage); window.clearTimeout(t); };
  }, [launch, origin, commit]);

  const close = async () => {
    setClosing(true);
    frame.current?.contentWindow?.postMessage({ escudoScorm: 1, type: "save" }, origin);
    await new Promise((r) => setTimeout(r, 400));   // lo que el paquete tenía sin guardar alcanza a llegar
    await queue.current;
    onClose();
  };
  return (
    <div ref={box} className="flex flex-col gap-2 bg-surface">
      <div className="flex flex-wrap items-center justify-between gap-2 text-sm">
        <p aria-live="polite" className={note ? (note.ok ? "text-ok" : "font-semibold text-bad") : "text-muted"}>{note?.text ?? (commitPath ? `Intento ${launch.attempt}. Tu avance se guarda solo.` : "Es una prueba: no se guarda nada.")}</p>
        <div className="flex gap-2">
          <Button size="sm" icon="expand" onClick={() => void (document.fullscreenElement ? document.exitFullscreen() : box.current?.requestFullscreen())}>Pantalla completa</Button>
          <Button size="sm" variant="primary" loading={closing} onClick={() => void close()}>{commitPath ? "Guardar y cerrar" : "Cerrar"}</Button>
        </div>
      </div>
      {!ready && slow && <p role="alert" className="rounded-lg bg-amber-soft px-3 py-2 text-sm text-amber-ink">El contenido no responde. Cierra y vuelve a abrirlo; si sigue igual, avisa a quien administra el curso.</p>}
      <iframe ref={frame} src={launch.url} title={launch.title} allow="autoplay; fullscreen" sandbox="allow-scripts allow-same-origin allow-forms allow-popups allow-modals"
        className="h-[70vh] min-h-96 w-full flex-1 rounded-xl border border-line bg-white" />
    </div>
  );
}

export type ScormOverview = { parts: { id: string; title: string; status: string }[]; attempt: number; can_open: boolean; can_restart: boolean; missing: string | null; score: number | null; passing: number | null };
const PART: Record<string, [string, string]> = { pending: ["Sin empezar", "text-muted"], started: ["En curso", "text-amber-ink"], done: ["Completado", "text-ok"], failed: ["Desaprobado", "text-bad"] };

/** La lección de paquete para quien aprende: sus partes, abrir o continuar, y empezar otro intento si desaprobó. */
export function ScormLesson({ enrollmentId, lessonId, info, done, locked, onChanged }: { enrollmentId: string; lessonId: string; info: ScormOverview; done: boolean; locked: boolean; onChanged: () => void }) {
  const [launch, setLaunch] = useState<ScormLaunch | null>(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const base = `/aul/enrollments/${enrollmentId}/lessons/${lessonId}`;
  const open = async (body: { part?: string; restart?: boolean }) => {
    setBusy(true);
    setError(null);
    try {
      setLaunch((await api<{ data: ScormLaunch }>(`${base}/scorm/launch`, { method: "POST", withCompany: true, body: { ...body, origin: window.location.origin } })).data);
    } catch (e) {
      setError((e as ApiError).detail ?? "No se pudo abrir el contenido.");
    } finally {
      setBusy(false);
    }
  };
  const finish = () => api(`${base}/done`, { method: "POST", withCompany: true }).then(onChanged).catch((e) => setError((e as ApiError).detail ?? "No se pudo guardar."));
  if (launch) return <ScormFrame key={`${launch.part}-${launch.attempt}`} launch={launch} commitPath={`${base}/scorm/commit`} onClose={() => { setLaunch(null); onChanged(); }} />;
  if (!info.can_open) return <p className="rounded-lg bg-amber-soft px-3 py-2 text-sm text-amber-ink">Este contenido no se puede abrir por ahora. Avisa a quien administra el curso.</p>;
  return (
    <div className="space-y-3 text-sm">
      {info.parts.length > 1 && (
        <ul className="divide-y divide-line rounded-xl border border-line">
          {info.parts.map((p) => (
            <li key={p.id} className="flex flex-wrap items-center justify-between gap-2 px-3 py-2">
              <span>{p.title} <span className={`text-xs font-semibold ${PART[p.status][1]}`}>· {PART[p.status][0]}</span></span>
              {!locked && <Button size="sm" disabled={busy} onClick={() => void open({ part: p.id })}>Abrir</Button>}
            </li>
          ))}
        </ul>
      )}
      {info.score !== null && <p>Tu nota: <b>{info.score.toLocaleString("es-PE")} %</b>{info.passing !== null && <span className="text-muted"> · para aprobar se pide {info.passing.toLocaleString("es-PE")} %</span>}</p>}
      {done ? <p className="text-ok">Lección vista ✓</p> : info.attempt > 0 && info.missing && <p className="rounded-lg bg-amber-soft px-3 py-2 text-amber-ink">{info.missing}</p>}
      {!locked && (
        <div className="flex flex-wrap gap-2">
          {info.can_restart && !done && <Button variant="primary" loading={busy} onClick={() => void open({ restart: true })}>Empezar otro intento</Button>}
          {!(info.can_restart && !done) && <Button variant={done ? "secondary" : "primary"} loading={busy} onClick={() => void open({})}>{done ? "Volver a abrir" : info.attempt > 0 ? "Continuar" : "Abrir el contenido"}</Button>}
          {!done && info.attempt > 0 && !info.missing && <Button onClick={() => void finish()}>Marcar como vista</Button>}
        </div>
      )}
      {error && <p role="alert" className="text-bad">{error}</p>}
    </div>
  );
}

/** Prueba del personal: abre el paquete sin guardar. */
export function ScormPreview({ packageId }: { packageId: string }) {
  const [launch, setLaunch] = useState<(ScormLaunch & { parts: { id: string; title: string }[] }) | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [round, setRound] = useState(0);
  const open = useCallback((part?: string) => {
    setError(null);
    api<{ data: ScormLaunch & { parts: { id: string; title: string }[] } }>(`/aul/admin/scorm/${packageId}/preview`, { method: "POST", withCompany: true, body: { origin: window.location.origin, part } })
      .then((r) => { setLaunch(r.data); setRound((n) => n + 1); }).catch((e) => setError((e as ApiError).detail ?? "No se pudo abrir el contenido."));
  }, [packageId]);
  return (
    <div className="space-y-3">
      {launch && launch.parts.length > 1 && (
        <label className="block text-sm">Parte <select className="input mt-1 block !w-auto" value={launch.part} onChange={(e) => open(e.target.value)}>{launch.parts.map((p) => <option key={p.id} value={p.id}>{p.title}</option>)}</select></label>
      )}
      {launch ? <ScormFrame key={round} launch={launch} onClose={() => setLaunch(null)} /> : <Button variant="primary" icon="play" onClick={() => open()}>Abrir el contenido (prueba)</Button>}
      {error && <p role="alert" className="text-sm text-bad">{error}</p>}
    </div>
  );
}
