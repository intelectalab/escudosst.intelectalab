"use client";

// Firmas de un registro (M-FIR): quién debe firmar, quién ya firmó (y cómo) y el botón para pedir otra firma.
// El usuario firma confirmando su contraseña; a un trabajador sin usuario lo firma el área SST «asistido en persona».
// Si el registro cambia después de pedir la firma, la firma no procede (se vuelve a pedir sobre la versión actual).

import { useCallback, useEffect, useState } from "react";
import { useApp } from "@/components/AppContext";
import { Button } from "@/components/ui/Button";
import { api, ApiError } from "@/lib/api";
import { RefSelect } from "./ModuleRecords";
import { SignaturePad } from "@/components/addons/SignaturePad";
import { session } from "@/lib/session";
import { signPlace } from "@/lib/geo";
import { canQueueSignature, listQueuedSignatures, queueSignature } from "@/lib/offline";
import { API_URL } from "@/lib/api";
import { VerifyResult, VoidNote, VoidSignature, type Verification } from "@/components/modules/FirTools";

type Req = {
  id: string; role_in_document: string; status: string; signer_user_id: string | null; signer_worker_id: string | null; signer_name: string | null;
  expires_at: string | null; signed_at: string | null; declined_reason: string | null; method: string | null; signature_id: string | null; has_image: boolean; signed_by_name: string | null;
  void_reason: string | null; voided_at: string | null; voided_by_name: string | null; can_void: boolean;
};

const ROLES: [string, string][] = [
  ["responsible", "Responsable"], ["approver", "Aprueba"], ["reviewer", "Revisa"], ["worker", "Trabajador"], ["attendee", "Asistente"],
  ["witness", "Testigo"], ["committee_member", "Miembro del comité"], ["doctor", "Médico"],
];
const ROLE = Object.fromEntries(ROLES);
const STATUS: Record<string, [string, string]> = {
  pending: ["Pendiente", "bg-amber-soft text-amber-ink"], signed: ["Firmado", "bg-ok-soft text-ok"], declined: ["Rechazado", "bg-bad-soft text-bad"],
  expired: ["Vencido", "bg-bg text-muted"], cancelled: ["Anulado", "bg-bg text-muted"], voided: ["Firma anulada", "bg-bad-soft text-bad"],
};
const METHOD: Record<string, string> = { pin: "con contraseña", assisted_in_person: "asistida en persona", stroke: "trazo", otp: "código", scanned: "escaneada" };
const dt = (v: string | null) => (v ? new Date(v).toLocaleString("es-PE", { timeZone: "America/Lima", dateStyle: "short", timeStyle: "short" }) : "");

export function SignaturePanel({ table, id, version }: { table: string; id: string; version: number }) {
  const { user, modules } = useApp();
  const enabled = modules.some((m) => m.code === "FIR" && m.mode === "enabled");
  const [items, setItems] = useState<Req[] | null>(null);
  const [asking, setAsking] = useState(false);
  const [who, setWho] = useState<{ kind: "user" | "worker"; id: string; role: string }>({ kind: "user", id: "", role: "responsible" });
  const [pwd, setPwd] = useState<Record<string, string>>({});
  const [assist, setAssist] = useState<{ id: string; image: string | null; dni?: string; pin?: string } | null>(null);
  // RN-OFF-09: firmas tomadas sin señal que esperan en el equipo.
  const [queued, setQueued] = useState<string[]>([]);
  useEffect(() => { void listQueuedSignatures().then((q) => setQueued(q.map((x) => x.id))).catch(() => undefined); }, [items]);
  const [msg, setMsg] = useState<string | null>(null);
  const [checks, setChecks] = useState<Verification[] | null>(null);
  const [note, setNote] = useState<string | null>(null);
  const [otp, setOtp] = useState<Record<string, string>>({});

  const load = useCallback(() => {
    if (!enabled) return;
    api<{ data: Req[] }>(`/fir/subject/${table}/${id}`, { withCompany: true }).then((r) => setItems(r.data)).catch(() => setItems([]));
  }, [enabled, table, id]);
  useEffect(load, [load, version]);

  if (!enabled || items === null) return null;
  const err = (e: unknown) => setMsg(Object.values((e as ApiError).errors ?? {})[0]?.[0] ?? (e as ApiError).detail ?? (e as ApiError).title);

  async function ask() {
    setMsg(null);
    try {
      await api("/fir/requests", { method: "POST", withCompany: true, body: { subject_table: table, subject_id: id, role_in_document: who.role,
        signer_user_id: who.kind === "user" ? who.id : null, signer_worker_id: who.kind === "worker" ? who.id : null } });
      setAsking(false);
      setWho({ ...who, id: "" });
      load();
    } catch (e) {
      err(e);
    }
  }
  // Reenviar recordatorio (SCR-FIR-03) y verificar la integridad de las firmas hechas (SCR-FIR-04).
  async function remind(r: Req) {
    setMsg(null);
    setNote(null);
    try {
      const out = await api<{ data: { reminder_count: number } }>(`/fir/requests/${r.id}/remind`, { method: "POST", withCompany: true });
      setNote(`Recordatorio enviado a ${r.signer_name ?? "el firmante"} (${out.data.reminder_count}.º).`);
    } catch (e) {
      err(e);
    }
  }
  async function verify() {
    setMsg(null);
    try {
      setChecks((await api<{ data: Verification[] }>(`/fir/verify/${table}/${id}`, { withCompany: true })).data);
    } catch (e) {
      err(e);
    }
  }
  // Firma con código de un solo uso (OTP) por WhatsApp o correo.
  async function sendOtp(r: Req) {
    setMsg(null);
    try {
      const res = await api<{ data: { sent_to: string; minutes: number } }>(`/fir/requests/${r.id}/otp`, { method: "POST", withCompany: true });
      setOtp((o) => ({ ...o, [r.id]: "" }));
      setMsg(`Te enviamos un código a ${res.data.sent_to}. Vale ${res.data.minutes} minutos.`);
    } catch (e) {
      err(e);
    }
  }
  async function sign(r: Req) {
    setMsg(null);
    try {
      const own = otp[r.id] !== undefined ? { otp: otp[r.id] } : { password: pwd[r.id] ?? "" };
      const place = await signPlace();
      const body = { ...(r.signer_user_id ? own : { assisted: true, image: assist?.image ?? null, dni: assist?.dni || undefined, pin: assist?.pin || undefined }), ...place };
      try {
        await api(`/fir/requests/${r.id}/sign`, { method: "POST", withCompany: true, body });
      } catch (e) {
        const offline = (e instanceof ApiError && e.status === 0) || e instanceof TypeError;
        if (!offline) throw e;
        // Sin señal: solo la firma con el trazo del trabajador se guarda en el equipo (nunca contraseñas, PIN ni códigos).
        if (r.signer_user_id || !assist?.image || assist.pin || !canQueueSignature()) {
          setMsg(r.signer_user_id ? "Sin señal: para firmar con tu contraseña o un código necesitas conexión." : "Sin señal: pide al trabajador que firme con su trazo en la pantalla (sin DNI ni PIN) para guardarla en el equipo.");
          return;
        }
        await queueSignature(r.id, r.signer_name ?? "el trabajador", { assisted: true, image: assist.image, ...place });
        setQueued((q) => [...q, r.id]);
        setMsg("Sin señal: la firma quedó guardada en el equipo y se envía sola al volver la conexión.");
        setAssist(null);
        return;   // sin señal no se recarga la lista: se ve la firma guardada
      }
      setOtp((o) => { const n = { ...o }; delete n[r.id]; return n; });
      setAssist(null);
      load();
    } catch (e) {
      err(e);
    }
  }

  return (
    <section className="space-y-2 rounded-xl border border-line px-4 py-3 text-sm">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <p className="font-semibold">Firmas {items.length > 0 && <span className="font-normal text-muted">· {items.filter((i) => i.status === "signed").length} de {items.length}</span>}</p>
        <span className="flex flex-wrap gap-2">
          {items.some((i) => i.status === "signed" || i.status === "voided") && <Button size="sm" variant="ghost" icon="shield" onClick={() => (checks ? setChecks(null) : verify())}>{checks ? "Ocultar verificación" : "Verificar integridad"}</Button>}
          {!asking && <Button size="sm" variant="secondary" icon="pen" onClick={() => setAsking(true)}>Pedir firma</Button>}
        </span>
      </div>
      {items.map((r) => {
        const [label, cls] = STATUS[r.status] ?? [r.status, "bg-bg"];
        const mine = r.signer_user_id === user.id;
        return (
          <div key={r.id} className="flex flex-wrap items-center justify-between gap-2 rounded-lg bg-bg px-3 py-2">
            <span>
              <b>{r.signer_name}</b> · {ROLE[r.role_in_document] ?? r.role_in_document}
              {r.signed_at && <span className="text-muted"> · {dt(r.signed_at)} {r.method ? `(${METHOD[r.method] ?? r.method})` : ""}</span>}
              {r.declined_reason && <span className="block text-xs text-bad">Motivo: {r.declined_reason}</span>}
              {r.voided_at && <VoidNote v={{ reason: r.void_reason ?? "", voided_at: r.voided_at, voided_by_name: r.voided_by_name ?? "" }} />}
            </span>
            <span className="flex flex-wrap items-center gap-2">
              {r.status === "pending" && mine && (
                <>
                  {otp[r.id] !== undefined ? (
                    <input className="input !h-8 !w-32" inputMode="numeric" maxLength={6} placeholder="Código" aria-label="Código recibido" value={otp[r.id]}
                      onChange={(e) => setOtp({ ...otp, [r.id]: e.target.value.replace(/\D/g, "") })} />
                  ) : (
                    <input type="password" className="input !h-8 !w-40" placeholder="Tu contraseña" aria-label="Contraseña para firmar" value={pwd[r.id] ?? ""}
                      onChange={(e) => setPwd({ ...pwd, [r.id]: e.target.value })} />
                  )}
                  <Button size="sm" variant="primary" onClick={() => sign(r)}>Firmar</Button>
                  {otp[r.id] === undefined && <button type="button" className="text-xs text-brand underline" onClick={() => void sendOtp(r)}>Firmar con código (correo o WhatsApp)</button>}
                </>
              )}
              {r.status === "pending" && queued.includes(r.id) && <span className="rounded-full bg-amber-soft px-2 py-0.5 text-xs font-semibold text-amber-ink">Firma guardada en el equipo, por enviar</span>}
              {r.status === "pending" && !r.signer_user_id && assist?.id !== r.id && !queued.includes(r.id) && (
                <Button size="sm" variant="secondary" onClick={() => setAssist({ id: r.id, image: null })} title="El trabajador está presente y firma en esta pantalla">Firma del trabajador (presente)</Button>
              )}
              {r.status === "pending" && !mine && (
                <Button size="sm" variant="ghost" icon="bell" onClick={() => remind(r)}>Reenviar recordatorio</Button>
              )}
              {r.has_image && r.signature_id && <SignatureThumb id={r.signature_id} />}
              {r.can_void && r.signature_id && <VoidSignature signatureId={r.signature_id} signerName={r.signed_by_name ?? r.signer_name} onDone={() => { load(); if (checks) void verify(); }} />}
              {r.signature_id && <a href={`/imprimir/constancia-firma/${r.signature_id}`} target="_blank" rel="noreferrer" className="text-xs font-semibold text-brand-strong underline">Constancia</a>}
              <span className={`rounded-md px-2 py-0.5 text-xs font-semibold ${cls}`}>{label}</span>
            </span>
            {assist?.id === r.id && (
              <div className="w-full space-y-2 rounded-lg bg-white p-2">
                <p className="text-xs text-muted">El trabajador se identifica con su DNI y PIN, o firma con su trazo aquí, en tu pantalla. Tú quedas como testigo de la «firma asistida en persona».</p>
                <div className="flex flex-wrap gap-2">
                  <input className="input !w-36" inputMode="numeric" placeholder="DNI" value={assist.dni ?? ""} onChange={(e) => setAssist({ ...assist, dni: e.target.value })} />
                  <input className="input !w-28" type="password" inputMode="numeric" placeholder="PIN" value={assist.pin ?? ""} onChange={(e) => setAssist({ ...assist, pin: e.target.value })} />
                </div>
                <SignaturePad height={150} onChange={(image) => setAssist({ ...assist, id: r.id, image })} />
                <div className="flex gap-2">
                  <Button size="sm" variant="primary" disabled={!assist.image && !(assist.dni && assist.pin)} onClick={() => sign(r)}>Confirmar firma</Button>
                  <Button size="sm" variant="ghost" onClick={() => setAssist(null)}>Cancelar</Button>
                </div>
              </div>
            )}
          </div>
        );
      })}
      {asking && (
        <div className="flex flex-wrap items-end gap-2 rounded-lg border border-dashed border-line p-3">
          <label className="text-xs">
            Firma
            <select className="input mt-1 !w-36" value={who.kind} onChange={(e) => setWho({ ...who, kind: e.target.value as "user" | "worker", id: "" })}>
              <option value="user">Un usuario</option>
              <option value="worker">Un trabajador</option>
            </select>
          </label>
          <div className="min-w-[14rem] flex-1 text-xs">
            {who.kind === "user" ? "Usuario" : "Trabajador"}
            <RefSelect key={who.kind} code="FIR" table="signature_requests"
              f={{ name: who.kind === "user" ? "signer_user_id" : "signer_worker_id", type: "ref", ref: who.kind === "user" ? "users" : "workers", label: "Firmante" } as never}
              value={who.id} disabled={false} invalid={false} onChange={(v) => setWho({ ...who, id: String(v ?? "") })} />
          </div>
          <label className="text-xs">
            En calidad de
            <select className="input mt-1 !w-44" value={who.role} onChange={(e) => setWho({ ...who, role: e.target.value })}>
              {ROLES.map(([v, l]) => <option key={v} value={v}>{l}</option>)}
            </select>
          </label>
          <Button size="sm" variant="primary" onClick={ask} disabled={!who.id}>Pedir</Button>
          <Button size="sm" variant="ghost" onClick={() => setAsking(false)}>Cancelar</Button>
        </div>
      )}
      {checks && (checks.length === 0 ? <p className="text-muted">No hay firmas hechas que verificar.</p> : checks.map((c) => <VerifyResult key={c.signature_id} v={c} showSubject={false} onVoided={() => { load(); void verify(); }} />))}
      {note && <p role="status" className="text-ok">{note}</p>}
      {msg && <p className="text-bad">{msg}</p>}
    </section>
  );
}

/** Imagen de una firma hecha (se pide con la sesión porque es privada de la empresa). */
function SignatureThumb({ id }: { id: string }) {
  const [src, setSrc] = useState<string | null>(null);
  useEffect(() => {
    let url: string | null = null;
    fetch(`${API_URL}/api/v1/fir/signatures/${id}/image`, { headers: { Authorization: `Bearer ${session.getToken()}`, "X-Company-Id": session.getCompanyId() ?? "" } })
      .then((r) => (r.ok ? r.blob() : null))
      .then((b) => { if (b) { url = URL.createObjectURL(b); setSrc(url); } })
      .catch(() => undefined);
    return () => { if (url) URL.revokeObjectURL(url); };
  }, [id]);
  // eslint-disable-next-line @next/next/no-img-element
  return src ? <img src={src} alt="Firma" className="h-8 rounded border border-line bg-white" /> : null;
}
