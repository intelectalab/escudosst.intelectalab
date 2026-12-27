"use client";

// Subida de un video (SCR-AUL-32): del navegador al proveedor, con progreso. EscudoSST no recibe el archivo.

import { useEffect, useRef, useState } from "react";
import { api } from "@/lib/api";
import { readVideo, type UploadPlan, uploadVideo, type VideoLibraryData, videoMime } from "@/lib/video";
import { Notice } from "@/components/addons/Forum";
import { Button } from "@/components/ui/Button";
import { FormField } from "@/components/ui/Form";
import { AulCrumbs } from "./AulAdmin";
import { fmtNum } from "./Summary";
import { errorText } from "./Wizard";

const back = () => window.location.assign("/m/aul/videos");

export function AulVideoUpload() {
  const [lib, setLib] = useState<VideoLibraryData | null>(null);
  const [file, setFile] = useState<File | null>(null);
  const [title, setTitle] = useState("");
  const [conn, setConn] = useState("");
  const [course, setCourse] = useState("");
  const [sent, setSent] = useState<number | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [finished, setFinished] = useState(false);
  const stop = useRef<AbortController | null>(null);
  useEffect(() => { api<{ data: VideoLibraryData }>("/aul/admin/video", { withCompany: true }).then((r) => setLib(r.data)).catch((e) => setError(errorText(e))); }, []);
  const uploading = sent !== null && !finished;
  useEffect(() => {
    if (!uploading) return;
    const warn = (e: BeforeUnloadEvent) => e.preventDefault();
    window.addEventListener("beforeunload", warn);
    return () => window.removeEventListener("beforeunload", warn);
  }, [uploading]);
  const ready = lib?.connections.filter((c) => c.status === "active") ?? [];
  const ofCourse = lib?.courses.find((c) => c.id === course)?.media_connection_id;
  const chosen = ready.find((c) => c.id === conn) ?? ready.find((c) => c.id === ofCourse) ?? ready.find((c) => c.is_default) ?? ready[0];
  const limits = [chosen?.upload_max_mb, lib?.max_mb].filter((x): x is number => !!x);
  const max = limits.length ? Math.min(...limits) : null;

  const start = async () => {
    if (!file || !chosen) { setError("Elige el video."); return; }
    if (title.trim().length < 2) { setError("Escribe el nombre del video."); return; }
    if (max && file.size > max * 1048576) { setError(`El video pesa más de ${max} MB.`); return; }
    setError(null);
    setSent(0);
    stop.current = new AbortController();
    let id: string | null = null;
    try {
      const { duration, thumbnail } = await readVideo(file);
      const r = await api<{ data: { id: string; upload: UploadPlan } }>("/aul/admin/video/assets", { method: "POST", withCompany: true, body: { title: title.trim(), bytes: file.size, mime: videoMime(file), connection_id: chosen.id, ...(duration ? { duration } : {}), ...(thumbnail ? { thumbnail } : {}) } });
      id = r.data.id;
      await uploadVideo(file, r.data.upload, stop.current.signal, setSent);
      await api(`/aul/admin/video/assets/${id}/uploaded`, { method: "POST", withCompany: true }).catch(() => undefined);   // si el proveedor no responde ahora, el sistema lo vuelve a consultar solo
      setFinished(true);
    } catch (e) {
      setSent(null);
      // Lo que quedó a medias se quita para no dejar videos vacíos en la lista.
      if (id) await api(`/aul/admin/video/assets/${id}`, { method: "DELETE", withCompany: true }).catch(() => undefined);
      setError((e as Error).name === "AbortError" ? "Subida cancelada." : e instanceof Error && !("status" in e) ? e.message : errorText(e));
    }
  };
  const pct = file && sent !== null ? Math.min(100, Math.floor((sent * 100) / file.size)) : 0;
  return (
    <div className="max-w-2xl space-y-4">
      <AulCrumbs items={[{ label: "Videos" }, { label: "Subir video" }]} />
      <h1 className="font-display text-2xl font-bold">Subir video</h1>
      {lib && !ready.length ? (
        <div className="space-y-3 rounded-xl border border-line bg-surface p-4 text-sm"><p>Primero conecta y prueba la cuenta de video de tu empresa.</p><Button onClick={back}>Ir a Videos</Button></div>
      ) : finished ? (
        <div className="space-y-3 rounded-xl border border-line bg-surface p-4 text-sm">
          <p role="status" className="font-semibold text-ok">El video se subió.</p>
          <p className="text-muted">{chosen?.provider === "s3_compatible" ? "Ya se puede usar en una lección." : "El proveedor lo está preparando: puede tardar unos minutos. Cuando diga «Listo», úsalo en una lección."}</p>
          <div className="flex gap-2"><Button variant="primary" onClick={back}>Ver mis videos</Button><Button onClick={() => { setFinished(false); setSent(null); setFile(null); setTitle(""); }}>Subir otro</Button></div>
        </div>
      ) : (
        <div className="space-y-3 rounded-xl border border-line bg-surface p-4">
          <FormField label="Video *" hint={`${chosen?.provider === "s3_compatible" ? "MP4 (H.264): se verá tal como lo subes" : "MP4, MOV, WebM, MKV, AVI o MPEG"}${max ? `. Hasta ${fmtNum(max)} MB` : ""}.`}>
            <input className="input" type="file" accept="video/*,.mkv,.avi" disabled={uploading} onChange={(e) => { const f = e.target.files?.[0] ?? null; setFile(f); if (f && !title.trim()) setTitle(f.name.replace(/\.[^.]+$/, "").slice(0, 150)); }} />
          </FormField>
          <FormField label="Nombre *"><input className="input" maxLength={150} value={title} disabled={uploading} onChange={(e) => setTitle(e.target.value)} /></FormField>
          {ready.length > 1 && !!lib?.courses.length && <FormField label="Para el curso (opcional)" hint="Se usa la cuenta de video que tiene ese curso en «Configuración». Luego agrega el video a una lección."><select className="input" value={course} disabled={uploading} onChange={(e) => { setCourse(e.target.value); setConn(""); }}><option value="">Ninguno en especial</option>{lib.courses.map((c) => <option key={c.id} value={c.id}>{c.title}</option>)}</select></FormField>}
          {ready.length > 1 && <FormField label="Cuenta de video"><select className="input" value={chosen?.id ?? ""} disabled={uploading} onChange={(e) => setConn(e.target.value)}>{ready.map((c) => <option key={c.id} value={c.id}>{c.name} ({c.provider_name})</option>)}</select></FormField>}
          {uploading && file && (
            <div className="space-y-1 text-sm">
              <div className="h-2 overflow-hidden rounded-full bg-bg" role="progressbar" aria-label="Progreso de la subida" aria-valuenow={pct} aria-valuemin={0} aria-valuemax={100}><div className="h-full bg-brand" style={{ width: `${pct}%` }} /></div>
              <p className="text-muted">{pct} % · {fmtNum((sent ?? 0) / 1048576, 1)} de {fmtNum(file.size / 1048576, 1)} MB. No cierres esta página.</p>
            </div>
          )}
          <Notice msg={error ? { ok: false, text: error } : null} />
          <div className="flex gap-2">
            {uploading ? <Button variant="danger-ghost" onClick={() => stop.current?.abort()}>Cancelar subida</Button> : <><Button variant="primary" disabled={!lib} onClick={() => void start()}>Subir</Button><Button onClick={back}>Volver</Button></>}
          </div>
        </div>
      )}
    </div>
  );
}
