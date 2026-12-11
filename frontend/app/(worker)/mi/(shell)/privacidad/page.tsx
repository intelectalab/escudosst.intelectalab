"use client";

// SEC-03 · Mis datos personales (Ley 29733, docs/10 §1.2 y §1.4): el trabajador da o retira sus consentimientos desde la app
// y pide el ejercicio de sus derechos ARCO a su empleador. Retirar no borra la constancia: queda con su fecha.

import { useEffect, useState } from "react";
import { Alert, BigButton, Empty, Loading, Panel, Pill, Title, type Tone } from "@/components/worker/WorkerUi";
import { errorText, fmtDate, workerApi } from "@/lib/workerApp";

type Consent = { consent_type: string; granted: boolean; granted_at: string; revoked_at: string | null };
type Arco = { id: string; request_type: string; description: string | null; status: string; received_at: string; due_on: string | null; resolution: string | null };
type Privacy = { text: string; text_version: string; to_confirm: boolean; consents: Consent[]; arco: Arco[] };

const CONSENTS: [string, string, string][] = [
  ["data_processing", "Tratamiento de mis datos personales", "Para gestionar la seguridad y salud en el trabajo."],
  ["health_data", "Datos de salud", "Lo que exceda lo que la ley SST ya obliga a tratar."],
  ["image_use", "Uso de mi imagen", "Fotos en mi fotocheck y evidencias."],
  ["whatsapp", "Avisos por WhatsApp", "Recibir avisos en mi celular por WhatsApp."],
];
const ARCO_TYPES: [string, string][] = [
  ["access", "Acceso: saber qué datos míos tienen"], ["rectification", "Rectificación: corregir un dato"],
  ["cancellation", "Cancelación: borrar datos que ya no se necesitan"], ["opposition", "Oposición: que no se use un dato para algo"],
  ["portability", "Portabilidad: recibir mis datos"],
];
const ARCO_STATUS: Record<string, [string, Tone]> = {
  received: ["Recibida", "brand"], in_review: ["En revisión", "amber"], extension_requested: ["Con prórroga", "amber"],
  resolved: ["Respondida", "ok"], rejected: ["No procede", "na"], withdrawn: ["Retirada", "na"],
};

export default function MyPrivacyPage() {
  const [p, setP] = useState<Privacy | null>(null);
  const [busy, setBusy] = useState<string | null>(null);
  const [msg, setMsg] = useState<{ tone: Tone; text: string } | null>(null);
  const [type, setType] = useState("access");
  const [desc, setDesc] = useState("");

  useEffect(() => {
    workerApi<Privacy>("/privacy").then(setP).catch((e) => setMsg({ tone: "bad", text: errorText(e) }));
  }, []);

  const toggle = async (code: string, granted: boolean) => {
    setBusy(code);
    setMsg(null);
    try {
      setP(await workerApi<Privacy>("/consents", { method: "POST", body: { consent_type: code, granted } }));
      setMsg({ tone: "ok", text: granted ? "Consentimiento registrado." : "Consentimiento retirado. Queda la constancia con la fecha." });
    } catch (e) {
      setMsg({ tone: "bad", text: errorText(e) });
    } finally {
      setBusy(null);
    }
  };
  const ask = async () => {
    setBusy("arco");
    setMsg(null);
    try {
      setP(await workerApi<Privacy>("/arco", { method: "POST", body: { request_type: type, description: desc.trim() } }));
      setDesc("");
      setMsg({ tone: "ok", text: "Solicitud enviada a tu empleador. Te responderán dentro del plazo que se muestra." });
    } catch (e) {
      setMsg({ tone: "bad", text: errorText(e) });
    } finally {
      setBusy(null);
    }
  };

  if (!p) return <>{msg ? <Alert>{msg.text}</Alert> : <Loading />}</>;
  const current = (code: string) => p.consents.find((c) => c.consent_type === code);
  return (
    <>
      <Title sub="Tú decides qué autorizas y puedes pedir ver, corregir o borrar tus datos.">Mis datos personales</Title>
      {msg && <Alert tone={msg.tone}>{msg.text}</Alert>}
      <Panel title="Mis consentimientos">
        <details className="rounded-xl border border-line px-3 py-2 text-sm">
          <summary className="cursor-pointer font-semibold">Leer la cláusula{p.text_version.includes("@") ? ` (vigente desde el ${fmtDate(p.text_version.split("@")[1])})` : ""}</summary>
          <p className="mt-2 whitespace-pre-line text-muted">{p.text}</p>
          {p.to_confirm && <p className="mt-2 text-xs text-muted">Texto referencial pendiente de aprobación por el área legal de la empresa.</p>}
        </details>
        <ul className="divide-y divide-line">
          {CONSENTS.map(([code, label, hint]) => {
            const c = current(code);
            const on = !!c && c.granted && !c.revoked_at;
            return (
              <li key={code} className="space-y-2 py-3">
                <div className="flex flex-wrap items-center justify-between gap-2">
                  <span><b className="block text-sm">{label}</b><span className="text-xs text-muted">{hint}</span></span>
                  <Pill tone={on ? "ok" : "na"}>{on ? `Autorizado el ${fmtDate(c!.granted_at)}` : c?.revoked_at ? `Retirado el ${fmtDate(c.revoked_at)}` : "Sin autorizar"}</Pill>
                </div>
                <BigButton variant={on ? "secondary" : "primary"} loading={busy === code} disabled={!!busy} onClick={() => void toggle(code, !on)}>
                  {on ? "Retirar mi consentimiento" : "Doy mi consentimiento"}
                </BigButton>
              </li>
            );
          })}
        </ul>
      </Panel>

      <Panel title="Mis derechos ARCO">
        <label htmlFor="arco-type" className="block space-y-1">
          <span className="text-sm font-semibold">¿Qué quieres pedir?</span>
          <select id="arco-type" value={type} onChange={(e) => setType(e.target.value)} className="h-12 w-full rounded-xl border border-line bg-surface px-3 text-base">
            {ARCO_TYPES.map(([v, l]) => <option key={v} value={v}>{l}</option>)}
          </select>
        </label>
        <label htmlFor="arco-desc" className="block space-y-1">
          <span className="text-sm font-semibold">Cuéntanos qué necesitas</span>
          <textarea id="arco-desc" rows={3} maxLength={2000} value={desc} onChange={(e) => setDesc(e.target.value)}
            className="w-full rounded-xl border border-line bg-surface px-4 py-3 text-base focus:border-brand focus:outline-none" />
        </label>
        <BigButton loading={busy === "arco"} disabled={!!busy || desc.trim().length < 5} onClick={() => void ask()}>Enviar solicitud</BigButton>
        {p.arco.length === 0 ? <Empty text="Aún no enviaste solicitudes." /> : (
          <ul className="divide-y divide-line">
            {p.arco.map((a) => (
              <li key={a.id} className="space-y-1 py-3">
                <div className="flex flex-wrap items-center justify-between gap-2">
                  <b className="text-sm">{ARCO_TYPES.find(([v]) => v === a.request_type)?.[1].split(":")[0] ?? a.request_type}</b>
                  <Pill tone={ARCO_STATUS[a.status]?.[1] ?? "na"}>{ARCO_STATUS[a.status]?.[0] ?? a.status}</Pill>
                </div>
                {a.description && <p className="line-clamp-2 text-sm text-muted">{a.description}</p>}
                <p className="text-xs text-muted">Enviada el {fmtDate(a.received_at)}{a.due_on ? ` · respuesta hasta el ${fmtDate(a.due_on)}` : ""}</p>
                {a.resolution && <p className="text-sm">Respuesta: {a.resolution}</p>}
              </li>
            ))}
          </ul>
        )}
      </Panel>
    </>
  );
}
