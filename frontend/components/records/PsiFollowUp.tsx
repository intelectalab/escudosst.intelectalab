"use client";

// Monitoreo psicosocial (ESC-PSI-04): presentar los resultados al Comité SST (queda como punto del acta), registrar medidas con
// responsable y plazo, y ver cuándo toca el próximo monitoreo.

import { useCallback, useEffect, useState } from "react";
import Link from "next/link";
import { api, type ApiError } from "@/lib/api";
import { records, recordsHref, type RecordRow } from "@/lib/records";
import { limaDay } from "@/lib/limaDay";
import { Button } from "@/components/ui/Button";
import { FormField } from "@/components/ui/Form";
import { RefSelect } from "./ModuleRecords";

type Meeting = { id: string; committee: string; held_on: string | null };
type Data = { needs_meeting: boolean; meetings: Meeting[]; presented: Meeting | null; can_act: boolean; monitoring: { months: number | null; last: string | null; due: string | null };
  actions: { id: string; code: string; title: string; status: string; due_on: string | null; responsible: string | null }[] };
const fmt = (d: string | null) => (d ? d.slice(0, 10).split("-").reverse().join("/") : "sin fecha");
const DONE: Record<string, string> = { open: "Abierta", in_progress: "En curso", overdue: "Vencida", executed: "Ejecutada", verified: "Verificada", closed: "Cerrada", cancelled: "Cancelada" };
const errText = (e: unknown) => { const x = e as ApiError; return x.errors ? Object.values(x.errors).flat()[0] : (x.detail ?? x.title); };

export function PsiFollowUp({ row, canEdit, onChanged }: { row: RecordRow; canEdit: boolean; onChanged: () => void }) {
  const [d, setD] = useState<Data | null>(null);
  const [meeting, setMeeting] = useState("");
  const [f, setF] = useState({ title: "", responsible_user_id: "", due_on: "" });
  const [key, setKey] = useState(0);
  const [msg, setMsg] = useState<{ ok: boolean; text: string } | null>(null);
  const [busy, setBusy] = useState(false);
  const [done, setDone] = useState(false);   // recién informada: la fila abierta conserva su estado anterior
  const closed = row.status === "closed" || row.status === "reported";
  const load = useCallback(() => api<{ data: Data }>(`/psi/surveys/${row.id}/follow-up`, { withCompany: true }).then((r) => setD(r.data)).catch(() => setD(null)), [row.id]);
  useEffect(() => { if (closed) void load(); }, [closed, load, row.status]);
  if (!closed || !d) return null;
  const act = async (fn: () => Promise<string>) => {
    setBusy(true);
    setMsg(null);
    try { setMsg({ ok: true, text: await fn() }); await load(); } catch (e) { setMsg({ ok: false, text: errText(e) }); } finally { setBusy(false); }
  };
  const report = () => act(async () => {
    await records.update("PSI", "psychosocial_surveys", String(row.id), { status: "reported", ...(d.needs_meeting ? { committee_meeting_id: meeting } : {}) });
    setDone(true);
    onChanged();
    return d.needs_meeting ? "Resultados informados. La presentación quedó como punto del acta." : "Resultados informados.";
  });
  const add = () => act(async () => {
    await api(`/psi/surveys/${row.id}/actions`, { method: "POST", withCompany: true, body: f });
    setF({ title: "", responsible_user_id: "", due_on: "" });
    setKey((k) => k + 1);
    return "Medida registrada en Acciones correctivas.";
  });
  return (
    <section className="space-y-4 rounded-xl border border-line px-4 py-3 text-sm">
      {msg && <p role={msg.ok ? "status" : "alert"} className={msg.ok ? "text-ok" : "text-bad"}>{msg.text}</p>}
      {row.status === "closed" && !done && canEdit && (
        <div className="space-y-2">
          <p className="font-semibold">{d.needs_meeting ? "Presentar los resultados al Comité SST" : "Informar los resultados"}</p>
          {d.needs_meeting && (d.meetings.length === 0 ? (
            <p className="text-muted">No hay una sesión realizada, con quórum y con el acta sin firmar. <Link href="/m/com" className="font-semibold text-brand hover:underline">Ir al Comité SST</Link></p>
          ) : (
            <FormField label="Sesión donde se presentaron">
              <select className="input" value={meeting} onChange={(e) => setMeeting(e.target.value)}>
                <option value="">Elige…</option>{d.meetings.map((m) => <option key={m.id} value={m.id}>{m.committee} · {fmt(m.held_on)}</option>)}
              </select>
            </FormField>
          ))}
          <Button variant="primary" loading={busy} disabled={busy || (d.needs_meeting && !meeting)} onClick={report}>Marcar como informada</Button>
        </div>
      )}
      {d.presented && <p>Presentada al comité «{d.presented.committee}» en la sesión del {fmt(d.presented.held_on)}.</p>}
      <div className="space-y-2">
        <p className="font-semibold">Medidas de mejora</p>
        {d.actions.length === 0 ? <p className="text-muted">Aún no hay medidas registradas.</p> : (
          <ul className="space-y-1">
            {d.actions.map((a) => (
              <li key={a.id}><Link href={recordsHref("ACR", "corrective_actions", { open: a.id })} className="font-semibold text-brand hover:underline">{a.code}</Link> {a.title}
                <span className="text-muted"> · {a.responsible ?? "sin responsable"} · {fmt(a.due_on)} · {DONE[a.status] ?? a.status}</span></li>
            ))}
          </ul>
        )}
        {d.can_act && canEdit && (
          <div className="grid gap-3 rounded-lg border border-dashed border-line p-3 sm:grid-cols-2">
            <div className="sm:col-span-2"><FormField label="Medida"><input className="input" maxLength={300} value={f.title} onChange={(e) => setF({ ...f, title: e.target.value })} /></FormField></div>
            <FormField label="Responsable"><RefSelect key={key} code="ACR" table="corrective_actions" f={{ name: "responsible_user_id", label: "Responsable", type: "ref", ref: "users" }} value={f.responsible_user_id} disabled={false} invalid={false} onChange={(v) => setF((x) => ({ ...x, responsible_user_id: String(v ?? "") }))} /></FormField>
            <FormField label="Fecha límite"><input type="date" className="input" min={limaDay()} value={f.due_on} onChange={(e) => setF({ ...f, due_on: e.target.value })} /></FormField>
            <div className="sm:col-span-2"><Button loading={busy} disabled={busy || f.title.trim().length < 5 || !f.responsible_user_id || !f.due_on} onClick={add}>Agregar medida</Button></div>
          </div>
        )}
      </div>
      {d.monitoring.months
        ? d.monitoring.due && <p className="text-muted">El próximo monitoreo toca el {fmt(d.monitoring.due)} (cada {d.monitoring.months} meses).</p>
        : <p className="text-muted">La periodicidad del monitoreo está por definir: cuando el especialista la fije, el sistema avisará solo.</p>}
    </section>
  );
}
