"use client";

// Reportar un equipo de emergencia dañado (M-EQE §4, worker): el QR del equipo abre esta pantalla en la app del trabajador.
// Solo si la empresa le habilitó el reporte (permiso opcional en un rol propio). «No funciona» lo deja fuera de servicio y
// genera la acción correctiva; «Está dañado» lo deja observado. Avisa al área de SST.

import Link from "next/link";
import { useParams } from "next/navigation";
import { useEffect, useState } from "react";
import { Alert, BigButton, Loading, Title } from "@/components/worker/WorkerUi";
import { uploadFile } from "@/lib/records";
import { errorText, workerApi } from "@/lib/workerApp";

type Eq = { id: string; code: string; type: string; location: string | null; site: string | null; status: string };
const STATUS: Record<string, string> = { operational: "Operativo", observed: "Observado", out_of_service: "Fuera de servicio", retired: "Dado de baja" };

export default function ReportEquipmentPage() {
  const { id } = useParams<{ id: string }>();
  const [eq, setEq] = useState<Eq | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [damage, setDamage] = useState("");
  const [text, setText] = useState("");
  const [photo, setPhoto] = useState<File | null>(null);
  const [busy, setBusy] = useState(false);
  const [done, setDone] = useState(false);
  useEffect(() => { workerApi<Eq>(`/equipment/${id}`).then(setEq).catch((e) => setError(errorText(e))); }, [id]);

  async function send() {
    setBusy(true);
    setError(null);
    try {
      const fileId = photo ? (await uploadFile(photo, "EQE")).id : null;
      await workerApi(`/equipment/${id}/report`, { method: "POST", body: { damage, description: text, file_id: fileId } });
      setDone(true);
    } catch (e) {
      setError(errorText(e));
    } finally {
      setBusy(false);
    }
  }

  return (
    <>
      <Title sub="Cuéntanos qué le pasa al equipo. El área de SST recibe tu reporte.">Reportar un equipo</Title>
      {error && <Alert>{error}</Alert>}
      {!eq && !error && <Loading />}
      {eq && (
        <div className="space-y-4">
          <div className="rounded-2xl border border-line bg-surface p-3 text-sm">
            <b className="block">{eq.code} · {eq.type}</b>
            <span className="text-muted">{[eq.location, eq.site].filter(Boolean).join(" · ") || "Sin ubicación"} · {STATUS[eq.status] ?? eq.status}</span>
          </div>
          {done ? (
            <Alert tone="ok">Gracias. Tu reporte llegó al área de SST. <Link href="/mi" className="font-semibold underline">Volver al inicio</Link></Alert>
          ) : (
            <div className="space-y-3">
              <fieldset className="space-y-2">
                <legend className="text-sm font-semibold">¿Cómo está el equipo?</legend>
                {[["not_working", "No funciona"], ["damaged", "Está dañado, pero funciona"]].map(([v, l]) => (
                  <label key={v} className="flex items-center gap-2 rounded-xl border border-line bg-surface p-3 text-sm">
                    <input type="radio" name="damage" checked={damage === v} onChange={() => setDamage(v)} /> {l}
                  </label>
                ))}
              </fieldset>
              <label className="block text-sm"><span className="mb-1 block font-semibold">¿Qué le pasa?</span>
                <textarea className="input min-h-[96px]" value={text} onChange={(e) => setText(e.target.value)} placeholder="Por ejemplo: el extintor no tiene presión, falta el precinto…" /></label>
              <label className="block text-sm"><span className="mb-1 block font-semibold">Foto (opcional)</span>
                <input type="file" accept="image/*" capture="environment" className="text-sm" onChange={(e) => setPhoto(e.target.files?.[0] ?? null)} /></label>
              <BigButton onClick={send} loading={busy} disabled={busy || !damage || text.trim().length < 5}>Enviar reporte</BigButton>
            </div>
          )}
        </div>
      )}
    </>
  );
}
