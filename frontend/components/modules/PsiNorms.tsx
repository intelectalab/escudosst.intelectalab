"use client";

// Normas de 2026 en Psicosocial y ergonomía: descanso sentado por puesto (Ley 32721, ESC-PSI-06) y autoevaluación del puesto de
// teletrabajo con el formulario oficial que sube la empresa (R.M. 051-2026-TR, ESC-PSI-05).

import { useCallback, useEffect, useState } from "react";
import Link from "next/link";
import { api, type ApiError } from "@/lib/api";
import { downloadFile, recordsHref, uploadFile, type RecordField } from "@/lib/records";
import { limaDay } from "@/lib/limaDay";
import { Button } from "@/components/ui/Button";
import { FormField } from "@/components/ui/Form";
import { RefSelect } from "@/components/records/ModuleRecords";
import { Chip, type Tone } from "./Summary";

type Msg = { ok: boolean; text: string } | null;
const errText = (e: unknown) => { const x = e as ApiError; return x.errors ? Object.values(x.errors).flat()[0] : (x.detail ?? x.title ?? "No se pudo guardar."); };
const fmt = (d: string | null | undefined) => (d ? d.slice(0, 10).split("-").reverse().join("/") : "—");
const when = (iso: string) => new Intl.DateTimeFormat("es-PE", { dateStyle: "short", timeStyle: "short", timeZone: "America/Lima" }).format(new Date(iso));
const ref = (name: string, label: string, table: string): RecordField => ({ name, label, type: "ref", ref: table });
const Note = ({ m }: { m: Msg }) => (m ? <p role={m.ok ? "status" : "alert"} className={`text-sm ${m.ok ? "text-ok" : "text-bad"}`}>{m.text}</p> : null);

/** Abre el panel cuando un aviso o una tarea del inicio enlaza a él (#descanso-sentado, #teletrabajo). */
function useHash(id: string, ready: boolean) {
  useEffect(() => {
    if (ready && window.location.hash === `#${id}`) document.getElementById(id)?.scrollIntoView({ block: "start" });
  }, [id, ready]);
}

type Scheme = { standing_hours: number; mode: "individual" | "rotating" | "exempt" | null; seats?: number; workers?: number | null; rotation_rule?: string; exempt_reason?: string; exempt_detail?: string; equivalent_measures?: string };
type Pos = { id: string; name: string; area: string | null; site: string | null; site_id: string | null; workers: number; assessment_id: string | null; assessed_on: string | null; scheme: Scheme | null;
  inspection_id: string | null; inspection_code: string | null; inspection_status: string | null; inspected_on: string | null; scheduled_on: string | null; open_findings: number;
  state: "undeclared" | "not_applicable" | "exempt" | "unverified" | "compliant" | "non_compliant" };
type Rest = { hours: number; deadline: string | null; positions: Pos[]; can_declare: boolean; can_inspect: boolean };

const STATE: Record<Pos["state"], [string, Tone]> = {
  undeclared: ["Sin declarar", "warn"], not_applicable: ["No le aplica", "na"], exempt: ["Exceptuado", "na"], unverified: ["Falta verificar", "warn"], compliant: ["Cumple", "ok"], non_compliant: ["En incumplimiento", "bad"],
};
const EMPTY = { position_id: "", assessed_on: "", standing_hours: "", mode: "", seats: "", rotation_rule: "", exempt_reason: "", exempt_detail: "", equivalent_measures: "" };

const schemeText = (s: Scheme | null) => !s ? "—"
  : s.mode === null ? `${s.standing_hours} h seguidas de pie`
  : s.mode === "exempt" ? `Exceptuado: ${s.exempt_detail}`
  : `${s.mode === "individual" ? "Asiento individual" : "Asientos rotativos"}: ${s.seats} para ${s.workers} trabajador(es)${s.rotation_rule ? `. ${s.rotation_rule}` : ""}`;

export function StandingRestPanel({ readOnly, onSaved }: { readOnly: boolean; onSaved: () => void }) {
  const [d, setD] = useState<Rest | null>(null);
  const [f, setF] = useState({ ...EMPTY, assessed_on: limaDay() });
  const [msg, setMsg] = useState<Msg>(null);
  const [busy, setBusy] = useState(false);
  const [visit, setVisit] = useState<{ position: Pos; on: string; site: string } | null>(null);
  const load = useCallback(() => api<{ data: Rest }>("/psi/standing-rest", { withCompany: true }).then((r) => setD(r.data)).catch(() => setD(null)), []);
  useEffect(() => { void load(); }, [load]);
  useHash("descanso-sentado", !!d);
  if (!d) return null;
  const set = (p: Partial<typeof f>) => setF((x) => ({ ...x, ...p }));
  const long = f.standing_hours !== "" && Number(f.standing_hours) >= d.hours;
  const act = async (fn: () => Promise<string>) => {
    setBusy(true);
    setMsg(null);
    try { setMsg({ ok: true, text: await fn() }); await load(); onSaved(); } catch (e) { setMsg({ ok: false, text: errText(e) }); } finally { setBusy(false); }
  };
  const declare = () => act(async () => {
    const body = Object.fromEntries(Object.entries({ ...f, mode: long ? f.mode : "" }).filter(([, v]) => v !== ""));
    await api("/psi/standing-rest", { method: "POST", withCompany: true, body });
    setF({ ...EMPTY, assessed_on: limaDay() });
    return "Esquema guardado.";
  });
  const inspect = () => act(async () => {
    const r = await api<{ data: { code: string | null } }>(`/psi/standing-rest/${visit!.position.id}/inspection`, { method: "POST", withCompany: true, body: { scheduled_on: visit!.on, site_id: visit!.site || null } });
    setVisit(null);
    return `Verificación ${r.data.code ?? ""} programada. Se responde en Inspecciones.`;
  });
  return (
    <div className="space-y-4">
      <p className="text-sm text-muted">
        Quien trabaja {d.hours} horas o más seguidas de pie debe poder sentarse o alternar la postura. Declara el esquema de cada puesto y verifícalo con una inspección.
        {d.deadline && <> El plazo de adecuación vence el <b className="text-ink">{fmt(d.deadline)}</b>.</>}
      </p>
      <Note m={msg} />
      {d.can_declare && !readOnly && (
        <div className="grid gap-3 rounded-lg border border-line p-3 sm:grid-cols-2">
          <FormField label="Puesto">
            <select className="input" value={f.position_id} onChange={(e) => set({ position_id: e.target.value })}>
              <option value="">Elige…</option>{d.positions.map((p) => <option key={p.id} value={p.id}>{p.name}{p.area ? ` · ${p.area}` : ""}</option>)}
            </select>
          </FormField>
          <FormField label="Fecha"><input type="date" className="input" max={limaDay()} value={f.assessed_on} onChange={(e) => set({ assessed_on: e.target.value })} /></FormField>
          <FormField label="Horas seguidas de pie"><input type="number" min={0} max={24} step={0.5} className="input" value={f.standing_hours} onChange={(e) => set({ standing_hours: e.target.value })} /></FormField>
          {long && (
            <FormField label="Cómo descansa sentado">
              <select className="input" value={f.mode} onChange={(e) => set({ mode: e.target.value })}>
                <option value="">Elige…</option><option value="individual">Un asiento por persona</option><option value="rotating">Asientos que se turnan</option><option value="exempt">Está exceptuado</option>
              </select>
            </FormField>
          )}
          {long && (f.mode === "individual" || f.mode === "rotating") && (
            <FormField label="Asientos con respaldo"><input type="number" min={1} className="input" value={f.seats} onChange={(e) => set({ seats: e.target.value })} /></FormField>
          )}
          {long && f.mode === "rotating" && (
            <div className="sm:col-span-2"><FormField label="Regla de rotación" hint="Cada cuánto y en qué orden se usa el asiento."><textarea className="input min-h-[64px]" value={f.rotation_rule} onChange={(e) => set({ rotation_rule: e.target.value })} /></FormField></div>
          )}
          {long && f.mode === "exempt" && (
            <>
              <FormField label="Motivo">
                <select className="input" value={f.exempt_reason} onChange={(e) => set({ exempt_reason: e.target.value })}>
                  <option value="">Elige…</option><option value="inherent">El trabajo solo se puede hacer de pie</option><option value="safety">Sentarse crea un riesgo de seguridad</option>
                </select>
              </FormField>
              <div className="sm:col-span-2"><FormField label="Explica la excepción"><textarea className="input min-h-[64px]" value={f.exempt_detail} onChange={(e) => set({ exempt_detail: e.target.value })} /></FormField></div>
              <div className="sm:col-span-2"><FormField label="Qué se hace en su lugar" hint="Pausas activas, rotación de tareas o descansos equivalentes."><textarea className="input min-h-[64px]" value={f.equivalent_measures} onChange={(e) => set({ equivalent_measures: e.target.value })} /></FormField></div>
            </>
          )}
          <div className="sm:col-span-2"><Button variant="primary" loading={busy} disabled={busy || !f.position_id || f.standing_hours === "" || (long && !f.mode)} onClick={declare}>Guardar esquema</Button></div>
        </div>
      )}
      {d.positions.length === 0 ? <p className="text-sm text-muted">Aún no hay puestos registrados.</p> : (
        <ul className="divide-y divide-line">
          {d.positions.map((p) => (
            <li key={p.id} className="flex flex-wrap items-start justify-between gap-3 py-3 text-sm">
              <div className="min-w-0 flex-1">
                <p className="font-semibold">{p.name} <span className="font-normal text-muted">{[p.area, `${p.workers} trabajador(es)`].filter(Boolean).join(" · ")}</span></p>
                {p.scheme && <p className="text-muted">{schemeText(p.scheme)}</p>}
                {p.scheme?.mode === "exempt" && <p className="text-muted">En su lugar: {p.scheme.equivalent_measures}</p>}
                {p.inspection_id && (
                  <p><Link className="font-semibold text-brand hover:underline" href={recordsHref("INS", "inspections", { open: p.inspection_id })}>Verificación {p.inspection_code}</Link>{" "}
                    <span className="text-muted">{p.inspected_on ? `del ${fmt(p.inspected_on)}` : `programada para el ${fmt(p.scheduled_on)}`}{p.open_findings > 0 ? ` · ${p.open_findings} hallazgo(s) sin cerrar` : ""}</span></p>
                )}
                {visit?.position.id === p.id && (
                  <div className="mt-2 flex flex-wrap items-end gap-2">
                    <FormField label="Fecha de la verificación"><input type="date" className="input" min={limaDay()} value={visit.on} onChange={(e) => setVisit({ ...visit, on: e.target.value })} /></FormField>
                    {!p.site_id && (
                      <div className="min-w-[14rem]"><FormField label="Sede"><RefSelect code="INS" table="inspections" f={ref("site_id", "Sede", "sites")} value={visit.site} disabled={false} invalid={false} onChange={(v) => setVisit({ ...visit, site: String(v ?? "") })} /></FormField></div>
                    )}
                    <Button variant="primary" loading={busy} disabled={busy || !visit.on || (!p.site_id && !visit.site)} onClick={inspect}>Programar</Button>
                    <Button variant="ghost" onClick={() => setVisit(null)}>Cancelar</Button>
                  </div>
                )}
              </div>
              <div className="flex items-center gap-2">
                <Chip tone={STATE[p.state][1]}>{STATE[p.state][0]}</Chip>
                {d.can_inspect && !readOnly && (p.scheme?.mode === "individual" || p.scheme?.mode === "rotating") && (!p.inspection_id || p.inspected_on) && visit?.position.id !== p.id && (
                  <Button size="sm" onClick={() => setVisit({ position: p, on: limaDay(), site: "" })}>Verificar</Button>
                )}
              </div>
            </li>
          ))}
        </ul>
      )}
    </div>
  );
}

type Tele = { id: string; worker: string; position: string | null; risk_level: string | null; findings: string | null; file_id: string | null; status: string; action_code: string | null; action_status: string | null;
  state: "assigned" | "instructed" | "submitted" | "closed"; steps: { form_file_id?: string; form_name?: string; instructed_at?: string; submitted_at?: string; visit?: { mode: string; scheduled_at: string } } };
type TeleData = { form: string; notice_hours: number; items: Tele[]; can_assign: boolean; can_edit: boolean };
const TSTATE: Record<Tele["state"], [string, Tone]> = { assigned: ["Falta que lea la instrucción", "warn"], instructed: ["Llenando el formulario", "warn"], submitted: ["Por revisar", "warn"], closed: ["Cerrada", "ok"] };
const RISK: Record<string, string> = { low: "Bajo", medium: "Medio", high: "Alto", very_high: "Muy alto" };

export function TeleworkPanel({ readOnly, onSaved }: { readOnly: boolean; onSaved: () => void }) {
  const [d, setD] = useState<TeleData | null>(null);
  const [workers, setWorkers] = useState<{ id: string; name: string }[]>([]);
  const [pick, setPick] = useState(0);
  const [instruction, setInstruction] = useState("");
  const [file, setFile] = useState<{ id: string; original_name: string } | null>(null);
  const [msg, setMsg] = useState<Msg>(null);
  const [busy, setBusy] = useState(false);
  const [open, setOpen] = useState<{ id: string; kind: "visit" | "close" } | null>(null);
  const [v, setV] = useState({ mode: "digital", at: "" });
  const blank = { risk_level: "", findings: "", recommendations: "", responsible_user_id: "", due_on: "" };
  const [c, setC] = useState(blank);
  const load = useCallback(() => api<{ data: TeleData }>("/psi/telework", { withCompany: true }).then((r) => setD(r.data)).catch(() => setD(null)), []);
  useEffect(() => { void load(); }, [load]);
  useHash("teletrabajo", !!d);
  if (!d) return null;
  const edit = d.can_edit && !readOnly;
  const high = c.risk_level === "high" || c.risk_level === "very_high";
  const act = async (fn: () => Promise<string>) => {
    setBusy(true);
    setMsg(null);
    try { setMsg({ ok: true, text: await fn() }); await load(); onSaved(); } catch (e) { setMsg({ ok: false, text: errText(e) }); } finally { setBusy(false); }
  };
  const addWorker = async (id: string) => {
    if (!id || workers.some((w) => w.id === id)) return;
    const name = await api<{ data: { full_name?: string } }>(`/records/TRB/workers/${id}`, { withCompany: true }).then((r) => r.data.full_name ?? "Trabajador").catch(() => "Trabajador");
    setWorkers((x) => [...x, { id, name }]);
    setPick((k) => k + 1);
  };
  const assign = () => act(async () => {
    const r = await api<{ data: { created: number; skipped: string[] } }>("/psi/telework", { method: "POST", withCompany: true, body: { worker_ids: workers.map((w) => w.id), instruction, form_file_id: file?.id } });
    setWorkers([]);
    return `Se asignó a ${r.data.created} trabajador(es).${r.data.skipped.length ? ` Ya tenían una pendiente: ${r.data.skipped.join(", ")}.` : ""}`;
  });
  const sendVisit = () => act(async () => {
    await api(`/psi/telework/${open!.id}/visit`, { method: "POST", withCompany: true, body: { mode: v.mode, scheduled_at: v.at } });
    setOpen(null);
    return "Evaluación del espacio programada. El trabajador ya recibió el aviso.";
  });
  const close = () => act(async () => {
    const r = await api<{ data: { corrective_action_id: string | null } }>(`/psi/telework/${open!.id}/close`, { method: "POST", withCompany: true, body: Object.fromEntries(Object.entries(c).filter(([, x]) => x !== "")) });
    setOpen(null);
    setC(blank);
    return r.data.corrective_action_id ? "Autoevaluación cerrada. Se creó la acción de mejora." : "Autoevaluación cerrada.";
  });
  return (
    <div className="space-y-4">
      <p className="text-sm text-muted">El trabajador recibe la instrucción y el formulario oficial ({d.form}), lo llena y lo devuelve desde su app. Sube el formulario tal como lo publica el Ministerio de Trabajo.</p>
      <Note m={msg} />
      {d.can_assign && !readOnly && (
        <div className="grid gap-3 rounded-lg border border-line p-3 sm:grid-cols-2">
          <div className="space-y-2">
            <FormField label="Trabajadores">
              <RefSelect key={pick} code="PSI" table="ergonomic_assessments" f={ref("worker_id", "Trabajador", "workers")} value="" disabled={false} invalid={false} onChange={(x) => void addWorker(String(x ?? ""))} />
            </FormField>
            {workers.length > 0 && (
              <ul className="flex flex-wrap gap-2">
                {workers.map((w) => (
                  <li key={w.id} className="flex items-center gap-1 rounded-full border border-line px-3 py-1 text-sm">{w.name}
                    <button type="button" aria-label={`Quitar a ${w.name}`} className="font-semibold text-muted hover:text-bad" onClick={() => setWorkers((x) => x.filter((y) => y.id !== w.id))}>×</button></li>
                ))}
              </ul>
            )}
          </div>
          <FormField label="Formulario oficial" hint={file ? file.original_name : "PDF o Word."}>
            <input type="file" accept=".pdf,.doc,.docx" className="input" onChange={async (e) => {
              const x = e.target.files?.[0];
              if (!x) return;
              setMsg(null);
              try { setFile(await uploadFile(x, "PSI")); } catch (err) { setMsg({ ok: false, text: errText(err) }); }
            }} />
          </FormField>
          <div className="sm:col-span-2"><FormField label="Instrucción para llenarlo"><textarea className="input min-h-[80px]" value={instruction} onChange={(e) => setInstruction(e.target.value)} /></FormField></div>
          <div className="sm:col-span-2"><Button variant="primary" loading={busy} disabled={busy || workers.length === 0 || !file || instruction.trim().length < 20} onClick={assign}>Asignar autoevaluación</Button></div>
        </div>
      )}
      {d.items.length === 0 ? <p className="text-sm text-muted">Aún no hay autoevaluaciones asignadas.</p> : (
        <ul className="divide-y divide-line">
          {d.items.map((t) => (
            <li key={t.id} className="space-y-2 py-3 text-sm">
              <div className="flex flex-wrap items-start justify-between gap-3">
                <div className="min-w-0 flex-1">
                  <p className="font-semibold">{t.worker} {t.position && <span className="font-normal text-muted">{t.position}</span>}</p>
                  <p className="text-muted">
                    {t.steps.instructed_at ? `Recibió la instrucción el ${when(t.steps.instructed_at)}` : "Aún no confirma la instrucción"}{t.steps.submitted_at ? ` · envió el formulario el ${when(t.steps.submitted_at)}` : ""}
                  </p>
                  {t.steps.visit && <p className="text-muted">Evaluación del espacio {t.steps.visit.mode === "physical" ? "presencial" : "digital"}: {when(t.steps.visit.scheduled_at)}</p>}
                  {t.risk_level && <p>Riesgo {RISK[t.risk_level]?.toLowerCase()}{t.action_code ? ` · acción ${t.action_code}` : ""}</p>}
                </div>
                <div className="flex flex-wrap items-center gap-2">
                  <Chip tone={TSTATE[t.state][1]}>{TSTATE[t.state][0]}</Chip>
                  {t.file_id && <Button size="sm" onClick={() => downloadFile(`/files/${t.file_id}`, `autoevaluacion-${t.worker}.pdf`).catch((e) => setMsg({ ok: false, text: errText(e) }))}>Ver formulario</Button>}
                  {edit && t.state !== "closed" && <Button size="sm" onClick={() => setOpen({ id: t.id, kind: "visit" })}>Evaluar el espacio</Button>}
                  {edit && t.state === "submitted" && <Button size="sm" variant="primary" onClick={() => { setC(blank); setOpen({ id: t.id, kind: "close" }); }}>Registrar resultado</Button>}
                </div>
              </div>
              {open?.id === t.id && open.kind === "visit" && (
                <div className="flex flex-wrap items-end gap-2 rounded-lg border border-line p-3">
                  <FormField label="Cómo se evalúa"><select className="input" value={v.mode} onChange={(e) => setV({ ...v, mode: e.target.value })}><option value="digital">Por medio digital</option><option value="physical">Con una visita</option></select></FormField>
                  <FormField label="Fecha y hora" hint={`Con ${d.notice_hours} horas de aviso como mínimo.`}><input type="datetime-local" className="input" value={v.at} onChange={(e) => setV({ ...v, at: e.target.value })} /></FormField>
                  <Button variant="primary" loading={busy} disabled={busy || !v.at} onClick={sendVisit}>Programar y avisar</Button>
                  <Button variant="ghost" onClick={() => setOpen(null)}>Cancelar</Button>
                </div>
              )}
              {open?.id === t.id && open.kind === "close" && (
                <div className="grid gap-3 rounded-lg border border-line p-3 sm:grid-cols-2">
                  <FormField label="Nivel de riesgo"><select className="input" value={c.risk_level} onChange={(e) => setC({ ...c, risk_level: e.target.value })}><option value="">Elige…</option>{Object.entries(RISK).map(([k, l]) => <option key={k} value={k}>{l}</option>)}</select></FormField>
                  <div className="sm:col-span-2"><FormField label="Qué se encontró"><textarea className="input min-h-[64px]" value={c.findings} onChange={(e) => setC({ ...c, findings: e.target.value })} /></FormField></div>
                  <div className="sm:col-span-2"><FormField label="Qué se recomienda"><textarea className="input min-h-[64px]" value={c.recommendations} onChange={(e) => setC({ ...c, recommendations: e.target.value })} /></FormField></div>
                  {high && (
                    <>
                      <FormField label="Responsable de la mejora"><RefSelect code="ACR" table="corrective_actions" f={ref("responsible_user_id", "Responsable", "users")} value={c.responsible_user_id} disabled={false} invalid={false} onChange={(x) => setC((y) => ({ ...y, responsible_user_id: String(x ?? "") }))} /></FormField>
                      <FormField label="Fecha límite"><input type="date" className="input" min={limaDay()} value={c.due_on} onChange={(e) => setC({ ...c, due_on: e.target.value })} /></FormField>
                    </>
                  )}
                  <div className="flex gap-2 sm:col-span-2">
                    <Button variant="primary" loading={busy} disabled={busy || !c.risk_level || !c.findings.trim() || (high && (!c.responsible_user_id || !c.due_on))} onClick={close}>Cerrar autoevaluación</Button>
                    <Button variant="ghost" onClick={() => setOpen(null)}>Cancelar</Button>
                  </div>
                </div>
              )}
            </li>
          ))}
        </ul>
      )}
    </div>
  );
}
