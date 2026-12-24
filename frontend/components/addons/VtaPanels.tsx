"use client";

// Venta de cursos (VTA): vender una oferta a una persona o a una empresa (cupos) y cobrar el pedido.
// El pago se registra a mano (Yape, Plin, transferencia, depósito o efectivo, con su número de operación); con la pasarela
// configurada en Proveedores y claves, el pago en línea se confirma solo.

import { confirmDialog, promptDialog } from "@/components/ui/Dialogs";
import Link from "next/link";
import { useCallback, useEffect, useState } from "react";
import { Button } from "@/components/ui/Button";
import { api, ApiError, API_URL } from "@/lib/api";
import { session } from "@/lib/session";
import { useSingleFlight } from "@/lib/useSingleFlight";
import { downloadFile, uploadFile, type RecordRow } from "@/lib/records";
import { useProviders } from "./TestModeBanner";
import { cmp, dec, formatSoles, isPositive, sub } from "@/lib/money";

/** Fecha de hoy en Lima (AAAA-MM-DD): con toISOString, desde las 19:00 sería «mañana» y el servidor la rechaza. */
const limaToday = () => new Intl.DateTimeFormat("en-CA", { timeZone: "America/Lima" }).format(new Date());
const errText = (e: unknown) => Object.values((e as ApiError).errors ?? {})[0]?.[0] ?? (e as ApiError).detail ?? (e as ApiError).title;

export function SellOffer({ row, onChanged }: { row: RecordRow; onChanged: () => void }) {
  const [f, setF] = useState({ buyer_type: "person", document_type: "DNI", document_number: "", first_name: "", last_name: "", legal_name: "", ruc: "", email: "", seats: "5", coupon_code: "" });
  const [order, setOrder] = useState<{ id: string; order_number: string; total: number } | null>(null);
  const [msg, setMsg] = useState<{ text: string; ok: boolean } | null>(null);
  const once = useSingleFlight();
  if (row.status !== "published") return <p className="rounded-xl bg-bg px-4 py-3 text-sm text-muted">Publica la oferta (estado «Publicada») para venderla.</p>;
  const company = f.buyer_type === "company";
  const set = (k: string, v: string) => setF({ ...f, [k]: v });
  const sell = () => once.run(() =>
    api<{ data: { id: string; order_number: string; total: number } }>("/vta/sell", {
      method: "POST", withCompany: true,
      body: { ...f, course_offer_id: row.id, document_type: company ? "RUC" : f.document_type, document_number: company ? f.ruc : f.document_number, seats: company ? Number(f.seats) : null },
    }).then((r) => { setOrder(r.data); setMsg(null); onChanged(); }).catch((e) => setMsg({ text: errText(e), ok: false })));
  const input = (k: string, label: string, w = "!w-44") => (
    <label className="text-xs">{label}<input className={`input mt-1 ${w}`} value={(f as Record<string, string>)[k]} onChange={(e) => set(k, e.target.value)} /></label>
  );
  return (
    <section className="space-y-3 rounded-xl border border-line px-4 py-3 text-sm">
      <CatalogLink offerSlug={String(row.slug ?? "")} isPublic={!!row.is_public} offerId={row.id} />
      <p className="font-semibold">Vender esta oferta</p>
      <div className="flex flex-wrap items-end gap-2">
        <label className="text-xs">Comprador
          <select className="input mt-1 !w-36" value={f.buyer_type} onChange={(e) => set("buyer_type", e.target.value)}>
            <option value="person">Una persona</option>
            <option value="company">Una empresa (cupos)</option>
          </select>
        </label>
        {company ? (<>{input("legal_name", "Razón social", "!w-56")}{input("ruc", "RUC", "!w-36")}{input("seats", "Cupos", "!w-20")}</>) : (<>{input("first_name", "Nombres")}{input("last_name", "Apellidos")}{input("document_number", "DNI", "!w-32")}</>)}
        {input("email", "Correo", "!w-56")}
        {input("coupon_code", "Cupón (opcional)", "!w-32")}
        <Button variant="primary" loading={once.busy} onClick={sell}>Crear pedido</Button>
      </div>
      {order && <PayOrder id={order.id} label={`Pedido ${order.order_number} · ${formatSoles(order.total)}`} onChanged={onChanged} />}
      {msg && <p className={msg.ok ? "text-ok" : "text-bad"}>{msg.text}</p>}
    </section>
  );
}

/** Pago y reembolso en la ficha del pedido. El aviso del pago se guarda aquí: al quedar pagado cambia el panel y se perdía al instante. */
export function OrderFlow({ row, onChanged }: { row: RecordRow; onChanged: () => void }) {
  const [paid, setPaid] = useState<string | null>(null);
  const status = String(row.status);
  return (
    <>
      {paid && <p role="status" className="mb-2 rounded-lg bg-ok-soft px-3 py-2 text-sm text-ok">{paid}</p>}
      {status === "pending_payment" && !paid && <PayOrder id={row.id} label={`Pedido ${String(row.order_number ?? "")}`} onPaid={setPaid} onChanged={onChanged} />}
      {["paid", "fulfilled", "partially_refunded", "refunded"].includes(status) && <RefundOrder row={row} onChanged={onChanged} />}
    </>
  );
}

export function PayOrder({ id, label, onPaid, onChanged }: { id: string; label?: string; onPaid?: (text: string) => void; onChanged: () => void }) {
  const providers = useProviders();
  const [f, setF] = useState({ method: "yape", reference: "", paid_on: limaToday(), evidence_file_id: "" });
  const [fileName, setFileName] = useState("");
  const [msg, setMsg] = useState<{ text: string; ok: boolean } | null>(null);
  const live = providers?.payments?.live;
  const once = useSingleFlight();
  const pay = () => once.run(() =>
    api<{ data: { delivered: { type: string; code?: string; seats?: number; learner?: string }[] } }>(`/vta/orders/${id}/pay`, { method: "POST", withCompany: true, body: f })
      .then((r) => {
        const d = r.data.delivered.map((x) => (x.type === "license" ? `licencia ${x.code} con ${x.seats} cupos` : `${x.learner} matriculado`)).join("; ");
        const text = `Pago registrado: ${d}.`;
        if (onPaid) onPaid(text);
        else setMsg({ text, ok: true });
        onChanged();
      })
      .catch((e) => setMsg({ text: errText(e), ok: false })));
  return (
    <div className="space-y-2 rounded-lg bg-bg px-3 py-2 text-sm">
      <p className="font-semibold">{label ?? "Pedido pendiente de pago"}</p>
      {live && <p className="text-xs text-muted">La pasarela está activa: si el cliente pagó en línea, el pedido se confirma solo. Si pagó por Yape, Plin o transferencia, regístralo aquí.</p>}
      <div className="flex flex-wrap items-end gap-2">
        <label className="text-xs">Cómo pagó
          <select className="input mt-1 !w-36" value={f.method} onChange={(e) => setF({ ...f, method: e.target.value })}>
            <option value="yape">Yape</option><option value="plin">Plin</option><option value="transfer">Transferencia</option><option value="deposit">Depósito</option><option value="cash">Efectivo</option>
          </select>
        </label>
        {f.method !== "cash" && <label className="text-xs">N.° de operación<input className="input mt-1 !w-40" value={f.reference} onChange={(e) => setF({ ...f, reference: e.target.value })} /></label>}
        <label className="text-xs">Fecha<input type="date" className="input mt-1 !w-40" value={f.paid_on} max={limaToday()} onChange={(e) => setF({ ...f, paid_on: e.target.value })} /></label>
        <label className="text-xs">Constancia del pago (foto o PDF)
          <input type="file" accept="image/*,application/pdf" className="mt-1 block text-xs" onChange={(e) => {
            const file = e.target.files?.[0];
            if (!file) return;
            setMsg(null);
            uploadFile(file, "VTA").then((u) => { setF((x) => ({ ...x, evidence_file_id: u.id })); setFileName(u.original_name); }).catch((er) => setMsg({ text: errText(er), ok: false }));
          }} />
          {fileName && <span className="text-ok">Adjunta: {fileName}</span>}
        </label>
        <Button size="sm" variant="primary" disabled={!f.evidence_file_id} loading={once.busy} onClick={pay}>Registrar pago</Button>
      </div>
      {msg && <p className={msg.ok ? "text-ok" : "text-bad"}>{msg.text}</p>}
    </div>
  );
}

/** Dirección del catálogo público de la empresa y de esta oferta (SCR-VTA-12/15); se puede cambiar el nombre de la dirección. */
export function CatalogLink({ offerSlug, isPublic, offerId }: { offerSlug: string; isPublic: boolean; offerId?: string }) {
  const [link, setLink] = useState<{ slug: string | null; url: string } | null>(null);
  const [slug, setSlug] = useState("");
  const [editing, setEditing] = useState(false);
  const [msg, setMsg] = useState<string | null>(null);
  useEffect(() => {
    api<{ data: { slug: string | null; url: string } }>("/vta/catalog", { withCompany: true }).then((r) => { setLink(r.data); setSlug(r.data.slug ?? ""); }).catch(() => setLink(null));
  }, []);
  if (!link) return null;
  const save = () =>
    api<{ data: { slug: string | null; url: string } }>("/vta/catalog", { method: "PUT", withCompany: true, body: { slug } })
      .then((r) => { setLink(r.data); setEditing(false); setMsg(null); })
      .catch((e) => setMsg(errText(e)));
  const offerUrl = offerSlug ? `${link.url}/${offerSlug}` : null;
  return (
    <div className="space-y-1 rounded-xl bg-bg px-3 py-2 text-xs">
      <p>
        Catálogo público: <a className="font-semibold text-brand underline" href={link.url} target="_blank" rel="noreferrer">{link.url}</a>{" "}
        <button type="button" className="text-muted underline" onClick={() => setEditing(!editing)}>{link.slug ? "Cambiar dirección" : "Elegir una dirección"}</button>
      </p>
      {offerUrl && (
        <p className="text-muted">
          Esta oferta: <a className="underline" href={offerUrl} target="_blank" rel="noreferrer">{offerUrl}</a>
          {isPublic ? "" : " · no aparece en el catálogo (solo con este enlace)"}
        </p>
      )}
      {offerId && (
        // SCR-VTA-03: vista previa pública (aunque esté en borrador o no visible), con un enlace que vence a las 2 horas.
        <button type="button" className="text-brand underline" onClick={() => {
          api<{ data: { url: string } }>(`/vta/offers/${offerId}/preview-link`, { withCompany: true })
            .then((r) => window.open(r.data.url, "_blank", "noopener"))
            .catch((e) => setMsg(errText(e)));
        }}>Vista previa pública</button>
      )}
      {editing && (
        <div className="flex flex-wrap items-end gap-2 pt-1">
          <label>Dirección<input className="input mt-1 !w-56" placeholder="mi-empresa" value={slug} onChange={(e) => setSlug(e.target.value.toLowerCase())} /></label>
          <Button variant="primary" onClick={save}>Guardar</Button>
        </div>
      )}
      {msg && <p className="text-bad">{msg}</p>}
    </div>
  );
}

/** SCR-VTA-07: reembolso total o parcial de un pedido pagado; el total anula la matrícula y el certificado.
 *  docs/05 §4.10: si la empresa lo configuró, el reembolso queda por confirmar y lo confirma otra persona. */
type PendingRefund = { id: string; amount: number; seats: number | null; reason: string; requested_at: string; requested_by_name: string | null; mine: boolean };
type RefundResult = { status: string; enrollments_cancelled?: number; certificates_voided?: number };

export function RefundOrder({ row, onChanged }: { row: RecordRow; onChanged: () => void }) {
  // Céntimos exactos (docs/02 §9): lo que queda por devolver y la comparación no usan number.
  const left = sub(row.total as string | number | null, row.refunded_total as string | number | null);
  const [f, setF] = useState({ amount: left, reason: "" });
  const [msg, setMsg] = useState<{ text: string; ok: boolean } | null>(null);
  const [pending, setPending] = useState<PendingRefund | null>(null);
  const [rejecting, setRejecting] = useState<string | null>(null);
  const loadPending = useCallback(() => {
    api<{ data: PendingRefund | null }>(`/vta/orders/${row.id}/refund-request`, { withCompany: true }).then((r) => setPending(r.data)).catch(() => setPending(null));
  }, [row.id]);
  useEffect(() => { if (isPositive(left)) loadPending(); }, [left, loadPending]);
  // Devuelto todo: ya no hay nada que registrar, pero el aviso de lo que se acaba de hacer queda a la vista
  // (la ficha se recarga con el pedido «reembolsado» y, sin esto, el mensaje desaparecía al instante).
  if (!isPositive(left)) return msg ? <p role="status" className={`rounded-lg bg-bg px-3 py-2 text-sm ${msg.ok ? "text-ok" : "text-bad"}`}>{msg.text}</p> : null;
  const done = (r: RefundResult) => {
    if (r.status === "pending_confirmation") {
      setMsg({ ok: true, text: "Reembolso registrado: queda por confirmar. Otra persona con permiso de ventas debe confirmarlo para que se devuelva el dinero." });
      loadPending();
      return;
    }
    setMsg({ ok: true, text: r.status === "refunded"
      ? `Reembolso total registrado: ${r.enrollments_cancelled ?? 0} matrícula(s) cancelada(s) y ${r.certificates_voided ?? 0} certificado(s) anulado(s). La nota de crédito queda pendiente del proveedor de comprobantes.`
      : "Reembolso parcial registrado." });
    setPending(null);
    onChanged();
  };
  const go = async () => {
    if (!await confirmDialog(`¿Registrar el reembolso de ${formatSoles(f.amount)}?${cmp(f.amount, left) >= 0 ? " Se cancelará la matrícula y se anulará el certificado." : ""}`)) return;
    api<{ data: RefundResult }>(`/vta/orders/${row.id}/refund`, { method: "POST", withCompany: true, body: { amount: dec(f.amount), reason: f.reason } })
      .then((r) => done(r.data))
      .catch((e) => setMsg({ text: errText(e), ok: false }));
  };
  const confirmPending = async (p: PendingRefund) => {
    if (!await confirmDialog(`¿Confirmar el reembolso de ${formatSoles(p.amount)}? Se devolverá el dinero${cmp(p.amount, left) >= 0 ? ", se cancelará la matrícula y se anulará el certificado" : ""}.`)) return;
    api<{ data: RefundResult }>(`/vta/refund-requests/${p.id}/confirm`, { method: "POST", withCompany: true })
      .then((r) => done(r.data))
      .catch((e) => setMsg({ text: errText(e), ok: false }));
  };
  const rejectPending = (p: PendingRefund) =>
    api(`/vta/refund-requests/${p.id}/reject`, { method: "POST", withCompany: true, body: { reason: rejecting ?? "" } })
      .then(() => { setMsg({ ok: true, text: "Reembolso no confirmado: el pedido sigue igual." }); setRejecting(null); setPending(null); })
      .catch((e) => setMsg({ text: errText(e), ok: false }));
  return (
    <div className="space-y-2 rounded-lg bg-bg px-3 py-2 text-sm">
      <p className="font-semibold">Reembolso</p>
      {pending ? (
        <div className="space-y-2 rounded-lg bg-amber-soft px-3 py-2 text-amber-ink">
          <p>
            Reembolso por confirmar: <b>{formatSoles(pending.amount)}</b> · {pending.reason}. Lo registró {pending.requested_by_name ?? "otra persona"}.
          </p>
          {pending.mine ? (
            <p className="text-xs">Lo debe confirmar otra persona con permiso de ventas.</p>
          ) : rejecting === null ? (
            <div className="flex flex-wrap gap-2">
              <Button size="sm" variant="primary" onClick={() => confirmPending(pending)}>Confirmar reembolso</Button>
              <Button size="sm" onClick={() => setRejecting("")}>No confirmar</Button>
            </div>
          ) : (
            <div className="flex flex-wrap items-end gap-2">
              <label className="text-xs">Motivo<input className="input mt-1 !w-72" value={rejecting} onChange={(e) => setRejecting(e.target.value)} autoFocus /></label>
              <Button size="sm" disabled={rejecting.trim().length < 5} onClick={() => rejectPending(pending)}>No confirmar</Button>
              <Button size="sm" variant="ghost" onClick={() => setRejecting(null)}>Volver</Button>
            </div>
          )}
        </div>
      ) : (
        <>
          <p className="text-xs text-muted">Queda por devolver {formatSoles(left)}. Haz la devolución por el mismo medio del pago y regístrala aquí.</p>
          <div className="flex flex-wrap items-end gap-2">
            <label className="text-xs">Importe (S/)<input className="input mt-1 !w-28" inputMode="decimal" value={f.amount} onChange={(e) => setF({ ...f, amount: e.target.value })} /></label>
            <label className="text-xs">Motivo<input className="input mt-1 !w-72" value={f.reason} onChange={(e) => setF({ ...f, reason: e.target.value })} /></label>
            <Button size="sm" onClick={go}>Registrar reembolso</Button>
          </div>
        </>
      )}
      {msg && <p className={msg.ok ? "text-ok" : "text-bad"}>{msg.text}</p>}
      {row.status === "paid" && <RetryDelivery id={row.id} onChanged={onChanged} />}
    </div>
  );
}

/** RN-VTA-13: si el pago quedó confirmado pero falta la matrícula o los cupos, se reintenta sin duplicar lo ya entregado. */
function RetryDelivery({ id, onChanged }: { id: string; onChanged: () => void }) {
  const [msg, setMsg] = useState<{ text: string; ok: boolean } | null>(null);
  const go = () =>
    api<{ data: { created: number } }>(`/vta/orders/${id}/retry-delivery`, { method: "POST", withCompany: true })
      .then((r) => {
        setMsg({ text: r.data.created > 0 ? `Listo: se creó lo que faltaba (${r.data.created}).` : "Este pedido ya tiene su matrícula o sus cupos: no faltaba nada.", ok: true });
        if (r.data.created > 0) onChanged();
      })
      .catch((e) => setMsg({ text: errText(e), ok: false }));
  return (
    <div className="flex flex-wrap items-center gap-2 border-t border-line pt-2 text-xs">
      <span className="text-muted">¿Pagado y sin matrícula o cupos?</span>
      <Button size="sm" onClick={go}>Crear lo que falta</Button>
      {msg && <span className={msg.ok ? "text-ok" : "text-bad"}>{msg.text}</span>}
    </div>
  );
}

type Assignment = { id: string; status: string; first_name: string; last_name: string; email: string; document_last4: string; enrollment_status: string | null; progress_pct: number | null; passed: boolean | null };
type Seats = { license: { seats: number; used: number; status: string }; assignments: Assignment[] };

/** SCR-VTA-08/19: cupos de una empresa compradora: asignar por documento y correo, liberar si no inició, avance de cada uno. */
export function LicenseSeats({ row }: { row: RecordRow }) {
  const [d, setD] = useState<Seats | null>(null);
  const [f, setF] = useState({ document_type: "DNI", document_number: "", first_name: "", last_name: "", email: "" });
  const [msg, setMsg] = useState<{ text: string; ok: boolean } | null>(null);
  const [tick, setTick] = useState(0);
  useEffect(() => {
    api<{ data: Seats }>(`/vta/licenses/${row.id}/assignments`, { withCompany: true }).then((r) => setD(r.data)).catch(() => setD(null));
  }, [row.id, tick]);
  const once = useSingleFlight();
  if (!d) return null;
  const assign = () => once.run(() => api(`/vta/licenses/${row.id}/assignments`, { method: "POST", withCompany: true, body: f })
    .then(() => { setF({ ...f, document_number: "", first_name: "", last_name: "", email: "" }); setMsg({ text: "Cupo asignado y persona matriculada.", ok: true }); setTick((t) => t + 1); })
    .catch((e) => setMsg({ text: errText(e), ok: false })));
  const release = async (id: string) => {
    const reason = await promptDialog("Motivo para liberar el cupo");
    if (!reason) return;
    api(`/vta/license-assignments/${id}/release`, { method: "POST", withCompany: true, body: { reason } })
      .then(() => { setMsg({ text: "Cupo liberado.", ok: true }); setTick((t) => t + 1); })
      .catch((e) => setMsg({ text: errText(e), ok: false }));
  };
  const free = d.license.seats - d.license.used;
  const input = (k: keyof typeof f, label: string, w = "!w-40") => (
    <label className="text-xs">{label}<input className={`input mt-1 ${w}`} value={f[k]} onChange={(e) => setF({ ...f, [k]: e.target.value })} /></label>
  );
  return (
    <section className="space-y-2 rounded-xl border border-line px-4 py-3 text-sm">
      <p className="font-semibold">Cupos: {d.license.used} asignados de {d.license.seats} · {free} disponibles</p>
      {free > 0 && d.license.status === "active" && (
        <div className="flex flex-wrap items-end gap-2">
          {input("first_name", "Nombres")}{input("last_name", "Apellidos")}{input("document_number", "DNI", "!w-28")}{input("email", "Correo", "!w-52")}
          <Button size="sm" variant="primary" loading={once.busy} onClick={assign}>Asignar cupo</Button>
        </div>
      )}
      {free > 0 && d.license.status === "active" && <SeatsImport licenseId={String(row.id)} onSaved={() => setTick((t) => t + 1)} />}
      {d.assignments.length > 0 && (
        <ul className="divide-y divide-line">{d.assignments.map((a) => (
          <li key={a.id} className="flex flex-wrap items-center justify-between gap-2 py-1.5">
            <span>{a.first_name} {a.last_name} · ***{a.document_last4} · {a.status === "released" ? "Liberado" : a.passed ? "Aprobado" : a.status === "completed" ? "Completado" : `Avance ${Math.round(Number(a.progress_pct ?? 0))} %`}</span>
            {a.status === "assigned" && a.enrollment_status === "enrolled" && Number(a.progress_pct ?? 0) === 0 && (
              <button type="button" className="text-xs text-muted underline" onClick={() => release(a.id)}>Liberar</button>
            )}
          </li>
        ))}</ul>
      )}
      {msg && <p className={msg.ok ? "text-ok" : "text-bad"}>{msg.text}</p>}
    </section>
  );
}

type SeatRow = { row: number; name: string; document: string; email: string; action: "assign" | "assigned" | "error"; errors: string[] };

/** SCR-VTA-19 «importar Excel»: revisa el archivo (datos, repetidos, cupos que quedan) y asigna las filas válidas. */
function SeatsImport({ licenseId, onSaved }: { licenseId: string; onSaved: () => void }) {
  const [file, setFile] = useState<File | null>(null);
  const [res, setRes] = useState<{ applied: boolean; saved: number; seats_left: number; rows: SeatRow[] } | null>(null);
  const [msg, setMsg] = useState<{ ok: boolean; text: string } | null>(null);
  const [busy, setBusy] = useState(false);
  const send = async (apply: boolean) => {
    if (!file) return;
    setBusy(true);
    setMsg(null);
    try {
      const body = new FormData();
      body.append("file", file);
      if (apply) body.append("apply", "1");
      const headers: Record<string, string> = { Accept: "application/json" };
      const t = session.getToken();
      const c = session.getCompanyId();
      if (t) headers.Authorization = `Bearer ${t}`;
      if (c) headers["X-Company-Id"] = c;
      const r = await fetch(`${API_URL}/api/v1/vta/licenses/${licenseId}/assignments/import`, { method: "POST", headers, body });
      const data = await r.json().catch(() => ({}));
      if (!r.ok) { setMsg({ ok: false, text: data.detail ?? data.title ?? "No se pudo leer el archivo." }); return; }
      setRes(data.data);
      if (apply) { setMsg({ ok: true, text: `Se asignaron ${data.data.saved} cupo(s).` }); onSaved(); }
    } finally {
      setBusy(false);
    }
  };
  const ready = res && !res.applied ? res.rows.filter((r) => r.action === "assign").length : 0;
  return (
    <details className="rounded-lg border border-line">
      <summary className="cursor-pointer px-3 py-2 text-xs font-semibold">Asignar varios desde Excel</summary>
      <div className="space-y-2 border-t border-line p-3 text-xs">
        <div className="flex flex-wrap items-center gap-2">
          <Button size="sm" icon="download" onClick={() => downloadFile(`/vta/licenses/${licenseId}/assignments/template.xlsx`, "asignar-cupos.xlsx")}>Plantilla</Button>
          <input type="file" accept=".xlsx,.csv" aria-label="Archivo de cupos (Excel o CSV)" onChange={(e) => { setFile(e.target.files?.[0] ?? null); setRes(null); setMsg(null); }} />
          <Button size="sm" disabled={!file || busy} onClick={() => void send(false)}>Revisar</Button>
        </div>
        {res && (
          <>
            <ul className="divide-y divide-line">{res.rows.map((r) => (
              <li key={r.row} className="py-1">
                Fila {r.row}: {r.name} · {r.document} · {r.email} · <b className={r.action === "error" ? "text-bad" : "text-ok"}>{r.action === "error" ? "Con error" : r.action === "assigned" ? "Asignado" : "Se asignará"}</b>
                {r.errors.length > 0 && <span className="block text-bad">{r.errors.join(" ")}</span>}
              </li>
            ))}</ul>
            {!res.applied && <Button size="sm" variant="primary" disabled={!ready || busy} onClick={() => void send(true)}>Asignar {ready} cupo(s)</Button>}
          </>
        )}
        {msg && <p className={msg.ok ? "text-ok" : "text-bad"}>{msg.text}</p>}
      </div>
    </details>
  );
}

type Dash = {
  from: string; to: string; sales: number; paid: number; pending: number; refunded: number; expired: number; refunded_amount: number; average_ticket: number;
  seats_sold: number; seats_assigned: number; top_courses: { title: string; units: number; amount: number }[]; coupons: { code: string; uses: number; discount: number }[];
};
const soles = (n: number) => `S/ ${Number(n).toLocaleString("es-PE", { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;

/** SCR-VTA-01 y 20: panel de ventas del periodo y reporte en Excel. */
export function VtaDashboard() {
  const today = limaToday();
  const [p, setP] = useState({ from: `${today.slice(0, 8)}01`, to: today });
  const [d, setD] = useState<Dash | null>(null);
  const [err, setErr] = useState<string | null>(null);
  useEffect(() => {
    api<{ data: Dash }>(`/vta/dashboard?from=${p.from}&to=${p.to}`, { withCompany: true }).then((r) => { setD(r.data); setErr(null); }).catch((e) => setErr(errText(e)));
  }, [p.from, p.to]);
  const download = async () => {
    const { session } = await import("@/lib/session");
    const { API_URL } = await import("@/lib/api");
    const res = await fetch(`${API_URL}/api/v1/vta/reports.xlsx?from=${p.from}&to=${p.to}`, { headers: { Authorization: `Bearer ${session.getToken() ?? ""}`, "X-Company-Id": session.getCompanyId() ?? "" } });
    if (!res.ok) { setErr("No se pudo descargar el reporte."); return; }
    const url = URL.createObjectURL(await res.blob());
    const a = document.createElement("a");
    a.href = url;
    a.download = `ventas-cursos-${p.from}-${p.to}.xlsx`;
    a.click();
    URL.revokeObjectURL(url);
  };
  if (err && !d) return null;
  const kpi = (label: string, value: string, sub?: string) => (
    <div className="rounded-xl border border-line bg-surface px-4 py-3"><p className="text-xs text-muted">{label}</p><p className="text-xl font-bold">{value}</p>{sub && <p className="text-xs text-muted">{sub}</p>}</div>
  );
  return (
    <section className="space-y-3">
      <div className="flex flex-wrap items-end justify-between gap-2">
        <h2 className="font-display text-lg font-semibold">Panel de ventas</h2>
        <div className="flex flex-wrap items-end gap-2 text-xs">
          <label>Desde<input type="date" className="input mt-1 !w-36" value={p.from} onChange={(e) => setP({ ...p, from: e.target.value })} /></label>
          <label>Hasta<input type="date" className="input mt-1 !w-36" value={p.to} onChange={(e) => setP({ ...p, to: e.target.value })} /></label>
          <Button size="sm" onClick={download}>Reporte en Excel</Button>
          <Button size="sm" onClick={() => downloadFile("/vta/seats.xlsx", "cupos-por-empresa.xlsx").catch((e) => setErr(errText(e)))}>Cupos por empresa compradora (Excel)</Button>
        </div>
      </div>
      {d && (
        <>
          <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
            {kpi("Ventas del periodo", soles(d.sales), d.refunded_amount ? `Reembolsado ${soles(d.refunded_amount)}` : undefined)}
            {kpi("Pedidos pagados", String(d.paid), `Ticket promedio ${soles(d.average_ticket)}`)}
            {kpi("Pendientes de pago", String(d.pending), `${d.expired} vencidos · ${d.refunded} con reembolso`)}
            {kpi("Cupos para empresas", `${d.seats_assigned} / ${d.seats_sold}`, "Asignados / vendidos")}
          </div>
          <div className="grid gap-3 text-sm lg:grid-cols-2">
            <div className="rounded-xl border border-line bg-surface px-4 py-3">
              <p className="font-semibold">Cursos más vendidos</p>
              {d.top_courses.length === 0 ? <p className="text-muted">Sin ventas en el periodo.</p> : <ul>{d.top_courses.map((c) => <li key={c.title}>{c.title} · {Number(c.units)} · {soles(c.amount)}</li>)}</ul>}
            </div>
            <div className="rounded-xl border border-line bg-surface px-4 py-3">
              <p className="font-semibold">Cupones usados</p>
              {d.coupons.length === 0 ? <p className="text-muted">Ningún cupón usado en el periodo.</p> : <ul>{d.coupons.map((c) => <li key={c.code}>{c.code} · {Number(c.uses)} usos · descuento {soles(c.discount)}</li>)}</ul>}
            </div>
          </div>
          <VtaConversion from={p.from} to={p.to} />
        </>
      )}
    </section>
  );
}

type Conv = {
  orders: { id: string; order_number: string; paid_at: string | null; buyer: string; buyer_ruc: string | null; course: string; source: string; campaign: string | null; amount: number }[];
  campaigns: { offer: string; sent_on: string; sent: number; viewed: number; clicked: number; converted: number; orders: number; amount: number; conversion_pct: number | null }[];
  companies: { ruc: string; name: string | null; recommendations: number; converted: number; orders: number; amount: number; conversion_pct: number | null }[];
};

/** M-VTA §11: conversión de recomendaciones y campañas en ventas, por pedido, campaña y empresa compradora. */
function VtaConversion({ from, to }: { from: string; to: string }) {
  const [c, setC] = useState<Conv | null>(null);
  const [tab, setTab] = useState<"orders" | "campaigns" | "companies">("orders");
  const [err, setErr] = useState<string | null>(null);
  useEffect(() => {
    api<{ data: Conv }>(`/vta/conversion?from=${from}&to=${to}`, { withCompany: true }).then((r) => { setC(r.data); setErr(null); }).catch((e) => setErr(errText(e)));
  }, [from, to]);
  if (!c) return err ? <p className="text-sm text-bad">{err}</p> : null;
  const pct = (v: number | null) => (v == null ? "—" : `${v}%`);
  const head = (cols: string[]) => <thead className="text-xs text-muted"><tr>{cols.map((h) => <th key={h} className="py-1 pr-3 font-semibold">{h}</th>)}</tr></thead>;
  return (
    <div className="space-y-2 rounded-xl border border-line bg-surface px-4 py-3 text-sm">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <p className="font-semibold">Conversión de recomendaciones y campañas</p>
        <div className="flex flex-wrap gap-1">
          {([["orders", "Por pedido"], ["campaigns", "Por campaña"], ["companies", "Por empresa compradora"]] as const).map(([v, l]) => (
            <button key={v} type="button" aria-pressed={tab === v} onClick={() => setTab(v)}
              className={`rounded-md px-2 py-1 text-xs font-semibold ${tab === v ? "bg-brand text-white" : "text-muted hover:text-fg"}`}>{l}</button>
          ))}
          <Button size="sm" onClick={() => downloadFile(`/vta/conversion.xlsx?from=${from}&to=${to}`, `conversion-ventas-${from}-${to}.xlsx`).catch((e) => setErr(errText(e)))}>Excel</Button>
        </div>
      </div>
      {err && <p className="text-bad">{err}</p>}
      <div className="overflow-x-auto">
        {tab === "orders" && (c.orders.length === 0 ? <p className="text-muted">Ningún pedido atribuido a una recomendación en el periodo.</p> : (
          <table className="w-full min-w-[640px] text-left">{head(["Pedido", "Comprador", "Curso", "Recomendación", "Campaña", "Vendido"])}
            <tbody className="divide-y divide-line">{c.orders.map((o) => (
              <tr key={o.id}><td className="py-1 pr-3">{o.order_number}</td><td className="pr-3">{o.buyer}{o.buyer_ruc ? <span className="block text-xs text-muted">RUC {o.buyer_ruc}</span> : null}</td>
                <td className="pr-3">{o.course}</td><td className="pr-3">{o.source}</td><td className="pr-3">{o.campaign ?? "—"}</td><td className="pr-3">{soles(o.amount)}</td></tr>
            ))}</tbody>
          </table>
        ))}
        {tab === "campaigns" && (c.campaigns.length === 0 ? <p className="text-muted">Sin campañas en el periodo.</p> : (
          <table className="w-full min-w-[640px] text-left">{head(["Oferta", "Envío", "Enviadas", "Vistas", "Con clic", "Convertidas", "Pedidos", "Vendido", "Tasa"])}
            <tbody className="divide-y divide-line">{c.campaigns.map((x, i) => (
              <tr key={i}><td className="py-1 pr-3">{x.offer}</td><td className="pr-3">{x.sent_on.split("-").reverse().join("/")}</td><td className="pr-3">{x.sent}</td><td className="pr-3">{x.viewed}</td>
                <td className="pr-3">{x.clicked}</td><td className="pr-3">{x.converted}</td><td className="pr-3">{x.orders}</td><td className="pr-3">{soles(x.amount)}</td><td className="pr-3 font-semibold">{pct(x.conversion_pct)}</td></tr>
            ))}</tbody>
          </table>
        ))}
        {tab === "companies" && (c.companies.length === 0 ? <p className="text-muted">Sin recomendaciones a empresas compradoras en el periodo.</p> : (
          <table className="w-full min-w-[560px] text-left">{head(["Empresa", "RUC", "Recomendaciones", "Convertidas", "Pedidos", "Vendido", "Tasa"])}
            <tbody className="divide-y divide-line">{c.companies.map((x) => (
              <tr key={x.ruc}><td className="py-1 pr-3">{x.name ?? "—"}</td><td className="pr-3">{x.ruc}</td><td className="pr-3">{x.recommendations}</td><td className="pr-3">{x.converted}</td>
                <td className="pr-3">{x.orders}</td><td className="pr-3">{soles(x.amount)}</td><td className="pr-3 font-semibold">{pct(x.conversion_pct)}</td></tr>
            ))}</tbody>
          </table>
        ))}
      </div>
    </div>
  );
}

type Reach = { base: number; without_consent: number; already_have: number; without_contact?: number; over_limit?: number; reach: number; whatsapp_ready?: boolean; created?: number; sent?: number };

/**
 * SCR-VTA-14 / RN-VTA-22: campaña de recomendación por correo o WhatsApp a quienes aprobaron un curso, recibieron cupos o tienen
 * un perfil similar; vista previa del alcance sin quienes no aceptaron publicidad, ya tienen el curso o llegaron al límite de envíos.
 */
export function VtaCampaign() {
  const [offers, setOffers] = useState<{ id: string; title: string }[]>([]);
  const [courses, setCourses] = useState<{ id: string; title: string }[]>([]);
  const [f, setF] = useState({ course_offer_id: "", audience: "passed_course", base_course_id: "", message: "", channel: "email", max_sends_per_person: "1", send_period_days: "30" });
  const [prev, setPrev] = useState<Reach | null>(null);
  const [msg, setMsg] = useState<string | null>(null);
  useEffect(() => {
    api<{ data: { id: string; title: string }[] }>("/records/VTA/course_offers?f[status]=published&per_page=100", { withCompany: true }).then((r) => setOffers(r.data)).catch(() => setOffers([]));
    api<{ data: { id: string; title: string }[] }>("/records/AUL/courses?per_page=200", { withCompany: true }).then((r) => setCourses(r.data)).catch(() => setCourses([]));
  }, []);
  const once = useSingleFlight();
  const run = (send: boolean) => once.run(() => {
    setMsg(null);
    const body = { ...f, base_course_id: f.audience === "similar_profile" ? null : f.base_course_id, max_sends_per_person: Number(f.max_sends_per_person) || 1, send_period_days: Number(f.send_period_days) || 30, send };
    return api<{ data: Reach }>("/vta/campaigns", { method: "POST", withCompany: true, body }).then((r) => setPrev(r.data)).catch((e) => setMsg(errText(e)));
  });
  if (offers.length === 0) return null;
  return (
    <details className="rounded-xl border border-line bg-surface">
      <summary className="cursor-pointer px-4 py-3 text-sm font-semibold">Campaña de recomendación</summary>
      <div className="space-y-2 border-t border-line p-4 text-sm">
        <div className="flex flex-wrap items-end gap-2">
          <label className="text-xs">Curso que se recomienda
            <select className="input mt-1 !w-56" value={f.course_offer_id} onChange={(e) => { setF({ ...f, course_offer_id: e.target.value }); setPrev(null); }}>
              <option value="">Elige…</option>{offers.map((o) => <option key={o.id} value={o.id}>{o.title}</option>)}
            </select>
          </label>
          <label className="text-xs">A quiénes
            <select className="input mt-1 !w-64" value={f.audience} onChange={(e) => { setF({ ...f, audience: e.target.value }); setPrev(null); }}>
              <option value="passed_course">Aprobaron el curso base</option><option value="license_buyers">Recibieron cupos de empresas para el curso base</option>
              <option value="similar_profile">Perfil similar (comparten cursos con quienes ya lo tomaron)</option>
            </select>
          </label>
          {f.audience !== "similar_profile" && <label className="text-xs">Curso base
            <select className="input mt-1 !w-56" value={f.base_course_id} onChange={(e) => { setF({ ...f, base_course_id: e.target.value }); setPrev(null); }}>
              <option value="">Elige…</option>{courses.map((c) => <option key={c.id} value={c.id}>{c.title}</option>)}
            </select>
          </label>}
          <label className="text-xs">Canal
            <select className="input mt-1 !w-36" value={f.channel} onChange={(e) => { setF({ ...f, channel: e.target.value }); setPrev(null); }}>
              <option value="email">Correo</option><option value="whatsapp">WhatsApp</option>
            </select>
          </label>
          <label className="text-xs">Máximo de envíos por persona
            <input className="input mt-1 !w-20" inputMode="numeric" value={f.max_sends_per_person} onChange={(e) => { setF({ ...f, max_sends_per_person: e.target.value.replace(/\D/g, "") }); setPrev(null); }} />
          </label>
          <label className="text-xs">cada (días)
            <input className="input mt-1 !w-20" inputMode="numeric" value={f.send_period_days} onChange={(e) => { setF({ ...f, send_period_days: e.target.value.replace(/\D/g, "") }); setPrev(null); }} />
          </label>
        </div>
        <label className="block text-xs">Mensaje (opcional)<input className="input mt-1" value={f.message} onChange={(e) => setF({ ...f, message: e.target.value })} /></label>
        <div className="flex gap-2">
          <Button size="sm" onClick={() => run(false)}>Ver alcance</Button>
          {prev && prev.reach + (prev.over_limit ?? 0) > 0 && prev.sent === undefined && (f.channel === "email" || prev.whatsapp_ready) && (
            <Button size="sm" variant="primary" loading={once.busy} onClick={() => run(true)}>{f.channel === "email" ? "Enviar por correo" : "Enviar por WhatsApp"}</Button>
          )}
        </div>
        {prev && (
          <p className="text-muted">
            Base {prev.base} · sin consentimiento de publicidad {prev.without_consent} · ya tienen el curso {prev.already_have}
            {prev.without_contact ? ` · sin ${f.channel === "email" ? "correo" : "celular"} ${prev.without_contact}` : ""}
            {prev.over_limit ? ` · llegaron al límite de envíos ${prev.over_limit} (lo verán solo en su portal)` : ""} · <b className="text-fg">llega a {prev.reach}</b>
            {prev.sent !== undefined ? ` · enviados ${prev.sent}` : ""}
          </p>
        )}
        {f.channel === "whatsapp" && prev && prev.whatsapp_ready === false && (
          <p className="text-xs text-muted">WhatsApp no está configurado en Proveedores y claves: por ahora la campaña solo puede salir por correo.</p>
        )}
        <p className="text-xs text-muted">Cada mensaje lleva el enlace para darse de baja.</p>
        {msg && <p className="text-bad">{msg}</p>}
      </div>
    </details>
  );
}

type Portal = {
  recommendations: { id: string; message: string; course_id: string; title: string; hours: number | null; offer_slug: string | null }[];
  company_slug: string | null;
  learner: { first_name: string; last_name: string; email: string; document: string; marketing_consent: boolean; data_consent_at: string | null } | null;
  certificates: { id: string; certificate_code: string; course_title: string; issued_on: string; expires_on: string | null; status: string }[];
  orders: { id: string; order_number: string; created_at: string; status: string; total: number; refunded_total: number; items: string | null }[];
  licenses: { id: string; license_code: string; title: string; seats_purchased: number; seats_used: number; expires_at: string | null; status: string }[];
};
const ORDER_ST: Record<string, string> = {
  draft: "Borrador", pending_payment: "Pendiente de pago", paid: "Pagado", fulfilled: "Entregado", expired: "Vencido", cancelled: "Anulado", failed: "Pago rechazado",
  partially_refunded: "Reembolso parcial", refunded: "Reembolsado",
};


/** SCR-VTA-18/19: portal del participante externo: certificados, pedidos, datos y consentimientos, y cupos si representa a una empresa. */
export function VtaPortal() {
  const [d, setD] = useState<Portal | null>(null);
  const [msg, setMsg] = useState<string | null>(null);
  useEffect(() => {
    api<{ data: Portal }>("/vta/portal", { withCompany: true }).then((r) => setD(r.data)).catch((e) => setMsg(errText(e)));
  }, []);
  if (!d) return <p className="text-sm text-muted">{msg ?? "Cargando…"}</p>;
  const consent = (v: boolean) =>
    api("/vta/portal/consents", { method: "PUT", withCompany: true, body: { marketing_consent: v } })
      .then(() => setD({ ...d, learner: d.learner && { ...d.learner, marketing_consent: v } })).catch((e) => setMsg(errText(e)));
  const box = "space-y-2 rounded-xl border border-line bg-surface px-4 py-3 text-sm";
  return (
    <div className="space-y-4">
      <p className="text-sm text-muted">Tus cursos están en <Link href="/m/aul" className="font-semibold text-brand underline">Aula virtual</Link>.</p>
      {d.recommendations.length > 0 && (
        <section className="space-y-2">
          <h2 className="font-display text-lg font-semibold">Recomendados para ti</h2>
          <div className="grid gap-3 sm:grid-cols-2">
            {d.recommendations.map((r) => (
              <article key={r.id} className="space-y-2 rounded-xl border border-line bg-surface p-4 text-sm">
                <p className="font-semibold">{r.title}{r.hours ? <span className="font-normal text-muted"> · {Number(r.hours)} h</span> : null}</p>
                <p className="text-muted">{r.message}</p>
                <div className="flex flex-wrap gap-3">
                  {r.offer_slug && d.company_slug && (
                    <a href={`/cursos/${d.company_slug}/${r.offer_slug}`} className="font-semibold text-brand underline"
                      onClick={() => { void api(`/vta/portal/recommendations/${r.id}`, { method: "POST", withCompany: true, body: { action: "click" } }).catch(() => undefined); }}>Ver curso y comprar</a>
                  )}
                  <button type="button" className="text-muted underline" onClick={async () => {
                    const reason = await promptDialog("¿Por qué no te interesa?", { detail: "Es opcional.", optional: true });
                    if (reason === null) return;
                    void api(`/vta/portal/recommendations/${r.id}`, { method: "POST", withCompany: true, body: { action: "dismiss", reason } })
                      .then(() => setD({ ...d, recommendations: d.recommendations.filter((x) => x.id !== r.id) })).catch((e) => setMsg(errText(e)));
                  }}>No me interesa</button>
                </div>
              </article>
            ))}
          </div>
        </section>
      )}
      {d.licenses.length > 0 && (
        <section className="space-y-2">
          <h2 className="font-display text-lg font-semibold">Cupos de tu empresa</h2>
          {d.licenses.map((l) => (
            <div key={l.id} className="space-y-1">
              <p className="text-sm font-semibold">{l.title} · {l.license_code}{l.expires_at ? ` · asignar hasta el ${new Date(l.expires_at).toLocaleDateString("es-PE")}` : ""}</p>
              <LicenseSeats row={{ id: l.id } as RecordRow} />
            </div>
          ))}
        </section>
      )}
      <section className={box}>
        <p className="font-semibold">Mis certificados</p>
        {d.certificates.length === 0 ? <p className="text-muted">Aún no tienes certificados.</p> : (
          <ul className="divide-y divide-line">{d.certificates.map((c) => (
            <li key={c.id} className="flex flex-wrap items-center justify-between gap-2 py-1.5">
              <span>{c.course_title} · {c.certificate_code} · {new Date(c.issued_on).toLocaleDateString("es-PE")}{c.status === "expired" ? " · vencido" : ""}</span>
              <a href={`/imprimir/certificado/${c.id}`} target="_blank" rel="noreferrer" className="text-brand underline">Ver</a>
            </li>
          ))}</ul>
        )}
      </section>
      <section className={box}>
        <p className="font-semibold">Mis pedidos</p>
        {d.orders.length === 0 ? <p className="text-muted">Aún no tienes pedidos.</p> : (
          <ul className="divide-y divide-line">{d.orders.map((o) => (
            <li key={o.id} className="py-1.5">{o.order_number} · {o.items ?? ""} · {soles(Number(o.total))} · {ORDER_ST[o.status] ?? o.status}{Number(o.refunded_total) > 0 ? ` · reembolsado ${soles(Number(o.refunded_total))}` : ""}</li>
          ))}</ul>
        )}
        <p className="text-xs text-muted">Los comprobantes electrónicos se mostrarán aquí cuando la empresa active su proveedor de comprobantes.</p>
      </section>
      {d.learner && (
        <section className={box}>
          <p className="font-semibold">Mis datos</p>
          <p>{d.learner.first_name} {d.learner.last_name} · {d.learner.email} · documento {d.learner.document}</p>
          <label className="flex items-center gap-2"><input type="checkbox" checked={d.learner.marketing_consent} onChange={(e) => consent(e.target.checked)} /> Acepto recibir información de otros cursos por correo o WhatsApp (puedes quitarlo cuando quieras)</label>
        </section>
      )}
      {d.learner && <LearnerArco />}
      {msg && <p className="text-sm text-bad">{msg}</p>}
    </div>
  );
}

type Arco = { id: string; request_type: string; received_at: string; due_on: string; status: string; resolution: string | null };
const ARCO_TYPES: [string, string][] = [["access", "Acceso: saber qué datos tienen de mí"], ["rectification", "Rectificación: corregir un dato"], ["cancellation", "Cancelación: eliminar mis datos"], ["opposition", "Oposición: que dejen de usar mis datos para algo"], ["portability", "Portabilidad: recibir mis datos"]];
const ARCO_ST: Record<string, string> = { received: "Recibida", in_review: "En revisión", extension_requested: "Plazo ampliado", resolved: "Atendida", rejected: "Denegada", withdrawn: "Retirada" };

/** M-VTA RN-VTA-19: el participante descarga sus datos y ejerce sus derechos ARCO desde su portal. */
function LearnerArco() {
  const [rows, setRows] = useState<Arco[]>([]);
  const [f, setF] = useState({ request_type: "access", description: "" });
  const [msg, setMsg] = useState<{ text: string; ok: boolean } | null>(null);
  const [busy, setBusy] = useState(false);
  const load = () => api<{ data: Arco[] }>("/vta/portal/arco", { withCompany: true }).then((r) => setRows(r.data)).catch(() => undefined);
  useEffect(() => { load(); }, []);
  const send = async () => {
    setBusy(true);
    setMsg(null);
    try {
      const r = await api<{ data: { due_on: string } }>("/vta/portal/arco", { method: "POST", withCompany: true, body: f });
      setMsg({ text: `Solicitud enviada. La empresa debe responderte hasta el ${new Date(r.data.due_on + "T12:00:00").toLocaleDateString("es-PE")}.`, ok: true });
      setF({ ...f, description: "" });
      load();
    } catch (e) {
      setMsg({ text: errText(e), ok: false });
    } finally {
      setBusy(false);
    }
  };
  return (
    <section className="space-y-3 rounded-xl border border-line bg-surface px-4 py-3 text-sm">
      <p className="font-semibold">Mis derechos sobre mis datos (ARCO)</p>
      <p className="text-xs text-muted">Puedes descargar los datos que la empresa tiene de ti o pedirle que los corrija, los elimine o deje de usarlos. La empresa te responde dentro del plazo legal.</p>
      <Button size="sm" icon="download" onClick={() => downloadFile("/vta/portal/my-data.xlsx", "mis-datos.xlsx").catch((e) => setMsg({ text: errText(e), ok: false }))}>Descargar mis datos (Excel)</Button>
      <div className="grid gap-2 sm:grid-cols-[16rem_1fr]">
        <label className="text-xs font-semibold text-muted">Qué quieres hacer
          <select className="input mt-1" value={f.request_type} onChange={(e) => setF({ ...f, request_type: e.target.value })}>
            {ARCO_TYPES.map(([v, l]) => <option key={v} value={v}>{l}</option>)}
          </select>
        </label>
        <label className="text-xs font-semibold text-muted">Detalle
          <textarea className="input mt-1" rows={2} maxLength={2000} value={f.description} placeholder="Ej.: mi apellido está mal escrito, es Quispe" onChange={(e) => setF({ ...f, description: e.target.value })} />
        </label>
      </div>
      <Button size="sm" loading={busy} onClick={send}>Enviar solicitud</Button>
      {msg && <p role="status" className={`text-sm ${msg.ok ? "text-ok" : "text-bad"}`}>{msg.text}</p>}
      {rows.length > 0 && (
        <ul className="divide-y divide-line">
          {rows.map((r) => (
            <li key={r.id} className="py-1.5">
              {ARCO_TYPES.find(([v]) => v === r.request_type)?.[1].split(":")[0] ?? r.request_type} · {new Date(r.received_at).toLocaleDateString("es-PE")} · {ARCO_ST[r.status] ?? r.status}
              {r.status === "received" || r.status === "in_review" ? ` · respuesta hasta el ${new Date(r.due_on + "T12:00:00").toLocaleDateString("es-PE")}` : ""}
              {r.resolution && <span className="block text-xs text-muted">Respuesta: {r.resolution}</span>}
            </li>
          ))}
        </ul>
      )}
    </section>
  );
}

/** SCR-VTA-09: exportar los datos de un participante externo para atender su solicitud ARCO. */
export function LearnerExport({ row }: { row: RecordRow }) {
  const [msg, setMsg] = useState<string | null>(null);
  return (
    <div className="flex flex-wrap items-center gap-2">
      <Button size="sm" icon="download" onClick={() => downloadFile(`/vta/learners/${row.id}/export.xlsx`, "datos-participante.xlsx").catch((e) => setMsg(errText(e)))}>Exportar sus datos (solicitud ARCO)</Button>
      {msg && <span className="text-xs text-bad">{msg}</span>}
    </div>
  );
}
