"use client";

// Auditorías (M-AUI): SCR-AUI-01 calendario anual por mes con estado, SCR-AUI-02 preparación con el último autodiagnóstico SUNAFIL,
// y por auditoría: cargar el checklist desde la plantilla de la Ley 29783 (RN-AUI-07) y dar acceso temporal al auditor externo (RN-AUI-02),
// acotado a los módulos que se eligen (RN-AUI-08). La plantilla ISO 45001 la escribe la empresa (cláusula y requisito): EscudoSST no
// trae el texto de la norma; al crear una auditoría ISO 45001 se precarga desde ella.

import { useCallback, useContext, useEffect, useState } from "react";
import { AppContext } from "@/components/AppContext";
import { api, type ApiError } from "@/lib/api";
import { Button } from "@/components/ui/Button";
import { AuditorRequests } from "./AuditorRequests";
import { Card } from "./Summary";
import Link from "next/link";
import { ReportButton } from "./CtrExtras";

type Audit = { id: string; code: string; audit_type: string; standard: string; starts_on: string | null; ends_on: string | null; status: string; lead_auditor_name: string | null; site: string | null; ncs: number };
type Requirement = {
  code: string | null; name: string; module: string; table: string | null; pct: number | null; result: string | null; severity_label: string | null; detail: string | null;
  readable: boolean; link: string | null; records_total: number | null; records: { id: string; label: string; link: string }[];
};
type Data = { year: number; audits: Audit[]; preparation: { id: string; title: string; diagnostic_on: string | null; score_pct: number | null; critical_gaps: unknown; requirements?: Requirement[] } | null };
const RESULT: Record<string, [string, string]> = { complies: ["Cumple", "text-ok"], partial: ["Parcial", "text-amber-ink"], fails: ["No cumple", "text-bad"], na: ["No medible", "text-muted"] };
const MONTHS = ["Enero", "Febrero", "Marzo", "Abril", "Mayo", "Junio", "Julio", "Agosto", "Setiembre", "Octubre", "Noviembre", "Diciembre"];
const TYPE: Record<string, string> = { internal: "Interna", external: "Externa", legal_mandatory: "Legal obligatoria", certification: "Certificación", client: "De cliente", supplier: "A proveedor" };
const STATUS: Record<string, string> = { planned: "Planificada", in_progress: "En curso", report_pending: "Informe pendiente", closed: "Cerrada", cancelled: "Cancelada" };
// Módulos con datos de salud (el auditor nunca los ve) y módulos base que todo acceso conserva (cuenta, avisos, estructura).
const NOT_OFFERED = ["EMO", "VMD", "DES", "PSI", "VUL", "USR", "NOT", "TEN"];
const fmt = (d: string | null) => (d ? d.slice(0, 10).split("-").reverse().join("/") : "—");
const gapsText = (g: unknown): string[] => (Array.isArray(g) ? g.map((x) => (typeof x === "string" ? x : String((x as Record<string, unknown>)?.title ?? (x as Record<string, unknown>)?.question ?? JSON.stringify(x)))) : []);

type TemplateItem = { clause: string; requirement: string };

/** RN-AUI-07: plantilla del checklist ISO 45001 de la empresa (o la de la plataforma, si la empresa no tiene una propia). */
function IsoTemplate({ readOnly }: { readOnly: boolean }) {
  const [t, setT] = useState<{ items: TemplateItem[]; own: boolean; can_edit: boolean } | null>(null);
  const [rows, setRows] = useState<TemplateItem[]>([]);
  const [open, setOpen] = useState(false);
  const [msg, setMsg] = useState<{ ok: boolean; text: string } | null>(null);
  useEffect(() => {
    api<{ data: { items: TemplateItem[]; own: boolean; can_edit: boolean } }>("/aui/checklist-template", { withCompany: true })
      .then((r) => { setT(r.data); setRows(r.data.items); }).catch(() => setT(null));
  }, []);
  if (!t) return null;
  const edit = t.can_edit && !readOnly;
  const save = async () => {
    setMsg(null);
    try {
      const r = await api<{ data: { items: TemplateItem[]; own: boolean; can_edit: boolean } }>("/aui/checklist-template", { method: "PUT", withCompany: true, body: { items: rows } });
      setT(r.data);
      setRows(r.data.items);
      setMsg({ ok: true, text: `Plantilla guardada con ${r.data.items.length} ítem(s).` });
    } catch (e) {
      const err = e as ApiError;
      setMsg({ ok: false, text: err.errors ? Object.values(err.errors).flat()[0] : (err.detail ?? err.title) });
    }
  };
  return (
    <Card title="Plantilla del checklist ISO 45001">
      <p className="text-sm text-muted">
        {t.items.length === 0 ? "Aún no hay plantilla: las auditorías ISO 45001 se crean sin ítems." : `${t.items.length} ítem(s)${t.own ? " escritos por tu empresa" : " de la plantilla de la plataforma"}.`}{" "}
        Escribe cada ítem con su cláusula y el requisito a auditar. Al crear una auditoría ISO 45001 se precarga con esta plantilla.
      </p>
      <button type="button" className="mt-2 text-sm font-semibold text-brand underline" onClick={() => setOpen(!open)}>{open ? "Ocultar plantilla" : "Ver plantilla"}</button>
      {open && (
        <div className="mt-3 space-y-2">
          {rows.map((r, i) => (
            <div key={i} className="flex flex-wrap items-start gap-2">
              <input className="input w-24" aria-label="Cláusula" placeholder="Cláusula" value={r.clause} disabled={!edit}
                onChange={(e) => setRows(rows.map((x, j) => (j === i ? { ...x, clause: e.target.value } : x)))} />
              <textarea className="input min-h-10 flex-1" aria-label="Requisito" placeholder="Requisito a auditar" value={r.requirement} disabled={!edit}
                onChange={(e) => setRows(rows.map((x, j) => (j === i ? { ...x, requirement: e.target.value } : x)))} />
              {edit && <button type="button" className="text-xs font-semibold text-muted underline hover:text-bad" onClick={() => setRows(rows.filter((_, j) => j !== i))}>Quitar</button>}
            </div>
          ))}
          {edit && (
            <div className="flex gap-2">
              <Button size="sm" onClick={() => setRows([...rows, { clause: "", requirement: "" }])}>Agregar ítem</Button>
              <Button size="sm" variant="primary" onClick={() => void save()}>Guardar plantilla</Button>
            </div>
          )}
          {msg && <p role={msg.ok ? "status" : "alert"} className={`text-sm ${msg.ok ? "text-ok" : "text-bad"}`}>{msg.text}</p>}
        </div>
      )}
    </Card>
  );
}

export function AuiTools({ readOnly, onSaved }: { readOnly: boolean; onSaved: () => void }) {
  const [year, setYear] = useState(new Date().getFullYear());
  const [d, setD] = useState<Data | null>(null);
  const [sel, setSel] = useState("");
  const [inv, setInv] = useState({ email: "", name: "" });
  const [mods, setMods] = useState<string[]>([]);
  const app = useContext(AppContext);
  const offered = (app?.modules ?? []).filter((m) => (m.mode === "enabled" || m.mode === "read_only") && !NOT_OFFERED.includes(m.code));
  const [msg, setMsg] = useState<{ ok: boolean; text: string } | null>(null);
  const load = useCallback(() => api<{ data: Data }>(`/aui/calendar?year=${year}`, { withCompany: true }).then((r) => setD(r.data)).catch(() => setD(null)), [year]);
  useEffect(() => { void load(); }, [load]);
  const fail = (e: unknown) => { const err = e as ApiError; setMsg({ ok: false, text: err.errors ? Object.values(err.errors).flat()[0] : (err.detail ?? err.title) }); };

  const loadChecklist = async () => {
    setMsg(null);
    try {
      const r = await api<{ data: { added: number } }>(`/aui/audits/${sel}/checklist`, { method: "POST", withCompany: true });
      setMsg({ ok: true, text: `Se cargaron ${r.data.added} ítem(s) del checklist.` });
      onSaved();
    } catch (e) { fail(e); }
  };
  const access = async () => {
    setMsg(null);
    try {
      const r = await api<{ data: { expires_on: string } }>(`/aui/audits/${sel}/auditor-access`, { method: "POST", withCompany: true, body: { email: inv.email, full_name: inv.name, modules: mods } });
      setMsg({ ok: true, text: `Se envió la invitación al auditor externo. Su acceso vence el ${fmt(r.data.expires_on)}.` });
      setInv({ email: "", name: "" });
      setMods([]);
      void load();
    } catch (e) { fail(e); }
  };

  return (
    <div className="space-y-4">
      {app?.company.role.code !== "external_auditor" && <AuditorRequests readOnly={readOnly} />}
      <div className="grid gap-4 xl:grid-cols-[minmax(0,2fr)_minmax(0,1fr)]">
        <Card title="Programa de auditorías">
          <div className="mb-3 flex flex-wrap items-center gap-2">
            <input type="number" className="input w-28" aria-label="Año" value={year} onChange={(e) => setYear(Number(e.target.value))} />
            <ReportButton path={`/aui/findings.xlsx?year=${year}`} file={`hallazgos-por-clausula-${year}.xlsx`} label="Hallazgos por cláusula en Excel" />
          </div>
          {d && (
            <div className="grid gap-2 sm:grid-cols-2 lg:grid-cols-3">
              {MONTHS.map((m, i) => {
                const list = d.audits.filter((a) => a.starts_on && Number(a.starts_on.slice(5, 7)) === i + 1);
                return (
                  <div key={m} className="rounded-lg border border-line p-2 text-xs">
                    <p className="mb-1 font-semibold">{m}</p>
                    {list.length === 0 ? <p className="text-muted">—</p> : list.map((a) => (
                      <p key={a.id}><b>{a.code}</b> · {TYPE[a.audit_type] ?? a.audit_type} · {STATUS[a.status] ?? a.status}{a.ncs ? ` · ${a.ncs} NC` : ""}</p>
                    ))}
                  </div>
                );
              })}
            </div>
          )}
        </Card>
        <Card title="Preparación">
          {!d?.preparation ? <p className="text-sm text-muted">Aún no hay un autodiagnóstico SUNAFIL completado. Hazlo en Modo Inspección SUNAFIL para preparar la auditoría.</p> : (
            <div className="space-y-2 text-sm">
              <p>Último autodiagnóstico: <b>{d.preparation.title}</b> del {fmt(d.preparation.diagnostic_on)}{d.preparation.score_pct != null ? ` · ${d.preparation.score_pct}%` : ""}</p>
              {gapsText(d.preparation.critical_gaps).length > 0 && (
                <><p className="font-semibold">Brechas críticas a revisar:</p><ul className="list-disc pl-5">{gapsText(d.preparation.critical_gaps).map((g, i) => <li key={i}>{g}</li>)}</ul></>
              )}
            </div>
          )}
        </Card>
      </div>
      {(d?.preparation?.requirements?.length ?? 0) > 0 && (
        <Card title="Evidencias por requisito del autodiagnóstico">
          <ul className="grid gap-2 md:grid-cols-2">
            {d!.preparation!.requirements!.map((r) => {
              const [label, tone] = RESULT[r.result ?? "na"] ?? [r.result ?? "—", "text-muted"];
              return (
                <li key={r.code ?? r.name} className="space-y-1 rounded-lg border border-line p-3 text-sm">
                  <p className="flex flex-wrap items-center justify-between gap-2"><b>{r.name}</b><span className={`text-xs font-semibold ${tone}`}>{label}{r.pct != null ? ` · ${r.pct}%` : ""}</span></p>
                  {r.detail && <p className="text-xs text-muted">{r.detail}</p>}
                  {r.readable && r.link ? (
                    <>
                      {r.records.length > 0 && <ul className="list-disc pl-5 text-xs">{r.records.map((x) => <li key={x.id}><Link href={x.link} className="text-brand hover:underline">{x.label}</Link></li>)}</ul>}
                      <Link href={r.link} className="text-xs font-semibold text-brand hover:underline">Ver los {r.records_total ?? 0} registro(s) en el módulo</Link>
                    </>
                  ) : <p className="text-xs text-muted">{["EMO", "VMD", "DES", "PSI"].includes(r.module) ? "Datos de salud: solo el porcentaje agregado." : "Tu rol no ve los registros de este módulo."}</p>}
                </li>
              );
            })}
          </ul>
        </Card>
      )}
      {!readOnly && d && d.audits.length > 0 && (
        <Card title="Preparar una auditoría">
          <select className="input max-w-xl" aria-label="Auditoría" value={sel} onChange={(e) => setSel(e.target.value)}>
            <option value="">Elige la auditoría…</option>
            {d.audits.filter((a) => !["closed", "cancelled"].includes(a.status)).map((a) => <option key={a.id} value={a.id}>{a.code} · {TYPE[a.audit_type] ?? a.audit_type} · {fmt(a.starts_on)} al {fmt(a.ends_on)}</option>)}
          </select>
          {sel && (
            <div className="mt-3 grid gap-4 md:grid-cols-2">
              <div className="space-y-2 text-sm">
                <p className="font-semibold">Checklist</p>
                {d.audits.find((a) => a.id === sel)?.standard === "iso_45001" ? (
                  <>
                    <p className="text-muted">Carga los ítems de la plantilla ISO 45001 de la empresa. No duplica los ya cargados.</p>
                    <Button onClick={loadChecklist}>Cargar checklist de la plantilla ISO 45001</Button>
                  </>
                ) : (
                  <>
                    <p className="text-muted">Carga los ítems de la plantilla de la Ley 29783 (las preguntas base de EscudoSST). No duplica los ya cargados.</p>
                    <Button onClick={loadChecklist}>Cargar checklist de la Ley 29783</Button>
                  </>
                )}
                <p className="text-muted">En cada ítem del checklist puedes vincular registros del sistema como evidencia.</p>
                <ReportButton path={`/aui/audits/${sel}/checklist.xlsx`} file="checklist-auditoria.xlsx" label="Checklist con evidencias en Excel" />
              </div>
              <div className="space-y-2 text-sm">
                <p className="font-semibold">Acceso del auditor externo</p>
                <input className="input" placeholder="Nombre completo" value={inv.name} onChange={(e) => setInv({ ...inv, name: e.target.value })} />
                <input className="input" type="email" placeholder="Correo" value={inv.email} onChange={(e) => setInv({ ...inv, email: e.target.value })} />
                <fieldset className="space-y-1">
                  <legend className="text-xs font-semibold">Módulos que podrá ver</legend>
                  <div className="grid max-h-40 grid-cols-2 gap-1 overflow-y-auto rounded-lg border border-line p-2 text-xs">
                    {offered.map((m) => (
                      <label key={m.code} className="flex items-center gap-1">
                        <input type="checkbox" checked={mods.includes(m.code)} onChange={(e) => setMods(e.target.checked ? [...mods, m.code] : mods.filter((x) => x !== m.code))} />
                        {m.name}
                      </label>
                    ))}
                  </div>
                  <p className="text-xs text-muted">Si no eliges ninguno, verá todos los módulos que su rol permite leer.</p>
                </fieldset>
                <Button disabled={!inv.email || !inv.name} onClick={access}>Dar acceso temporal</Button>
                <p className="text-xs text-muted">El acceso vence al terminar la auditoría (más los días de gracia configurados).</p>
              </div>
            </div>
          )}
        </Card>
      )}
      {msg && <p role={msg.ok ? "status" : "alert"} className={`text-sm ${msg.ok ? "text-ok" : "text-bad"}`}>{msg.text}</p>}
      <IsoTemplate readOnly={readOnly} />
    </div>
  );
}
