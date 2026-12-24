"use client";

// Paneles de campo encima de la lista de registros:
//  - EPP: matriz puesto × EPP con el cumplimiento de cada trabajador (RN-EPP-04) y solicitudes de reposición desde la app.
//  - INS: tablero del año por área con % de inspecciones ejecutadas, puntaje promedio y críticas.

import { useCallback, useEffect, useState } from "react";
import { api, type ApiError } from "@/lib/api";
import { Button } from "@/components/ui/Button";
import { Card, Kpi } from "./Summary";
import { ReportButton } from "./CtrExtras";
import { RefSelect } from "./RefSelect";

type W = { worker_id: string; name: string; position_id: string; compliant: boolean; pct: number; items: { ppe_item_id: string; item: string; state: "ok" | "expired" | "missing" }[] };
type Matrix = { positions: { position_id: string; position: string; items: { ppe_item_id: string; item: string; quantity: number; mandatory: boolean; origin?: string }[] }[]; workers: W[]; compliance: number | null };
type Stock = { item_id: string; code: string; item: string; site_id: string | null; site: string; balance: number; min_stock: number | null; low: boolean };
type Req = { id: string; reason: string; notes: string | null; status: string; created_at: string; worker: string; item: string; resolution_note: string | null };
const REASON: Record<string, string> = { worn: "Desgastado", damaged: "Dañado", lost: "Perdido", size: "Talla", other: "Otro" };
const STATE: Record<string, [string, string]> = { ok: ["Vigente", "text-ok"], expired: ["Para reponer", "text-amber-ink"], missing: ["Sin entregar", "text-bad"] };
const RSTATUS: Record<string, string> = { pending: "Pendiente", attended: "Atendida", rejected: "Rechazada" };

export function EppPanel({ readOnly }: { readOnly: boolean }) {
  const [m, setM] = useState<Matrix | null>(null);
  const [reqs, setReqs] = useState<Req[]>([]);
  const [stock, setStock] = useState<Stock[] | null>(null);
  const [only, setOnly] = useState(true);
  const [note, setNote] = useState<Record<string, string>>({});
  const [msg, setMsg] = useState<string | null>(null);
  const load = useCallback(() => {
    api<{ data: Matrix }>("/epp/matrix", { withCompany: true }).then((r) => setM(r.data)).catch(() => setM(null));
    api<{ data: Req[] }>("/epp/replacement-requests", { withCompany: true }).then((r) => setReqs(r.data)).catch(() => setReqs([]));
    api<{ data: Stock[] }>("/epp/stock", { withCompany: true }).then((r) => setStock(r.data)).catch(() => setStock([]));
  }, []);
  useEffect(() => { load(); }, [load]);
  const reject = async (id: string) => {
    try { await api(`/epp/replacement-requests/${id}/resolve`, { method: "POST", withCompany: true, body: { status: "rejected", note: note[id] ?? "" } }); setMsg(null); load(); }
    catch (e) { const x = e as ApiError; setMsg(x.errors ? Object.values(x.errors).flat()[0] : (x.detail ?? x.title)); }
  };
  const pending = reqs.filter((r) => r.status === "pending");
  const rows = (m?.workers ?? []).filter((w) => !only || !w.compliant);
  return (
    <div className="space-y-4">
      {/* SCR-EPP-01 y SCR-EPP-04: saldo por sede frente al mínimo; kárdex y consumo en Excel. */}
      <Card title="Stock por sede">
        <div className="mb-2 flex justify-end">
          <ReportButton path="/epp/kardex.xlsx" file={`kardex-epp-${new Date().getFullYear()}.xlsx`} label="Kárdex y consumo en Excel" />
        </div>
        {!stock ? <div className="h-16 animate-pulse rounded-lg bg-bg" /> : stock.length === 0 ? <p className="text-sm text-muted">Aún no hay movimientos de stock. Registra los ingresos en «Kárdex».</p> : (
          <div className="overflow-x-auto">
            <table className="w-full text-sm">
              <thead className="text-left text-xs text-muted"><tr><th className="py-1 pr-2">EPP</th><th className="py-1 pr-2">Sede</th><th className="py-1 pr-2 text-right">Saldo</th><th className="py-1 text-right">Mínimo</th></tr></thead>
              <tbody>{stock.map((x) => (
                <tr key={`${x.item_id}-${x.site_id ?? "g"}`} className="border-t border-line">
                  <td className="py-1.5 pr-2">{x.item}</td><td className="py-1.5 pr-2">{x.site}</td>
                  <td className={`py-1.5 pr-2 text-right tabular-nums ${x.low ? "font-semibold text-bad" : ""}`}>{x.balance}</td>
                  <td className="py-1.5 text-right tabular-nums text-muted">{x.min_stock ?? "—"}</td>
                </tr>
              ))}</tbody>
            </table>
          </div>
        )}
      </Card>
      {pending.length > 0 && (
        <Card title={`Solicitudes de reposición (${pending.length})`}>
          {msg && <p role="alert" className="mb-2 text-sm text-bad">{msg}</p>}
          <table className="w-full text-left text-sm">
            <thead className="border-b border-line text-xs text-muted"><tr><th className="py-1">Trabajador</th><th>EPP</th><th>Motivo</th><th>Pedido el</th><th /></tr></thead>
            <tbody>{pending.map((r) => (
              <tr key={r.id} className="border-b border-line last:border-0 align-top">
                <td className="py-1.5">{r.worker}</td><td>{r.item}</td><td>{REASON[r.reason] ?? r.reason}{r.notes ? <span className="block text-xs text-muted">{r.notes}</span> : null}</td>
                <td>{new Date(r.created_at).toLocaleDateString("es-PE")}</td>
                <td>{!readOnly && <div className="flex flex-wrap gap-1"><input className="input h-8 w-40" placeholder="Motivo si no se repone" value={note[r.id] ?? ""} onChange={(e) => setNote({ ...note, [r.id]: e.target.value })} />
                  <Button size="sm" onClick={() => reject(r.id)}>Rechazar</Button></div>}</td>
              </tr>
            ))}</tbody>
          </table>
          <p className="mt-2 text-xs text-muted">Al registrar la entrega del EPP a ese trabajador, la solicitud queda atendida sola.</p>
        </Card>
      )}
      {m && m.positions.length > 0 && (
        <Card title="Cumplimiento de EPP por trabajador">
          <div className="mb-3 grid gap-3 sm:grid-cols-3">
            <Kpi label="Trabajadores que cumplen" value={m.compliance != null ? `${m.compliance} %` : "—"} color={(m.compliance ?? 0) < 100 ? "text-amber-ink" : "text-ok"} />
            <Kpi label="Puestos con EPP obligatorio" value={String(m.positions.length)} />
            <Kpi label="Trabajadores evaluados" value={String(m.workers.length)} />
          </div>
          <label className="mb-2 flex items-center gap-2 text-sm"><input type="checkbox" checked={only} onChange={(e) => setOnly(e.target.checked)} /> Solo quienes no cumplen</label>
          {rows.length === 0 ? <p className="text-sm text-muted">Todos cumplen con su EPP obligatorio.</p> : (
            <table className="w-full text-left text-sm">
              <thead className="border-b border-line text-xs text-muted"><tr><th className="py-1">Trabajador</th><th>Puesto</th><th>EPP</th><th>Cumple</th></tr></thead>
              <tbody>{rows.map((w) => (
                <tr key={w.worker_id} className="border-b border-line last:border-0 align-top">
                  <td className="py-1.5">{w.name}</td><td>{m.positions.find((p) => p.position_id === w.position_id)?.position ?? "—"}</td>
                  <td>{w.items.map((i) => <span key={i.ppe_item_id} className={`mr-2 inline-block ${STATE[i.state][1]}`}>{i.item}: {STATE[i.state][0]}</span>)}</td>
                  <td>{w.pct} %</td>
                </tr>
              ))}</tbody>
            </table>
          )}
          <details className="mt-3 text-sm"><summary className="cursor-pointer font-semibold">Matriz puesto × EPP</summary>
            <ul className="mt-2 space-y-2">{m.positions.map((p) => (
              <li key={p.position_id}><b>{p.position}</b>
                <ul className="ml-4 list-disc">{p.items.map((i) => (
                  <li key={i.ppe_item_id}>{i.item}{i.quantity > 1 ? ` ×${i.quantity}` : ""}{i.mandatory ? "" : " (opcional)"}{i.origin && <span className="text-xs text-muted"> · Origen: {i.origin}</span>}</li>
                ))}</ul>
              </li>
            ))}</ul>
          </details>
        </Card>
      )}
      {reqs.filter((r) => r.status !== "pending").length > 0 && (
        <details className="rounded-xl border border-line bg-surface px-4 py-3 text-sm"><summary className="cursor-pointer font-semibold">Solicitudes resueltas</summary>
          <ul className="mt-2">{reqs.filter((r) => r.status !== "pending").map((r) => <li key={r.id}>{r.worker} · {r.item} · {RSTATUS[r.status]}{r.resolution_note ? ` · ${r.resolution_note}` : ""}</li>)}</ul>
        </details>
      )}
    </div>
  );
}

type Area = { area: string; site: string | null; due: number; done: number; overdue: string; avg_score: number | null; critical: string; pct: number | null; findings_open: string; findings_overdue: string };
type Dash = { year: number; areas: Area[]; total: { due: number; done: number; pct: number | null; avg_score: number | null; critical: number; findings_open: number; findings_overdue: number } };

export function InsDashboard() {
  const [d, setD] = useState<Dash | null>(null);
  useEffect(() => { api<{ data: Dash }>("/ins/dashboard", { withCompany: true }).then((r) => setD(r.data)).catch(() => setD(null)); }, []);
  if (!d || d.areas.length === 0) return null;
  return (
    <Card title={`Tablero de inspecciones ${d.year}`}>
      <div className="mb-3 grid gap-3 sm:grid-cols-3 lg:grid-cols-5">
        <Kpi label="Ejecutadas a la fecha" value={d.total.pct != null ? `${d.total.pct} %` : "—"} sub={`${d.total.done} de ${d.total.due}`} />
        <Kpi label="Puntaje promedio" value={d.total.avg_score != null ? `${d.total.avg_score} %` : "—"} />
        <Kpi label="Con ítems críticos incumplidos" value={String(d.total.critical)} color={d.total.critical ? "text-bad" : "text-ok"} />
        <Kpi label="Hallazgos abiertos" value={String(d.total.findings_open)} color={d.total.findings_open ? "text-amber-ink" : "text-ok"} />
        <Kpi label="Hallazgos vencidos" value={String(d.total.findings_overdue)} sub="Su acción pasó la fecha meta" color={d.total.findings_overdue ? "text-bad" : "text-ok"} />
      </div>
      <div className="overflow-x-auto">
      <table className="w-full min-w-[640px] text-left text-sm">
        <thead className="border-b border-line text-xs text-muted"><tr><th className="py-1">Sede · área</th><th>Ejecutadas</th><th>Atrasadas</th><th>Puntaje promedio</th><th>Críticas</th><th>Hallazgos abiertos</th><th>Vencidos</th></tr></thead>
        <tbody>{d.areas.map((a, k) => (
          <tr key={k} className="border-b border-line last:border-0"><td className="py-1.5">{a.site ? `${a.site} · ` : ""}{a.area}</td><td>{a.done} de {a.due}{a.pct != null ? ` (${a.pct} %)` : ""}</td>
            <td className={Number(a.overdue) ? "text-bad" : ""}>{a.overdue}</td><td>{a.avg_score != null ? `${a.avg_score} %` : "—"}</td><td>{a.critical}</td><td>{a.findings_open}</td><td className={Number(a.findings_overdue) ? "text-bad" : ""}>{a.findings_overdue}</td></tr>
        ))}</tbody>
      </table>
      </div>
    </Card>
  );
}

const INS_TYPES: [string, string][] = [["planned", "Planificada"], ["housekeeping", "Orden y limpieza"], ["ppe", "EPP"], ["emergency_equipment", "Equipos de emergencia"],
  ["first_aid", "Primeros auxilios"], ["pre_use", "Previa al uso"], ["vehicle", "Vehículo"], ["tool", "Herramienta"], ["other", "Otro"]];
const FREQS: [string, string][] = [["weekly", "Cada semana"], ["biweekly", "Cada 2 semanas"], ["monthly", "Cada mes"], ["bimonthly", "Cada 2 meses"], ["quarterly", "Cada 3 meses"], ["semiannual", "Cada 6 meses"]];

/** INS-03 (SCR-INS-01): programa de una vez una inspección que se repite por sede, área y responsable con una frecuencia. */
export function InsSeries() {
  const [open, setOpen] = useState(false);
  const today = new Date().toLocaleDateString("en-CA", { timeZone: "America/Lima" });
  const [f, setF] = useState({ title: "", inspection_type: "planned", site_id: "", area_id: "", template_id: "", inspector_user_id: "", start_on: today, frequency: "monthly", occurrences: "12" });
  const [busy, setBusy] = useState(false);
  const [msg, setMsg] = useState<{ ok: boolean; text: string } | null>(null);
  const save = async () => {
    setBusy(true);
    setMsg(null);
    try {
      const r = await api<{ data: { created: number; last_on: string } }>("/ins/inspections/series", { method: "POST", withCompany: true,
        body: { ...f, occurrences: Number(f.occurrences), area_id: f.area_id || null, template_id: f.template_id || null, inspector_user_id: f.inspector_user_id || null } });
      setMsg({ ok: true, text: `Se programaron ${r.data.created} inspecciones, de la ${f.start_on.split("-").reverse().join("/")} a la ${r.data.last_on.split("-").reverse().join("/")}. Las ves en la lista de abajo.` });
      setOpen(false);
    } catch (e) {
      const err = e as ApiError;
      setMsg({ ok: false, text: err.errors ? Object.values(err.errors).flat()[0] : (err.detail ?? err.title) });
    } finally {
      setBusy(false);
    }
  };
  return (
    <section className="space-y-3 rounded-xl border border-line bg-surface p-4 text-sm">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <span><b>Programar inspecciones que se repiten</b><span className="block text-xs text-muted">Por sede, área y responsable, con la frecuencia que elijas.</span></span>
        {!open && <Button onClick={() => setOpen(true)}>Programar</Button>}
      </div>
      {msg && <p role={msg.ok ? "status" : "alert"} className={msg.ok ? "text-ok" : "text-bad"}>{msg.text}</p>}
      {open && (
        <div className="grid gap-3 sm:grid-cols-2">
          <label className="text-xs font-semibold text-muted">Título<input className="input mt-1" maxLength={200} value={f.title} onChange={(e) => setF({ ...f, title: e.target.value })} placeholder="Ej.: Inspección mensual de extintores" /></label>
          <label className="text-xs font-semibold text-muted">Tipo
            <select className="input mt-1" value={f.inspection_type} onChange={(e) => setF({ ...f, inspection_type: e.target.value })}>{INS_TYPES.map(([v, l]) => <option key={v} value={v}>{l}</option>)}</select>
          </label>
          <RefSelect label="Sede" module="INS" table="inspections" field="site_id" value={f.site_id} onChange={(id) => setF({ ...f, site_id: id })} />
          <RefSelect label="Área (opcional)" module="INS" table="inspections" field="area_id" value={f.area_id} onChange={(id) => setF({ ...f, area_id: id })} />
          <RefSelect label="Plantilla (opcional)" module="INS" table="inspections" field="template_id" value={f.template_id} onChange={(id) => setF({ ...f, template_id: id })} />
          <RefSelect label="Responsable (opcional)" module="INS" table="inspections" field="inspector_user_id" value={f.inspector_user_id} onChange={(id) => setF({ ...f, inspector_user_id: id })} />
          <label className="text-xs font-semibold text-muted">Primera inspección<input className="input mt-1" type="date" min={today} value={f.start_on} onChange={(e) => setF({ ...f, start_on: e.target.value })} /></label>
          <label className="text-xs font-semibold text-muted">Frecuencia
            <select className="input mt-1" value={f.frequency} onChange={(e) => setF({ ...f, frequency: e.target.value })}>{FREQS.map(([v, l]) => <option key={v} value={v}>{l}</option>)}</select>
          </label>
          <label className="text-xs font-semibold text-muted">Cuántas veces<input className="input mt-1" type="number" min={2} max={52} value={f.occurrences} onChange={(e) => setF({ ...f, occurrences: e.target.value })} /></label>
          <div className="flex items-end gap-2">
            <Button variant="primary" loading={busy} disabled={!f.title.trim() || !f.site_id || !f.start_on} onClick={() => void save()}>Programar inspecciones</Button>
            <Button onClick={() => setOpen(false)}>Cancelar</Button>
          </div>
        </div>
      )}
    </section>
  );
}

type CalItem = { id: string; code: string; title: string; inspection_type: string; scheduled_on: string; status: string; is_critical: boolean; site: string | null; area: string | null };
const CAL_STATUS: Record<string, string> = { scheduled: "bg-brand-soft text-brand-strong", in_progress: "bg-amber-soft text-amber-ink", overdue: "bg-bad-soft text-bad",
  completed: "bg-ok-soft text-ok", signed: "bg-ok-soft text-ok", closed: "bg-bg text-muted", cancelled: "bg-bg text-muted line-through" };

/** M-INS SCR-INS-01: el programa de inspecciones en calendario del mes, filtrable por sede, área y tipo. */
export function InsCalendar() {
  const now = new Date();
  const [month, setMonth] = useState(`${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, "0")}`);
  const [items, setItems] = useState<CalItem[] | null>(null);
  const [site, setSite] = useState("");
  const [area, setArea] = useState("");
  const [type, setType] = useState("");
  useEffect(() => {
    api<{ data: { items: CalItem[] } }>(`/ins/calendar?month=${month}`, { withCompany: true }).then((r) => setItems(r.data.items)).catch(() => setItems([]));
  }, [month]);
  if (!items) return null;
  const sites = [...new Set(items.map((i) => i.site ?? "Sin sede"))].sort();
  const areas = [...new Set(items.filter((i) => !site || (i.site ?? "Sin sede") === site).map((i) => i.area ?? "Sin área"))].sort();
  const shown = items.filter((i) => (!site || (i.site ?? "Sin sede") === site) && (!area || (i.area ?? "Sin área") === area) && (!type || i.inspection_type === type));
  const [y, m] = month.split("-").map(Number);
  const first = new Date(y, m - 1, 1);
  const offset = (first.getDay() + 6) % 7;
  const days = new Date(y, m, 0).getDate();
  const move = (k: number) => { const d = new Date(y, m - 1 + k, 1); setMonth(`${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, "0")}`); };
  return (
    <Card title="Programa de inspecciones (calendario)">
      <div className="mb-3 flex flex-wrap items-end gap-2 text-sm">
        <button type="button" className="rounded-lg border border-line px-2 py-1" onClick={() => move(-1)} aria-label="Mes anterior">‹</button>
        <input type="month" className="input w-52" aria-label="Mes" value={month} onChange={(e) => e.target.value && setMonth(e.target.value)} />
        <button type="button" className="rounded-lg border border-line px-2 py-1" onClick={() => move(1)} aria-label="Mes siguiente">›</button>
        <select className="input w-auto" aria-label="Sede" value={site} onChange={(e) => { setSite(e.target.value); setArea(""); }}><option value="">Todas las sedes</option>{sites.map((s) => <option key={s}>{s}</option>)}</select>
        <select className="input w-auto" aria-label="Área" value={area} onChange={(e) => setArea(e.target.value)}><option value="">Todas las áreas</option>{areas.map((a) => <option key={a}>{a}</option>)}</select>
        <select className="input w-auto" aria-label="Tipo" value={type} onChange={(e) => setType(e.target.value)}><option value="">Todos los tipos</option>{INS_TYPES.map(([v, l]) => <option key={v} value={v}>{l}</option>)}</select>
      </div>
      <div className="grid grid-cols-7 gap-1 text-[11px]">
        {["Lun", "Mar", "Mié", "Jue", "Vie", "Sáb", "Dom"].map((d) => <div key={d} className="px-1 font-semibold text-muted">{d}</div>)}
        {Array.from({ length: offset }).map((_, i) => <div key={`e${i}`} />)}
        {Array.from({ length: days }).map((_, i) => {
          const day = `${month}-${String(i + 1).padStart(2, "0")}`;
          const list = shown.filter((x) => x.scheduled_on === day);
          return (
            <div key={day} className="min-h-[4.5rem] rounded-lg border border-line p-1">
              <p className="font-semibold">{i + 1}</p>
              {list.map((x) => (
                <a key={x.id} href={`/m/ins?t=inspections&open=${x.id}`} title={`${x.code} · ${x.title}${x.site ? ` · ${x.site}` : ""}${x.area ? ` · ${x.area}` : ""}`}
                  className={`mt-0.5 block truncate rounded px-1 ${CAL_STATUS[x.status] ?? "bg-bg"} ${x.is_critical ? "ring-1 ring-bad" : ""}`}>{x.code} · {x.title}</a>
              ))}
            </div>
          );
        })}
      </div>
      <p className="mt-2 text-xs text-muted">{shown.length} inspección(es) en el mes. Borde rojo: con ítem crítico que no cumple.</p>
    </Card>
  );
}
