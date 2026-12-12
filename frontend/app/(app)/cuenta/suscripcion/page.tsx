"use client";

// SCR-SUS-05 · Mi suscripción (administrador de la cuenta): plan, complementos y módulos con su estado; los bloqueados
// tienen «Solicitar mejora», que llega como consulta al equipo de EscudoSST. Los precios se muestran «Por definir».
// docs/06 §20 · Baja: el administrador de la cuenta la programa (sigue activa hasta el fin del periodo) o la revierte.
// SCR-SUS-06 · Módulos opcionales por empresa (docs/03 §7.1): interruptores del aula y de la venta de cursos, alcanzables aunque estén apagados.

import { useEffect, useState } from "react";
import { api, ApiError } from "@/lib/api";
import { CompanyModuleSwitches } from "@/components/modules/CompanyModuleSwitches";

const INV_TYPE: Record<string, string> = { invoice: "Factura", receipt: "Boleta", credit_note: "Nota de crédito", debit_note: "Nota de débito" };
const INV_STATUS: Record<string, string> = { draft: "Borrador", issued: "Emitido", overdue: "Vencido", paid: "Pagado", voided: "Anulado", refunded: "Reembolsado" };

type Detail = {
  plan: { code: string; name: string; status: string; billing_period: string | null; period_label?: string; started_at: string | null; trial_ends_at: string | null; current_period_end: string | null;
    cancel_at?: string | null; cancel_reason?: string | null; data_retention_until?: string | null; can_cancel?: boolean;
    limits: { workers: number | null; sites: number | null; companies: number | null }; price: string } | null;
  usage: Record<string, { used: number; limit: number | null }> | null;
  addons: { code: string; name: string; status: string }[];
  invoices?: { id: string; document_type: string; series: string | null; number: number | string | null; issue_on: string | null; due_on: string | null; currency: string; total: string | number; status: string; sunat_status: string }[];
  modules: { code: string; name: string; group_number: number; is_addon: boolean; mode: string; company_enabled: boolean }[];
};
const MODE: Record<string, [string, string]> = {
  enabled: ["Activo", "text-ok"], read_only: ["Solo lectura", "text-amber-ink"], disabled_by_company: ["Desactivado por la empresa", "text-muted"], locked: ["No incluido", "text-muted"],
};
const STATUS: Record<string, string> = { trialing: "En prueba", active: "Activa", past_due: "Pago pendiente", grace: "En periodo de gracia", read_only: "Solo lectura", cancelled: "Cancelada", pending_cancellation: "Baja programada", trial_expired: "Prueba terminada" };
// Límites del plan (docs/03 §5): al llegar al tope no se crean más; lo existente sigue igual.
const USAGE: [string, string, string?][] = [
  ["workers", "Trabajadores"], ["sites", "Sedes"], ["management_users", "Usuarios de gestión"], ["qr_points", "Puntos de reporte QR"], ["storage", "Almacenamiento", "GB"],
];
const num = (v: number) => v.toLocaleString("es-PE", { maximumFractionDigits: 2 });
const day = (v: string | null) => (v ? new Date(v).toLocaleDateString("es-PE") : "—");

export default function MySubscriptionPage() {
  const [d, setD] = useState<Detail | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [msg, setMsg] = useState<string | null>(null);
  useEffect(() => {
    api<{ data: Detail }>("/me/subscription/detail", { withCompany: true }).then((r) => setD(r.data)).catch((e) => setError(e instanceof ApiError ? e.detail ?? e.title : "No se pudo cargar."));
  }, []);
  const [reason, setReason] = useState("");
  const [confirming, setConfirming] = useState(false);
  const [busy, setBusy] = useState(false);
  const load = () => api<{ data: Detail }>("/me/subscription/detail", { withCompany: true }).then((r) => setD(r.data));
  const cancelAction = (revert: boolean) => {
    setBusy(true);
    api(revert ? "/me/subscription/cancel/revert" : "/me/subscription/cancel", { method: "POST", withCompany: true, body: revert ? {} : { reason } })
      .then(() => { setMsg(revert ? "Se revirtió la baja: tu suscripción sigue activa." : "Baja programada: tu suscripción sigue activa hasta el fin del periodo."); setConfirming(false); setReason(""); return load(); })
      .catch((e) => setMsg(e instanceof ApiError ? e.detail ?? e.title : "No se pudo completar."))
      .finally(() => setBusy(false));
  };
  const ask = (code?: string) => api<{ data: { code: string } }>("/me/subscription/upgrade", { method: "POST", withCompany: true, body: code ? { module_code: code } : {} })
    .then((r) => setMsg(`Solicitud enviada (${r.data.code}). El equipo de EscudoSST te responderá en «Ayuda».`)).catch((e) => setMsg(e instanceof ApiError ? e.detail ?? e.title : "No se pudo enviar."));
  if (error) return <p className="rounded-xl border border-line bg-surface p-6 text-muted">{error}</p>;
  if (!d) return <div className="h-48 animate-pulse rounded-xl bg-surface" />;
  return (
    <div className="space-y-4">
      <h1 className="font-display text-2xl font-bold">Mi suscripción</h1>
      {msg && <p role="status" className="rounded-lg bg-ok-soft px-4 py-2 text-sm text-ok">{msg}</p>}
      {d.plan && (
        <section className="grid gap-3 rounded-xl border border-line bg-surface p-4 text-sm sm:grid-cols-5">
          <div><p className="text-xs text-muted">Plan</p><p className="text-lg font-bold">{d.plan.name}</p></div>
          <div><p className="text-xs text-muted">Estado</p><p className="font-semibold">{STATUS[d.plan.status] ?? d.plan.status}</p></div>
          <div><p className="text-xs text-muted">{d.plan.status === "trialing" ? "Prueba hasta" : "Periodo actual hasta"}</p><p className="font-semibold">{day(d.plan.status === "trialing" ? d.plan.trial_ends_at : d.plan.current_period_end)}</p></div>
          <div><p className="text-xs text-muted">Pago</p><p className="font-semibold">{d.plan.period_label ?? "—"}</p></div>
          <div><p className="text-xs text-muted">Precio</p><p className="font-semibold">{d.plan.price}</p></div>
          <div className="sm:col-span-5"><button type="button" className="rounded-lg bg-brand px-4 py-2 font-semibold text-white" onClick={() => ask()}>Solicitar mejora del plan</button></div>
        </section>
      )}
      {d.usage && (
        <section className="space-y-2 rounded-xl border border-line bg-surface p-4 text-sm">
          <p className="font-semibold">Uso del plan</p>
          <ul className="grid gap-3 sm:grid-cols-2 lg:grid-cols-5">{USAGE.map(([k, label, unit]) => {
            const u = d.usage?.[k];
            if (!u) return null;
            const full = u.limit !== null && u.used >= u.limit;
            const pct = u.limit ? Math.min(100, Math.round((u.used / u.limit) * 100)) : 0;
            return (
              <li key={k}>
                <p className="text-xs text-muted">{label}</p>
                <p className={`font-semibold ${full ? "text-amber-ink" : ""}`}>{num(u.used)}{unit ? ` ${unit}` : ""} de {u.limit === null ? "sin límite" : `${num(u.limit)}${unit ? ` ${unit}` : ""}`}</p>
                {u.limit !== null && <div className="mt-1 h-1.5 rounded-full bg-line"><div className={`h-1.5 rounded-full ${full ? "bg-amber" : "bg-brand"}`} style={{ width: `${pct}%` }} /></div>}
                {full && <p className="mt-1 text-xs text-muted">Llegaste al límite: mejora el plan para agregar más.</p>}
              </li>
            );
          })}</ul>
        </section>
      )}
      <section className="space-y-2 rounded-xl border border-line bg-surface p-4 text-sm">
        <p className="font-semibold">Complementos</p>
        {d.addons.length === 0 ? <p className="text-muted">Sin complementos contratados.</p> : <ul>{d.addons.map((a) => <li key={a.code}>{a.name} · {a.status === "active" ? "Activo" : a.status}</li>)}</ul>}
      </section>
      {/* SUS-04: comprobantes de la suscripción de la cuenta. */}
      <section className="space-y-2 rounded-xl border border-line bg-surface p-4 text-sm">
        <p className="font-semibold">Comprobantes</p>
        {!d.invoices?.length ? <p className="text-muted">Aún no hay comprobantes de tu suscripción.</p> : (
          <table className="w-full text-left">
            <thead className="border-b border-line text-xs text-muted"><tr><th className="py-1">Comprobante</th><th>Fecha</th><th>Total</th><th>Estado</th></tr></thead>
            <tbody>{d.invoices.map((i) => (
              <tr key={i.id} className="border-b border-line last:border-0">
                <td className="py-1.5">{INV_TYPE[i.document_type] ?? i.document_type} {i.series && i.number ? `${i.series}-${i.number}` : <span className="text-muted">(serie y número al emitirse)</span>}</td>
                <td>{i.issue_on ? new Date(`${i.issue_on}T12:00:00-05:00`).toLocaleDateString("es-PE") : "—"}</td>
                <td>{i.currency === "PEN" ? "S/" : i.currency} {Number(i.total).toFixed(2)}</td>
                <td>{INV_STATUS[i.status] ?? i.status}{i.sunat_status === "accepted" ? " · aceptado por SUNAT" : ""}</td>
              </tr>
            ))}</tbody>
          </table>
        )}
      </section>
      <section className="space-y-2 rounded-xl border border-line bg-surface p-4 text-sm">
        <p className="font-semibold">Módulos</p>
        <ul className="divide-y divide-line">{d.modules.map((m) => {
          const [label, tone] = MODE[m.mode] ?? [m.mode, "text-muted"];
          return (
            <li key={m.code} className="flex flex-wrap items-center justify-between gap-2 py-1.5">
              <span><b className="font-mono">{m.code}</b> {m.name}{m.is_addon ? " · complemento" : ""}</span>
              <span className="flex items-center gap-3"><span className={tone}>{label}</span>
                {m.mode === "locked" && <button type="button" className="text-xs font-semibold text-brand underline" onClick={() => ask(m.code)}>Solicitar mejora</button>}</span>
            </li>
          );
        })}</ul>
      </section>
      {d.plan?.status === "pending_cancellation" && (
        <section className="space-y-2 rounded-xl border border-amber bg-amber-soft p-4 text-sm">
          <p className="font-semibold">Baja programada</p>
          <p>Tu suscripción sigue activa hasta el <b>{day(d.plan.cancel_at ?? d.plan.current_period_end)}</b>. Después la cuenta quedará en solo lectura: podrás ver y descargar tus registros durante el periodo de conservación, pero no crear ni editar.</p>
          {d.plan.cancel_reason && <p className="text-muted">Motivo: {d.plan.cancel_reason}</p>}
          {d.plan.can_cancel && <button type="button" disabled={busy} className="rounded-lg bg-brand px-4 py-2 font-semibold text-white disabled:opacity-50" onClick={() => cancelAction(true)}>Revertir la baja</button>}
        </section>
      )}
      {d.plan?.status === "cancelled" && (
        <section className="space-y-1 rounded-xl border border-line bg-surface p-4 text-sm">
          <p className="font-semibold">Suscripción cancelada</p>
          <p className="text-muted">La cuenta está en solo lectura: puedes ver y exportar tus registros{d.plan.data_retention_until ? ` hasta el ${day(d.plan.data_retention_until)}` : ""}. Para volver a registrar, usa «Solicitar mejora del plan».</p>
        </section>
      )}
      {d.plan?.status === "active" && d.plan.can_cancel && (
        <section className="space-y-2 rounded-xl border border-line bg-surface p-4 text-sm">
          <p className="font-semibold">Dar de baja la suscripción</p>
          {!confirming ? (
            <>
              <p className="text-muted">La suscripción seguirá activa hasta el {day(d.plan.current_period_end)}. Luego la cuenta queda en solo lectura y exportación durante el periodo de conservación. Puedes revertir la baja antes de esa fecha.</p>
              <button type="button" className="rounded-lg border border-bad px-4 py-2 font-semibold text-bad" onClick={() => setConfirming(true)}>Dar de baja…</button>
            </>
          ) : (
            <>
              <label className="block text-xs font-semibold text-muted" htmlFor="cancel-reason">Motivo de la baja *</label>
              <textarea id="cancel-reason" className="w-full rounded-lg border border-line bg-bg p-2" rows={3} maxLength={500} value={reason} onChange={(e) => setReason(e.target.value)} placeholder="Ej.: cerramos la operación en Perú" />
              <div className="flex flex-wrap gap-2">
                <button type="button" disabled={busy || reason.trim().length < 5} className="rounded-lg bg-bad px-4 py-2 font-semibold text-white disabled:opacity-50" onClick={() => cancelAction(false)}>Confirmar la baja</button>
                <button type="button" className="rounded-lg border border-line px-4 py-2 font-semibold" onClick={() => { setConfirming(false); setReason(""); }}>Cancelar</button>
              </div>
            </>
          )}
        </section>
      )}
      <CompanyModuleSwitches title="Módulos opcionales por empresa: aula virtual y venta de cursos" withCases />
    </div>
  );
}
