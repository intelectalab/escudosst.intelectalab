"use client";

// Autoevaluación del puesto de teletrabajo en la app del trabajador (ESC-PSI-05): primero confirma que recibió la instrucción y
// recién entonces puede enviar el formulario oficial lleno.

import Link from "next/link";
import { useParams } from "next/navigation";
import { useEffect, useState } from "react";
import { Alert, BigButton, Loading, Title } from "@/components/worker/WorkerUi";
import { useWorker } from "@/components/worker/WorkerContext";
import { uploadFile } from "@/lib/records";
import { errorText, openProtectedFile, workerApi } from "@/lib/workerApp";

type Tele = { id: string; form: string; instruction: string; form_name: string; instructed_at: string | null; submitted_at: string | null; closed: boolean; visit: { mode: string; scheduled_at: string } | null };
const when = (iso: string) => new Intl.DateTimeFormat("es-PE", { dateStyle: "long", timeStyle: "short", timeZone: "America/Lima" }).format(new Date(iso));

export default function TeleworkPage() {
  const { id } = useParams<{ id: string }>();
  const { reload } = useWorker();
  const [t, setT] = useState<Tele | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [file, setFile] = useState<File | null>(null);
  const [busy, setBusy] = useState(false);
  useEffect(() => { workerApi<Tele>(`/telework/${id}`).then(setT).catch((e) => setError(errorText(e))); }, [id]);
  if (error && !t) return <Alert>{error}</Alert>;
  if (!t) return <Loading />;
  const run = async (fn: () => Promise<Tele>) => {
    setBusy(true);
    setError(null);
    try { setT(await fn()); reload(); } catch (e) { setError(errorText(e)); } finally { setBusy(false); }
  };
  const visit = t.visit && !t.closed && (
    <Alert tone="ok">{t.visit.mode === "physical" ? "Visitarán" : "Revisarán por medio digital"} tu espacio de trabajo el {when(t.visit.scheduled_at)}.</Alert>
  );
  if (t.submitted_at || t.closed) return (
    <div className="space-y-4"><Title>Autoevaluación de tu teletrabajo</Title>{visit}
      <Alert tone="ok">{t.submitted_at ? "Tu formulario ya fue enviado. El área de SST lo revisa y te avisa si hay algo que mejorar." : "Esta autoevaluación ya se cerró."}</Alert>
      <Link href="/mi" className="text-sm font-semibold text-brand-strong underline">Volver al inicio</Link></div>
  );
  return (
    <div className="space-y-4">
      <Title sub={`Formulario oficial: ${t.form}`}>Autoevaluación de tu teletrabajo</Title>
      {error && <Alert>{error}</Alert>}
      {visit}
      <section className="space-y-2 rounded-2xl border border-line bg-surface p-4">
        <h2 className="font-semibold">1. Lee la instrucción</h2>
        <p className="whitespace-pre-line text-sm">{t.instruction}</p>
        {t.instructed_at ? <p className="text-sm font-semibold text-ok">Confirmaste que la recibiste.</p>
          : <BigButton loading={busy} disabled={busy} onClick={() => run(() => workerApi<Tele>(`/telework/${id}/instructed`, { method: "POST" }))}>Recibí la instrucción</BigButton>}
      </section>
      <section className={`space-y-3 rounded-2xl border border-line bg-surface p-4 ${t.instructed_at ? "" : "opacity-60"}`}>
        <h2 className="font-semibold">2. Llena y envía el formulario</h2>
        {!t.instructed_at ? <p className="text-sm text-muted">Se habilita cuando confirmes la instrucción.</p> : (
          <>
            <button type="button" className="text-sm font-semibold text-brand-strong underline" onClick={() => openProtectedFile(`/me/worker/telework/${id}/form`).catch((e) => setError(errorText(e)))}>Abrir el formulario ({t.form_name})</button>
            <label className="block text-sm"><span className="mb-1 block font-semibold">Formulario lleno (archivo o foto)</span>
              <input type="file" accept=".pdf,.doc,.docx,image/*" className="text-sm" onChange={(e) => setFile(e.target.files?.[0] ?? null)} /></label>
            <BigButton loading={busy} disabled={busy || !file} onClick={() => run(async () => workerApi<Tele>(`/telework/${id}/submit`, { method: "POST", body: { file_id: (await uploadFile(file!, "PSI")).id } }))}>Enviar formulario</BigButton>
          </>
        )}
      </section>
    </div>
  );
}
