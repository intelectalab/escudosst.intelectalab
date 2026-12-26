"use client";

// Panel › Proveedores y claves › Aula virtual: el dominio de los paquetes SCORM, el proveedor de video que se propone, el tamaño máximo y los
// meses que se guardan los mensajes de los foros. Todo empieza vacío y vacío significa apagado.

import { useEffect, useState } from "react";
import { api, ApiError } from "@/lib/api";
import { Button } from "@/components/ui/Button";
import { Chip } from "@/components/ui/Display";
import { FormField } from "@/components/ui/Form";

type Data = {
  content_domain: string | null; video_provider: string | null; video_max_mb: number | null; forum_months: number | null; xapi_months: number | null;
  providers: Record<string, string>; check: { ok: boolean; message: string; at: string } | null; app_host: string | null;
};
const blank = { content_domain: "", video_provider: "", video_max_mb: "", forum_months: "", xapi_months: "" };

export function AulaSettings({ canEdit, onSaved }: { canEdit: boolean; onSaved: (t: { text: string; tone: "ok" | "bad" }) => void }) {
  const [d, setD] = useState<Data | null>(null);
  const [f, setF] = useState(blank);
  const [errors, setErrors] = useState<Record<string, string[]>>({});
  const [busy, setBusy] = useState(false);
  const put = (x: Data) => {
    setD(x);
    setF({ content_domain: x.content_domain ?? "", video_provider: x.video_provider ?? "", video_max_mb: x.video_max_mb?.toString() ?? "", forum_months: x.forum_months?.toString() ?? "", xapi_months: x.xapi_months?.toString() ?? "" });
  };
  useEffect(() => { api<{ data: Data }>("/internal/aula").then((r) => put(r.data)).catch((e) => setErrors({ _: [(e as ApiError).detail ?? "No se pudo cargar."] })); }, []);
  const save = async () => {
    setBusy(true);
    setErrors({});
    const n = (v: string) => (v.trim() === "" ? null : Number(v));
    try {
      const r = await api<{ data: Data }>("/internal/aula", { method: "PUT", body: { content_domain: f.content_domain.trim() || null, video_provider: f.video_provider || null, video_max_mb: n(f.video_max_mb), forum_months: n(f.forum_months), xapi_months: n(f.xapi_months) } });
      put(r.data);
      onSaved({ text: "Aula virtual: guardado.", tone: "ok" });
    } catch (e) {
      const ae = e as ApiError;
      setErrors(ae.errors ?? { _: [ae.detail ?? "No se pudo guardar."] });
    } finally {
      setBusy(false);
    }
  };
  const check = async () => {
    setBusy(true);
    try {
      const r = await api<{ data: NonNullable<Data["check"]> }>("/internal/aula/check", { method: "POST" });
      setD((x) => x && { ...x, check: r.data });
    } catch (e) {
      onSaved({ text: (e as ApiError).detail ?? "No se pudo comprobar.", tone: "bad" });
    } finally {
      setBusy(false);
    }
  };
  const err = (k: string) => errors[k]?.[0];
  const set = (k: keyof typeof blank) => (e: { target: { value: string } }) => setF({ ...f, [k]: e.target.value });
  return (
    <section id="aula-virtual" className="scroll-mt-24 space-y-4 rounded-2xl border border-line bg-surface p-5 shadow-sm">
      <div className="flex flex-wrap items-start justify-between gap-2">
        <div><h2 className="font-display text-lg font-semibold">Aula virtual</h2><p className="text-sm text-muted">Valores generales de los cursos. Un campo vacío está apagado.</p></div>
        {d && <Chip tone={d.content_domain ? (d.check?.ok ? "ok" : "amber") : "na"} dot>{d.content_domain ? (d.check?.ok ? "Paquetes: se abren" : "Paquetes: dominio sin comprobar") : "Paquetes: solo se guardan"}</Chip>}
      </div>
      <div className="grid grid-cols-1 gap-3 lg:grid-cols-2">
        <div className="space-y-2">
          <FormField label="Dominio de los paquetes SCORM" error={err("content_domain")} hint="Vacío: los paquetes se suben y se revisan, pero no se abren.">
            <input className="input" autoComplete="off" disabled={!canEdit || !d} placeholder="Solo el dominio, sin https://" value={f.content_domain} onChange={set("content_domain")} />
          </FormField>
          <details className="rounded-lg border border-brand/30 bg-brand-soft/30 px-3 py-2 text-sm">
            <summary className="cursor-pointer font-semibold text-brand-strong">Qué es y cómo se pone</summary>
            <ol className="mt-2 list-decimal space-y-1 pl-5">
              <li>Un paquete es un curso hecho por otra empresa y trae su propio código. Por eso se abre en otra dirección, lejos de las cuentas de tus clientes.</li>
              <li>Compra un dominio distinto{d?.app_host ? ` de ${d.app_host}` : ""}. Es lo más seguro; un subdominio también funciona.</li>
              <li>En la página donde lo compraste, apúntalo (registro A) al mismo servidor de EscudoSST.</li>
              <li>Pide a soporte técnico que lo publique en el servidor con su certificado.</li>
              <li>Escríbelo aquí, guarda y presiona «Comprobar dominio».</li>
            </ol>
          </details>
          {d?.check && <p className={`text-sm ${d.check.ok ? "text-ok" : "text-bad"}`}>{d.check.message}<span className="block text-xs text-muted">Comprobado: {new Date(d.check.at).toLocaleString("es-PE", { timeZone: "America/Lima" })}</span></p>}
        </div>
        <div className="space-y-3">
          <FormField label="Proveedor de video que se propone" error={err("video_provider")} hint="Vacío: cada empresa elige el suyo. La cuenta y las claves son siempre de cada empresa.">
            <select className="input" disabled={!canEdit || !d} value={f.video_provider} onChange={set("video_provider")}><option value="">Sin proponer</option>{Object.entries(d?.providers ?? {}).map(([k, l]) => <option key={k} value={k}>{l}</option>)}</select>
          </FormField>
          <FormField label="Tamaño máximo por video (MB)" error={err("video_max_mb")} hint="Vacío: sin tope general.">
            <input className="input" inputMode="numeric" disabled={!canEdit || !d} value={f.video_max_mb} onChange={set("video_max_mb")} />
          </FormField>
          <FormField label="Meses que se guardan los mensajes de los foros" error={err("forum_months")} hint="Se cuentan desde que el foro se archiva; después se quitan los textos y los nombres. Vacío: no se borra nada. Consulta el plazo con un abogado: trata de datos personales.">
            <input className="input" inputMode="numeric" disabled={!canEdit || !d} value={f.forum_months} onChange={set("forum_months")} />
          </FormField>
          <FormField label="Meses que se guardan las declaraciones xAPI" error={err("xapi_months")} hint="Se cuentan desde que se cierra la matrícula. La nota y el certificado no se borran. Vacío: no se borra nada. Consulta el plazo con tu abogado.">
            <input className="input" inputMode="numeric" disabled={!canEdit || !d} value={f.xapi_months} onChange={set("xapi_months")} />
          </FormField>
          <p className="text-xs text-muted">Los minutos de video que incluye cada plan se escriben en Planes y módulos.</p>
        </div>
      </div>
      {err("_") && <p className="rounded-lg bg-bad-soft px-3 py-2 text-sm text-bad">{err("_")}</p>}
      {canEdit && d && <div className="flex flex-wrap gap-2"><Button variant="primary" icon="check" loading={busy} onClick={() => void save()}>Guardar</Button><Button disabled={busy || !d.content_domain || f.content_domain.trim() !== d.content_domain} onClick={() => void check()}>Comprobar dominio</Button></div>}
    </section>
  );
}
