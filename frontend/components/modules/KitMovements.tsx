"use client";

// EQE-03 (SCR-EQE-03 «Contenido … reposición»): consumos y reposiciones de cada ítem del botiquín y su historial. El movimiento
// cambia la cantidad actual del ítem y el estado del botiquín (conforme si nada falta ni está vencido, RN-EQE-04).

import { useCallback, useEffect, useState } from "react";
import { api, type ApiError } from "@/lib/api";
import { Button } from "@/components/ui/Button";

type Item = { id: string; item_name: string; unit: string | null; required_quantity: string | number | null; current_quantity: string | number | null; expires_on: string | null };
type Move = { id: string; item_name: string; unit: string | null; movement_type: "consumption" | "replenishment"; quantity: string; quantity_after: string; reason: string | null;
  expires_on: string | null; lot: string | null; moved_at: string; moved_by: string | null };

const fmt = (d: string) => new Intl.DateTimeFormat("es-PE", { dateStyle: "short", timeStyle: "short", timeZone: "America/Lima" }).format(new Date(d));
const num = (v: string | number | null) => (v == null ? 0 : Number(v));

export function KitMovements({ kitId, readOnly }: { kitId: string; readOnly: boolean }) {
  const [items, setItems] = useState<Item[] | null>(null);
  const [moves, setMoves] = useState<Move[]>([]);
  const [f, setF] = useState({ item: "", type: "consumption", quantity: "1", reason: "", expires_on: "", lot: "" });
  const [busy, setBusy] = useState(false);
  const [msg, setMsg] = useState<{ ok: boolean; text: string } | null>(null);
  const load = useCallback(() => {
    api<{ data: Item[] }>(`/records/EQE/first_aid_kit_items?f[kit_id]=${kitId}&per_page=200`, { withCompany: true }).then((r) => setItems(r.data)).catch(() => setItems([]));
    api<{ data: Move[] }>(`/eqe/kits/${kitId}/movements`, { withCompany: true }).then((r) => setMoves(r.data)).catch(() => setMoves([]));
  }, [kitId]);
  useEffect(load, [load]);

  const save = async () => {
    setBusy(true);
    setMsg(null);
    try {
      const r = await api<{ data: { quantity_after: number } }>(`/eqe/kit-items/${f.item}/movements`, { method: "POST", withCompany: true, body: {
        movement_type: f.type, quantity: Number(f.quantity), reason: f.reason.trim() || null,
        expires_on: f.type === "replenishment" && f.expires_on ? f.expires_on : null, lot: f.type === "replenishment" && f.lot.trim() ? f.lot.trim() : null } });
      setMsg({ ok: true, text: `${f.type === "consumption" ? "Consumo" : "Reposición"} registrada. Ahora quedan ${r.data.quantity_after}.` });
      setF({ ...f, quantity: "1", reason: "", expires_on: "", lot: "" });
      load();
    } catch (e) {
      const err = e as ApiError;
      setMsg({ ok: false, text: err.errors ? Object.values(err.errors).flat()[0] : (err.detail ?? err.title) });
    } finally {
      setBusy(false);
    }
  };

  if (!items) return <p className="text-sm text-muted">Cargando…</p>;
  return (
    <div className="space-y-4 text-sm">
      {!readOnly && (
        <div className="space-y-2 rounded-xl border border-line p-3">
          <p className="font-semibold">Registrar consumo o reposición</p>
          {items.length === 0 ? <p className="text-muted">Primero agrega los ítems del botiquín en su pestaña.</p> : (
            <div className="grid gap-2 sm:grid-cols-2">
              <label className="text-xs font-semibold text-muted">Ítem
                <select className="input mt-1" value={f.item} onChange={(e) => setF({ ...f, item: e.target.value })}>
                  <option value="">Elige…</option>
                  {items.map((i) => <option key={i.id} value={i.id}>{i.item_name} · hay {num(i.current_quantity)}{i.unit ? ` ${i.unit}` : ""} (mínimo {num(i.required_quantity)})</option>)}
                </select>
              </label>
              <label className="text-xs font-semibold text-muted">Movimiento
                <select className="input mt-1" value={f.type} onChange={(e) => setF({ ...f, type: e.target.value })}>
                  <option value="consumption">Consumo (se usó)</option><option value="replenishment">Reposición (se repuso)</option>
                </select>
              </label>
              <label className="text-xs font-semibold text-muted">Cantidad<input className="input mt-1" type="number" min={0.01} step="any" value={f.quantity} onChange={(e) => setF({ ...f, quantity: e.target.value })} /></label>
              <label className="text-xs font-semibold text-muted">{f.type === "consumption" ? "Para qué se usó" : "Motivo (opcional)"}
                <input className="input mt-1" maxLength={300} value={f.reason} onChange={(e) => setF({ ...f, reason: e.target.value })} placeholder={f.type === "consumption" ? "Ej.: atención de corte leve en almacén" : ""} /></label>
              {f.type === "replenishment" && (
                <>
                  <label className="text-xs font-semibold text-muted">Nuevo vencimiento (opcional)<input className="input mt-1" type="date" value={f.expires_on} onChange={(e) => setF({ ...f, expires_on: e.target.value })} /></label>
                  <label className="text-xs font-semibold text-muted">Lote (opcional)<input className="input mt-1" maxLength={60} value={f.lot} onChange={(e) => setF({ ...f, lot: e.target.value })} /></label>
                </>
              )}
              <div className="flex items-end"><Button variant="primary" loading={busy} disabled={!f.item || !(Number(f.quantity) > 0)} onClick={() => void save()}>Registrar</Button></div>
            </div>
          )}
          {msg && <p role={msg.ok ? "status" : "alert"} className={msg.ok ? "text-ok" : "text-bad"}>{msg.text}</p>}
        </div>
      )}
      <div>
        <p className="mb-1 font-semibold">Historial</p>
        {moves.length === 0 ? <p className="text-muted">Aún no hay consumos ni reposiciones registrados.</p> : (
          <table className="w-full text-left">
            <thead className="border-b border-line text-xs text-muted"><tr><th className="py-1">Fecha</th><th>Ítem</th><th>Movimiento</th><th>Quedó</th><th>Detalle</th></tr></thead>
            <tbody>{moves.map((m) => (
              <tr key={m.id} className="border-b border-line last:border-0">
                <td className="py-1.5">{fmt(m.moved_at)}</td><td>{m.item_name}</td>
                <td className={m.movement_type === "consumption" ? "text-bad" : "text-ok"}>{m.movement_type === "consumption" ? "−" : "+"}{Number(m.quantity)}{m.unit ? ` ${m.unit}` : ""}</td>
                <td>{Number(m.quantity_after)}</td>
                <td className="text-xs text-muted">{[m.reason, m.lot ? `lote ${m.lot}` : null, m.expires_on ? `vence ${m.expires_on.split("-").reverse().join("/")}` : null, m.moved_by].filter(Boolean).join(" · ")}</td>
              </tr>
            ))}</tbody>
          </table>
        )}
      </div>
    </div>
  );
}
