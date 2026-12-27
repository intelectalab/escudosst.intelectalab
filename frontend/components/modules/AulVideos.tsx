"use client";

// Videos de la empresa (M-AUL SCR-AUL-31): su cuenta en un proveedor de video, la biblioteca y los minutos vistos en el mes.

import { AulVideoUsage } from "./AulVideoUsage";
import Link from "next/link";
import { useCallback, useEffect, useState } from "react";
import { api } from "@/lib/api";
import { fmtWhen } from "@/lib/forums";
import { type VideoAsset, type VideoConnection, type VideoLibraryData, videoTime } from "@/lib/video";
import { Notice } from "@/components/addons/Forum";
import { OwnVideo } from "@/components/addons/VideoPlayer";
import { Button } from "@/components/ui/Button";
import { Chip, type ChipTone, EmptyState } from "@/components/ui/Display";
import { FormField } from "@/components/ui/Form";
import { Modal } from "@/components/ui/Modal";
import { AulCrumbs } from "./AulAdmin";
import { fmtNum } from "./Summary";
import { errorText } from "./Wizard";

type Msg = { ok: boolean; text: string } | null;
const CONN: Record<string, [string, ChipTone]> = { active: ["Activa", "ok"], pending: ["Falta probarla", "amber"], error: ["Con error", "bad"], disabled: ["Apagada", "na"] };
const PROC: Record<string, [string, ChipTone]> = { pending: ["Subiendo", "amber"], uploading: ["Subiendo", "amber"], processing: ["Preparando", "amber"], ready: ["Listo", "ok"], error: ["Con error", "bad"] };

export function AulVideos({ readOnly }: { readOnly: boolean }) {
  const [d, setD] = useState<VideoLibraryData | null>(null);
  const [msg, setMsg] = useState<Msg>(null);
  const [edit, setEdit] = useState<VideoConnection | "new" | null>(null);
  const [view, setView] = useState<VideoAsset | null>(null);
  const [rename, setRename] = useState<VideoAsset | null>(null);
  const [removing, setRemoving] = useState<{ path: string; title: string; text: string } | null>(null);
  const [busy, setBusy] = useState<string | null>(null);
  const [archived, setArchived] = useState(false);
  const load = useCallback(() => api<{ data: VideoLibraryData }>("/aul/admin/video", { withCompany: true }).then((r) => setD(r.data)).catch((e) => setMsg({ ok: false, text: errorText(e) })), []);
  useEffect(() => { void load(); }, [load]);
  // Mientras haya videos preparándose, pregunta al proveedor cada 15 segundos.
  const waiting = (d?.assets ?? []).filter((a) => a.processing_status === "processing").map((a) => a.id).slice(0, 5).join(",");
  useEffect(() => {
    if (!waiting) return;
    const t = window.setInterval(() => {
      if (document.visibilityState !== "visible") return;
      void Promise.allSettled(waiting.split(",").map((id) => api(`/aul/admin/video/assets/${id}/refresh`, { method: "POST", withCompany: true }))).then(load);
    }, 15000);
    return () => window.clearInterval(t);
  }, [waiting, load]);
  const can = d && !readOnly ? d.can : { connect: false, edit: false, disconnect: false, test: false, upload: false, rename: false, delete: false };
  const act = async (key: string, path: string, ok: string | null, method: "POST" | "DELETE" = "POST", body?: object) => {
    setBusy(key);
    setMsg(null);
    try {
      const r = await api<{ data: { ok?: boolean; message?: string } }>(`/aul/admin/video/${path}`, { method, withCompany: true, body });
      await load();
      setMsg(ok ? { ok: true, text: ok } : { ok: r.data.ok !== false, text: r.data.message ?? "Listo." });
    } catch (e) {
      setMsg({ ok: false, text: errorText(e) });
    } finally {
      setBusy(null);
      setRemoving(null);
    }
  };
  const old = d?.assets.filter((a) => a.status === "archived").length ?? 0;
  const shown = d?.assets.filter((a) => (a.status === "archived") === (archived && old > 0)) ?? [];
  const active = d?.connections.some((c) => c.status === "active");
  const used = d ? d.usage : null;
  const pct = used?.limit ? Math.round((used.minutes * 100) / used.limit) : null;
  return (
    <div className="space-y-4">
      <AulCrumbs items={[{ label: "Videos" }]} />
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div className="flex-1 basis-80">
          <h1 className="font-display text-2xl font-bold">Videos</h1>
          <p className="text-sm text-muted">Los videos se guardan en la cuenta de video de tu empresa, no en EscudoSST. Solo los ve quien está matriculado en el curso.</p>
        </div>
        {can.upload && active && <Button variant="primary" icon="plus" onClick={() => window.location.assign("/m/aul/videos/subir")}>Subir video</Button>}
      </div>
      <Notice msg={msg} />
      {!d ? !msg && <div className="h-32 animate-pulse rounded-xl bg-surface" /> : (
        <>
          <section className="space-y-3 rounded-xl border border-line bg-surface p-4 text-sm">
            <div className="flex flex-wrap items-center justify-between gap-2">
              <h2 className="font-display text-base font-semibold">Cuenta de video</h2>
              {can.connect && <Button size="sm" icon="plus" onClick={() => setEdit("new")}>Conectar una cuenta</Button>}
            </div>
            {!d.connections.length && <p className="text-muted">Aún no hay una cuenta conectada. Puedes seguir poniendo enlaces de Vimeo en las lecciones; para subir videos propios, conecta la cuenta de tu empresa.</p>}
            {d.connections.map((c) => {
              const [st, tone] = CONN[c.status] ?? [c.status, "na" as ChipTone];
              return (
                <div key={c.id} className="space-y-2 rounded-lg border border-line p-3">
                  <div className="flex flex-wrap items-center gap-2"><b>{c.name}</b><span className="text-muted">{c.provider_name}</span><Chip tone={tone}>{st}</Chip>{c.is_default && <Chip tone="na">Para los videos nuevos</Chip>}</div>
                  {c.last_error && c.status === "error" && <p className="text-bad">{c.last_error}</p>}
                  {c.last_tested_at && c.status === "active" && <p className="text-xs text-muted">Probada el {fmtWhen(c.last_tested_at)}</p>}
                  <div className="flex flex-wrap gap-2">
                    {can.test && c.status !== "disabled" && <Button size="sm" icon="plug" variant={c.status === "pending" ? "primary" : "secondary"} loading={busy === `t${c.id}`} onClick={() => void act(`t${c.id}`, `connections/${c.id}/test`, null)}>Probar conexión</Button>}
                    {can.edit && <Button size="sm" icon="pen" onClick={() => setEdit(c)}>Editar</Button>}
                    {can.edit && !c.is_default && c.status === "active" && <Button size="sm" icon="star" onClick={() => void act(c.id, `connections/${c.id}/default`, "Los videos nuevos irán a esta cuenta.")}>Usar para los nuevos</Button>}
                    {can.edit && <Button size="sm" onClick={() => void act(c.id, `connections/${c.id}/toggle`, c.status === "disabled" ? "Encendida: pruébala para activarla." : "Apagada: no recibe videos nuevos. Los que ya tiene se siguen viendo.")}>{c.status === "disabled" ? "Encender" : "Apagar"}</Button>}
                    {can.disconnect && !d.assets.some((a) => a.media_connection_id === c.id) && <Button size="sm" variant="danger-ghost" icon="trash" onClick={() => setRemoving({ path: `connections/${c.id}`, title: "Quitar cuenta", text: `¿Quitar «${c.name}» y borrar sus claves de EscudoSST? La cuenta en ${c.provider_name} no cambia.` })}>Quitar</Button>}
                  </div>
                </div>
              );
            })}
          </section>
          <section className="space-y-2 rounded-xl border border-line bg-surface p-4 text-sm">
            <h2 className="font-display text-base font-semibold">Minutos vistos este mes</h2>
            <p><b className="text-lg">{fmtNum(used!.minutes)}</b>{used!.limit ? ` de ${fmtNum(used!.limit)} que incluye tu plan (${pct} %)` : " minutos"}</p>
            {pct !== null && <div className="h-2 overflow-hidden rounded-full bg-bg"><div className={`h-full ${pct >= 90 ? "bg-amber" : "bg-brand"}`} style={{ width: `${Math.min(100, pct)}%` }} /></div>}
            <p className="text-xs text-muted">Los mide el aula: es el tiempo que los participantes reprodujeron. Lo que cobra tu proveedor está en su propio panel.</p>
          </section>
          <AulVideoUsage />
          <section className="overflow-hidden rounded-xl border border-line bg-surface">
            <div className="flex flex-wrap items-center justify-between gap-2 px-4 pt-4"><h2 className="font-display text-base font-semibold">{archived && old > 0 ? "Videos archivados" : "Biblioteca"}</h2>
              {old > 0 && <Button size="sm" onClick={() => setArchived(!archived)}>{archived ? "Volver a la biblioteca" : `Ver archivados (${old})`}</Button>}</div>
            {!shown.length ? <EmptyState icon="video" text="Aún no hay videos." /> : (
              <div className="overflow-x-auto">
                <table className="w-full min-w-[52rem] text-sm">
                  <thead><tr className="border-b border-line text-left text-xs text-muted"><th className="px-4 py-2">Video</th><th className="px-2">Estado</th><th className="px-2">Duración</th><th className="px-2">Cursos</th><th className="px-2">Visto</th><th className="px-4 text-right">Acciones</th></tr></thead>
                  <tbody className="divide-y divide-line">
                    {shown.map((a) => {
                      const [st, tone] = PROC[a.processing_status] ?? [a.processing_status, "na" as ChipTone];
                      return (
                        <tr key={a.id} className="align-top">
                          <td className="px-4 py-3"><div className="flex gap-3">{a.thumbnail_url && <img src={a.thumbnail_url} alt="" className="h-12 w-20 shrink-0 rounded object-cover" />}<div><b>{a.title}</b><span className="block text-xs text-muted">{a.size_mb ? `${fmtNum(Number(a.size_mb), 1)} MB · ` : ""}{a.uploaded_by ?? "—"} · {fmtWhen(a.created_at)}</span></div></div></td>
                          <td className="px-2 py-3"><Chip tone={tone}>{st}</Chip>{a.processing_error && <span className="mt-1 block max-w-56 text-xs text-bad">{a.processing_error}</span>}</td>
                          <td className="px-2 py-3 tabular-nums">{videoTime(a.duration_seconds)}</td>
                          <td className="px-2 py-3">{a.courses.length ? a.courses.map((c) => <Link key={c.id} href={`/m/aul/${c.id}`} className="block text-brand hover:underline">{c.title}</Link>) : <span className="text-muted">Ninguno</span>}</td>
                          <td className="px-2 py-3">{fmtNum(a.minutes)} min<span className="block text-xs text-muted">{a.plays_count === 1 ? "1 vez" : `${a.plays_count} veces`}</span></td>
                          <td className="px-4 py-3"><div className="flex justify-end gap-1">
                            {a.processing_status === "ready" && <Button size="sm" icon="play" onClick={() => setView(a)}>Ver</Button>}
                            {can.rename && a.processing_status === "error" && <Button size="sm" icon="refresh" loading={busy === `r${a.id}`} onClick={() => void act(`r${a.id}`, `assets/${a.id}/retry`, "Se está procesando otra vez. No hace falta subirlo de nuevo.")}>Reintentar</Button>}
                            {can.rename && a.processing_status === "ready" && <Button size="sm" icon="box" loading={busy === `a${a.id}`} onClick={() => void act(`a${a.id}`, `assets/${a.id}/archive`, a.status === "archived" ? "El video volvió a la biblioteca." : "Video archivado: ya no se ofrece para lecciones nuevas. Los cursos que lo usan lo siguen mostrando.", "POST", { archive: a.status !== "archived" })}>{a.status === "archived" ? "Devolver" : "Archivar"}</Button>}
                            {can.rename && <Button size="sm" icon="pen" aria-label={`Cambiar nombre de ${a.title}`} onClick={() => setRename(a)} />}
                            {can.delete && !a.courses.length && <Button size="sm" variant="danger-ghost" icon="trash" aria-label={`Eliminar ${a.title}`} onClick={() => setRemoving({ path: `assets/${a.id}`, title: "Eliminar video", text: `¿Eliminar «${a.title}»? También se borra de la cuenta de video de tu empresa y no se puede recuperar.` })} />}
                          </div></td>
                        </tr>
                      );
                    })}
                  </tbody>
                </table>
              </div>
            )}
          </section>
        </>
      )}
      {edit && d && <ConnectionForm d={d} c={edit === "new" ? null : edit} onClose={() => setEdit(null)} onSaved={() => { setEdit(null); void load().then(() => setMsg({ ok: true, text: "Guardado. Usa «Probar conexión» para comprobar las claves." })); }} />}
      {view && <Modal title={view.title} icon="video" size="lg" onClose={() => setView(null)}><OwnVideo path={`/aul/admin/video/assets/${view.id}/playback`} title={view.title} /></Modal>}
      {rename && <Rename a={rename} onClose={() => setRename(null)} onSaved={() => { setRename(null); void load(); }} />}
      {removing && (
        <Modal title={removing.title} icon="trash" size="sm" onClose={() => setRemoving(null)} footer={<div className="flex w-full justify-end gap-2"><Button onClick={() => setRemoving(null)}>Cancelar</Button><Button variant="danger" loading={busy === "del"} onClick={() => void act("del", removing.path, "Eliminado.", "DELETE")}>Eliminar</Button></div>}>
          <p className="text-sm">{removing.text}</p>
        </Modal>
      )}
    </div>
  );
}

function ConnectionForm({ d, c, onClose, onSaved }: { d: VideoLibraryData; c: VideoConnection | null; onClose: () => void; onSaved: () => void }) {
  const [provider, setProvider] = useState(c?.provider ?? d.provider_default ?? "");
  const p = d.providers.find((x) => x.code === provider);
  const [name, setName] = useState(c?.name ?? "");
  const [fields, setFields] = useState<Record<string, string>>(Object.fromEntries(Object.entries(c?.fields ?? {}).map(([k, v]) => [k, v ?? ""])));
  const [secrets, setSecrets] = useState<Record<string, string>>({});
  const [signed, setSigned] = useState(c?.signed_playback_enabled ?? true);
  const [ttl, setTtl] = useState(String(c?.token_ttl_seconds ?? d.ttl_default));
  const [max, setMax] = useState(c?.upload_max_mb ? String(c.upload_max_mb) : "");
  const [errors, setErrors] = useState<Record<string, string[]>>({});
  const [busy, setBusy] = useState(false);
  const save = async () => {
    setBusy(true);
    setErrors({});
    try {
      await api(`/aul/admin/video/connections${c ? `/${c.id}` : ""}`, { method: c ? "PUT" : "POST", withCompany: true,
        body: { provider, name, fields, secrets, signed_playback_enabled: signed, token_ttl_seconds: ttl.trim() ? Number(ttl) : null, upload_max_mb: max.trim() ? Number(max) : null } });
      onSaved();
    } catch (e) {
      setErrors((e as { errors?: Record<string, string[]> }).errors ?? { _: [errorText(e)] });
      setBusy(false);
    }
  };
  const err = (k: string) => errors[k]?.[0];
  const star = (r: boolean | "signed" | "unsigned") => (r === true || (r === "signed" && signed) || (r === "unsigned" && !signed) ? " *" : "");
  return (
    <Modal title={c ? "Editar cuenta de video" : "Conectar una cuenta de video"} icon="plug" size="lg" onClose={onClose}
      footer={<div className="flex w-full justify-end gap-2"><Button onClick={onClose}>Cancelar</Button><Button variant="primary" loading={busy} disabled={!p} onClick={() => void save()}>Guardar</Button></div>}>
      <div className="space-y-3">
        <FormField label="Proveedor *" error={err("provider")} hint={c ? "El proveedor de una cuenta no cambia: para usar otro, conecta una cuenta nueva." : "La cuenta la contrata y la paga tu empresa."}>
          <select className="input" value={provider} disabled={!!c} onChange={(e) => { setProvider(e.target.value); setFields({}); setSecrets({}); setErrors({}); }}><option value="">Elige uno</option>{d.providers.map((x) => <option key={x.code} value={x.code}>{x.name}</option>)}</select>
        </FormField>
        {p && (
          <>
            {p.note && <p className="rounded-lg bg-bg px-3 py-2 text-sm text-muted">{p.note}</p>}
            {p.code === "s3_compatible" && <p className="rounded-lg bg-bg px-3 py-2 text-sm text-muted">Dirección del sistema para el permiso CORS: <b className="text-fg">{window.location.origin}</b></p>}
            <div className="grid gap-3 sm:grid-cols-2">
              <FormField label="Nombre para reconocerla *" error={err("name")}><input className="input" maxLength={80} value={name} onChange={(e) => setName(e.target.value)} /></FormField>
              {p.fields.map((f) => <FormField key={f.key} label={f.label + star(f.required)} hint={f.hint ?? undefined} error={err(`fields.${f.key}`)}><input className="input" autoComplete="off" value={fields[f.key] ?? ""} onChange={(e) => setFields({ ...fields, [f.key]: e.target.value })} /></FormField>)}
            </div>
            <div className="grid gap-3 sm:grid-cols-2">
              {p.secrets.map((f) => {
                const has = c?.secrets_set?.[f.key];
                const props = { className: "input", autoComplete: "new-password", "data-1p-ignore": true, "data-lpignore": "true", name: `video-${p.code}-${f.key}`, value: secrets[f.key] ?? "", placeholder: has ?? "" };
                return (
                  <FormField key={f.key} label={f.label + star(f.required)} error={err(`secrets.${f.key}`)} hint={[f.hint, has ? "Ya está guardada: déjalo vacío para conservarla." : "Se guarda cifrada y no se vuelve a mostrar."].filter(Boolean).join(" ")}>
                    {f.key === "signing_private_key" ? <textarea {...props} className="input min-h-20 font-mono text-xs" spellCheck={false} onChange={(e) => setSecrets({ ...secrets, [f.key]: e.target.value })} />
                      : <input {...props} type="password" onChange={(e) => setSecrets({ ...secrets, [f.key]: e.target.value })} />}
                  </FormField>
                );
              })}
            </div>
            {p.signed && (
              <label className="flex items-start gap-2 text-sm"><input type="checkbox" className="mt-1" checked={signed} onChange={(e) => setSigned(e.target.checked)} />
                <span><b>Reproducción protegida</b> (recomendado). El enlace del video deja de servir al terminar; sin esto, quien lo copie puede verlo fuera del curso.</span></label>
            )}
            <div className="grid gap-3 sm:grid-cols-2">
              {p.signed && signed && <FormField label="Margen del permiso (segundos)" hint="Se suma a lo que dura el video." error={err("token_ttl_seconds")}><input className="input" inputMode="numeric" value={ttl} onChange={(e) => setTtl(e.target.value)} /></FormField>}
              <FormField label="Tamaño máximo por video (MB)" hint={d.max_mb ? `Vacío: ${fmtNum(d.max_mb)} MB, el tope general.` : "Vacío: sin tope."} error={err("upload_max_mb")}><input className="input" inputMode="numeric" value={max} onChange={(e) => setMax(e.target.value)} /></FormField>
            </div>
          </>
        )}
        <Notice msg={err("_") ? { ok: false, text: err("_")! } : null} />
      </div>
    </Modal>
  );
}

function Rename({ a, onClose, onSaved }: { a: VideoAsset; onClose: () => void; onSaved: () => void }) {
  const [title, setTitle] = useState(a.title);
  const [error, setError] = useState<string | null>(null);
  const save = () => api(`/aul/admin/video/assets/${a.id}`, { method: "PUT", withCompany: true, body: { title } }).then(onSaved).catch((e) => setError(errorText(e)));
  return (
    <Modal title="Cambiar nombre" icon="pen" size="sm" onClose={onClose} footer={<div className="flex w-full justify-end gap-2"><Button onClick={onClose}>Cancelar</Button><Button variant="primary" onClick={() => void save()}>Guardar</Button></div>}>
      <FormField label="Nombre" error={error ?? undefined}><input className="input" maxLength={150} value={title} onChange={(e) => setTitle(e.target.value)} /></FormField>
    </Modal>
  );
}
