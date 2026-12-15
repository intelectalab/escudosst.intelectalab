"use client";

// SCR-VTA-16 (formulario de la pasarela) y SCR-VTA-17 (resultado del pago) del catálogo público de cursos.
// El estado se confirma en el servidor (webhook o consulta a la pasarela), nunca por esta página; nunca se muestran ni
// se piden datos de tarjeta aquí: los captura el formulario de la pasarela. Sin pasarela conectada, la empresa indica cómo pagar.

import { useCallback, useEffect, useState } from "react";
import { soles } from "@/lib/courseCatalog";
import { shieldFields } from "@/lib/formShield";

const API = process.env.NEXT_PUBLIC_API_URL ?? "http://localhost:8000";

type Checkout = { provider: string; label?: string; tokens?: { token: string; label: string }[] };
type State = {
  order_number: string; total: number; status: string; expires_at: string | null;
  state: "paid" | "pending_confirmation" | "awaiting_payment" | "rejected" | "closed";
  online_payment: { available: boolean; message?: string; label?: string; provider?: string; test_mode?: boolean; checkout?: Checkout };
  can_simulate: boolean; charge_message?: string | null;
};

export function OrderPayment({ catalog, number, paymentKey, company }: { catalog: string; number: string; paymentKey: string; company: string }) {
  const [s, setS] = useState<State | null>(null);
  const [msg, setMsg] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const base = `${API}/api/v1/public/courses/${encodeURIComponent(catalog)}/orders/${encodeURIComponent(number)}`;

  const call = useCallback(async (path: string, body?: unknown) => {
    const res = await fetch(`${base}${path}`, body
      ? { method: "POST", headers: { Accept: "application/json", "Content-Type": "application/json" }, body: JSON.stringify(body) }
      : { headers: { Accept: "application/json" }, cache: "no-store" });
    const j = await res.json().catch(() => ({}));
    if (!res.ok) throw new Error(res.status === 404 ? "No encontramos ese pedido." : res.status === 429 ? "Hiciste varios intentos seguidos. Espera un momento." : (j.detail ?? "No pudimos consultar el pedido."));
    return j.data as State;
  }, [base]);

  const refresh = useCallback(() => call(`?key=${encodeURIComponent(paymentKey)}`).then((d) => { setS(d); setMsg(null); }).catch((e: Error) => setMsg(e.message)), [call, paymentKey]);
  useEffect(() => { void refresh(); }, [refresh]);
  // Mientras el pago está pendiente de confirmación se vuelve a consultar cada 10 segundos.
  useEffect(() => {
    if (s?.state !== "pending_confirmation") return;
    const t = setInterval(() => void refresh(), 10000);
    return () => clearInterval(t);
  }, [s?.state, refresh]);

  const pay = (token: string) => {
    setBusy(true);
    shieldFields().then((sh) => call("/pay", { key: paymentKey, token, ...sh })).then((d) => { setS(d); setMsg(d.charge_message ?? null); }).catch((e: Error) => setMsg(e.message)).finally(() => setBusy(false));
  };
  const simulate = (status: "succeeded" | "failed") => {
    setBusy(true);
    call("/simulate", { key: paymentKey, status }).then(setS).catch((e: Error) => setMsg(e.message)).finally(() => setBusy(false));
  };

  if (!s) return <p className="site-card p-6 text-[var(--site-text-2)]">{msg ?? "Consultando tu pedido…"}</p>;
  const online = s.online_payment;
  const tokens = online.checkout?.tokens ?? [];
  return (
    <div className="site-card space-y-4 p-6 text-[var(--site-text-2)]">
      <p>Pedido <b className="font-mono text-[var(--site-navy-title)]">{s.order_number}</b> por <b className="text-[var(--site-navy-title)]">{soles(s.total)}</b></p>
      {s.state === "paid" && (
        <div className="rounded-xl bg-[var(--site-surface)] p-4">
          <b className="block text-[var(--site-navy-title)]">Pago confirmado</b>
          <p>Ya tienes acceso. Te enviamos por correo el enlace para entrar al curso (o, si compraste cupos, para asignarlos a tus trabajadores).</p>
        </div>
      )}
      {s.state === "pending_confirmation" && (
        <div className="rounded-xl bg-[var(--site-surface)] p-4">
          <b className="block text-[var(--site-navy-title)]">Pago pendiente de confirmación</b>
          <p>Estamos esperando la confirmación de la pasarela. No vuelvas a pagar: esta página se actualiza sola y te avisaremos por correo.</p>
          {s.can_simulate && (
            <div className="mt-3 flex flex-wrap gap-2 text-sm">
              <span className="w-full text-xs">Simulador de pruebas: no cobra dinero real.</span>
              <button type="button" disabled={busy} className="site-btn site-btn-outline" onClick={() => simulate("succeeded")}>Simular aviso: pago aprobado</button>
              <button type="button" disabled={busy} className="site-btn site-btn-outline" onClick={() => simulate("failed")}>Simular aviso: pago rechazado</button>
            </div>
          )}
        </div>
      )}
      {s.state === "rejected" && (
        <div className="rounded-xl bg-[var(--site-surface)] p-4">
          <b className="block text-[var(--site-navy-title)]">El pago fue rechazado</b>
          <p>No se hizo ningún cobro. Puedes intentarlo de nuevo.</p>
        </div>
      )}
      {s.state === "closed" && <p>Este pedido ya no está pendiente de pago (venció o se anuló). Si aún quieres el curso, haz un pedido nuevo.</p>}
      {["awaiting_payment", "rejected"].includes(s.state) && (
        online.available ? (
          <div className="space-y-2">
            <b className="block text-[var(--site-navy-title)]">Pagar en línea{online.label ? ` · ${online.label}` : ""}</b>
            {online.checkout?.provider === "fake" ? (
              <div className="flex flex-wrap gap-2 text-sm">
                {tokens.map((t) => <button key={t.token} type="button" disabled={busy} className="site-btn site-btn-outline" onClick={() => pay(t.token)}>{t.label}</button>)}
              </div>
            ) : (
              <p>El formulario de pago de la pasarela aún no está disponible en esta página. {company} te indicará cómo pagar.</p>
            )}
          </div>
        ) : (
          <p>{online.message ?? "El pago en línea aún no está disponible."} {company} se comunicará contigo para indicarte cómo pagar.</p>
        )
      )}
      {msg && <p className="text-sm text-[var(--site-danger,#b42318)]">{msg}</p>}
    </div>
  );
}
