"use client";

// Biblioteca de paquetes SCORM (M-AUL SCR-AUL-23): subir un .zip, ver qué leyó el sistema de su manifiesto, versiones y cursos que lo
// usan, probarlos y seguir su ejecución (SCR-AUL-33). Se abren en el dominio que fija el Dueño (RN-AUL-46). Endpoints: /aul/admin/scorm…

import Link from "next/link";
import { useCallback, useEffect, useState } from "react";
import { API_URL, api, ApiError } from "@/lib/api";
import { session } from "@/lib/session";
import { fmtWhen } from "@/lib/forums";
import { Button } from "@/components/ui/Button";
import { Chip, EmptyState, type ChipTone } from "@/components/ui/Display";
import { FormField } from "@/components/ui/Form";
import { Modal } from "@/components/ui/Modal";
import { Notice } from "@/components/addons/Forum";
import { ScormPreview } from "@/components/addons/ScormPlayer";
import { AulCrumbs } from "./AulAdmin";
import { ReportButton } from "./CtrExtras";
import { fmtNum } from "./Summary";
import { errorText } from "./Wizard";

export type ScormPackage = {
  id: string; title: string; standard: string; scorm_edition: string | null; entry_href: string | null; sco_count: number | null; mastery_score: string | number | null; max_time_allowed_seconds: number | null;
  size_mb: string | number; package_version: number; replaces_package_id: string | null; validation_report: { errors?: string[]; warnings?: string[]; files?: number }; status: string; created_at: string;
  uploaded_by: string | null; file_name: string | null; courses: { id: string; title: string; status: string }[];
};
type Library = { data: ScormPackage[]; meta: { max_mb: number; completion_source_default: string; can_open: boolean; can: { create: boolean; update: boolean; delete: boolean } } };
type Msg = { ok: boolean; text: string } | null;
const ST: Record<string, [string, ChipTone]> = { ready: ["Listo", "ok"], error: ["Con errores", "bad"], archived: ["Archivado", "na"], uploaded: ["Subido", "na"], validating: ["Revisando", "amber"] };
const STANDARD: Record<string, string> = { scorm_12: "SCORM 1.2", scorm_2004: "SCORM 2004", cmi5: "cmi5", xapi: "xAPI", aicc: "AICC" };
export const COMPLETION_SOURCE: Record<string, string> = { both: "El paquete y el tiempo medido por el aula", package: "Solo lo que declara el paquete", activity_time: "Solo el tiempo medido por el aula" };

export function AulScorm({ readOnly }: { readOnly: boolean }) {
  const [d, setD] = useState<Library | null>(null);
  const [msg, setMsg] = useState<Msg>(null);
  const [upload, setUpload] = useState<ScormPackage | "new" | null>(null);
  const [rename, setRename] = useState<ScormPackage | null>(null);
  const [test, setTest] = useState<ScormPackage | null>(null);
  const [track, setTrack] = useState<ScormPackage | null>(null);
  const [removing, setRemoving] = useState<ScormPackage | null>(null);
  const load = useCallback(() => api<Library>("/aul/admin/scorm", { withCompany: true }).then(setD).catch((e) => setMsg({ ok: false, text: errorText(e) })), []);
  useEffect(() => { void load(); }, [load]);
  const done = (m: Msg) => { setUpload(null); setRename(null); setRemoving(null); void load().then(() => setMsg(m)); };
  const run = (p: ScormPackage, method: "POST" | "DELETE", ok: string) =>
    api(`/aul/admin/scorm/${p.id}${method === "POST" ? "/archive" : ""}`, { method, withCompany: true }).then(() => done({ ok: true, text: ok })).catch((e) => done({ ok: false, text: errorText(e) }));
  const can = d && !readOnly ? d.meta.can : { create: false, update: false, delete: false };
  const replaced = new Set(d?.data.map((p) => p.replaces_package_id).filter(Boolean));
  return (
    <div className="space-y-4">
      <AulCrumbs items={[{ label: "Paquetes SCORM" }]} />
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div className="flex-1 basis-80">
          <h1 className="font-display text-2xl font-bold">Paquetes SCORM</h1>
          <p className="text-sm text-muted">Cursos hechos con otra herramienta (Articulate, iSpring, Captivate) que se exportan en un archivo .zip. Acepta SCORM 1.2 y 2004, cmi5, xAPI y AICC{d ? `, de hasta ${d.meta.max_mb} MB` : ""}.</p>
        </div>
        <div className="flex flex-wrap gap-2">
          <Link href="/m/aul/declaraciones" className="inline-flex h-10 items-center gap-2 rounded-lg border border-line bg-surface px-4 text-sm font-semibold hover:border-brand hover:text-brand-strong">Declaraciones xAPI</Link>
          {can.create && <Button variant="primary" icon="plus" onClick={() => setUpload("new")}>Subir paquete</Button>}
        </div>
      </div>
      {d && !d.meta.can_open && <p className="rounded-xl bg-amber-soft px-4 py-3 text-sm text-amber-ink"><b>Por ahora se guardan y se revisan, pero no se abren dentro del curso.</b> EscudoSST aún no tiene configurado el dominio donde se abren. Un curso que tenga un paquete se queda en borrador.</p>}
      <Notice msg={msg} />
      {!d ? !msg && <div className="h-32 animate-pulse rounded-xl bg-surface" /> : d.data.length === 0 ? <div className="rounded-xl border border-line bg-surface"><EmptyState icon="box" text="Aún no hay paquetes." /></div> : d.data.map((p) => {
        const [st, tone] = ST[p.status] ?? [p.status, "na" as ChipTone];
        const r = p.validation_report;
        return (
          <section key={p.id} className="space-y-2 rounded-xl border border-line bg-surface p-4 text-sm">
            <div className="flex flex-wrap items-center gap-2"><h2 className="font-display text-base font-semibold">{p.title}</h2><Chip tone={tone}>{st}</Chip>
              <Chip tone="na">{STANDARD[p.standard] ?? p.standard}{p.scorm_edition ? ` (${p.scorm_edition.replace(/\D+/g, "")}.ª edición)` : ""}</Chip><Chip tone="na">Versión {p.package_version}</Chip></div>
            <p className="text-muted">{p.file_name} · {fmtNum(Number(p.size_mb), 2)} MB · {r.files ?? 0} archivo(s){p.sco_count ? ` · ${p.sco_count} parte(s)` : ""} · subido por {p.uploaded_by ?? "—"} el {fmtWhen(p.created_at)}</p>
            {(p.mastery_score != null || p.max_time_allowed_seconds) && <p className="text-muted">{p.mastery_score != null ? `Nota mínima del paquete: ${fmtNum(Number(p.mastery_score))}. ` : ""}{p.max_time_allowed_seconds ? `Tiempo máximo: ${Math.round(p.max_time_allowed_seconds / 60)} min.` : ""}</p>}
            {!!r.errors?.length && <ul className="list-inside list-disc rounded-lg bg-bad-soft px-3 py-2 text-bad">{r.errors.map((x) => <li key={x}>{x}</li>)}</ul>}
            {!!r.warnings?.length && <ul className="list-inside list-disc rounded-lg bg-amber-soft px-3 py-2 text-amber-ink">{r.warnings.map((x) => <li key={x}>{x}</li>)}</ul>}
            <p className="text-muted">{p.courses.length ? <>Lo usan: {p.courses.map((c, i) => <span key={c.id}>{i > 0 && ", "}<Link href={`/m/aul/${c.id}`} className="font-semibold text-brand hover:underline">{c.title}</Link></span>)}</> : "Ningún curso lo usa."}</p>
            <div className="flex flex-wrap gap-2">
              {d.meta.can_open && p.status !== "error" && <Button size="sm" icon="play" onClick={() => setTest(p)}>Probar</Button>}
              {p.status !== "error" && <Button size="sm" icon="activity" onClick={() => setTrack(p)}>Seguimiento</Button>}
              {can.create && p.status !== "archived" && !replaced.has(p.id) && <Button size="sm" icon="refresh" onClick={() => setUpload(p)}>Subir versión nueva</Button>}
              {can.update && p.status !== "archived" && <Button size="sm" icon="pen" onClick={() => setRename(p)}>Cambiar nombre</Button>}
              {can.update && p.status !== "archived" && !p.courses.length && <Button size="sm" icon="box" onClick={() => void run(p, "POST", "Paquete archivado.")}>Archivar</Button>}
              {can.delete && !p.courses.length && <Button size="sm" variant="danger-ghost" icon="trash" onClick={() => setRemoving(p)}>Eliminar</Button>}
            </div>
          </section>
        );
      })}
      {upload && d && <Upload replaces={upload === "new" ? null : upload} maxMb={d.meta.max_mb} onClose={() => setUpload(null)} onDone={done} />}
      {rename && <Rename p={rename} onClose={() => setRename(null)} onSaved={() => done({ ok: true, text: "Nombre cambiado." })} />}
      {test && <Modal title={`Probar «${test.title}»`} icon="play" size="lg" onClose={() => setTest(null)}><ScormPreview packageId={test.id} /></Modal>}
      {track && <Tracking p={track} readOnly={readOnly} onClose={() => setTrack(null)} />}
      {removing && (
        <Modal title="Eliminar paquete" icon="trash" size="sm" onClose={() => setRemoving(null)} footer={<div className="flex w-full justify-end gap-2"><Button onClick={() => setRemoving(null)}>Cancelar</Button><Button variant="danger" onClick={() => void run(removing, "DELETE", "Paquete eliminado.")}>Eliminar</Button></div>}>
          <p className="text-sm">¿Eliminar <b>{removing.title}</b> (versión {removing.package_version}) y su archivo?</p>
        </Modal>
      )}
    </div>
  );
}

function Upload({ replaces, maxMb, onClose, onDone }: { replaces: ScormPackage | null; maxMb: number; onClose: () => void; onDone: (m: Msg) => void }) {
  const [file, setFile] = useState<File | null>(null);
  const [title, setTitle] = useState(replaces?.title ?? "");
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const save = async () => {
    if (!file) { setError("Elige el paquete en .zip."); return; }
    if (file.size > maxMb * 1024 * 1024) { setError(`El paquete pesa más de ${maxMb} MB.`); return; }
    setBusy(true);
    setError(null);
    const body = new FormData();
    body.append("file", file);
    if (title.trim()) body.append("title", title.trim());
    if (replaces) body.append("replaces_package_id", replaces.id);
    try {
      const res = await fetch(`${API_URL}/api/v1/aul/admin/scorm`, { method: "POST", headers: { Accept: "application/json", Authorization: `Bearer ${session.getToken()}`, "X-Company-Id": session.getCompanyId() ?? "" }, body });
      const j = await res.json().catch(() => ({}));
      if (!res.ok) throw new ApiError(res.status, j.type ?? "error", j.title ?? "No se pudo subir", j.detail, j.errors);
      onDone(j.data.status === "ready" ? { ok: true, text: `«${j.data.title}» quedó listo en la biblioteca.` } : { ok: false, text: `«${j.data.title}» se guardó con errores: ${j.data.errors[0]}` });
    } catch (e) {
      setError(errorText(e));
      setBusy(false);
    }
  };
  return (
    <Modal title={replaces ? "Subir versión nueva" : "Subir paquete"} subtitle={replaces ? `Reemplaza la versión ${replaces.package_version} de «${replaces.title}»` : undefined} icon="box" onClose={onClose}
      footer={<div className="flex w-full justify-end gap-2"><Button onClick={onClose}>Cancelar</Button><Button variant="primary" loading={busy} onClick={() => void save()}>Subir y revisar</Button></div>}>
      <div className="space-y-3">
        <FormField label="Archivo .zip *" hint={`Tal como lo exporta la herramienta, sin descomprimir. Hasta ${maxMb} MB.`}><input className="input" type="file" accept=".zip,application/zip" onChange={(e) => setFile(e.target.files?.[0] ?? null)} /></FormField>
        <FormField label="Nombre (opcional)" hint="Vacío: se usa el que trae el paquete."><input className="input" maxLength={200} value={title} onChange={(e) => setTitle(e.target.value)} /></FormField>
        {replaces && <p className="text-xs text-muted">La versión anterior sigue en los cursos que la usan y se archiva sola cuando ninguno la necesite.</p>}
        <Notice msg={error ? { ok: false, text: error } : null} />
      </div>
    </Modal>
  );
}

function Rename({ p, onClose, onSaved }: { p: ScormPackage; onClose: () => void; onSaved: () => void }) {
  const [title, setTitle] = useState(p.title);
  const [error, setError] = useState<string | null>(null);
  const save = () => api(`/aul/admin/scorm/${p.id}`, { method: "PUT", withCompany: true, body: { title } }).then(onSaved).catch((e) => setError(errorText(e)));
  return (
    <Modal title="Cambiar nombre" icon="pen" size="sm" onClose={onClose} footer={<div className="flex w-full justify-end gap-2"><Button onClick={onClose}>Cancelar</Button><Button variant="primary" onClick={() => void save()}>Guardar</Button></div>}>
      <FormField label="Nombre" error={error ?? undefined}><input className="input" maxLength={200} value={title} onChange={(e) => setTitle(e.target.value)} /></FormField>
    </Modal>
  );
}

type Track = {
  id: string; enrollment_id: string; lesson_id: string; person: string; course: string; lesson: string; part: string; attempt: number; is_current: boolean; status: string; score: number | null; score_max: number | null;
  progress: number | null; declared_seconds: number; measured_seconds: number; commits: number; rejected: number; rejected_reasons: { text: string; count: number }[]; last_commit_at: string | null;
};
const TRACK: Record<string, [string, ChipTone]> = { pending: ["Sin empezar", "na"], started: ["En curso", "amber"], done: ["Completado", "ok"], failed: ["Desaprobado", "bad"] };
const mins = (s: number) => (s < 60 ? `${s} s` : `${Math.round(s / 60)} min`);

/** SCR-AUL-33: qué declaró el paquete por participante, junto al tiempo que midió el aula. */
function Tracking({ p, readOnly, onClose }: { p: ScormPackage; readOnly: boolean; onClose: () => void }) {
  const [d, setD] = useState<{ data: Track[]; meta: { can_reset: boolean } } | null>(null);
  const [msg, setMsg] = useState<Msg>(null);
  const [reset, setReset] = useState<Track | null>(null);
  const [reason, setReason] = useState("");
  const load = useCallback(() => api<{ data: Track[]; meta: { can_reset: boolean } }>(`/aul/admin/scorm/${p.id}/tracking`, { withCompany: true }).then(setD).catch((e) => setMsg({ ok: false, text: errorText(e) })), [p.id]);
  useEffect(() => { void load(); }, [load]);
  const save = (t: Track) => api(`/aul/admin/scorm/tracking/${t.enrollment_id}/${t.lesson_id}/reset`, { method: "POST", withCompany: true, body: { reason } })
    .then(() => { setReset(null); setReason(""); void load(); setMsg({ ok: true, text: `${t.person} empezará un intento nuevo.` }); }).catch((e) => setMsg({ ok: false, text: errorText(e) }));
  return (
    <Modal title={`Seguimiento de «${p.title}»`} subtitle={`Versión ${p.package_version}`} icon="activity" size="lg" onClose={onClose}>
      <div className="space-y-3 text-sm">
        <div className="flex flex-wrap items-start justify-between gap-2"><p className="flex-1 basis-72 text-muted">El tiempo del paquete es el que él declara y no da horas. Las horas salen del tiempo medido por el aula.</p>
          {!!d?.data.length && <ReportButton path={`/aul/admin/scorm/${p.id}/tracking.xlsx`} file="seguimiento-paquete.xlsx" label="Descargar en Excel" />}</div>
        <Notice msg={msg} />
        {!d ? !msg && <div className="h-24 animate-pulse rounded-xl bg-bg" /> : !d.data.length ? <EmptyState icon="activity" text="Todavía nadie abrió este paquete en un curso." /> : (
          <div className="overflow-x-auto">
            <table className="w-full min-w-[46rem]">
              <thead><tr className="border-b border-line text-left text-xs text-muted"><th className="py-2 pr-2">Participante</th><th className="px-2">Parte</th><th className="px-2">Estado</th><th className="px-2">Nota</th><th className="px-2">Tiempo</th><th className="px-2">Envíos</th><th /></tr></thead>
              <tbody className="divide-y divide-line">
                {d.data.map((t) => {
                  const [st, tone] = TRACK[t.status] ?? [t.status, "na" as ChipTone];
                  return (
                    <tr key={t.id} className={`align-top ${t.is_current ? "" : "opacity-60"}`}>
                      <td className="py-2 pr-2"><b>{t.person}</b><span className="block text-xs text-muted">{t.course} · intento {t.attempt}</span></td>
                      <td className="px-2 py-2">{t.part}</td>
                      <td className="px-2 py-2"><Chip tone={tone}>{st}</Chip>{t.progress !== null && <span className="block text-xs text-muted">{t.progress} %</span>}</td>
                      <td className="px-2 py-2">{t.score !== null ? `${fmtNum(t.score, 2)}${t.score_max !== null ? ` de ${fmtNum(t.score_max)}` : ""}` : "—"}</td>
                      <td className="px-2 py-2">{mins(t.measured_seconds)} medidos<span className="block text-xs text-muted">{mins(t.declared_seconds)} según el paquete</span></td>
                      <td className="px-2 py-2">{t.commits}{t.rejected > 0 && <span className="block text-xs text-bad">{t.rejected === 1 ? "1 rechazado" : `${t.rejected} rechazados`}</span>}{t.rejected_reasons.map((r) => <span key={r.text} className="block max-w-48 text-xs text-muted">{r.text}: {r.count}</span>)}</td>
                      <td className="space-y-1 py-2 text-right">{["cmi5", "xapi"].includes(p.standard) && <Link href={`/m/aul/declaraciones?matricula=${t.enrollment_id}`} className="block text-xs font-semibold text-brand hover:underline">Declaraciones</Link>}{!readOnly && d.meta.can_reset && t.is_current && <Button size="sm" icon="refresh" onClick={() => setReset(t)}>Reiniciar</Button>}</td>
                    </tr>
                  );
                })}
              </tbody>
            </table>
          </div>
        )}
        {reset && (
          <div className="space-y-2 rounded-xl border border-line p-3">
            <p><b>{reset.person}</b> empezará de cero en «{reset.lesson}». Lo anterior queda en el historial.</p>
            <FormField label="Motivo *"><input className="input" maxLength={300} value={reason} onChange={(e) => setReason(e.target.value)} /></FormField>
            <div className="flex gap-2"><Button variant="primary" onClick={() => void save(reset)}>Reiniciar intento</Button><Button onClick={() => setReset(null)}>Cancelar</Button></div>
          </div>
        )}
      </div>
    </Modal>
  );
}
