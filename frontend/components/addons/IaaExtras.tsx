"use client";

// Asistente (M-IAA): «Leer documento» (SCR-IAA-03: sube el PDF de un requerimiento SUNAFIL y propone el expediente) y
// «Cursos sugeridos» (SCR-IAA-04: cursos del aula por cargo; al aceptarlos quedan en la bandeja de recomendaciones por
// aprobar del aula). Antes de procesar se quitan nombres, DNI, teléfonos y correos.

import Link from "next/link";
import { useState } from "react";
import { RefSelect } from "@/components/records/ModuleRecords";
import { Button } from "@/components/ui/Button";
import { api, ApiError } from "@/lib/api";
import { useSingleFlight } from "@/lib/useSingleFlight";
import { recordsHref, uploadFile, type RecordField } from "@/lib/records";

const ref = (name: string, label: string, target: string): RecordField => ({ name, label, type: "ref", ref: target });

/** SCR-IAA-03: qué documento se lee. */
export function IaaDocuments() {
  const [kind, setKind] = useState<"sunafil" | "monitoring" | "contractor">("sunafil");
  const KINDS: [typeof kind, string][] = [["sunafil", "Requerimiento SUNAFIL"], ["monitoring", "Informe de monitoreo"], ["contractor", "Documento de contratista"]];
  return (
    <div className="space-y-3">
      <div className="flex flex-wrap gap-2" role="tablist" aria-label="Tipo de documento">
        {KINDS.map(([k, l]) => (
          <button key={k} role="tab" aria-selected={kind === k} onClick={() => setKind(k)}
            className={`rounded-full px-4 py-2 text-sm font-semibold ${kind === k ? "bg-brand text-white" : "border border-line hover:border-brand"}`}>{l}</button>
        ))}
      </div>
      {kind === "sunafil" ? <IaaDocument /> : <IaaReportRead key={kind} kind={kind} />}
    </div>
  );
}

type Reading = { monitoring_point_id: string; point: string; agent: string | null; value: number; unit: string | null; measured_on: string | null; line: string };

/** Informe de monitoreo (MAG) o documento de contratista (CTR): datos leídos como sugerencia; la persona corrige y acepta. */
function IaaReportRead({ kind }: { kind: "monitoring" | "contractor" }) {
  const monitoring = kind === "monitoring";
  const [target, setTarget] = useState("");
  const [busy, setBusy] = useState(false);
  const [msg, setMsg] = useState<string | null>(null);
  const [s, setS] = useState<Suggestion | null>(null);
  const [form, setForm] = useState<Record<string, string>>({});
  const [readings, setReadings] = useState<(Reading & { keep: boolean })[]>([]);
  const [hidden, setHidden] = useState<string[]>([]);
  const [ocr, setOcr] = useState(false);
  const [done, setDone] = useState<string | null>(null);
  const FIELDS: [string, string, string][] = monitoring
    ? [["provider_name", "Laboratorio o proveedor", "text"], ["provider_ruc", "RUC del proveedor", "text"], ["laboratory_accreditation", "Acreditación", "text"], ["starts_on", "Desde", "date"], ["ends_on", "Hasta", "date"]]
    : [["issued_on", "Fecha de emisión", "date"], ["expires_on", "Fecha de vencimiento", "date"]];

  const read = async (file?: File) => {
    if (!file) return;
    setBusy(true); setMsg(null); setS(null); setDone(null);
    try {
      const f = await uploadFile(file, monitoring ? "MAG" : "CTR");
      const r = await api<{ data: { suggestion: Suggestion; redacted: string[]; ocr?: boolean } }>("/iaa/document/read", { method: "POST", withCompany: true,
        body: { file_id: f.id, kind, ...(target ? (monitoring ? { campaign_id: target } : { contractor_id: target }) : {}) } });
      const p = r.data.suggestion.payload;
      setS(r.data.suggestion); setHidden(r.data.redacted); setOcr(!!r.data.ocr);
      setForm(Object.fromEntries(FIELDS.map(([k]) => [k, String(p[k] ?? "")])));
      setReadings(((p.readings as Reading[] | undefined) ?? []).map((x) => ({ ...x, keep: true })));
      if (!monitoring && !target && p.contractor_id) setTarget(String(p.contractor_id));
    } catch (e) { setMsg(err(e)); } finally { setBusy(false); }
  };
  const accept = async () => {
    if (!s) return;
    const p = s.payload;
    const edit: Record<string, unknown> = Object.fromEntries(Object.entries(form).filter(([k, v]) => v !== String(p[k] ?? "")));
    if (monitoring) {
      if (target && target !== s.target_id) edit.campaign_id = target;
      if (readings.some((x) => !x.keep)) edit.readings = readings.filter((x) => x.keep).map((x) => ({ ...x, keep: undefined }));
    } else if (target && target !== String(p.contractor_id ?? "")) edit.contractor_id = target;
    try {
      const r = await api<{ data: { campaign_id?: string; measurements?: number; errors?: string[]; document_id?: string } }>(`/iaa/suggestions/${s.id}/accept`,
        { method: "POST", withCompany: true, body: Object.keys(edit).length ? { [monitoring ? "report" : "document"]: edit } : {} });
      setDone(monitoring
        ? `Campaña actualizada con el informe adjunto y ${r.data.measurements ?? 0} medición(es) en borrador.${r.data.errors?.length ? ` No se registraron: ${r.data.errors.join(" · ")}` : ""}`
        : "Documento registrado como presentado: lo revisa el responsable de contratistas.");
    } catch (e) { setMsg(err(e)); }
  };
  return (
    <section className="space-y-3 rounded-xl border border-line bg-surface p-4 text-sm">
      <div>
        <p className="font-semibold">{monitoring ? "Leer un informe de monitoreo" : "Leer un documento de contratista"}</p>
        <p className="text-xs text-muted">
          {monitoring
            ? "Sube el PDF del laboratorio: el asistente propone el proveedor, el periodo y las mediciones de tus puntos de monitoreo (los reconoce por su código). Tú revisas antes de cargarlas: quedan en borrador."
            : "Sube el PDF que presentó la contratista: el asistente propone la contratista (por su RUC), el requisito que cumple y las fechas de emisión y vencimiento. Tú revisas antes de registrarlo."}
        </p>
      </div>
      <label className="block max-w-md text-xs">{monitoring ? "Campaña de monitoreo" : "Contratista (si no, se busca por el RUC del documento)"}
        <div className="mt-1">
          {monitoring
            ? <RefSelect code="MAG" table="measurements" f={ref("campaign_id", "Campaña", "monitoring_campaigns")} value={target} disabled={busy} invalid={false} onChange={(v) => setTarget((v as string) ?? "")} />
            : <RefSelect code="CTR" table="contractor_documents" f={ref("contractor_id", "Contratista", "contractors")} value={target} disabled={busy} invalid={false} onChange={(v) => setTarget((v as string) ?? "")} />}
        </div>
      </label>
      <label className="inline-flex cursor-pointer items-center gap-2 rounded-lg border border-line px-3 py-2 font-semibold hover:border-brand">
        {busy ? "Leyendo…" : "Subir PDF"}
        <input type="file" accept="application/pdf,.pdf" className="hidden" disabled={busy} onChange={(e) => { void read(e.target.files?.[0]); e.target.value = ""; }} />
      </label>
      {msg && <p className="text-bad">{msg}</p>}
      {s && !done && (
        <div className="space-y-2 rounded-lg bg-bg p-3">
          {ocr && <p className="text-xs font-semibold text-amber-ink">Documento escaneado: se leyó como imagen. Revisa cada dato con el original.</p>}
          {hidden.length > 0 && <p className="text-xs text-muted">Se ocultaron {hidden.map((h) => HIDDEN[h] ?? h).join(", ")} antes de procesar.</p>}
          {!monitoring && <p className="text-xs">Requisito: <b>{String(s.payload.requirement ?? "No se reconoció: elígelo luego en el documento")}</b></p>}
          <div className="grid gap-2 sm:grid-cols-2">
            {FIELDS.map(([k, l, t]) => (
              <label key={k} className="block text-xs">{l}<input className="input mt-1" type={t} value={form[k] ?? ""} onChange={(e) => setForm({ ...form, [k]: e.target.value })} /></label>
            ))}
          </div>
          {monitoring && (
            readings.length === 0 ? <p className="text-xs text-muted">No se reconocieron mediciones de tus puntos de monitoreo: regístralas en la campaña.</p> : (
              <ul className="divide-y divide-line rounded-lg border border-line bg-surface">
                {readings.map((x, i) => (
                  <li key={i} className="flex items-start gap-2 p-2 text-xs">
                    <input type="checkbox" className="mt-0.5" checked={x.keep} aria-label={`Cargar la medición de ${x.point}`} onChange={() => setReadings(readings.map((y, k) => (k === i ? { ...y, keep: !y.keep } : y)))} />
                    <span><b>{x.point}</b>{x.agent ? ` · ${x.agent}` : ""} · {x.value} {x.unit ?? ""}{x.measured_on ? ` · ${x.measured_on}` : ""}<span className="block text-muted">{x.line}</span></span>
                  </li>
                ))}
              </ul>
            )
          )}
          {s.rationale && <p className="text-xs text-muted">{s.rationale}</p>}
          <Button variant="primary" size="sm" disabled={!target && (monitoring || !s.payload.contractor_id)} onClick={() => void accept()}>
            {monitoring ? "Cargar a la campaña" : "Registrar el documento"}
          </Button>
        </div>
      )}
      {done && <p className="text-ok">{done}</p>}
    </section>
  );
}

type Suggestion = { id: string; status: string; target_id?: string | null; rationale: string | null; confidence: number | null; payload: Record<string, unknown> };
const err = (e: unknown) => (e instanceof ApiError ? Object.values(e.errors ?? {})[0]?.[0] ?? e.detail ?? e.title : "No se pudo completar.");
const HIDDEN: Record<string, string> = { PERSONA: "nombres", DNI: "DNI", RUC: "RUC de persona", "TELÉFONO": "teléfonos", CORREO: "correos" };

export function IaaDocument() {
  const [busy, setBusy] = useState(false);
  const [msg, setMsg] = useState<string | null>(null);
  const [s, setS] = useState<Suggestion | null>(null);
  const [hidden, setHidden] = useState<string[]>([]);
  const [form, setForm] = useState<Record<string, string>>({});
  const [done, setDone] = useState<string | null>(null);
  const [ocr, setOcr] = useState(false);
  const [docsText, setDocsText] = useState("");
  const [preview, setPreview] = useState("");
  const once = useSingleFlight();

  const read = async (file?: File) => {
    if (!file) return;
    setBusy(true); setMsg(null); setS(null); setDone(null);
    try {
      const f = await uploadFile(file, "SUN");
      const r = await api<{ data: { suggestion: Suggestion; redacted: string[]; ocr?: boolean; preview?: string } }>("/iaa/document/read", { method: "POST", withCompany: true, body: { file_id: f.id } });
      setS(r.data.suggestion); setHidden(r.data.redacted); setOcr(!!r.data.ocr); setPreview(r.data.preview ?? "");
      setDocsText(((r.data.suggestion.payload.requested_documents as string[] | undefined) ?? []).join("\n"));
      const p = r.data.suggestion.payload;
      setForm({ inspection_order_number: String(p.inspection_order_number ?? ""), inspector_name: String(p.inspector_name ?? ""),
        appearance_at: String(p.appearance_at ?? "").slice(0, 16), period_from: String(p.period_from ?? ""), period_to: String(p.period_to ?? "") });
    } catch (e) { setMsg(err(e)); } finally { setBusy(false); }
  };
  const accept = async () => {
    if (!s) return;
    const p = s.payload;
    const edit: Record<string, unknown> = Object.fromEntries(Object.entries(form).filter(([k, v]) => v !== "" && v !== String(p[k] ?? "").slice(0, k === "appearance_at" ? 16 : undefined)));
    const docs = docsText.split("\n").map((d) => d.trim()).filter(Boolean);
    if (docs.join("\n") !== ((p.requested_documents as string[] | undefined) ?? []).join("\n")) edit.requested_documents = docs;
    await once.run(async () => {
      try {
        const r = await api<{ data: { dossier_id: string } }>(`/iaa/suggestions/${s.id}/accept`, { method: "POST", withCompany: true, body: Object.keys(edit).length ? { dossier: edit } : {} });
        setDone(r.data.dossier_id);
      } catch (e) { setMsg(err(e)); }
    });
  };
  const input = (k: string, label: string, type = "text") => (
    <label className="block text-xs">{label}<input className="input mt-1" type={type} value={form[k] ?? ""} onChange={(e) => setForm({ ...form, [k]: e.target.value })} /></label>
  );
  return (
    <section className="space-y-3 rounded-xl border border-line bg-surface p-4 text-sm">
      <div>
        <p className="font-semibold">Leer un requerimiento de SUNAFIL</p>
        <p className="text-xs text-muted">Sube el PDF del requerimiento: el asistente propone la orden, el inspector, la comparecencia, el periodo y los documentos pedidos. Tú revisas y corriges antes de crear el expediente.</p>
      </div>
      <ul className="list-disc space-y-0.5 pl-5 text-xs text-muted">
        <li>Mejor el PDF original que llega a la casilla electrónica de SUNAFIL: se lee completo.</li>
        <li>Si es escaneado o una foto: que esté nítido, derecho, con buena luz y sin sombras ni dobleces.</li>
        <li>Lo que no encuentre queda vacío: complétalo tú en el formulario.</li>
      </ul>
      <label className="inline-flex cursor-pointer items-center gap-2 rounded-lg border border-line px-3 py-2 font-semibold hover:border-brand">
        {busy ? "Leyendo…" : "Subir PDF"}
        <input type="file" accept="application/pdf,.pdf" className="hidden" disabled={busy} onChange={(e) => { void read(e.target.files?.[0]); e.target.value = ""; }} />
      </label>
      {msg && <p className="text-bad">{msg}</p>}
      {s && !done && (
        <div className="space-y-2 rounded-lg bg-bg p-3">
          {ocr && <p className="text-xs font-semibold text-amber-ink">Documento escaneado: se leyó como imagen. Revisa cada dato con el original.</p>}
          {hidden.length > 0 && <p className="text-xs text-muted">Se ocultaron {hidden.map((h) => HIDDEN[h] ?? h).join(", ")} antes de procesar.</p>}
          <div className="grid gap-2 sm:grid-cols-2">
            {input("inspection_order_number", "Orden de inspección")}
            {input("inspector_name", "Inspector")}
            {input("appearance_at", "Comparecencia", "datetime-local")}
            <div className="grid grid-cols-2 gap-2">{input("period_from", "Periodo desde", "date")}{input("period_to", "Periodo hasta", "date")}</div>
          </div>
          <label className="block text-xs">Documentos pedidos (uno por línea; corrige, agrega o borra)
            <textarea className="input mt-1 min-h-28" value={docsText} onChange={(e) => setDocsText(e.target.value)} placeholder="Ej.: Matriz IPERC vigente" />
          </label>
          {preview && (
            <details className="text-xs">
              <summary className="cursor-pointer text-brand">Ver el texto que se leyó del documento</summary>
              <pre className="mt-1 max-h-56 overflow-auto whitespace-pre-wrap rounded bg-surface p-2 text-[11px]">{preview}</pre>
            </details>
          )}
          <Button variant="primary" size="sm" loading={once.busy} onClick={() => void accept()}>Crear el expediente con estos datos</Button>
        </div>
      )}
      {done && <p className="text-ok">Expediente creado. <Link className="underline" href={recordsHref("SUN", "inspection_dossiers", { open: done })}>Ábrelo para armarlo</Link>.</p>}
    </section>
  );
}

const SCOPES: ["position" | "person" | "buyer_company", string][] = [["position", "Por cargo"], ["person", "Por persona"], ["buyer_company", "Por empresa compradora"]];

export function IaaCourses() {
  const [busy, setBusy] = useState(false);
  const [list, setList] = useState<Suggestion[] | null>(null);
  const [msg, setMsg] = useState<string | null>(null);
  // SCR-IAA-04: por cargo, por persona o por empresa compradora (RUC).
  const [scope, setScope] = useState<"position" | "person" | "buyer_company">("position");
  const [worker, setWorker] = useState("");
  const [ruc, setRuc] = useState("");
  const run = async () => {
    setBusy(true); setMsg(null);
    const body = scope === "person" ? { scope, worker_id: worker } : scope === "buyer_company" ? { scope, buyer_company_ruc: ruc.trim() } : {};
    try { setList((await api<{ data: { suggestions: Suggestion[] } }>("/iaa/courses/suggest", { method: "POST", withCompany: true, body })).data.suggestions); }
    catch (e) { setMsg(err(e)); } finally { setBusy(false); }
  };
  const act = async (s: Suggestion, ok: boolean) => {
    try {
      await api(`/iaa/suggestions/${s.id}/${ok ? "accept" : "reject"}`, { method: "POST", withCompany: true, body: {} });
      setList((l) => (l ?? []).map((x) => (x.id === s.id ? { ...x, status: ok ? "accepted" : "discarded" } : x)));
    } catch (e) { setMsg(err(e)); }
  };
  return (
    <section className="space-y-3 rounded-xl border border-line bg-surface p-4 text-sm">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <div>
          <p className="font-semibold">Cursos sugeridos</p>
          <p className="text-xs text-muted">Compara los cursos publicados del aula con los peligros del IPERC y las capacitaciones exigidas del cargo, los cursos que la persona ya llevó o lo que la empresa compradora ya compró. Al aceptar, quedan en la bandeja de recomendaciones del aula: no se envían hasta que alguien las apruebe.</p>
        </div>
        <Button size="sm" onClick={() => void run()} disabled={busy || (scope === "person" && !worker) || (scope === "buyer_company" && !/^(10|15|17|20)\d{9}$/.test(ruc.trim()))}>{busy ? "Buscando…" : "Sugerir cursos"}</Button>
      </div>
      <div className="flex flex-wrap items-end gap-3">
        <div className="flex flex-wrap gap-1" role="tablist" aria-label="Sugerir cursos">
          {SCOPES.map(([k, l]) => (
            <button key={k} role="tab" aria-selected={scope === k} onClick={() => { setScope(k); setList(null); }}
              className={`rounded-full px-3 py-1.5 text-xs font-semibold ${scope === k ? "bg-brand text-white" : "border border-line hover:border-brand"}`}>{l}</button>
          ))}
        </div>
        {scope === "person" && (
          <div className="w-72"><RefSelect code="AUL" table="course_recommendations" f={ref("worker_id", "Persona", "workers")} value={worker} disabled={busy} invalid={false} onChange={(v) => setWorker((v as string) ?? "")} /></div>
        )}
        {scope === "buyer_company" && (
          <label className="text-xs">RUC de la empresa compradora<input className="input mt-1 w-48" inputMode="numeric" maxLength={11} value={ruc} onChange={(e) => setRuc(e.target.value.replace(/\D/g, ""))} /></label>
        )}
      </div>
      {msg && <p className="text-bad">{msg}</p>}
      {list && list.length === 0 && <p className="text-muted">No hay cursos nuevos que sugerir: los cargos ya los llevan o no hay coincidencias.</p>}
      {list && list.length > 0 && (
        <ul className="divide-y divide-line">
          {list.map((s) => (
            <li key={s.id} className="flex flex-wrap items-center justify-between gap-2 py-2">
              <span>
                <b>{String(s.payload.course)}</b> → {s.payload.scope === "buyer_company" ? `${String(s.payload.buyer_company_name ?? "Empresa")} (RUC ${String(s.payload.buyer_company_ruc)})`
                  : s.payload.scope === "person" ? `la persona elegida${s.payload.position ? ` · ${String(s.payload.position)}` : ""}` : `${String(s.payload.position)} · ${String(s.payload.workers)} trabajador(es)`}
                <span className="block text-xs text-muted">{s.rationale}</span>
              </span>
              {s.status === "pending" ? (
                <span className="flex gap-2">
                  <Button size="sm" variant="primary" onClick={() => void act(s, true)}>Enviar a la bandeja</Button>
                  <Button size="sm" onClick={() => void act(s, false)}>Descartar</Button>
                </span>
              ) : <span className="text-xs text-muted">{s.status === "discarded" ? "Descartada" : "En la bandeja del aula"}</span>}
            </li>
          ))}
        </ul>
      )}
    </section>
  );
}

// ─────────────── §12: sugerencias aplicables en ATS y RISST ───────────────

/** ATS: peligros, riesgos y controles para la tarea (o un paso) del ATS en borrador; RISST: secciones del art. 74 que el borrador ya incluye. */
export function IaaAtsRisst() {
  const [ats, setAts] = useState("");
  const [risst, setRisst] = useState("");
  const [busy, setBusy] = useState<"ats" | "ris" | null>(null);
  const [msg, setMsg] = useState<string | null>(null);
  const [steps, setSteps] = useState<Suggestion[] | null>(null);
  const [outline, setOutline] = useState<{ s: Suggestion; picked: string[] } | null>(null);
  const [done, setDone] = useState<string | null>(null);

  const suggestAts = async () => {
    setBusy("ats"); setMsg(null); setDone(null);
    try { setSteps((await api<{ data: { suggestions: Suggestion[] } }>("/iaa/ats/suggest", { method: "POST", withCompany: true, body: { ats_form_id: ats } })).data.suggestions); }
    catch (e) { setMsg(err(e)); } finally { setBusy(null); }
  };
  const actAts = async (s: Suggestion, ok: boolean) => {
    try {
      await api(`/iaa/suggestions/${s.id}/${ok ? "accept" : "reject"}`, { method: "POST", withCompany: true, body: {} });
      setSteps((l) => (l ?? []).map((x) => (x.id === s.id ? { ...x, status: ok ? "accepted" : "discarded" } : x)));
    } catch (e) { setMsg(err(e)); }
  };
  const readRisst = async () => {
    setBusy("ris"); setMsg(null); setDone(null);
    try {
      const r = await api<{ data: { suggestion: Suggestion } }>("/iaa/risst/outline", { method: "POST", withCompany: true, body: { risst_version_id: risst } });
      setOutline({ s: r.data.suggestion, picked: (r.data.suggestion.payload.content_outline as string[]) ?? [] });
    } catch (e) { setMsg(err(e)); } finally { setBusy(null); }
  };
  const acceptRisst = async () => {
    if (!outline) return;
    const proposed = (outline.s.payload.content_outline as string[]) ?? [];
    const same = proposed.length === outline.picked.length && proposed.every((x) => outline.picked.includes(x));
    try {
      await api(`/iaa/suggestions/${outline.s.id}/accept`, { method: "POST", withCompany: true, body: same ? {} : { risst: { content_outline: outline.picked } } });
      setOutline(null);
      setDone("Secciones marcadas en el borrador del reglamento.");
    } catch (e) { setMsg(err(e)); }
  };
  const sections = (outline?.s.payload.sections as { name: string; found: boolean }[] | undefined) ?? [];

  return (
    <div className="space-y-4">
      {msg && <p className="rounded-lg bg-bad-soft px-4 py-3 text-sm text-bad">{msg}</p>}
      {done && <p className="rounded-lg bg-ok-soft px-4 py-3 text-sm text-ok">{done}</p>}
      <section className="space-y-3 rounded-xl border border-line bg-surface p-4 text-sm">
        <div>
          <p className="font-semibold">Pasos para un ATS</p>
          <p className="text-xs text-muted">Propone peligros, riesgos y controles por jerarquía para la tarea del ATS (en borrador). Cada propuesta aceptada se agrega como un paso nuevo; revísalo y ajústalo en el ATS.</p>
        </div>
        <div className="flex flex-wrap items-end gap-2">
          <div className="w-80"><RefSelect code="ATS" table="ats_steps" f={ref("ats_form_id", "ATS", "ats_forms")} value={ats} disabled={!!busy} invalid={false} onChange={(v) => { setAts((v as string) ?? ""); setSteps(null); }} /></div>
          <Button size="sm" icon="sparkle" loading={busy === "ats"} disabled={!ats} onClick={() => void suggestAts()}>Sugerir pasos</Button>
        </div>
        {steps && steps.length === 0 && <p className="text-muted">No encontré peligros para esa tarea. Describe mejor la tarea, los equipos o el lugar en el ATS.</p>}
        {steps && steps.length > 0 && (
          <ul className="divide-y divide-line rounded-lg border border-line">
            {steps.map((s) => (
              <li key={s.id} className="flex flex-wrap items-start justify-between gap-2 p-3">
                <span className="min-w-0 flex-1">
                  <b>{String(s.payload.hazards)}</b>{s.payload.risks ? ` · ${String(s.payload.risks)}` : ""}
                  <span className="block whitespace-pre-line text-xs text-muted">{String(s.payload.controls)}</span>
                </span>
                {s.status === "pending" ? (
                  <span className="flex gap-2">
                    <Button size="sm" variant="primary" onClick={() => void actAts(s, true)}>Agregar paso</Button>
                    <Button size="sm" onClick={() => void actAts(s, false)}>Descartar</Button>
                  </span>
                ) : <span className="text-xs text-muted">{s.status === "discarded" ? "Descartada" : "Agregado al ATS"}</span>}
              </li>
            ))}
          </ul>
        )}
        {ats && <Link className="text-xs text-brand underline" href={recordsHref("ATS", "ats_forms", { open: ats })}>Abrir el ATS</Link>}
      </section>

      <section className="space-y-3 rounded-xl border border-line bg-surface p-4 text-sm">
        <div>
          <p className="font-semibold">Secciones del RISST</p>
          <p className="text-xs text-muted">Lee el texto (o el PDF) del borrador del reglamento y propone qué secciones mínimas del art. 74 ya incluye. Marca solo las que de verdad tiene: sin todas, la versión no se envía a aprobación.</p>
        </div>
        <div className="flex flex-wrap items-end gap-2">
          <div className="w-80"><RefSelect code="RIS" table="risst_deliveries" f={ref("risst_version_id", "Versión del RISST", "risst_versions")} value={risst} disabled={!!busy} invalid={false} onChange={(v) => { setRisst((v as string) ?? ""); setOutline(null); }} /></div>
          <Button size="sm" icon="sparkle" loading={busy === "ris"} disabled={!risst} onClick={() => void readRisst()}>Revisar secciones</Button>
        </div>
        {outline && (
          <div className="space-y-2 rounded-lg bg-bg p-3">
            <ul className="space-y-1">
              {sections.map((x) => (
                <li key={x.name}>
                  <label className="flex items-center gap-2">
                    <input type="checkbox" checked={outline.picked.includes(x.name)}
                      onChange={() => setOutline({ ...outline, picked: outline.picked.includes(x.name) ? outline.picked.filter((y) => y !== x.name) : [...outline.picked, x.name] })} />
                    {x.name} {!x.found && <span className="text-xs text-amber-ink">· no la encontré en el texto</span>}
                  </label>
                </li>
              ))}
            </ul>
            {outline.s.rationale && <p className="text-xs text-muted">{outline.s.rationale}</p>}
            <Button size="sm" variant="primary" onClick={() => void acceptRisst()}>Marcar en el borrador</Button>
          </div>
        )}
      </section>
    </div>
  );
}
