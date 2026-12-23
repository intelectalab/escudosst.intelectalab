"use client";

// Ficha 360° del trabajador (M-TRB, SCR-TRB-02): cabecera con nombre, documento enmascarado, puesto, sede y chip
// «Habilitado / No habilitado» (semáforo de requisitos), y pestañas Datos · Asignaciones · Capacitaciones · EPP ·
// Aptitud (solo el estado, nunca datos clínicos) · SCTR · Eventos · Legajo (sus documentos). Cada pestaña lista los registros
// del trabajador en su módulo (f[worker_id]): se agregan y se abren aquí mismo, y dice de dónde salen. En «Datos», el
// estado del consentimiento de datos.

import Link from "next/link";
import { useParams } from "next/navigation";
import { useEffect, useMemo, useState } from "react";
import { useApp } from "@/components/AppContext";
import { Icon } from "@/components/ui/Icon";
import { EnabledChip, RequirementChips, useRequirements } from "@/components/modules/WorkerChecks";
import { WorkerAppActivation } from "@/components/worker/WorkerAppActivation";
import { WorkerConsentStatus } from "@/components/records/WorkerExtras";
import { ResourcePanel } from "@/components/records/ModuleRecords";
import { openDocumentPreview } from "@/components/DocumentPreview";
import { Button } from "@/components/ui/Button";
import { FormField } from "@/components/ui/Form";
import { Modal } from "@/components/ui/Modal";
import type { ApiError } from "@/lib/api";
import { displayValue, records, recordsHref, type ModuleSchema, type RecordField, type RecordResource, type RecordRow } from "@/lib/records";

type Tab = {
  key: string; label: string; module: string; table: string; columns?: string[];
  /** De dónde salen los registros de esta pestaña. */
  hint?: string;
  link?: { text: string; href: string };
};

const TABS: Tab[] = [
  { key: "data", label: "Datos", module: "TRB", table: "workers" },
  { key: "assign", label: "Asignaciones", module: "TRB", table: "worker_assignments", columns: ["site_id", "area_id", "position_id", "starts_on", "ends_on", "is_primary"],
    hint: "Dónde trabaja y desde cuándo. Si cambia de puesto, agrega una asignación nueva." },
  { key: "cap", label: "Capacitaciones", module: "CAP", table: "training_certificates", columns: ["course_title", "certificate_code", "issued_on", "expires_on", "status"],
    hint: "Aquí no se agrega a mano: el certificado aparece solo cuando el trabajador asiste a una capacitación y se emiten los certificados.",
    link: { text: "Ir a Capacitaciones", href: recordsHref("CAP", "trainings") } },
  { key: "epp", label: "EPP", module: "EPP", table: "ppe_deliveries", columns: ["ppe_item_id", "quantity", "delivered_at", "expires_on", "status"],
    hint: "Los equipos que se le entregaron. «Agregar» registra una entrega nueva." },
  // Solo el estado de aptitud y su vigencia (RN-TRB-09, RN-PTR-02): ningún dato clínico.
  { key: "emo", label: "Aptitud", module: "EMO", table: "fitness_status", columns: ["status", "valid_from", "valid_until", "is_current"],
    hint: "Aquí no se agrega a mano: lo registra el médico ocupacional al terminar el examen. Solo se ve si está apto, nunca el diagnóstico.",
    link: { text: "Ir a Exámenes médicos", href: recordsHref("EMO", "medical_exam_orders") } },
  { key: "sct", label: "SCTR", module: "SCT", table: "sctr_coverages", columns: ["sctr_policy_id", "covered_from", "covered_until", "status"],
    hint: "Su seguro de trabajo de riesgo. «Agregar» lo incluye en una póliza ya registrada." },
  { key: "acc", label: "Eventos", module: "ACC", table: "event_people", columns: ["event_id", "person_role", "injury_type", "lost_days"],
    hint: "Accidentes e incidentes en los que participó. «Agregar» lo suma a un evento ya registrado.",
    link: { text: "Registrar un evento nuevo", href: recordsHref("ACC", "sst_events") } },
  { key: "doc", label: "Legajo", module: "TRB", table: "worker_documents", columns: ["title", "document_kind", "issued_on", "expires_on", "status"],
    hint: "El legajo es la carpeta de documentos del trabajador: contrato, copia del DNI, constancias. Lo de las otras pestañas no se vuelve a subir aquí." },
];

const DATA_FIELDS = ["document_type", "full_name", "birth_on", "sex", "nationality", "phone_e164", "personal_email", "emergency_contact_name", "emergency_contact_phone",
  "employee_code", "hire_on", "employment_type", "contract_type", "current_site_id", "current_area_id", "current_position_id", "termination_on", "status"];

/** «PE» → «Perú». */
const countryName = (v: unknown) => {
  const code = String(v ?? "").trim().toUpperCase();
  if (!/^[A-Z]{2}$/.test(code)) return String(v ?? "") || "—";
  return new Intl.DisplayNames(["es"], { type: "region" }).of(code) ?? code;
};

const schemas = new Map<string, Promise<ModuleSchema>>();
const schemaOf = (code: string) => {
  if (!schemas.has(code)) schemas.set(code, records.schema(code).catch((e) => { schemas.delete(code); throw e; }));
  return schemas.get(code)!;
};

export default function WorkerPage() {
  const { id } = useParams<{ id: string }>();
  const { modules } = useApp();
  const [worker, setWorker] = useState<RecordRow | null>(null);
  const [fields, setFields] = useState<RecordField[]>([]);
  const [error, setError] = useState<string | null>(null);
  const [tab, setTab] = useState("data");
  const [canEdit, setCanEdit] = useState(false);
  const [ending, setEnding] = useState(false);
  const [version, setVersion] = useState(0);
  const { data: req } = useRequirements([id]);
  const r = req[id];

  useEffect(() => {
    Promise.all([records.get("TRB", "workers", id), schemaOf("TRB")])
      .then(([w, s]) => {
        setWorker(w.data);
        const res = s.resources.find((x) => x.table === "workers");
        setFields(res?.fields ?? []);
        setCanEdit(!!res?.can.update && s.mode !== "read_only");
      })
      .catch((e) => setError(e?.detail ?? "No se pudo abrir la ficha del trabajador."));
  }, [id, version]);

  const usable = (code: string) => {
    const m = modules.find((x) => x.code === code);
    return !!m && m.role_can_use && (m.mode === "enabled" || m.mode === "read_only");
  };
  const tabs = TABS.filter((t) => usable(t.module));
  const current = tabs.find((t) => t.key === tab) ?? tabs[0];

  if (error) {
    return (
      <div className="space-y-3 rounded-xl border border-line bg-surface p-8">
        <h1 className="text-xl font-semibold">Ficha no disponible</h1>
        <p className="text-muted">{error}</p>
        <Link href="/m/trb" className="inline-block rounded-lg border border-line px-4 py-2 hover:bg-bg">Volver a trabajadores</Link>
      </div>
    );
  }
  if (!worker) return <div className="h-48 animate-pulse rounded-xl bg-surface" />;

  const label = (k: string) => (worker[`${k}__label`] as string) || "";
  return (
    <div className="space-y-4">
      <nav aria-label="Migas de pan" className="text-xs text-muted">
        EscudoSST › <Link href="/m/trb" className="hover:text-brand">Trabajadores</Link> › <span className="text-fg">{String(worker.full_name ?? "")}</span>
      </nav>
      <header className="flex flex-col gap-4 rounded-xl border border-line bg-surface p-4 xl:flex-row xl:items-start">
        <div className="flex min-w-0 flex-1 items-start gap-4">
        <span className="grid h-14 w-14 shrink-0 place-items-center rounded-full bg-brand-soft text-brand-strong" aria-hidden="true"><Icon name="user" size={26} /></span>
        <div className="min-w-0 flex-1 space-y-1">
          <div className="flex flex-wrap items-center gap-2">
            <h1 className="font-display text-2xl font-bold leading-tight">{String(worker.full_name ?? "")}</h1>
            {r && <EnabledChip enabled={r.enabled} />}
          </div>
          <p className="text-sm text-muted">
            {String(worker.document_type ?? "DNI")} ****{String(worker.document_last4 ?? "")}
            {label("current_position_id") && ` · ${label("current_position_id")}`}
            {label("current_site_id") && ` · ${label("current_site_id")}`}
          </p>
          {r && <RequirementChips checks={r.checks} />}
        </div>
        </div>
        <div className="flex flex-wrap items-center gap-2">
          <Button icon="file" title="Datos, puestos, cursos, EPP, aptitud, SCTR y documentos en un solo PDF" onClick={() => openDocumentPreview(`/imprimir/legajo/${id}`, "Ficha completa del trabajador")}>Ficha en PDF</Button>
          <WorkerAppActivation workerId={id} />
          {canEdit && worker.status !== "terminated" && <Button variant="danger-ghost" icon="logout" onClick={() => setEnding(true)}>Registrar cese</Button>}
          <Link href={recordsHref("TRB", "workers", { open: id })} className="rounded-lg border border-line px-3 py-2 text-sm font-semibold hover:border-brand hover:text-brand-strong">Editar ficha</Link>
        </div>
      </header>

      <div role="tablist" aria-label="Secciones de la ficha" className="flex gap-1 overflow-x-auto border-b border-line">
        {tabs.map((t) => (
          <button key={t.key} role="tab" type="button" aria-selected={current?.key === t.key} onClick={() => setTab(t.key)}
            className={`shrink-0 border-b-2 px-3 py-2 text-sm font-semibold ${current?.key === t.key ? "border-brand text-brand-strong" : "border-transparent text-muted hover:text-fg"}`}>
            {t.label}
          </button>
        ))}
      </div>

      <div role="tabpanel">
        {current?.key === "data" ? (
          <div className="space-y-3">
            <dl className="grid gap-x-6 gap-y-3 rounded-xl border border-line bg-surface p-4 sm:grid-cols-2 lg:grid-cols-3">
              {DATA_FIELDS.map((k) => fields.find((f) => f.name === k)).filter((f): f is RecordField => !!f).map((f) => (
                <div key={f.name}>
                  <dt className="text-xs text-muted">{f.label}</dt>
                  <dd className="text-sm font-medium">{f.name === "nationality" ? countryName(worker.nationality) : displayValue(f, worker)}</dd>
                </div>
              ))}
            </dl>
            <WorkerConsentStatus workerId={id} />
          </div>
        ) : current ? (
          <WorkerTab key={current.key} tab={current} workerId={id} onChanged={() => setVersion((v) => v + 1)} />
        ) : null}
      </div>
      {worker.status === "terminated" && <p className="rounded-xl bg-na-soft px-4 py-3 text-sm">Trabajador cesado. Su historial se conserva.</p>}
      {ending && <EndWorker id={id} name={String(worker.full_name ?? "")} onClose={() => setEnding(false)} onDone={() => { setEnding(false); setVersion((v) => v + 1); }} />}
    </div>
  );
}

/** Los registros del trabajador en su módulo: se agregan, abren y editan aquí mismo, sin salir de la ficha. */
function WorkerTab({ tab, workerId, onChanged }: { tab: Tab; workerId: string; onChanged: () => void }) {
  const [res, setRes] = useState<RecordResource | null | undefined>(undefined);
  const [readOnly, setReadOnly] = useState(true);
  useEffect(() => {
    schemaOf(tab.module).then((s) => {
      const found = s.resources.find((r) => r.table === tab.table);
      setReadOnly(s.mode === "read_only");
      setRes(found ? { ...found, tab: tab.label, intro: undefined, columns: tab.columns ?? found.columns } : null);
    }).catch(() => setRes(null));
  }, [tab]);
  const fixed = useMemo(() => ({ worker_id: workerId }), [workerId]);
  if (res === undefined) return <div className="h-32 animate-pulse rounded-xl bg-surface" />;
  if (res === null) return <p className="rounded-xl border border-line bg-surface p-4 text-sm text-muted">Tu rol no puede ver estos registros.</p>;
  return (
    <div className="space-y-3 rounded-xl border border-line bg-surface p-4">
      {tab.hint && (
        <p className="flex flex-wrap items-center justify-between gap-x-4 gap-y-1 rounded-lg bg-bg px-3 py-2 text-sm text-muted">
          <span>{tab.hint}</span>
          {tab.link && <Link href={tab.link.href} className="font-semibold text-brand hover:underline">{tab.link.text}</Link>}
        </p>
      )}
      <ResourcePanel code={tab.module} res={res} readOnly={readOnly} fixed={fixed} nested title={tab.label} onDataChanged={onChanged} />
    </div>
  );
}

/** Cese (M-TRB §7): fecha y motivo. Lo demás (accesos, fotocheck, asignación) lo hace el servidor. */
function EndWorker({ id, name, onClose, onDone }: { id: string; name: string; onClose: () => void; onDone: () => void }) {
  const [on, setOn] = useState(new Date().toLocaleDateString("en-CA", { timeZone: "America/Lima" }));
  const [reason, setReason] = useState("");
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const save = async () => {
    const missing = [!on && "«Fecha de cese»", reason.trim().length < 3 && "«Motivo»"].filter(Boolean);
    if (missing.length) return setError(`No se puede guardar: falta ${missing.join(" y ")}.`);
    setBusy(true);
    try {
      await records.update("TRB", "workers", id, { status: "terminated", termination_on: on, termination_reason: reason.trim() });
      onDone();
    } catch (e) {
      const x = e as ApiError;
      setError(Object.values(x.errors ?? {})[0]?.[0] ?? x.detail ?? x.title);
      setBusy(false);
    }
  };
  return (
    <Modal title="Registrar cese" subtitle={name} icon="logout" size="sm" onClose={onClose}
      footer={<><Button onClick={onClose} disabled={busy}>Cancelar</Button><Button variant="danger" loading={busy} onClick={save}>Registrar cese</Button></>}>
      <div className="space-y-4">
        <div className="rounded-lg bg-amber-soft/60 px-4 py-3 text-sm">
          <p>El trabajador deja la empresa. Al guardar:</p>
          <ul className="mt-1 list-disc space-y-0.5 pl-5"><li>se cierra su puesto actual,</li><li>pierde el acceso al sistema,</li><li>se anula su fotocheck.</li></ul>
          <p className="mt-1">Su historial se conserva.</p>
        </div>
        <FormField label="Fecha de cese"><input type="date" className="input" value={on} onChange={(e) => setOn(e.target.value)} /></FormField>
        <FormField label="Motivo" hint="Por ejemplo: renuncia o fin de contrato."><input className="input" maxLength={300} value={reason} onChange={(e) => setReason(e.target.value)} /></FormField>
        {error && <p role="alert" className="rounded-lg bg-bad-soft px-3 py-2 text-sm text-bad">{error}</p>}
      </div>
    </Modal>
  );
}
