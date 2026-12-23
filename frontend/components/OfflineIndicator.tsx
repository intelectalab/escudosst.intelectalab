"use client";

// Indicador de conexión y sincronización (M-OFF SCR-OFF-01, 03 y 04; docs/16 §1):
// «Sin conexión — N registros por sincronizar», «Sincronizando (N)», pendientes, rechazados y conflictos,
// con la cola local y la resolución de conflictos. Registra el service worker (app instalable) y, si la empresa
// tiene el complemento OFF, el dispositivo y la cola offline. Sin OFF solo avisa que no hay conexión.

import { confirmDialog } from "@/components/ui/Dialogs";
import { useCallback, useEffect, useRef, useState } from "react";
import { useApp } from "@/components/AppContext";
import {
  discardOp, listOutbox, loadConflicts, OFFLINE_ENTITIES, registerDevice, resolveConflict, retryOp, setOfflineContext,
  setOnline, subscribeOffline, syncNow, unsyncedDays, type OfflineState, type OutboxOp, type SyncConflict,
} from "@/lib/offline";

const CONFLICT_TEXT: Record<string, string> = {
  version_mismatch: "Cambió también en el servidor",
  deleted_on_server: "Archivado en el servidor",
  state_transition: "Cambió de estado en el servidor",
  duplicate: "Persona ya registrada",
  validation_failed: "Datos por revisar",
  permission_denied: "Sin permiso",
};

function WifiOff() {
  return (
    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
      <path d="M2 2l20 20M8.5 16.5a5 5 0 0 1 7 0M5 13a10 10 0 0 1 5.2-2.8M19 13a10 10 0 0 0-2.2-1.6M2 8.8a15 15 0 0 1 4.2-2.6M22 8.8A15 15 0 0 0 11 5M12 20h.01" />
    </svg>
  );
}

const fmt = (iso: string) => {
  try {
    return new Date(iso).toLocaleString("es-PE", { day: "2-digit", month: "2-digit", hour: "2-digit", minute: "2-digit" });
  } catch {
    return iso;
  }
};

/**
 * SCR-OFF-04: comparación lado a lado; por cada campo se elige el valor del teléfono o el del servidor y se guarda
 * la combinación (se aplica con las mismas validaciones que una edición en línea).
 */
function MergeTable({ c, busy, onMerge }: { c: SyncConflict; busy: boolean; onMerge: (payload: Record<string, unknown>) => void }) {
  const fields = Object.keys(c.client_payload ?? {});
  const [pick, setPick] = useState<Record<string, "phone" | "server">>(() => Object.fromEntries(fields.map((k) => [k, "server"])));
  const canMerge = c.conflict_type !== "deleted_on_server" && !!c.server_snapshot;
  const show = (v: unknown) => (v == null || v === "" ? "—" : typeof v === "object" ? JSON.stringify(v) : String(v));
  return (
    <div className="mt-1 space-y-1.5">
      <table className="w-full text-left text-xs">
        <thead className="text-muted"><tr><th className="pr-3 font-normal">Campo</th><th className="pr-3 font-normal">En el teléfono</th><th className="font-normal">En el servidor</th></tr></thead>
        <tbody>
          {fields.map((k) => (
            <tr key={k} className="align-top">
              <td className="pr-3">{k}</td>
              {(["phone", "server"] as const).map((side) => (
                <td key={side} className="pr-3">
                  <label className="inline-flex items-start gap-1">
                    {canMerge && <input type="radio" name={`${c.id}-${k}`} checked={pick[k] === side} onChange={() => setPick({ ...pick, [k]: side })} aria-label={`${k}: ${side === "phone" ? "valor del teléfono" : "valor del servidor"}`} />}
                    <span>{show(side === "phone" ? c.client_payload?.[k] : c.server_snapshot?.[k])}</span>
                  </label>
                </td>
              ))}
            </tr>
          ))}
        </tbody>
      </table>
      {canMerge && fields.length > 1 && (
        <button className="rounded-md border border-line px-2 py-0.5 hover:bg-bg" disabled={busy}
          onClick={() => onMerge(Object.fromEntries(fields.map((k) => [k, pick[k] === "phone" ? c.client_payload?.[k] : c.server_snapshot?.[k]])))}>
          Guardar la combinación elegida
        </button>
      )}
    </div>
  );
}

/** Indicador compacto de conexión en la cabecera (solo visible con App móvil offline o sin conexión). */
export function ConnectionBadge() {
  const { modules } = useApp();
  const enabled = modules.some((m) => m.code === "OFF" && m.mode === "enabled");
  const [s, setS] = useState<OfflineState | null>(null);
  useEffect(() => subscribeOffline(setS), []);
  if (!s) return null;
  if (!enabled && s.online) return null;

  const hasIssues = !s.online || s.rejected > 0 || s.conflicts > 0 || s.storageFull;
  const label = !s.online
    ? (s.pending > 0 ? `Sin señal (${s.pending})` : "Sin señal")
    : s.syncing
      ? `Sincronizando (${s.pending})`
      : s.pending > 0
        ? `${s.pending} por enviar`
        : "En línea";

  return (
    <button
      type="button"
      onClick={() => window.dispatchEvent(new CustomEvent("escudo:toggle-offline-queue"))}
      title={!s.online ? "Trabajando sin conexión. Clic para ver la cola." : enabled ? "Estado de conexión y cola offline. Clic para ver detalles." : "Sin conexión a internet."}
      className={`hidden h-9 items-center gap-1.5 rounded-lg border px-2.5 text-xs font-semibold transition sm:inline-flex ${
        hasIssues
          ? "border-amber-ink/40 bg-amber-soft text-amber-ink hover:bg-amber-soft/80"
          : "border-line bg-surface text-muted hover:border-brand hover:text-fg"
      }`}
    >
      <span className={`h-2 w-2 rounded-full ${!s.online ? "bg-amber-ink" : s.syncing || s.pending > 0 ? "bg-brand animate-pulse" : "bg-ok"}`} aria-hidden="true" />
      <span>{label}</span>
    </button>
  );
}

export function OfflineIndicator() {
  const { user, company, modules } = useApp();
  const enabled = modules.some((m) => m.code === "OFF" && m.mode === "enabled");
  const [s, setS] = useState<OfflineState | null>(null);
  const [open, setOpen] = useState(false);
  const [ops, setOps] = useState<OutboxOp[]>([]);
  const [conflicts, setConflicts] = useState<SyncConflict[]>([]);
  const [busy, setBusy] = useState<string | null>(null);
  // Aviso breve al volver la señal: «Conexión restablecida» (y si se enviaron los pendientes).
  const [back, setBack] = useState<string | null>(null);
  const wasOnline = useRef<boolean | null>(null);
  const pendingWhenOff = useRef(0);

  // App instalable: service worker en producción (en desarrollo, con localStorage escudo.sw = 1).
  useEffect(() => {
    if (!("serviceWorker" in navigator)) return;
    let dev = false;
    try {
      dev = localStorage.getItem("escudo.sw") === "1";
    } catch {
      dev = false;
    }
    if (process.env.NODE_ENV === "production" || dev) navigator.serviceWorker.register("/sw.js").catch(() => undefined);
  }, []);

  useEffect(() => {
    setOfflineContext({ userId: user.id, companyId: company.company_id, enabled });
    const unsub = subscribeOffline(setS);
    const on = () => setOnline(true);
    const off = () => setOnline(false);
    window.addEventListener("online", on);
    window.addEventListener("offline", off);
    if (enabled) void registerDevice().then(() => syncNow());
    return () => {
      unsub();
      window.removeEventListener("online", on);
      window.removeEventListener("offline", off);
    };
  }, [user.id, company.company_id, enabled]);

  const refresh = useCallback(async () => {
    setOps(await listOutbox().catch(() => []));
    setConflicts(navigator.onLine ? await loadConflicts() : []);
  }, []);

  useEffect(() => {
    const toggle = () => setOpen((o) => !o);
    window.addEventListener("escudo:toggle-offline-queue", toggle);
    return () => window.removeEventListener("escudo:toggle-offline-queue", toggle);
  }, []);

  useEffect(() => {
    if (open) void refresh();
  }, [open, refresh, s?.pending, s?.rejected, s?.conflicts]);

  useEffect(() => {
    if (!s) return;
    if (wasOnline.current === false && s.online) {
      setBack(pendingWhenOff.current > 0 ? "Conexión restablecida: enviando lo que registraste sin señal." : "Conexión restablecida: ya puedes seguir trabajando con normalidad.");
    }
    if (!s.online) {
      pendingWhenOff.current = s.pending;
      setBack(null);
    }
    wasOnline.current = s.online;
  }, [s]);

  useEffect(() => {
    if (!back) return;
    const t = window.setTimeout(() => setBack(null), 6000);
    return () => window.clearTimeout(t);
  }, [back]);

  if (!s) return null;
  if (back && s.online && !s.syncing && s.pending === 0 && s.rejected === 0 && s.conflicts === 0) {
    return (
      <div className="mb-3 rounded-lg border border-ok/30 bg-ok-soft px-3 py-2 text-sm font-semibold text-ok" role="status" aria-live="polite">
        {back}
      </div>
    );
  }
  // docs/16 §3: aviso de espacio lleno siempre; el aviso de almacenamiento no persistente solo si está sin señal, tiene pendientes o abrió la cola.
  const storageWarn = enabled && (s.storageFull || (s.persisted === false && (!s.online || s.pending > 0)));
  const show = open || !s.online || s.syncing || s.pending > 0 || s.rejected > 0 || s.conflicts > 0 || storageWarn;
  if (!show) return null;

  let text: string;
  if (!s.online) {
    text = !enabled
      ? "Sin conexión a internet — lo que necesite guardarse en el servidor no se podrá hacer hasta que vuelva la señal"
      : `Sin conexión — ${s.pending} ${s.pending === 1 ? "registro" : "registros"} por sincronizar`;
  } else if (s.syncing) {
    text = `Sincronizando (${s.pending})…`;
  } else {
    const parts = [];
    if (s.pending) parts.push(`${s.pending} ${s.pending === 1 ? "pendiente" : "pendientes"}`);
    if (s.rejected) parts.push(`${s.rejected} ${s.rejected === 1 ? "rechazado" : "rechazados"}`);
    if (s.conflicts) parts.push(`${s.conflicts} ${s.conflicts === 1 ? "conflicto" : "conflictos"} por revisar`);
    text = parts.join(" · ");
  }
  if (enabled && s.storageFull) text = `${text ? `${text} · ` : ""}queda poco espacio en el equipo: sincroniza o libera espacio del navegador para seguir guardando`;
  else if (!text) text = "En línea · cola de la app sin conexión";
  // M-OFF §10: aviso local si el dispositivo lleva offline_warning_days sin sincronizar y tiene pendientes.
  const stale = enabled ? unsyncedDays(s.pending) : null;
  if (stale !== null) text = `${text} · llevas ${stale} días sin sincronizar: conéctate para no perder lo registrado`;
  const warn = !s.online || s.rejected > 0 || s.conflicts > 0 || stale !== null || storageWarn;

  async function act(id: string, fn: () => Promise<void>) {
    setBusy(id);
    try {
      await fn();
    } finally {
      setBusy(null);
      void refresh();
    }
  }

  return (
    <div className={`mb-3 rounded-lg border text-sm ${warn ? "border-amber-ink/30 bg-amber-soft text-amber-ink" : "border-line bg-brand-soft text-brand-strong"}`} role="status" aria-live="polite">
      <div className="flex flex-wrap items-center gap-2 px-3 py-2">
        <WifiOff />
        <span className="font-semibold">{text}</span>
        {s.lastSync && <span className="opacity-75">· última sincronización {fmt(s.lastSync)}</span>}
        <span className="ml-auto flex gap-2">
          {enabled && s.online && s.pending > 0 && !s.syncing && (
            <button className="rounded-md bg-white/70 px-2.5 py-0.5 font-semibold hover:bg-white" onClick={() => void syncNow()}>
              Sincronizar ahora
            </button>
          )}
          {enabled && (
            <button className="rounded-md px-2.5 py-0.5 font-semibold underline-offset-2 hover:underline" onClick={() => setOpen((o) => !o)} aria-expanded={open}>
              {open ? "Ocultar" : "Ver cola"}
            </button>
          )}
        </span>
      </div>
      {s.lastError && s.online && <p className="px-3 pb-2 text-xs">{s.lastError}</p>}
      {enabled && s.persisted === false && (open || !s.online || s.pending > 0) && (
        <p className="px-3 pb-2 text-xs">Nota de la app sin señal: si trabajas sin internet, sincroniza seguido o instala la app en tu dispositivo para evitar que el navegador libere espacio automáticamente.</p>
      )}

      {open && enabled && (
        <div className="space-y-3 border-t border-current/15 bg-surface px-3 py-3 text-fg">
          <section>
            <h3 className="mb-1 font-display font-semibold">Registros en este dispositivo</h3>
            {s.storageQuota !== null && s.storageUsage !== null && (
              <p className="mb-1 text-xs text-muted">
                Espacio del navegador: {(s.storageUsage / 1048576).toFixed(1)} MB usados de {(s.storageQuota / 1048576).toFixed(0)} MB
                {s.persisted ? " · almacenamiento persistente concedido" : ""}.
              </p>
            )}
            {ops.length === 0 ? (
              <p className="text-muted">No hay registros por sincronizar.</p>
            ) : (
              <ul className="divide-y divide-line">
                {ops.map((o) => (
                  <li key={o.idempotency_key} className="flex flex-wrap items-center gap-2 py-1.5">
                    <span className="font-semibold">{OFFLINE_ENTITIES[o.entity]?.label ?? o.entity}</span>
                    <span className="text-muted">{o.op === "update" ? "edición" : "nuevo"} · {fmt(o.created_at_device)}</span>
                    {o.status === "rejected" ? (
                      <>
                        <span className="text-bad">Rechazado: {o.reason ?? "sin motivo"}</span>
                        <span className="ml-auto flex gap-2">
                          <button className="rounded-md border border-line px-2 py-0.5 hover:bg-bg" disabled={busy === o.idempotency_key}
                            onClick={() => act(o.idempotency_key, () => retryOp(o.idempotency_key))}>Reintentar</button>
                          <button className="rounded-md border border-line px-2 py-0.5 text-bad hover:bg-bg" disabled={busy === o.idempotency_key}
                            onClick={async () => await confirmDialog("¿Descartar este registro del dispositivo? No se podrá recuperar.") && act(o.idempotency_key, () => discardOp(o.idempotency_key))}>
                            Descartar
                          </button>
                        </span>
                      </>
                    ) : (
                      <span className="ml-auto text-muted">Pendiente</span>
                    )}
                  </li>
                ))}
              </ul>
            )}
          </section>
          {conflicts.length > 0 && (
            <section>
              <h3 className="mb-1 font-display font-semibold">Conflictos por revisar</h3>
              <p className="mb-1 text-xs text-muted">Nada se sobrescribe sin revisión: elige qué valor conservar.</p>
              <ul className="divide-y divide-line">
                {conflicts.map((c) => (
                  <li key={c.id} className="py-2">
                    <div className="flex flex-wrap items-center gap-2">
                      <span className="font-semibold">{OFFLINE_ENTITIES[c.entity_type]?.label ?? c.entity_type}</span>
                      <span className="text-muted">{CONFLICT_TEXT[c.conflict_type] ?? c.conflict_type} · {fmt(c.created_at)}{c.user_name ? ` · ${c.user_name}` : ""}</span>
                    </div>
                    {c.operation === "update" && c.client_payload && (
                      <MergeTable c={c} busy={busy === c.id} onMerge={(payload) => act(c.id, () => resolveConflict(c.id, "merged", payload))} />
                    )}
                    <div className="mt-1.5 flex flex-wrap gap-2">
                      {c.operation === "update" && c.conflict_type !== "deleted_on_server" && (
                        <button className="rounded-md border border-line px-2 py-0.5 hover:bg-bg" disabled={busy === c.id}
                          onClick={() => act(c.id, () => resolveConflict(c.id, "client_wins"))}>Conservar el del teléfono</button>
                      )}
                      <button className="rounded-md bg-brand px-2 py-0.5 font-semibold text-white hover:bg-brand-strong" disabled={busy === c.id}
                        onClick={() => act(c.id, () => resolveConflict(c.id, c.operation === "update" ? "server_wins" : "discarded"))}>
                        {c.operation === "update" ? "Conservar el del servidor" : "Descartar el del teléfono"}
                      </button>
                    </div>
                  </li>
                ))}
              </ul>
            </section>
          )}
        </div>
      )}
    </div>
  );
}
