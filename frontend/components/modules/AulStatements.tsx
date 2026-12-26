"use client";

// Declaraciones xAPI (M-AUL SCR-AUL-25): lo que los paquetes cmi5 y xAPI dicen que hizo cada participante, con un código en vez de su nombre.
// Conexión con el LRS de la empresa (SCR-AUL-26): dirección, credencial, prueba, envío e historial. Endpoints: /aul/admin/xapi y /aul/admin/lrs.

import Link from "next/link";
import { useSearchParams } from "next/navigation";
import { useCallback, useEffect, useState } from "react";
import { api, ApiError } from "@/lib/api";
import { fmtWhen } from "@/lib/forums";
import { Button } from "@/components/ui/Button";
import { Chip, EmptyState, type ChipTone } from "@/components/ui/Display";
import { FormField, SwitchRow } from "@/components/ui/Form";
import { Modal } from "@/components/ui/Modal";
import { Notice } from "@/components/addons/Forum";
import { AulCrumbs } from "./AulAdmin";
import { ReportButton } from "./CtrExtras";
import { fmtNum } from "./Summary";
import { errorText } from "./Wizard";

type Row = {
  id: string; at: string; actor: string; verb_id: string; verb: string | null; object_id: string; object: string | null; score: string | number | null; success: boolean | null; completion: boolean | null;
  forwarded_at: string | null; forward_error: string | null; course: string; lesson: string | null; is_void: boolean; voided: boolean;
};
type List = { data: Row[]; meta: { page: number; pages: number; total: number; courses: { id: string; title: string }[]; verbs: string[]; can: { export: boolean; lrs: boolean } } };
type Msg = { ok: boolean; text: string } | null;

// Los verbos más usados de los estándares; los demás se muestran como los escribe el paquete.
const VERB: Record<string, string> = {
  launched: "Abrió", initialized: "Empezó", completed: "Completó", passed: "Aprobó", failed: "Desaprobó", terminated: "Cerró", satisfied: "Cumplió", answered: "Respondió", attempted: "Intentó", experienced: "Vio",
  progressed: "Avanzó", interacted: "Interactuó", suspended: "Pausó", resumed: "Retomó", exited: "Salió", voided: "Anuló",
};
export const verbLabel = (id: string, display?: string | null) => VERB[id.split("/").pop() ?? ""] ?? display ?? id.split("/").pop() ?? id;

export function AulStatements({ readOnly }: { readOnly: boolean }) {
  const enrollment = useSearchParams().get("matricula");
  const [f, setF] = useState({ course_id: "", verb: "", page: 1 });
  const [d, setD] = useState<List | null>(null);
  const [msg, setMsg] = useState<Msg>(null);
  const [lrs, setLrs] = useState(false);
  const qs = new URLSearchParams({ ...(f.course_id && { course_id: f.course_id }), ...(f.verb && { verb: f.verb }), ...(enrollment && { enrollment_id: enrollment }) }).toString();
  useEffect(() => {
    let live = true;
    api<List>(`/aul/admin/xapi?${qs}&page=${f.page}`, { withCompany: true }).then((r) => live && setD(r)).catch((e) => live && setMsg({ ok: false, text: errorText(e) }));
    return () => { live = false; };
  }, [qs, f.page]);
  return (
    <div className="space-y-4">
      <AulCrumbs items={[{ label: "Paquetes SCORM", href: "/m/aul/paquetes" }, { label: "Declaraciones xAPI" }]} />
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div className="flex-1 basis-80">
          <h1 className="font-display text-2xl font-bold">Declaraciones xAPI</h1>
          <p className="text-sm text-muted">Lo que los paquetes cmi5 y xAPI informan de cada participante. Se guarda un código en lugar de su nombre, y nadie puede cambiarlas.</p>
        </div>
        <div className="flex flex-wrap gap-2">
          {d?.meta.can.export && d.meta.total > 0 && <ReportButton path={`/aul/admin/xapi/export.xlsx?${qs}`} file="declaraciones-xapi.xlsx" label="Excel" />}
          {d?.meta.can.lrs && <Button icon="plug" onClick={() => setLrs(true)}>Conexión con LRS (opcional)</Button>}
        </div>
      </div>
      <Notice msg={msg} />
      {enrollment && <p className="rounded-xl bg-brand-soft px-4 py-3 text-sm">Ves solo las de una matrícula. <Link href="/m/aul/declaraciones" className="font-semibold text-brand hover:underline">Ver todas</Link></p>}
      {d && (d.meta.courses.length > 0 || f.course_id || f.verb) && (
        <div className="grid gap-3 sm:grid-cols-2 lg:max-w-2xl">
          <FormField label="Curso"><select className="input" value={f.course_id} onChange={(e) => setF({ ...f, course_id: e.target.value, page: 1 })}><option value="">Todos</option>{d.meta.courses.map((c) => <option key={c.id} value={c.id}>{c.title}</option>)}</select></FormField>
          <FormField label="Qué hizo"><select className="input" value={f.verb} onChange={(e) => setF({ ...f, verb: e.target.value, page: 1 })}><option value="">Todo</option>{d.meta.verbs.map((v) => <option key={v} value={v}>{verbLabel(v)}</option>)}</select></FormField>
        </div>
      )}
      {!d ? !msg && <div className="h-32 animate-pulse rounded-xl bg-surface" /> : d.data.length === 0 ? (
        <div className="rounded-xl border border-line bg-surface"><EmptyState icon="activity" text="Aún no hay declaraciones. Llegan cuando alguien abre un paquete cmi5 o xAPI en un curso." /></div>
      ) : (
        <div className="overflow-x-auto rounded-xl border border-line bg-surface">
          <table className="w-full min-w-[52rem] text-sm">
            <thead><tr className="border-b border-line text-left text-xs text-muted"><th className="px-4 py-2">Fecha</th><th className="px-2">Participante</th><th className="px-2">Qué hizo</th><th className="px-2">Actividad</th><th className="px-2">Resultado</th><th className="px-4">LRS</th></tr></thead>
            <tbody className="divide-y divide-line">
              {d.data.map((r) => (
                <tr key={r.id} className={`align-top ${r.voided ? "opacity-60" : ""}`}>
                  <td className="whitespace-nowrap px-4 py-2">{fmtWhen(r.at)}</td>
                  <td className="px-2 py-2 font-mono text-xs">{r.actor}</td>
                  <td className="px-2 py-2"><b>{verbLabel(r.verb_id, r.verb)}</b>{r.voided && <span className="block text-xs text-muted">Anulada por otra declaración</span>}</td>
                  <td className="px-2 py-2">{r.is_void ? "Otra declaración" : r.object ?? r.object_id}<span className="block text-xs text-muted">{r.course}{r.lesson ? ` · ${r.lesson}` : ""}</span></td>
                  <td className="px-2 py-2">{[r.score !== null && `Nota ${fmtNum(Number(r.score), 2)}`, r.success !== null && (r.success ? "aprobó" : "no aprobó"), r.completion && "terminó"].filter(Boolean).join(", ") || "—"}</td>
                  <td className="px-4 py-2 text-xs">{r.forwarded_at ? `Enviada ${fmtWhen(r.forwarded_at)}` : r.forward_error ? <span className="text-bad">{r.forward_error}</span> : "—"}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
      {d && d.meta.pages > 1 && (
        <div className="flex items-center justify-between text-sm text-muted">
          <span>{fmtNum(d.meta.total)} declaraciones · página {d.meta.page} de {d.meta.pages}</span>
          <div className="flex gap-2"><Button size="sm" disabled={f.page <= 1} onClick={() => setF({ ...f, page: f.page - 1 })}>Anterior</Button><Button size="sm" disabled={f.page >= d.meta.pages} onClick={() => setF({ ...f, page: f.page + 1 })}>Siguiente</Button></div>
        </div>
      )}
      {lrs && <LrsModal readOnly={readOnly} onClose={() => setLrs(false)} />}
    </div>
  );
}

type Lrs = {
  connection: { base_url: string; statements_path: string; xapi_version: string; status: string; forward: boolean; username: string | null; last_tested_at: string | null; last_sync_at: string | null; last_error: string | null; pending: number } | null;
  forward_default: boolean; history: { at: string; actor: string | null; sent?: number; rejected?: number; status?: string; error?: string | null }[]; can: { update: boolean; test: boolean; sync: boolean };
};
const STATUS: Record<string, [string, ChipTone]> = { draft: ["Sin probar", "amber"], active: ["Conectado", "ok"], error: ["Con errores", "bad"], disabled: ["Desactivado", "na"] };
const RESULT: Record<string, [string, ChipTone]> = { ok: ["Correcto", "ok"], partial: ["Parcial", "amber"], failed: ["Falló", "bad"] };

function LrsModal({ readOnly, onClose }: { readOnly: boolean; onClose: () => void }) {
  const [d, setD] = useState<Lrs | null>(null);
  const [f, setF] = useState({ base_url: "", statements_path: "/statements", xapi_version: "1.0.3", username: "", password: "", forward: false, enabled: true });
  const [errors, setErrors] = useState<Record<string, string[]>>({});
  const [msg, setMsg] = useState<Msg>(null);
  const [busy, setBusy] = useState("");
  const put = useCallback((x: Lrs) => {
    setD(x);
    const c = x.connection;
    setF(c ? { base_url: c.base_url, statements_path: c.statements_path, xapi_version: c.xapi_version, username: c.username ?? "", password: "", forward: c.forward, enabled: c.status !== "disabled" } : (v) => ({ ...v, forward: x.forward_default }));
  }, []);
  const load = useCallback(() => api<{ data: Lrs }>("/aul/admin/lrs", { withCompany: true }).then((r) => put(r.data)).catch((e) => setMsg({ ok: false, text: errorText(e) })), [put]);
  useEffect(() => { void load(); }, [load]);
  const run = async (key: string, fn: () => Promise<Msg>) => {
    setBusy(key);
    setMsg(null);
    setErrors({});
    try {
      setMsg(await fn());
    } catch (e) {
      setErrors((e as ApiError).errors ?? {});
      setMsg({ ok: false, text: errorText(e) });
    } finally {
      setBusy("");
    }
  };
  const save = () => run("save", async () => { put((await api<{ data: Lrs }>("/aul/admin/lrs", { method: "PUT", withCompany: true, body: { ...f, password: f.password || null } })).data); return { ok: true, text: "Conexión guardada. Pruébala para activarla." }; });
  const test = () => run("test", async () => { const r = await api<{ data: { ok: boolean; message: string } }>("/aul/admin/lrs/test", { method: "POST", withCompany: true }); await load(); return { ok: r.data.ok, text: r.data.message }; });
  const send = () => run("send", async () => {
    const r = await api<{ data: { sent: number; rejected: number; pending: number; error: string | null } }>("/aul/admin/lrs/forward", { method: "POST", withCompany: true });
    await load();
    return r.data.error ? { ok: false, text: r.data.error } : { ok: true, text: `Enviadas: ${r.data.sent}${r.data.rejected ? `. Rechazadas por el LRS: ${r.data.rejected}` : ""}.` };
  });
  const c = d?.connection;
  const edit = !!d?.can.update && !readOnly;
  const set = (k: "base_url" | "statements_path" | "xapi_version" | "username" | "password") => (e: { target: { value: string } }) => setF({ ...f, [k]: e.target.value });
  const [st, tone] = STATUS[c?.status ?? ""] ?? ["Sin configurar", "na" as ChipTone];
  return (
    <Modal title="Conexión con LRS (opcional)" icon="plug" size="lg" onClose={onClose}
      footer={<div className="flex w-full flex-wrap justify-end gap-2"><Button onClick={onClose}>Cerrar</Button>
        {c && !readOnly && d.can.sync && c.status === "active" && c.forward && <Button icon="refresh" loading={busy === "send"} disabled={!!busy} onClick={() => void send()}>Enviar ahora ({c.pending})</Button>}
        {c && !readOnly && d.can.test && <Button icon="plug" loading={busy === "test"} disabled={!!busy} onClick={() => void test()}>Probar</Button>}
        {edit && <Button variant="primary" loading={busy === "save"} disabled={!!busy} onClick={() => void save()}>Guardar</Button>}</div>}>
      <div className="space-y-4 text-sm">
        <p className="text-muted">Un LRS es un sistema aparte donde algunas empresas juntan toda la actividad de capacitación. Si la tuya no usa uno, deja esto vacío: el aula funciona igual.</p>
        <Notice msg={msg} />
        {!d ? !msg && <div className="h-32 animate-pulse rounded-xl bg-bg" /> : (
          <>
            <div className="flex flex-wrap items-center gap-2"><Chip tone={tone} dot>{st}</Chip>{c?.last_tested_at && <span className="text-xs text-muted">Probado {fmtWhen(c.last_tested_at)}</span>}</div>
            {c?.last_error && <p className="rounded-lg bg-bad-soft px-3 py-2 text-bad">{c.last_error}</p>}
            <fieldset disabled={!edit} className="grid gap-3 sm:grid-cols-2">
              <FormField label="Dirección del LRS *" error={errors.base_url?.[0]}><input className="input" placeholder="https://…" value={f.base_url} onChange={set("base_url")} /></FormField>
              <FormField label="Ruta de declaraciones *" error={errors.statements_path?.[0]}><input className="input" value={f.statements_path} onChange={set("statements_path")} /></FormField>
              <FormField label="Usuario o clave de acceso *" error={errors.username?.[0]}><input className="input" autoComplete="off" value={f.username} onChange={set("username")} /></FormField>
              <FormField label={c ? "Contraseña o secreto" : "Contraseña o secreto *"} hint={c ? "Ya está guardada. Vacío: se conserva." : "Se guarda cifrada y no se vuelve a mostrar."} error={errors.password?.[0]}><input className="input" type="password" autoComplete="new-password" value={f.password} onChange={set("password")} /></FormField>
              <FormField label="Versión de xAPI" error={errors.xapi_version?.[0]}><select className="input" value={f.xapi_version} onChange={set("xapi_version")}>{["1.0.0", "1.0.1", "1.0.2", "1.0.3", "2.0.0"].map((v) => <option key={v}>{v}</option>)}</select></FormField>
            </fieldset>
            <fieldset disabled={!edit} className="space-y-2">
              <SwitchRow label="Enviar las declaraciones" hint="Se envían las que lleguen desde que lo enciendes, cada 10 minutos y sin el nombre del participante." checked={f.forward} onChange={(v) => setF({ ...f, forward: v })} />
              <SwitchRow label="Conexión activa" hint="Apágala para detener el envío sin perder los datos de la conexión." checked={f.enabled} onChange={(v) => setF({ ...f, enabled: v })} />
            </fieldset>
            {d.history.length > 0 && (
              <div><h3 className="mb-1 font-semibold">Últimos envíos</h3>
                <ul className="divide-y divide-line rounded-xl border border-line">
                  {d.history.map((h, i) => { const [l, t] = RESULT[h.status ?? ""] ?? [h.status ?? "—", "na" as ChipTone]; return (
                    <li key={i} className="flex flex-wrap items-center gap-2 px-3 py-2"><span>{fmtWhen(h.at)}</span><Chip tone={t}>{l}</Chip><span className="text-muted">{h.sent ?? 0} enviadas{h.rejected ? `, ${h.rejected} rechazadas` : ""} · {h.actor ?? "automático"}</span>{h.error && <span className="w-full text-xs text-bad">{h.error}</span>}</li>
                  ); })}
                </ul>
              </div>
            )}
          </>
        )}
      </div>
    </Modal>
  );
}
