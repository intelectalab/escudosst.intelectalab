"use client";

// Procesos de mejora continua dentro de cada registro:
// - TraceStrip: «Viene de» → este registro → «Generó», con enlaces a cada registro o lista filtrada (cualquier módulo).
// - RecordActions: los pasos propios del proceso según la tabla (acción correctiva, inspección, hallazgo).

import { confirmDialog, promptDialog } from "@/components/ui/Dialogs";
import { AttendanceSign, CredentialPreview, CredentialVerify, TrainerWarning } from "./PeopleExtras";
import { SiteMapLink } from "@/components/modules/SiteMapLink";
import { InvWorkspace } from "./InvWorkspace";
import { BaselineRadar } from "@/components/modules/LbaExtras";
import { AccreditationScope } from "@/components/modules/CtrExtras";
import { AtsTrainingCheck, EscalateReport, PermitQr, RotateQr, TemplateVersion, TrainingProgramVersion } from "./FieldExtras";
import { populationLabel } from "@/lib/kpiCatalog";
import Link from "next/link";
import { useEffect, useState } from "react";
import { session } from "@/lib/session";
import { LbaEvidence } from "@/components/modules/LbaEvidence";
import { api, ApiError } from "@/lib/api";
import type { PermissionsResponse } from "@/lib/types";
import { QrCode } from "@/components/mfa/QrCode";
import { downloadFile, uploadFile, recordsHref, traceOf, type RecordResource, type RecordRow, type RecordField, type TraceGroup, type TraceNode, records } from "@/lib/records";
import { Button } from "@/components/ui/Button";
import { FormField } from "@/components/ui/Form";
import { Modal } from "@/components/ui/Modal";
import { RefSelect } from "./ModuleRecords";
import { GasEditor, gasValues, type GasLimit, type GasValues } from "./GasEditor";
import { PsiPanel } from "./PsiPanel";
import { PsiFollowUp } from "./PsiFollowUp";
import { CriteriaEditor, ScoreForm } from "@/components/addons/HomPanels";
import { IsoAssess, PseApply } from "@/components/addons/IsoPsePanels";
import { LinkedRecordsList, asLinked } from "./LinkedRecordsPicker";
import { LearnerExport, LicenseSeats, OrderFlow, SellOffer } from "@/components/addons/VtaPanels";
import { QuestionOptions } from "@/components/addons/AulLearner";
import { RiskMapEditor } from "./RiskMapEditor";
import { InvTreeWithGuide } from "@/components/addons/IaaGuided";
import { EmoClinical } from "@/components/modules/EmoClinical";
import { EmoOrderExposures } from "@/components/modules/EmoProtocols";
import { DocFicha } from "@/components/modules/DocModule";
import { InvScatPanel } from "@/components/modules/InvScat";
import { PolicyCommentsPanel } from "@/components/modules/PolicyCommentsPanel";
import { CertificatePreviewModal } from "./CertificatePreviewModal";
import { PetSteps } from "@/components/modules/PetSteps";
import { InvTeamSignatures } from "@/components/modules/InvSignatures";
import { DossierSharePanel, ShareLinkDetail } from "@/components/modules/SunShare";
import { buildDossier, waitDossier, type DossierStatus } from "@/components/modules/SunBuildStatus";
import { useApp } from "@/components/AppContext";
import { submitInspectionAnswers } from "@/lib/offline";
import { AtsSignRound } from "@/components/modules/FieldWork";
import { fieldPlace } from "@/lib/geo";
import { limaDay } from "@/lib/limaDay";
import { SAT_EVENTS } from "@/lib/satSheet";

/** Texto de un filtro que llegó por enlace (chips «Mostrando solo: …»). */
export function describeFilter(res: RecordResource, key: string, value: string): string {
  const [name, op] = key.split("__");
  if (name === "source_id") return "Generados desde el registro de origen";
  const f = res.fields.find((x) => x.name === name);
  const label = f?.label ?? name;
  const val =
    value === "today"
      ? "hoy"
      : f?.type === "enum"
        ? value.split(",").map((v) => f.options?.find((o) => o.value === v)?.label ?? v).join(" o ")
        : f?.type === "ref"
          ? "el registro elegido"
          : /^\d{4}-\d{2}-\d{2}$/.test(value)
            ? `${value.slice(8, 10)}/${value.slice(5, 7)}/${value.slice(0, 4)}`
            : value;
  switch (op) {
    case "lt":
      return `${label} antes de ${val}`;
    case "lte":
      return `${label} hasta ${val}`;
    case "gt":
      return `${label} después de ${val}`;
    case "gte":
      return `${label} desde ${val}`;
    case "null":
      return value === "1" ? `${label} sin completar` : `${label} completado`;
    default:
      return `${label}: ${val}`;
  }
}

/** Registros que ya cerraron su ciclo: se consultan, no se editan (sus pasos siguen en la trazabilidad). */
export function lockedReason(table: string, row: RecordRow): string | null {
  const st = String(row.status ?? "");
  if (table === "inspections" && ["completed", "signed", "closed"].includes(st))
    return "Inspección finalizada: no se edita. Sus hallazgos y acciones siguen en la trazabilidad.";
  if (table === "corrective_actions" && ["verified", "cancelled"].includes(st))
    return st === "verified" ? "Acción verificada: queda como registro cerrado." : "Acción anulada: queda como registro cerrado.";
  if (table === "sst_events" && ["closed", "discarded"].includes(st)) return "Evento cerrado: queda como registro.";
  if (table === "committee_meetings" && st === "minutes_signed") return "Acta firmada: la sesión no se modifica.";
  if (table === "ppe_deliveries") return ["delivered", "pending_signature"].includes(st) ? null : "Entrega cerrada: queda como registro.";
  if ((table === "annual_programs" || table === "training_programs") && st === "closed") return "Programa cerrado.";
  if (table === "risst_versions" && ["effective", "obsolete"].includes(st))
    return st === "effective" ? "Versión vigente: no se edita. Para cambiarla, crea una nueva versión." : "Versión obsoleta: queda como historial.";
  if (["sst_policies", "risst_versions", "procedure_versions", "document_versions"].includes(table) && ["current", "obsolete"].includes(st))
    return st === "current" ? "Versión vigente: no se edita. Para cambiarla, crea una nueva versión." : "Versión obsoleta: queda como historial.";
  if (table === "ats_forms" && ["closed", "cancelled"].includes(st)) return "ATS cerrado.";
  return null;
}

export function TraceStrip({ module, table, id, version }: { module: string; table: string; id: string; version: number }) {
  const [trace, setTrace] = useState<{ parents: TraceNode[]; children: TraceGroup[] } | null>(null);

  useEffect(() => {
    traceOf(module, table, id)
      .then((r) => setTrace(r.data))
      .catch(() => setTrace({ parents: [], children: [] }));
  }, [module, table, id, version]);

  if (!trace || (trace.parents.length === 0 && trace.children.length === 0)) return null;

  return (
    <nav aria-label="Trazabilidad" className="rounded-xl border border-brand/20 bg-brand-soft/40 p-3 text-sm">
      <p className="mb-2 text-xs font-semibold uppercase tracking-wide text-brand-strong">Trazabilidad</p>
      <div className="flex flex-wrap items-center gap-2">
        {trace.parents.length > 0 && (
          <>
            <span className="text-xs text-muted">Viene de</span>
            {trace.parents.map((p) => (
              <Link
                key={`${p.table}-${p.id}`}
                href={recordsHref(p.module, p.table, { open: p.id })}
                className="rounded-lg border border-line bg-surface px-2.5 py-1 font-medium shadow-sm hover:border-brand hover:text-brand"
                title={`${p.via} · abrir`}
              >
                <span className="text-xs text-muted">{p.tab}:</span> {p.label || "ver"}
              </Link>
            ))}
            <span aria-hidden="true" className="text-brand">→</span>
          </>
        )}
        <span className="rounded-lg bg-brand px-2.5 py-1 font-semibold text-white">Este registro</span>
        {trace.children.length > 0 && (
          <>
            <span aria-hidden="true" className="text-brand">→</span>
            <span className="text-xs text-muted">Generó</span>
            {trace.children.map((c) => (
              <Link
                key={`${c.table}-${Object.keys(c.filter)[0]}`}
                href={recordsHref(c.module, c.table, { filters: c.filter })}
                className="rounded-lg border border-line bg-surface px-2.5 py-1 font-medium shadow-sm hover:border-brand hover:text-brand"
                title="Ver la lista"
              >
                <b>{c.count}</b> {c.tab.toLowerCase()}
              </Link>
            ))}
          </>
        )}
      </div>
    </nav>
  );
}

/** Informes imprimibles (§11 de las fichas) en PDF desde el navegador: [página, texto del botón] por tabla. */
const FIELD_PDF: Record<string, [string, string][]> = {
  inspections: [["inspeccion", "Descargar PDF"]], work_permits: [["petar", "Descargar PDF"]], ats_forms: [["ats", "Descargar PDF"]], drills: [["simulacro", "Informe en PDF"]],
  workers: [["legajo", "Ficha completa en PDF"], ["entrega-epp", "Entregas de EPP en PDF"]],
  sst_policies: [["politica", "Descargar PDF"]], sst_events: [["constancia-notificacion", "Constancias de notificación"]], risst_versions: [["reglamento", "PDF con acta"]], annual_plans: [["plan-anual", "Descargar PDF"]], annual_programs: [["passt", "Descargar PDF"]], training_programs: [["programa-capacitacion", "Descargar PDF"]], procedure_versions: [["pets", "Descargar PDF"]],
  baseline_assessments: [["linea-base", "Descargar PDF"]], legal_requirements: [["matriz-legal", "Matriz legal en PDF"]],
  management_reviews: [["revision-direccion", "Informe en PDF"]], elections: [["acta-convocatoria", "Acta de convocatoria en PDF"]],
  committees: [["acta-instalacion", "Acta de instalación en PDF"], ["informe-comite", "Informe anual en PDF"]], documents: [["documento", "Historial y cargos en PDF"]],
};

export function RecordActions(props: { code: string; res: RecordResource; row: RecordRow; readOnly: boolean; onChanged: () => void }) {
  const pages = FIELD_PDF[props.res.table];
  if (!pages) return <RecordActionsInner {...props} />;
  return (
    <div className="space-y-3">
      <div className="flex flex-wrap justify-end gap-2">
        {pages.map(([page, label]) => (
          <a key={page} href={page === "matriz-legal" ? "/imprimir/matriz-legal" : `/imprimir/${page}/${props.row.id}`} target="_blank" rel="noreferrer"
            className="inline-flex h-8 items-center gap-1.5 rounded-lg border border-line bg-surface px-3 text-sm font-semibold hover:border-brand hover:text-brand-strong">
            {label}
          </a>
        ))}
      </div>
      <RecordActionsInner {...props} />
    </div>
  );
}

function RecordActionsInner({
  code,
  res,
  row,
  readOnly,
  onChanged,
}: {
  code: string;
  res: RecordResource;
  row: RecordRow;
  readOnly: boolean;
  onChanged: () => void;
}) {
  if (res.table === "investigations")
    return (
      <div className="space-y-3">
        <InvWorkspace row={row} readOnly={readOnly} onChanged={onChanged} />
        <InvScatPanel row={row} readOnly={readOnly} onChanged={onChanged} />
        <InvTeamSignatures investigationId={row.id} readOnly={readOnly} />
        <InvTreeWithGuide row={row} readOnly={readOnly} />
        {!readOnly && <StepButtons code={code} table={res.table} row={row} canEdit={res.can.update} onChanged={onChanged} />}
      </div>
    );
  if (res.table === "medical_exam_orders")
    return (
      <div className="space-y-3">
        <EmoOrderExposures orderId={row.id} />
        <EmoClinicalForRole orderId={row.id} readOnly={readOnly} onSaved={onChanged} />
        {!readOnly && <StepButtons code={code} table={res.table} row={row} canEdit={res.can.update} onChanged={onChanged} />}
      </div>
    );
  if (res.table === "documents") return <DocFicha documentId={row.id} readOnly={readOnly} />;
  if (res.table === "procedure_versions")
    return (
      <div className="space-y-3">
        <PetSteps versionId={row.id} readOnly={readOnly} />
        {!readOnly && <StepButtons code={code} table={res.table} row={row} canEdit={res.can.update} onChanged={onChanged} />}
      </div>
    );
  // M-AUI RN-AUI-07: registros del sistema vinculados como evidencia del ítem, con enlace a su ficha (también en solo lectura).
  if (res.table === "audit_checklist_items")
    return (
      <section className="space-y-2 rounded-xl border border-line px-4 py-3 text-sm">
        <p className="font-semibold">Registros del sistema vinculados como evidencia</p>
        <LinkedRecordsList value={asLinked(row.linked_records)} />
      </section>
    );
  if (res.table === "sst_objectives") return (
    <div className="space-y-3">
      <TargetSources row={row} />
      {!readOnly && <ObjectiveFlow row={row} canApprove={!!res.can.approve} canEdit={res.can.update && !res.can.approve} onChanged={onChanged} />}
    </div>
  );
  if (readOnly) return null;
  if (res.table === "corrective_actions") return <CorrectiveFlow row={row} canEdit={res.can.update} onChanged={onChanged} />;
  if (res.table === "inspections") return <InspectionRun row={row} onChanged={onChanged} />;
  if (ACTION_SOURCES[res.table] && STEPS[res.table])
    return (
      <div className="space-y-3">
        <FindingAction table={res.table} row={row} onChanged={onChanged} />
        <StepButtons code={code} table={res.table} row={row} canEdit={res.can.update} onChanged={onChanged} />
      </div>
    );
  // Una revisión de equipo conforme no necesita acción (RN-EQE-03: solo la observada o inoperativa).
  if (res.table === "equipment_checks" && row.result === "ok") return null;
  if (ACTION_SOURCES[res.table]) return <FindingAction table={res.table} row={row} onChanged={onChanged} />;
  if (res.table === "baseline_assessments") return <BaselineFlow row={row} canEdit={res.can.update} canApprove={!!res.can.approve} onChanged={onChanged} />;
  if (res.table === "monthly_statistics") return <CloseMonth row={row} onChanged={onChanged} />;
  if (res.table === "inspection_dossiers") return <DossierBuild row={row} onChanged={onChanged} />;
  if (res.table === "api_clients") return <ApiSecret row={row} canEdit={res.can.update} onChanged={onChanged} />;
  if (res.table === "webhooks") return <WebhookSecret row={row} canEdit={res.can.update} />;
  if (res.table === "report_points") return <ReportPointQr row={row} />;
  if (res.table === "vendor_evaluation_templates") return <CriteriaEditor row={row} canEdit={res.can.update} onChanged={onChanged} />;
  if (res.table === "vendor_evaluations") return <ScoreForm row={row} canEdit={res.can.update} onChanged={onChanged} />;
  if (res.table === "course_offers") return <SellOffer row={row} onChanged={onChanged} />;
  if (res.table === "contractor_accreditations") return (
    <div className="space-y-3">
      <AccreditationScope row={row} canEdit={res.can.update && !readOnly} onChanged={onChanged} />
      {!readOnly && STEPS[res.table] && <StepButtons code={code} table={res.table} row={row} canEdit={res.can.update} onChanged={onChanged} />}
    </div>
  );
  if (res.table === "questions") return <QuestionOptions row={row} canEdit={res.can.update} onChanged={onChanged} />;
  if (res.table === "course_enrollments") return <Link href={`/aula/${row.id}`} className="inline-block rounded-lg border border-line px-3 py-1.5 text-sm font-semibold text-brand hover:border-brand">Abrir el curso de esta matrícula</Link>;
  if (res.table === "orders") return <OrderFlow row={row} onChanged={onChanged} />;
  if (res.table === "course_licenses") return <LicenseSeats row={row} />;
  if (res.table === "external_learners") return <LearnerExport row={row} />;
  if (res.table === "dossier_share_links") return <ShareLinkRevoke row={row} onChanged={onChanged} />;
  if (res.table === "training_certificates")
    return <CertificateActions row={row} canUpdate={res.can.update} onChanged={onChanged} />;
  if (res.table === "sst_policies")
    return (
      <div className="space-y-3">
        <PolicyCommentsPanel policyId={row.id} status={String(row.status ?? "draft")} canComment={!readOnly} />
        {!readOnly && STEPS[res.table] && <StepButtons code={code} table={res.table} row={row} canEdit={res.can.update} onChanged={onChanged} />}
      </div>
    );
  if (res.table === "risk_maps")
    return (
      <div className="space-y-3">
        <RiskMapEditor row={row} canEdit={res.can.update} />
        <StepButtons code={code} table={res.table} row={row} canEdit={res.can.update} onChanged={onChanged} />
      </div>
    );
  if (res.table === "psychosocial_surveys")
    return (
      <div className="space-y-3">
        <PsiPanel row={row} />
        <PsiFollowUp row={row} canEdit={res.can.update && !readOnly} onChanged={onChanged} />
        <StepButtons code={code} table={res.table} row={row} canEdit={res.can.update} onChanged={onChanged} />
      </div>
    );
  if (res.table === "substandard_reports")
    return (
      <div className="space-y-3">
        <StepButtons code={code} table={res.table} row={row} canEdit={res.can.update} onChanged={onChanged} />
        {res.can.update && !readOnly && <EscalateReport row={row} onChanged={onChanged} />}
      </div>
    );
  if (res.table === "ats_forms")
    return (
      <div className="space-y-3">
        <AtsTrainingCheck row={row} />
        {!readOnly && <AtsSignRound atsId={row.id} canSignForm={res.can.update} onChanged={onChanged} />}
        <StepButtons code={code} table={res.table} row={row} canEdit={res.can.update} onChanged={onChanged} />
      </div>
    );
  if (res.table === "inspection_templates" && res.can.create && !readOnly && row.status !== "draft") return <TemplateVersion row={row} onChanged={onChanged} />;
  if (res.table === "training_programs" && res.can.create && !readOnly && ["approved", "in_execution"].includes(String(row.status)))
    return (
      <div className="space-y-3">
        <StepButtons code={code} table={res.table} row={row} canEdit={res.can.update} onChanged={onChanged} />
        <TrainingProgramVersion row={row} onChanged={onChanged} />
      </div>
    );
  if (res.table === "credentials" || res.table === "work_permits")
    return (
      <div className="space-y-3">
        <StepButtons code={code} table={res.table} row={row} canEdit={res.can.update} onChanged={onChanged} />
        {res.table === "credentials" ? <><CredentialPreview row={row} canEdit={res.can.update} onChanged={onChanged} /><CredentialVerify row={row} /></> : <PermitQr row={row} />}
      </div>
    );
  if (STEPS[res.table]) return <StepButtons code={code} table={res.table} row={row} canEdit={res.can.update} onChanged={onChanged} />;
  if (res.table === "event_notifications") return <NotifyNow row={row} canEdit={res.can.update} onChanged={onChanged} />;
  if (res.table === "committee_meetings") return <MeetingFlow row={row} canEdit={res.can.update} onChanged={onChanged} />;
  if (res.table === "annual_programs" || res.table === "training_programs")
    return <ProgramFlow code={code} table={res.table} row={row} canEdit={res.can.update} onChanged={onChanged} />;
  if (res.table === "program_activities") return <ActivityExecution row={row} onChanged={onChanged} />;
  if (res.table === "training_sessions")
    return (
      <div className="space-y-3">
        <TrainerWarning row={row} />
        {!!row.out_of_hours && <p className="rounded-lg bg-amber-soft px-3 py-2 text-sm text-amber-ink">Sesión fuera del horario de trabajo de la sede: quedó registrada con advertencia (RN-CAP-17).</p>}
        <SessionHeld row={row} canEdit={res.can.update} onChanged={onChanged} />
        <InductionMap row={row} />
      </div>
    );
  if (res.table === "training_attendances" && res.can.update && !readOnly) return <AttendanceSign row={row} onChanged={onChanged} />;
  if (res.table === "trainings") return <IssueCertificates row={row} onChanged={onChanged} />;
  void code;
  return null;
}

/** M-MAP §11: en la sesión de una inducción (general o específica) se muestra el mapa de riesgos vigente de su sede. */
function InductionMap({ row }: { row: RecordRow }) {
  const [type, setType] = useState<string | null>(null);
  useEffect(() => {
    if (!row.training_id) return;
    records.get("CAP", "trainings", String(row.training_id)).then((r) => setType(String(r.data.training_type ?? ""))).catch(() => setType(null));
  }, [row.training_id]);
  if (type !== "induction" && type !== "specific") return null;
  return <SiteMapLink siteId={row.site_id ? String(row.site_id) : null} purpose="Úsalo en la inducción para mostrar los riesgos, las rutas de evacuación y los puntos de reunión." />;
}

// ─────────────── ACT: QR del punto de reporte ───────────────

function ReportPointQr({ row }: { row: RecordRow }) {
  const [link, setLink] = useState<{ url: string; active: boolean } | null>(null);
  const [msg, setMsg] = useState<string | null>(null);
  useEffect(() => {
    api<{ data: { url: string; active: boolean } }>(`/act/report-points/${row.id}/link`, { withCompany: true })
      .then((r) => setLink(r.data))
      .catch((e: ApiError) => setMsg(e.detail ?? e.title));
  }, [row.id]);
  if (msg) return <p className="text-sm text-bad">{msg}</p>;
  if (!link) return null;
  return (
    <section className="flex flex-wrap items-center gap-4 rounded-xl border border-line px-4 py-3 text-sm">
      <div className="rounded-lg bg-white p-2 ring-1 ring-line">
        <QrCode value={link.url} size={120} />
      </div>
      <div className="min-w-0 flex-1 space-y-2">
        <p>
          {link.active ? "Imprime este QR y pégalo en el lugar. Quien lo escanee reporta desde su celular, sin instalar nada." : "El punto está desactivado: el QR muestra que ya no está activo."}
        </p>
        <p className="break-all text-xs text-muted">{link.url}</p>
        <div className="flex flex-wrap gap-2">
          <a href={`/imprimir/punto-reporte/${row.id}`} target="_blank" rel="noreferrer" className="rounded-lg bg-brand px-3 py-1.5 font-semibold text-white">Imprimir cartel con QR</a>
          <a href={link.url} target="_blank" rel="noreferrer" className="rounded-lg border border-line px-3 py-1.5 font-semibold text-brand hover:border-brand">Probar el formulario</a>
          <RotateQr id={String(row.id)} onRotated={(url) => setLink({ ...link, url })} />
        </div>
      </div>
    </section>
  );
}

// ─────────────── ACR: ciclo de la acción correctiva ───────────────

const ACR_STEPS: [string, string][] = [
  ["open", "Abierta"],
  ["in_progress", "En curso"],
  ["pending_verification", "Por verificar"],
  ["verified", "Verificada"],
];

const EVIDENCE_TYPE: Record<string, string> = { photo: "Foto", document: "Documento", record: "Registro", other: "Otro" };

function CorrectiveFlow({ row, canEdit, onChanged }: { row: RecordRow; canEdit: boolean; onChanged: () => void }) {
  const status = String(row.status);
  const [evidences, setEvidences] = useState<RecordRow[]>([]);
  const [desc, setDesc] = useState("");
  const [file, setFile] = useState<File | null>(null);
  const [busy, setBusy] = useState(false);
  const [msg, setMsg] = useState<string | null>(null);
  const [dialog, setDialog] = useState<"verify" | "cancel" | null>(null);
  const [text, setText] = useState("");
  // Agregar una evidencia no cambia la acción: este contador vuelve a leer la lista.
  const [evVersion, setEvVersion] = useState(0);

  useEffect(() => {
    records.list("ACR", "action_evidences", { filters: { corrective_action_id: row.id } }).then((r) => setEvidences(r.data)).catch(() => setEvidences([]));
  }, [row.id, row.updated_at, evVersion]);

  const act = async (fn: () => Promise<unknown>) => {
    setBusy(true);
    setMsg(null);
    try {
      await fn();
      setDialog(null);
      setText("");
      onChanged();
    } catch (e) {
      const err = e as ApiError;
      setMsg(Object.values(err.errors ?? {})[0]?.[0] ?? err.detail ?? err.title);
    } finally {
      setBusy(false);
    }
  };
  const move = (body: Record<string, unknown>) => act(() => records.update("ACR", "corrective_actions", row.id, body));
  const today = limaDay();
  const overdue = ["open", "in_progress", "overdue"].includes(status) && String(row.due_on) < today;
  const idx = ACR_STEPS.findIndex(([s]) => s === status);
  const closed = status === "verified" || status === "cancelled";

  return (
    <section aria-label="Proceso de la acción" className="space-y-3 rounded-xl border border-line p-4">
      <ol className="flex flex-wrap items-center gap-2 text-xs font-semibold">
        {ACR_STEPS.map(([s, l], i) => (
          <li key={s} className="flex items-center gap-2">
            <span className={`rounded-full px-3 py-1 ${i < idx || status === "verified" ? "bg-ok-soft text-ok" : i === idx ? "bg-brand text-white" : "bg-bg text-muted"}`}>
              {i + 1}. {l}
            </span>
            {i < ACR_STEPS.length - 1 && <span aria-hidden="true" className="text-muted">→</span>}
          </li>
        ))}
        {status === "cancelled" && <li className="rounded-full bg-bad-soft px-3 py-1 text-bad">Anulada</li>}
        {overdue && <li className="rounded-full bg-bad-soft px-3 py-1 text-bad">Vencida</li>}
      </ol>
      {status === "verified" && (
        <p className="text-sm">{row.effectiveness === "not_effective" ? "Verificada como no eficaz: se abrió una nueva acción con el mismo origen." : "Verificada como eficaz. Su origen quedó atendido."}</p>
      )}

      <div className="space-y-2">
        <p className="text-sm font-semibold">Evidencias ({evidences.length})</p>
        {evidences.map((e) => (
          <p key={e.id} className="rounded-lg bg-bg px-3 py-2 text-sm">
            {String(e.description ?? "Evidencia")} <span className="text-xs text-muted">· {EVIDENCE_TYPE[String(e.evidence_type)] ?? String(e.evidence_type ?? "")}</span>
            {e.file_id ? (
              <button type="button" className="ml-2 text-xs font-semibold text-brand hover:underline" onClick={() => downloadFile(`/files/${e.file_id}`, String(e.file_id__label ?? "evidencia"))}>
                📎 {String(e.file_id__label ?? "archivo")}
              </button>
            ) : null}
          </p>
        ))}
        {!closed && canEdit && (
          <div className="flex gap-2">
            <input className="input" placeholder="Qué se hizo (p. ej. «Se instaló la baranda»)" aria-label="Nueva evidencia" value={desc} onChange={(e) => setDesc(e.target.value)} />
            <input type="file" aria-label="Foto o documento de la evidencia" accept=".pdf,.jpg,.jpeg,.png,.webp" className="input !w-56 text-xs" onChange={(e) => setFile(e.target.files?.[0] ?? null)} />
            <Button
              variant="soft"
              icon="plus"
              disabled={!desc.trim()}
              loading={busy}
              onClick={() =>
                act(async () => {
                  const up = file ? await uploadFile(file, "ACR") : null;
                  await records.create("ACR", "action_evidences", {
                    corrective_action_id: row.id,
                    evidence_type: up ? (file!.type.startsWith("image/") ? "photo" : "document") : "record",
                    description: desc,
                    ...(up ? { file_id: up.id } : {}),
                  });
                  setDesc("");
                  setFile(null);
                  setEvVersion((v) => v + 1);
                })
              }
            >
              Agregar
            </Button>
          </div>
        )}
      </div>

      {msg && <p role="alert" className="rounded-lg bg-bad-soft px-3 py-2 text-sm text-bad">{msg}</p>}
      {canEdit && !closed && (
        <div className="flex flex-wrap gap-2">
          {status === "open" && <Button onClick={() => move({ status: "in_progress" })} loading={busy}>Empezar</Button>}
          {["open", "in_progress", "overdue"].includes(status) && (
            <Button variant="primary" onClick={() => move({ status: "pending_verification" })} loading={busy}>
              Enviar a verificación
            </Button>
          )}
          {status === "pending_verification" && (
            <>
              <Button variant="primary" onClick={() => setDialog("verify")}>Verificar</Button>
              <Button onClick={() => move({ status: "in_progress" })} loading={busy}>Devolver: falta completar</Button>
            </>
          )}
          {status !== "pending_verification" && <Button variant="danger-ghost" onClick={() => setDialog("cancel")}>Anular</Button>}
        </div>
      )}

      {dialog === "verify" && (
        <Modal title="Verificar la acción" icon="checklist" size="sm" z={60} onClose={() => setDialog(null)}
          footer={
            <div className="flex w-full flex-wrap justify-end gap-2">
              <Button variant="danger-ghost" loading={busy} onClick={() => move({ status: "verified", effectiveness: "not_effective", verification_notes: text || null })}>
                No fue eficaz
              </Button>
              <Button variant="primary" loading={busy} onClick={() => move({ status: "verified", effectiveness: "effective", verification_notes: text || null })}>
                Fue eficaz
              </Button>
            </div>
          }
        >
          <FormField label="Observaciones de la verificación" hint="Si no fue eficaz, se abre otra acción con el mismo origen.">
            <textarea className="input min-h-[4rem] py-2" value={text} onChange={(e) => setText(e.target.value)} />
          </FormField>
          {msg && <p className="mt-2 text-sm text-bad">{msg}</p>}
        </Modal>
      )}
      {dialog === "cancel" && (
        <Modal title="Anular la acción" icon="close" size="sm" z={60} onClose={() => setDialog(null)}
          footer={
            <div className="flex w-full justify-end gap-2">
              <Button onClick={() => setDialog(null)}>Volver</Button>
              <Button variant="danger" disabled={!text.trim()} loading={busy} onClick={() => move({ status: "cancelled", cancel_reason: text })}>
                Anular
              </Button>
            </div>
          }
        >
          <FormField label="Motivo">
            <textarea autoFocus className="input min-h-[4rem] py-2" value={text} onChange={(e) => setText(e.target.value)} />
          </FormField>
          {msg && <p className="mt-2 text-sm text-bad">{msg}</p>}
        </Modal>
      )}
    </section>
  );
}

// ─────────────── INS: ejecutar el checklist ───────────────

type Item = {
  id: string;
  section: string | null;
  item_code: string;
  question: string;
  answer_type: string;
  weight: number;
  is_critical: boolean;
  requires_photo_on_fail: boolean;
  answer: string | null;
  comment: string | null;
  photo_file_id: string | null;
};
type Checklist = {
  inspection: { status: string; score_pct: number | null; template_name: string | null; inspection_type?: string };
  items: Item[];
  findings: { id: string; description: string; severity: string; status: string; corrective_action_id: string | null; action_code: string | null }[];
  editable: boolean;
};

const CHOICES: Record<string, [string, string][]> = {
  yes_no_na: [["yes", "Sí"], ["no", "No"], ["na", "N/A"]],
  compliant_noncompliant: [["compliant", "Cumple"], ["noncompliant", "No cumple"], ["na", "N/A"]],
  scale_1_5: [["1", "1"], ["2", "2"], ["3", "3"], ["4", "4"], ["5", "5"]],
};

function InspectionRun({ row, onChanged }: { row: RecordRow; onChanged: () => void }) {
  const [open, setOpen] = useState(false);
  const [data, setData] = useState<Checklist | null>(null);
  const [answers, setAnswers] = useState<Record<string, { answer: string; comment: string; photo_file_id?: string | null; photo_name?: string }>>({});
  const [busy, setBusy] = useState(false);
  const [msg, setMsg] = useState<string | null>(null);
  // SCR-INS-03: ubicación GPS del equipo al ejecutar el checklist (se guarda en la inspección la primera vez).
  const [loc, setLoc] = useState<{ lat: number; lng: number; accuracy_m: number } | null | undefined>(undefined);
  useEffect(() => {
    if (open && data?.editable && loc === undefined) void fieldPlace().then(setLoc);
  }, [open, data?.editable, loc]);

  const load = () =>
    api<{ data: Checklist }>(`/ins/inspections/${row.id}/checklist`, { withCompany: true }).then((r) => {
      setData(r.data);
      // Una lectura que llega tarde (la ficha se vuelve a leer al abrirse) no borra lo que la persona ya marcó y aún no guardó.
      setAnswers((prev) =>
        Object.fromEntries(
          r.data.items.map((i) => [i.id, !i.answer && prev[i.id]?.answer ? prev[i.id] : { answer: i.answer ?? "", comment: i.comment ?? "", photo_file_id: i.photo_file_id }]),
        ),
      );
    });
  useEffect(() => {
    load().catch(() => setData(null));
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [row.id, row.updated_at]);

  if (!data || data.items.length === 0) return null;
  const answered = data.items.filter((i) => answers[i.id]?.answer).length;

  const save = async (finish: boolean) => {
    setBusy(true);
    setMsg(null);
    try {
      const list = Object.entries(answers).filter(([, a]) => a.answer).map(([item_id, a]) => ({ item_id, answer: a.answer, comment: a.comment || null, ...(a.photo_file_id ? { photo_file_id: a.photo_file_id } : {}) }));
      if (list.length) await submitInspectionAnswers(row.id, list, loc);
      if (finish) {
        const r = await api<{ data: { score_pct: number | null; findings_created: number; critical: boolean } }>(`/ins/inspections/${row.id}/finish`, { method: "POST", body: loc ? { location: loc } : {}, withCompany: true });
        setMsg(`Finalizada: ${r.data.score_pct ?? "—"} % · ${r.data.findings_created} hallazgo(s)${r.data.critical ? " · incluye un ítem crítico" : ""}.`);
        setOpen(false);
      }
      await load();
      onChanged();
    } catch (e) {
      setMsg((e as ApiError).detail ?? (e as ApiError).title);
    } finally {
      setBusy(false);
    }
  };

  return (
    <section aria-label="Checklist" className="space-y-2 rounded-xl border border-line p-4">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <p className="text-sm">
          <b>Checklist:</b> {answered} de {data.items.length} respondidos
          {data.inspection.score_pct !== null && <> · <b>Puntaje {data.inspection.score_pct} %</b></>}
          {data.findings.length > 0 && <> · {data.findings.length} hallazgo(s)</>}
        </p>
        <Button variant={data.editable ? "primary" : "secondary"} icon="checklist" onClick={() => setOpen(true)}>
          {data.editable ? "Ejecutar checklist" : "Ver respuestas"}
        </Button>
      </div>
      {msg && <p className="text-sm text-brand-strong">{msg}</p>}
      {row.latitude != null && row.longitude != null && (
        <p className="text-xs text-muted">
          Ubicación GPS: {Number(row.latitude).toFixed(6)}, {Number(row.longitude).toFixed(6)}
          {row.location_accuracy_m != null ? ` (± ${Number(row.location_accuracy_m)} m)` : ""} ·{" "}
          <a className="text-brand underline" target="_blank" rel="noreferrer"
            href={`https://www.openstreetmap.org/?mlat=${Number(row.latitude)}&mlon=${Number(row.longitude)}#map=17/${Number(row.latitude)}/${Number(row.longitude)}`}>Ver en el mapa</a>
        </p>
      )}
      {open && (
        <Modal
          title="Checklist de la inspección"
          subtitle={`${data.inspection.template_name ?? ""} · Puntaje = ítems que cumplen / ítems aplicables (los N/A no cuentan). Cada «No» crea un hallazgo.`}
          icon="checklist"
          size="lg"
          z={60}
          onClose={() => setOpen(false)}
          footer={
            data.editable ? (
              <div className="flex w-full flex-wrap items-center justify-between gap-2">
                <span className="text-sm text-muted">{answered} de {data.items.length} respondidos · {loc === undefined ? "obteniendo ubicación…" : loc ? `📍 ubicación ±${Math.round(loc.accuracy_m)} m` : "sin ubicación GPS"}</span>
                <div className="flex gap-2">
                  <Button loading={busy} onClick={() => save(false)}>Guardar avance</Button>
                  <Button variant="primary" loading={busy} disabled={answered < data.items.length} onClick={() => save(true)}>
                    Finalizar inspección
                  </Button>
                </div>
              </div>
            ) : undefined
          }
        >
          <div className="space-y-3">
            {msg && <p role="alert" className="rounded-lg bg-bad-soft px-3 py-2 text-sm text-bad">{msg}</p>}
            {data.items.map((it, n) => (
              <div key={it.id} className={`space-y-2 rounded-lg border p-3 ${it.is_critical ? "border-bad/40" : "border-line"}`}>
                <p className="text-sm font-medium">
                  {n + 1}. {it.question} {it.is_critical && <span className="text-xs font-semibold text-bad">(crítico)</span>}
                </p>
                {CHOICES[it.answer_type] ? (
                  <div className="flex flex-wrap gap-2" role="radiogroup" aria-label={it.question}>
                    {CHOICES[it.answer_type].map(([v, l]) => {
                      const on = answers[it.id]?.answer === v;
                      return (
                        <button
                          key={v}
                          role="radio"
                          aria-checked={on}
                          disabled={!data.editable}
                          onClick={() => setAnswers((x) => ({ ...x, [it.id]: { ...x[it.id], answer: v } }))}
                          className={`rounded-lg border px-3 py-1.5 text-sm font-semibold ${on ? (v === "no" || v === "noncompliant" ? "border-bad bg-bad-soft text-bad" : "border-brand bg-brand-soft text-brand-strong") : "border-line"}`}
                        >
                          {l}
                        </button>
                      );
                    })}
                  </div>
                ) : (
                  <input className="input" disabled={!data.editable} aria-label={it.question} value={answers[it.id]?.answer ?? ""}
                    onChange={(e) => setAnswers((x) => ({ ...x, [it.id]: { ...x[it.id], answer: e.target.value } }))} />
                )}
                <input className="input !h-9 text-sm" placeholder={data.inspection.inspection_type === "standing_rest" && answers[it.id]?.answer === "no" ? "Describe el hallazgo (obligatorio)" : "Comentario (opcional)"} aria-label={`Comentario de ${it.question}`} disabled={!data.editable}
                  value={answers[it.id]?.comment ?? ""} onChange={(e) => setAnswers((x) => ({ ...x, [it.id]: { ...x[it.id], comment: e.target.value } }))} />
                {["no", "noncompliant"].includes(answers[it.id]?.answer ?? "") && (it.is_critical || it.requires_photo_on_fail) && (
                  <div className="flex flex-wrap items-center gap-2 text-sm">
                    {answers[it.id]?.photo_file_id ? (
                      <span className="text-ok">📷 Foto adjunta{answers[it.id]?.photo_name ? `: ${answers[it.id]?.photo_name}` : ""}</span>
                    ) : (
                      <span className="font-semibold text-bad">Este «no cumple» necesita foto de evidencia.</span>
                    )}
                    {data.editable && (
                      <input type="file" accept="image/*" capture="environment" aria-label={`Foto de ${it.question}`} className="input !h-9 !w-56 text-xs"
                        onChange={async (e) => {
                          const f = e.target.files?.[0];
                          if (!f) return;
                          try {
                            const up = await uploadFile(f, "INS");
                            setAnswers((x) => ({ ...x, [it.id]: { ...x[it.id], photo_file_id: up.id, photo_name: up.original_name } }));
                          } catch (err) {
                            setMsg((err as ApiError).detail ?? "No se pudo subir la foto.");
                          }
                        }} />
                    )}
                  </div>
                )}
              </div>
            ))}
          </div>
        </Modal>
      )}
    </section>
  );
}

// ─────────────── INS: del hallazgo a la acción correctiva ───────────────

/** Registros desde los que se crea una acción correctiva (su origen queda en la trazabilidad). */
const ACTION_SOURCES: Record<string, string> = {
  findings: "Este hallazgo",
  investigation_causes: "Esta causa",
  meeting_agreements: "Este acuerdo",
  baseline_gaps: "Esta brecha",
  substandard_reports: "Este reporte",
  requirement_evaluations: "Esta evaluación",
  audit_findings: "Este hallazgo de auditoría",
  management_review_outputs: "Esta salida de la revisión",
  measurements: "Esta medición",
  behavior_observations: "Esta observación",
  change_requests: "Este cambio",
  environmental_aspects: "Este aspecto ambiental",
  equipment_checks: "Esta revisión del equipo",
  drills: "Este simulacro",
};

export function FindingAction({ table, row, onChanged }: { table: string; row: RecordRow; onChanged: () => void }) {
  const [open, setOpen] = useState(false);
  const [form, setForm] = useState({ title: "", responsible_user_id: "", due_on: "" });
  const [errors, setErrors] = useState<Record<string, string[]>>({});
  const [busy, setBusy] = useState(false);

  if (row.corrective_action_id || ["dismissed", "cancelled", "rejected", "closed"].includes(String(row.status))) return null;
  if (table === "requirement_evaluations" && row.result === "compliant") return null;

  const create = async () => {
    setBusy(true);
    setErrors({});
    try {
      await api(`/acr/from/${table}/${row.id}`, { method: "POST", body: form, withCompany: true });
      setOpen(false);
      onChanged();
    } catch (e) {
      setErrors((e as ApiError).errors ?? { title: [(e as ApiError).detail ?? "Error"] });
    } finally {
      setBusy(false);
    }
  };

  return (
    <section className="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-amber-ink/30 bg-amber-soft px-4 py-3 text-sm text-amber-ink">
      <span>{ACTION_SOURCES[table]} aún no tiene acción correctiva.</span>
      <Button variant="primary" icon="plus" onClick={() => setOpen(true)}>Crear acción correctiva</Button>
      {open && (
        <Modal title="Nueva acción correctiva" subtitle="Queda vinculada a este registro (trazabilidad)." icon="plus" size="sm" z={60} onClose={() => setOpen(false)}
          footer={
            <div className="flex w-full justify-end gap-2">
              <Button onClick={() => setOpen(false)}>Cancelar</Button>
              <Button variant="primary" loading={busy} onClick={create}>Crear</Button>
            </div>
          }
        >
          <div className="space-y-3">
            <FormField label="Qué se va a hacer *" error={errors.title?.[0]}>
              <input className="input" value={form.title} onChange={(e) => setForm({ ...form, title: e.target.value })} />
            </FormField>
            <FormField label="Responsable *" error={errors.responsible_user_id?.[0]}>
              <RefSelect code="ACR" table="corrective_actions" f={{ name: "responsible_user_id", label: "Responsable", type: "ref", ref: "users" }}
                value={form.responsible_user_id} disabled={false} invalid={!!errors.responsible_user_id} onChange={(v) => setForm({ ...form, responsible_user_id: (v as string) ?? "" })} />
            </FormField>
            <FormField label="Fecha meta *" error={errors.due_on?.[0]}>
              <input className="input" type="date" value={form.due_on} onChange={(e) => setForm({ ...form, due_on: e.target.value })} />
            </FormField>
          </div>
        </Modal>
      )}
    </section>
  );
}


// ─────────────── PAS / PCA: aprobación del programa ───────────────

const PROGRAM_STEPS: [string, string][] = [
  ["draft", "Borrador"],
  ["committee_review", "Revisión del comité"],
  ["approved", "Aprobado"],
  ["in_execution", "En ejecución"],
  ["closed", "Cerrado"],
];

function ProgramFlow({ code, table, row, canEdit, onChanged }: { code: string; table: string; row: RecordRow; canEdit: boolean; onChanged: () => void }) {
  const status = String(row.status);
  const idx = PROGRAM_STEPS.findIndex(([s]) => s === status);
  const [msg, setMsg] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const move = async (to: string) => {
    setBusy(true);
    setMsg(null);
    try {
      await records.update(code, table, row.id, { status: to });
      onChanged();
    } catch (e) {
      const err = e as ApiError;
      setMsg(Object.values(err.errors ?? {})[0]?.[0] ?? err.detail ?? err.title);
    } finally {
      setBusy(false);
    }
  };
  const isPas = table === "annual_programs";
  return (
    <section aria-label="Proceso del programa" className="space-y-3 rounded-xl border border-line p-4">
      <ol className="flex flex-wrap items-center gap-2 text-xs font-semibold">
        {PROGRAM_STEPS.map(([s, l], i) => (
          <li key={s} className="flex items-center gap-2">
            <span className={`rounded-full px-3 py-1 ${i < idx ? "bg-ok-soft text-ok" : i === idx ? "bg-brand text-white" : "bg-bg text-muted"}`}>{l}</span>
            {i < PROGRAM_STEPS.length - 1 && <span aria-hidden="true" className="text-muted">→</span>}
          </li>
        ))}
      </ol>
      {isPas && row.progress_pct !== undefined && row.progress_pct !== null && (
        <div>
          <p className="text-sm">Avance del programa: <b>{String(row.progress_pct)} %</b></p>
          <div className="mt-1 h-2 rounded-full bg-bg"><div className="h-2 rounded-full bg-brand" style={{ width: `${Math.min(100, Number(row.progress_pct))}%` }} /></div>
        </div>
      )}
      <p className="text-xs text-muted">
        {status === "draft" || status === "committee_review"
          ? `Agrega ${isPas ? "las actividades" : "los temas"} y envíalo a aprobación. Una vez aprobado, ${isPas ? "sus actividades" : "sus temas"} ya no cambian.`
          : status === "closed"
            ? "Programa cerrado."
            : isPas
              ? "Aprobado: registra la ejecución desde cada actividad; el avance se calcula solo."
              : "Aprobado: cada tema se marca ejecutado cuando su capacitación tiene una sesión realizada."}
      </p>
      {msg && <p role="alert" className="rounded-lg bg-bad-soft px-3 py-2 text-sm text-bad">{msg}</p>}
      {canEdit && (
        <div className="flex flex-wrap gap-2">
          {status === "draft" && <Button loading={busy} onClick={() => move("committee_review")}>Enviar al comité</Button>}
          {(status === "draft" || status === "committee_review") && <Button variant="primary" loading={busy} onClick={() => move("approved")}>Aprobar</Button>}
          {status === "committee_review" && <Button loading={busy} onClick={() => move("draft")}>Devolver a borrador</Button>}
          {status === "approved" && <Button variant="primary" loading={busy} onClick={() => move("in_execution")}>Iniciar ejecución</Button>}
          {(status === "approved" || status === "in_execution") && <Button loading={busy} onClick={() => move("closed")}>Cerrar programa</Button>}
        </div>
      )}
    </section>
  );
}

// ─────────────── PAS: registrar la ejecución de una actividad ───────────────

function ActivityExecution({ row, onChanged }: { row: RecordRow; onChanged: () => void }) {
  const [form, setForm] = useState({ executed_on: limaDay(), quantity: "1", description: "" });
  const [file, setFile] = useState<File | null>(null);
  const [list, setList] = useState<RecordRow[]>([]);
  const [msg, setMsg] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  useEffect(() => {
    records.list("PAS", "activity_executions", { filters: { activity_id: row.id } }).then((r) => setList(r.data)).catch(() => setList([]));
  }, [row.id, row.updated_at]);
  const add = async () => {
    setBusy(true);
    setMsg(null);
    try {
      // RN-PAS-04: la ejecución lleva su evidencia (archivo).
      const up = file ? await uploadFile(file, "PAS") : null;
      await records.create("PAS", "activity_executions", {
        activity_id: row.id, executed_on: form.executed_on, quantity: Number(form.quantity), description: form.description || (file ? `Evidencia adjunta: ${file.name}` : ""),
        ...(up ? { evidence_file_id: up.id } : {}),
      });
      setForm({ ...form, description: "" });
      setFile(null);
      onChanged();
    } catch (e) {
      const err = e as ApiError;
      setMsg(Object.values(err.errors ?? {})[0]?.[0] ?? err.detail ?? err.title);
    } finally {
      setBusy(false);
    }
  };
  return (
    <section aria-label="Ejecución" className="space-y-3 rounded-xl border border-line p-4">
      <p className="text-sm">
        Avance: <b>{String(row.executed_quantity ?? 0)}</b> de <b>{String(row.goal_quantity ?? 1)}</b> ({String(row.progress_pct ?? 0)} %)
      </p>
      <div className="h-2 rounded-full bg-bg"><div className="h-2 rounded-full bg-brand" style={{ width: `${Math.min(100, Number(row.progress_pct ?? 0))}%` }} /></div>
      {list.map((e) => (
        <p key={e.id} className="rounded-lg bg-bg px-3 py-2 text-sm">
          {String(e.executed_on ?? "").slice(0, 10)} · {String(e.quantity ?? "")} · {String(e.description ?? "")}
        </p>
      ))}
      <div className="grid gap-2 sm:grid-cols-[9rem_6rem_1fr_auto]">
        <input className="input" type="date" aria-label="Fecha de ejecución" value={form.executed_on} onChange={(e) => setForm({ ...form, executed_on: e.target.value })} />
        <input className="input" type="number" min={1} aria-label="Cantidad" value={form.quantity} onChange={(e) => setForm({ ...form, quantity: e.target.value })} />
        <input className="input" placeholder="Qué se hizo (acta, informe, registro)" aria-label="Descripción de lo ejecutado" value={form.description} onChange={(e) => setForm({ ...form, description: e.target.value })} />
        <Button variant="primary" loading={busy} disabled={!file} onClick={add}>Registrar ejecución</Button>
      </div>
      <label className="flex flex-wrap items-center gap-2 text-sm">
        <span className="font-semibold">Evidencia (obligatoria):</span>
        <input type="file" accept=".pdf,.jpg,.jpeg,.png,.webp,.xlsx,.docx" aria-label="Archivo de evidencia" className="input !h-9 !w-64 text-xs" onChange={(e) => setFile(e.target.files?.[0] ?? null)} />
      </label>
      {msg && <p role="alert" className="rounded-lg bg-bad-soft px-3 py-2 text-sm text-bad">{msg}</p>}
    </section>
  );
}

// ─────────────── CAP: sesión realizada y certificados ───────────────

function SessionHeld({ row, canEdit, onChanged }: { row: RecordRow; canEdit: boolean; onChanged: () => void }) {
  const [msg, setMsg] = useState<string | null>(null);
  if (!canEdit || row.status !== "scheduled") return null;
  return (
    <section className="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-line px-4 py-3 text-sm">
      <span>Cuando termine la sesión y tengas las asistencias, márcala como realizada: el tema del programa queda ejecutado.</span>
      <Button
        variant="primary"
        onClick={() =>
          records.update("CAP", "training_sessions", row.id, { status: "held" }).then(onChanged).catch((e: ApiError) => setMsg(Object.values(e.errors ?? {})[0]?.[0] ?? e.detail ?? e.title))
        }
      >
        Marcar como realizada
      </Button>
      {msg && <p role="alert" className="w-full text-bad">{msg}</p>}
    </section>
  );
}

function IssueCertificates({ row, onChanged }: { row: RecordRow; onChanged: () => void }) {
  const [msg, setMsg] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const issue = async () => {
    setBusy(true);
    setMsg(null);
    try {
      const r = await api<{ data: { issued: number; skipped: string[] } }>(`/cap/trainings/${row.id}/certificates`, { method: "POST", withCompany: true });
      setMsg(`${r.data.issued} certificado(s) emitido(s).${r.data.skipped.length ? ` Sin certificado: ${r.data.skipped.join(", ")}.` : ""}`);
      onChanged();
    } catch (e) {
      setMsg((e as ApiError).detail ?? (e as ApiError).title);
    } finally {
      setBusy(false);
    }
  };
  return (
    <section className="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-line px-4 py-3 text-sm">
      <span>Emite un certificado a cada asistente de una sesión realizada. En una capacitación presencial cuenta la asistencia firmada y con las horas mínimas de la sesión; si la capacitación exige nota, también la evaluación aprobada.</span>
      <Button variant="primary" loading={busy} onClick={issue}>Emitir certificados</Button>
      {msg && <p className="w-full text-brand-strong">{msg}</p>}
    </section>
  );
}

/** Emitir certificados desde su propia lista: se elige la capacitación y salen los de quienes asistieron (y aprobaron). */
function IssueFromList({ onDone }: { onDone: () => void }) {
  const [open, setOpen] = useState(false);
  const [training, setTraining] = useState("");
  const [can, setCan] = useState(false);
  const [busy, setBusy] = useState(false);
  const [msg, setMsg] = useState<{ ok: boolean; text: string } | null>(null);
  useEffect(() => {
    api<PermissionsResponse>("/me/permissions", { withCompany: true }).then((r) => setCan(r.data.includes("cap.training_certificates.generate"))).catch(() => setCan(false));
  }, []);
  if (!can) return null;
  const issue = async () => {
    setBusy(true);
    setMsg(null);
    try {
      const r = await api<{ data: { issued: number; skipped: string[] } }>(`/cap/trainings/${training}/certificates`, { method: "POST", withCompany: true });
      setMsg({ ok: true, text: `${r.data.issued} certificado(s) emitido(s).${r.data.skipped.length ? ` Sin certificado: ${r.data.skipped.join(", ")}.` : ""}` });
      onDone();
    } catch (e) {
      setMsg({ ok: false, text: (e as ApiError).detail ?? (e as ApiError).title });
    } finally {
      setBusy(false);
    }
  };
  const close = () => { setOpen(false); setMsg(null); setTraining(""); };
  return (
    <>
      <Button variant="primary" icon="plus" onClick={() => setOpen(true)}>Emitir certificados</Button>
      {open && (
        <Modal title="Emitir certificados" subtitle="Uno por cada persona que asistió." icon="graduation" size="sm" onClose={close}
          footer={<><Button onClick={close}>Cerrar</Button><Button variant="primary" disabled={!training} loading={busy} onClick={issue}>Emitir</Button></>}>
          <div className="space-y-4 text-sm">
            <ol className="list-decimal space-y-1 pl-5 text-muted">
              <li>En «Capacitaciones», abre el tema y agrega su sesión con los asistentes.</li>
              <li>Cuando termine, marca la sesión como realizada.</li>
              <li>Elige aquí la capacitación y pulsa «Emitir».</li>
            </ol>
            <div><p className="mb-1 font-semibold">Capacitación</p><RefSelect code="CAP" table="training_certificates" f={{ name: "training_id", label: "Capacitación", type: "ref", ref: "trainings" } as RecordField} value={training} disabled={false} invalid={false} onChange={(id) => { setTraining(String(id ?? "")); setMsg(null); }} /></div>
            <p className="text-xs text-muted">Si la capacitación pide nota, solo sale para quien aprobó. Quien ya tiene uno vigente no recibe otro.</p>
            {msg && <p role="status" className={`rounded-lg px-3 py-2 ${msg.ok ? "bg-ok-soft text-ok" : "bg-bad-soft text-bad"}`}>{msg.text}</p>}
          </div>
        </Modal>
      )}
    </>
  );
}

/** Vista previa en pantalla e impresión PDF del certificado (M-CAP SCR-CAP-10/11). */
function CertificateActions({ row, canUpdate, onChanged }: { row: RecordRow; canUpdate: boolean; onChanged: () => void }) {
  const [preview, setPreview] = useState(false);
  const ready = row.status !== "pending_validation";
  return (
    <div className="space-y-3">
      <section className="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-line px-4 py-3 text-sm">
        <span>
          {ready
            ? <>Vista previa, impresión o descarga en PDF del certificado con su QR. {row.public_verification_enabled ? "La verificación pública está activa." : "Activa «Verificación pública» para que el QR funcione."}</>
            : "Este certificado está pendiente de validación: podrás verlo e imprimirlo cuando el Jefe SST lo valide."}
        </span>
        {ready && (
          <div className="flex flex-wrap gap-2">
            <Button size="sm" icon="eye" onClick={() => setPreview(true)}>Vista previa</Button>
            <a href={`/imprimir/certificado/${row.id}`} target="_blank" rel="noreferrer" className="inline-flex items-center rounded-lg bg-brand px-4 py-2 font-semibold text-white">Imprimir / PDF</a>
          </div>
        )}
      </section>
      {row.status === "validated" && canUpdate && <ReissueCertificate row={row} onChanged={onChanged} />}
      {preview && <CertificatePreviewModal id={row.id} onClose={() => setPreview(false)} />}
    </div>
  );
}

/** RN-CAP-11: un certificado validado no se corrige; se reemite uno nuevo que lo reemplaza y el anterior queda anulado. */
function ReissueCertificate({ row, onChanged }: { row: RecordRow; onChanged: () => void }) {
  const [open, setOpen] = useState(false);
  const [name, setName] = useState(String(row.holder_name ?? ""));
  const [hours, setHours] = useState(row.hours == null ? "" : String(row.hours));
  const [reason, setReason] = useState("");
  const [msg, setMsg] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const send = async () => {
    setBusy(true);
    setMsg(null);
    try {
      const r = await api<{ data: { certificate_code: string } }>(`/cap/certificates/${row.id}/reissue`, {
        method: "POST", withCompany: true, body: { reason, holder_name: name || null, hours: hours === "" ? null : Number(hours) },
      });
      setMsg(`Se emitió el certificado ${r.data.certificate_code}; este quedó anulado.`);
      setOpen(false);
      onChanged();
    } catch (e) {
      setMsg((e as ApiError).detail ?? (e as ApiError).title);
    } finally {
      setBusy(false);
    }
  };
  return (
    <section className="space-y-2 rounded-xl border border-line px-4 py-3 text-sm">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <span>¿Hay un error en el nombre o en las horas? El certificado validado no se corrige: se reemite uno nuevo que lo reemplaza.</span>
        <Button onClick={() => setOpen(!open)}>Reemitir</Button>
      </div>
      {open && (
        <div className="grid gap-2 sm:grid-cols-3">
          <FormField label="Nombre del titular"><input className="input" value={name} onChange={(e) => setName(e.target.value)} /></FormField>
          <FormField label="Horas"><input className="input" type="number" min={0} step="0.5" value={hours} onChange={(e) => setHours(e.target.value)} /></FormField>
          <FormField label="Motivo de la reemisión"><input className="input" value={reason} onChange={(e) => setReason(e.target.value)} /></FormField>
          <div className="sm:col-span-3"><Button variant="primary" loading={busy} disabled={!reason.trim()} onClick={send}>Reemitir certificado</Button></div>
        </div>
      )}
      {msg && <p className="text-brand-strong">{msg}</p>}
    </section>
  );
}

// ─────────────── ACC: plazo de notificación ───────────────

function EventDeadline({ row }: { row: RecordRow }) {
  const deadline = row.notification_deadline_at ? new Date(String(row.notification_deadline_at)) : null;
  // Con todas sus notificaciones registradas el plazo ya no corre (ESC-ACC-05). Sin permiso para verlas, queda el plazo del evento.
  const [done, setDone] = useState(false);
  const has = !!deadline;
  useEffect(() => {
    if (!has) return;
    records.list("ACC", "event_notifications", { filters: { event_id: String(row.id) } })
      .then((r) => { const due = r.data.filter((n) => n.status !== "not_required"); setDone(due.length > 0 && due.every((n) => ["sent", "acknowledged"].includes(String(n.status)))); })
      .catch(() => setDone(false));
  }, [has, row.id]);
  if (!deadline || ["closed", "discarded"].includes(String(row.status))) return null;
  if (done) return <p className="rounded-xl bg-ok-soft px-4 py-3 text-sm text-ok" role="status"><b>Notificación registrada.</b> El plazo ya no corre.</p>;
  const hours = Math.round((deadline.getTime() - Date.now()) / 3600000);
  const late = hours < 0;
  return (
    <section className={`rounded-xl px-4 py-3 text-sm ${late ? "bg-bad-soft text-bad" : hours <= 24 ? "bg-amber-soft text-amber-ink" : "bg-bg"}`} role="status">
      <b>Plazo de notificación:</b> {deadline.toLocaleString("es-PE", { dateStyle: "medium", timeStyle: "short" })}
      {" · "}
      {late ? "vencido" : hours < 48 ? `quedan ${hours} h` : `quedan ${Math.floor(hours / 24)} días`}. Regístrala en «Notificaciones» (está en la trazabilidad).
    </section>
  );
}

/** M-ACC ESC-ACC-05: abre la ficha con los datos del formulario del Ministerio; la ve quien registra la notificación. */
function SatSheetLink({ row }: { row: RecordRow }) {
  const [can, setCan] = useState(false);
  const shown = SAT_EVENTS.includes(String(row.event_type));
  useEffect(() => {
    if (!shown) return;
    api<PermissionsResponse>("/me/permissions", { withCompany: true }).then((r) => setCan(r.data.includes("acc.event_notifications.update"))).catch(() => setCan(false));
  }, [shown]);
  if (!shown || !can) return null;
  return (
    <p className="flex flex-wrap items-center gap-3 rounded-xl border border-line px-4 py-3 text-sm">
      <span className="flex-1">Datos del evento en el orden del formulario del Ministerio de Trabajo, con la lista de lo que falta.</span>
      <Link href={`/m/acc/ficha/${row.id}`} className="inline-flex h-10 items-center rounded-lg bg-brand px-4 font-semibold text-white hover:bg-brand-strong">Ficha para el Ministerio</Link>
    </p>
  );
}

function NotifyNow({ row, canEdit, onChanged }: { row: RecordRow; canEdit: boolean; onChanged: () => void }) {
  const [number, setNumber] = useState("");
  const [msg, setMsg] = useState<string | null>(null);
  // Una notificación vencida también se registra: queda marcada fuera de plazo.
  if (!["pending", "overdue"].includes(String(row.status)) || !canEdit) {
    if (row.status === "overdue") return <p className="rounded-xl bg-bad-soft px-4 py-3 text-sm text-bad">El plazo venció y aún no se registra la notificación.</p>;
    return row.notification_overdue ? <p className="rounded-xl bg-bad-soft px-4 py-3 text-sm text-bad">Notificada fuera de plazo.</p> : null;
  }
  return (
    <section className="flex flex-wrap items-center gap-2 rounded-xl border border-line px-4 py-3 text-sm">
      <span className="flex-1">¿Ya la notificaste? Regístrala con su número de constancia; si es después del plazo quedará «fuera de plazo».
        {row.authority === "mtpe_sat" && <> <Link className="font-semibold text-brand hover:underline" href={`/m/acc/ficha/${String(row.event_id)}`}>Abrir la ficha para el Ministerio</Link></>}
      </span>
      <input className="input !w-48" placeholder="N.° de constancia" aria-label="Número de constancia" value={number} onChange={(e) => setNumber(e.target.value)} />
      <Button
        variant="primary"
        onClick={() =>
          // La hora de la notificación la fija el servidor (now()), no el reloj del equipo.
          records
            .update("ACC", "event_notifications", row.id, { status: "sent", notification_number: number || null })
            .then(onChanged)
            .catch((e: ApiError) => setMsg(e.detail ?? e.title))
        }
      >
        Registrar notificación
      </Button>
      {msg && <p className="w-full text-bad">{msg}</p>}
    </section>
  );
}

// ─────────────── COM: sesión y acta ───────────────

function MeetingFlow({ row, canEdit, onChanged }: { row: RecordRow; canEdit: boolean; onChanged: () => void }) {
  const [msg, setMsg] = useState<string | null>(null);
  const st = String(row.status);
  const move = (body: Record<string, unknown>) =>
    records.update("COM", "committee_meetings", row.id, body).then(onChanged).catch((e: ApiError) => setMsg(Object.values(e.errors ?? {})[0]?.[0] ?? e.detail ?? e.title));
  if (!canEdit || ["minutes_signed", "cancelled"].includes(st)) {
    return st === "minutes_signed" ? <p className="rounded-xl bg-ok-soft px-4 py-3 text-sm text-ok">Acta firmada: la sesión queda cerrada.</p> : null;
  }
  return (
    <section className="space-y-2 rounded-xl border border-line px-4 py-3 text-sm">
      <p>
        Sesión N.° {String(row.number ?? "")} · {row.quorum_reached ? "con quórum: puede adoptar acuerdos" : "sin quórum marcado: no se registran acuerdos"}.
      </p>
      <div className="flex flex-wrap gap-2">
        {st === "scheduled" && (
          <>
            <Button onClick={() => move({ status: "held", quorum_reached: true })}>Realizada con quórum</Button>
            <Button onClick={() => move({ status: "held", quorum_reached: false })}>Realizada sin quórum</Button>
          </>
        )}
        {(st === "held" || st === "minutes_draft") && <Button variant="primary" onClick={() => move({ status: "minutes_signed" })}>Cerrar acta firmada</Button>}
      </div>
      {(st === "held" || st === "minutes_draft") && <p className="text-xs text-muted">Antes de cerrarla, los asistentes firman el acta en el sistema o adjuntas el acta firmada y escaneada.</p>}
      {msg && <p className="text-bad">{msg}</p>}
    </section>
  );
}


/** Tablas cuyos registros los crea un flujo (no el botón «Nuevo»). */
export const NO_CREATE = new Set(["work_adjustments", "fitness_status", "monthly_statistics", "training_certificates", "iperc_versions", "event_notifications", "register_exports", "dossier_share_links", "signature_requests"]);

/** Acciones de la lista completa (arriba, junto a «Nuevo»). */
export function PanelActions({ table, onDone }: { table: string; onDone: () => void }) {
  const now = new Date();
  const [period, setPeriod] = useState(`${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, "0")}`);
  const [msg, setMsg] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  if (table === "register_exports") return null;
  if (table === "iso_evidences") return <IsoAssess onDone={onDone} />;
  if (table === "company_sector_packs") return <PseApply onDone={onDone} />;
  if (table === "training_certificates") return <IssueFromList onDone={onDone} />;
  if (table !== "monthly_statistics") return null;
  const run = async () => {
    setBusy(true);
    setMsg(null);
    try {
      const [y, m] = period.split("-").map(Number);
      await api(`/est/months`, { method: "POST", body: { year: y, month: m }, withCompany: true });
      setMsg("Mes calculado con las horas-hombre y los eventos registrados.");
      onDone();
    } catch (e) {
      setMsg((e as ApiError).detail ?? (e as ApiError).title);
    } finally {
      setBusy(false);
    }
  };
  return (
    <div className="flex flex-wrap items-center gap-2">
      <input className="input !w-52" type="month" aria-label="Mes a calcular" value={period} onChange={(e) => setPeriod(e.target.value)} />
      <Button variant="primary" loading={busy} onClick={run}>Calcular mes</Button>
      {msg && <span className="text-sm text-muted">{msg}</span>}
    </div>
  );
}

// ─────────────── LBA: diagnóstico ───────────────

type Source = { id: string; period: string; actual: number | null; name: string; unit: string | null; period_end: string | null; value: number | null; numerator: number | null; denominator: number | null; population: string | null; status: string | null };

/** ESC-POL-04: con un indicador enlazado, el valor alcanzado se toma solo, y aquí se dice de qué cálculo salió. */
function TargetSources({ row }: { row: RecordRow }) {
  const [list, setList] = useState<Source[]>([]);
  useEffect(() => {
    if (!row.indicator_kpi_id) return setList([]);
    api<{ data: Source[] }>(`/pol/objectives/${row.id}/sources`, { withCompany: true }).then((r) => setList(r.data)).catch(() => setList([]));
  }, [row]);
  if (!list.length) return null;
  return (
    <section className="space-y-1.5 rounded-xl border border-line px-4 py-3 text-sm">
      <p className="font-semibold">Se mide con el indicador «{list[0].name}»</p>
      {list.map((s) => (
        <p key={s.id} className="text-muted"><b className="text-fg">{s.period}:</b>{" "}
          {s.period_end
            ? <>valor {String(s.value).replace(".", ",")} {s.unit ?? ""} calculado al {s.period_end.split("-").reverse().join("/")}{s.numerator !== null && s.denominator !== null ? ` (${s.numerator} de ${s.denominator})` : ""}. Población: {populationLabel(s.population).toLowerCase()}. {s.status === "closed" ? "Mes cerrado." : "Mes en curso: puede cambiar hasta que cierre."}</>
            : s.actual !== null ? `valor ${String(s.actual).replace(".", ",")}, registrado sin guardar de qué cálculo salió.` : "todavía no hay un valor guardado de este indicador. Se toma solo cada noche."}
        </p>
      ))}
    </section>
  );
}

/** M-POL §9: el objetivo en borrador lo aprueba la gerencia (pol.sst_objectives.approve); aprobado, el área de SST lo pone en curso. */
function ObjectiveFlow({ row, canApprove, canEdit, onChanged }: { row: RecordRow; canApprove: boolean; canEdit: boolean; onChanged: () => void }) {
  const [msg, setMsg] = useState<string | null>(null);
  const st = String(row.status);
  const act = (status: string, ok: string) =>
    records.update("POL", "sst_objectives", row.id, { status })
      .then(() => { setMsg(ok); onChanged(); })
      .catch((e: ApiError) => setMsg(Object.values(e.errors ?? {})[0]?.[0] ?? e.detail ?? e.title));
  if (st !== "draft" && st !== "approved") return null;
  return (
    <section className="space-y-2 rounded-xl border border-line px-4 py-3 text-sm">
      {st === "draft" && (canApprove ? (
        <div className="flex flex-wrap gap-2">
          <Button variant="primary" onClick={() => act("approved", "Objetivo aprobado.")}>Aprobar objetivo</Button>
        </div>
      ) : <p className="text-muted">En borrador: la gerencia lo aprueba antes de ponerlo en curso.</p>)}
      {st === "approved" && (canEdit ? (
        <div className="flex flex-wrap gap-2">
          <Button variant="primary" onClick={() => act("active", "Objetivo en curso: ya puedes registrar el avance de sus metas.")}>Poner en curso</Button>
        </div>
      ) : <p className="text-muted">Aprobado por la gerencia. El área de SST lo pone en curso.</p>)}
      {msg && <p className="text-brand-strong">{msg}</p>}
    </section>
  );
}

function BaselineFlow({ row, canEdit, canApprove, onChanged }: { row: RecordRow; canEdit: boolean; canApprove: boolean; onChanged: () => void }) {
  const [msg, setMsg] = useState<string | null>(null);
  const st = String(row.status);
  const done = st === "approved" || st === "archived";
  const decide = (decision: "approve" | "return", notes?: string) => api(`/lba/assessments/${row.id}/decision`, { method: "POST", withCompany: true, body: { decision, notes } });
  const act = (fn: () => Promise<unknown>, ok?: string) =>
    fn()
      .then(() => {
        if (ok) setMsg(ok);
        onChanged();
      })
      .catch((e: ApiError) => setMsg(Object.values(e.errors ?? {})[0]?.[0] ?? e.detail ?? e.title));
  return (
    <section className="space-y-2 rounded-xl border border-line px-4 py-3 text-sm">
      <p>
        Puntaje: <b>{row.score_pct === null || row.score_pct === undefined ? "—" : `${String(row.score_pct)} %`}</b> · {String(row.compliant_items ?? 0)} de{" "}
        {String(row.total_items ?? 0)} ítems aplicables cumplen (parcial cuenta 0,5; «no aplica» no cuenta).
      </p>
      <LbaEvidence assessmentId={String(row.id)} canReview={!done} />
      {st === "in_review" && canApprove && (
        <div className="space-y-2 rounded-lg bg-bg p-3">
          <p className="text-xs text-muted">Da la conformidad el comité o el supervisor SST, el Jefe SST o el administrador. Quien hizo el diagnóstico no lo aprueba si otra persona puede hacerlo.</p>
          <div className="flex flex-wrap gap-2">
            <Button variant="primary" icon="check" onClick={() => act(() => decide("approve"), "Diagnóstico aprobado: se generaron las brechas.")}>Aprobar diagnóstico</Button>
            <Button onClick={async () => { const notes = await promptDialog("¿Qué se debe corregir?", { detail: "El diagnóstico vuelve a borrador con estas observaciones.", confirmLabel: "Devolver" }); if (notes) act(() => decide("return", notes), "Diagnóstico devuelto con observaciones."); }}>Devolver con observaciones</Button>
          </div>
        </div>
      )}
      {!done && canEdit && (
        <>
          <p className="text-xs text-muted">Responde cada ítem en «Ítems». Al aprobar se crean las brechas de los ítems parciales o que no cumplen.</p>
          <div className="flex flex-wrap gap-2">
            <Button
              onClick={() =>
                act(async () => {
                  const r = await api<{ data: { added: number } }>(`/lba/assessments/${row.id}/load`, { method: "POST", withCompany: true });
                  setMsg(`${r.data.added} pregunta(s) base cargada(s). Complétalas con tu lista de verificación (Anexo 3).`);
                })
              }
            >
              Cargar preguntas base
            </Button>
            {st !== "in_review" && (
              <Button variant="primary" onClick={() => act(() => records.update("LBA", "baseline_assessments", row.id, { status: "in_review" }), "Enviado a revisión del comité.")}>
                Enviar a revisión del comité
              </Button>
            )}
          </div>
          {row.review_notes ? <p className="text-xs text-amber-ink">Observaciones de la revisión: {String(row.review_notes)}</p> : null}
        </>
      )}
      <a href="#" onClick={(e) => { e.preventDefault(); void downloadFile(`/lba/assessments/${row.id}.xlsx`, `linea-base-anexo3.xlsx`); }} className="inline-block text-xs font-semibold text-brand underline">Anexo 3 en Excel</a>
      <BaselineRadar id={row.id} />
      {msg && <p className="text-brand-strong">{msg}</p>}
    </section>
  );
}

// ─────────────── EST: cerrar el mes ───────────────

function CloseMonth({ row, onChanged }: { row: RecordRow; onChanged: () => void }) {
  const [msg, setMsg] = useState<string | null>(null);
  if (row.is_closed) return <p className="rounded-xl bg-ok-soft px-4 py-3 text-sm text-ok">Mes cerrado: sus cifras ya no cambian.</p>;
  return (
    <section className="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-line px-4 py-3 text-sm">
      <span>Cierra el mes cuando todas las sedes tengan sus horas-hombre. Cerrado, no se recalcula.</span>
      <Button
        variant="primary"
        onClick={() =>
          api(`/est/months/${row.id}/close`, { method: "POST", withCompany: true })
            .then(onChanged)
            .catch((e: ApiError) => setMsg(e.detail ?? e.title))
        }
      >
        Cerrar mes
      </Button>
      {msg && <p role="alert" className="w-full text-bad">{msg}</p>}
    </section>
  );
}


// ─────────────── Pasos por estado (documentos con versiones y registros de campo) ───────────────

type Step = { from: string[]; label: string; body: Record<string, unknown>; primary?: boolean; ask?: string; when?: (row: RecordRow) => boolean; /** Permiso que necesita el rol para ver el botón. */ perm?: string };

const VERSION_STEPS: Step[] = [
  { from: ["draft"], label: "Enviar a revisión", body: { status: "in_review" } },
  { from: ["draft", "in_review"], label: "Aprobar", body: { status: "approved" }, primary: true },
  { from: ["in_review", "approved"], label: "Devolver a borrador", body: { status: "draft" } },
  { from: ["approved"], label: "Poner vigente", body: { status: "current" }, primary: true },
];

/** Los mismos pasos con los nombres de estado de la ficha de cada tabla (p. ej. M-RIS: in_review → submitted, current → effective). */
function renamedSteps(names: Record<string, string>): Step[] {
  const n = (s: string) => names[s] ?? s;
  return VERSION_STEPS.map((x) => ({ ...x, from: x.from.map(n), body: { ...x.body, status: n(String(x.body.status)) } }));
}

/** Por tabla: el texto que explica el ciclo y los botones disponibles en cada estado. */
/** M-ACC SCR-ACC-05: definiciones del glosario del D.S. 005-2012-TR, a la vista al clasificar. */
const EVENT_DEFINITIONS: [string, string][] = [
  ["Accidente leve", "suceso cuya lesión, resultado de la evaluación médica, genera en el accidentado un descanso breve con retorno máximo al día siguiente a sus labores habituales."],
  ["Accidente incapacitante", "suceso cuya lesión, resultado de la evaluación médica, da lugar a descanso, ausencia justificada al trabajo y tratamiento. Según el grado de incapacidad puede ser total temporal, parcial permanente o total permanente."],
  ["Accidente mortal", "suceso cuyas lesiones producen la muerte del trabajador."],
  ["Incidente peligroso", "todo suceso potencialmente riesgoso que pudiera causar lesiones o enfermedades a las personas en su trabajo o a la población."],
  ["Incidente", "suceso acaecido en el curso del trabajo o en relación con el trabajo, en el que la persona afectada no sufre lesiones corporales, o en el que estas solo requieren cuidados de primeros auxilios."],
  ["Enfermedad ocupacional", "enfermedad contraída como resultado de la exposición a factores de riesgo relacionados al trabajo."],
];

const STEPS: Record<string, { help: string; steps: Step[] }> = {
  sst_policies: {
    help: "Borrador → revisión → aprobada por gerencia con el código que llega a su correo (queda su firma) → vigente. Al ponerla vigente, la anterior queda obsoleta.",
    steps: VERSION_STEPS.map((x) => (x.body.status === "approved" ? { ...x, label: "Aprobar con código", ask: "policy_otp", perm: "pol.sst_policies.approve" } : x)),
  },
  risst_versions: {
    help: "Con Comité, la aprobación pide la sesión. Al ponerla vigente se entrega a los trabajadores desde «Entregas».",
    steps: renamedSteps({ in_review: "submitted", current: "effective" }).map((x) => (x.body.status === "submitted" ? { ...x, label: "Enviar a aprobación" } : x)),
  },
  procedure_versions: { help: "La versión vigente queda como la actual del procedimiento.", steps: VERSION_STEPS },
  document_versions: { help: "La versión vigente queda como la actual del documento; los trabajadores toman conocimiento de ella.", steps: VERSION_STEPS },
  risk_maps: {
    help: "Una versión vigente por sede: al poner vigente la nueva, la anterior queda reemplazada. Si cambia el IPERC de la sede, el mapa vigente pasa a «requiere revisión» hasta que lo revises.",
    steps: [
      ...renamedSteps({ current: "effective" }),
      { from: ["review_required"], label: "Revisado: sigue vigente", body: { status: "effective" }, primary: true },
    ],
  },
  signature_requests: {
    help: "Solo la persona a quien se pidió la firma puede firmar o rechazar (con motivo).",
    steps: [
      { from: ["pending"], label: "Firmar", body: { status: "signed" }, primary: true },
      { from: ["pending"], label: "Rechazar", body: { status: "declined" }, ask: "declined_reason" },
    ],
  },
  substandard_reports: {
    help: "Recibido → revisado (con nivel de riesgo) → asignado a un responsable (p. ej. el jefe del área) → en acción (con su acción correctiva) → cerrado. También se puede descartar (con motivo) o escalar a incidente.",
    steps: [
      { from: ["received"], label: "Marcar revisado", body: { status: "triaged" }, primary: true },
      { from: ["triaged", "assigned"], label: "Asignar a un responsable", body: { status: "assigned" }, ask: "assigned_to_user_id", primary: true },
      { from: ["received", "triaged", "assigned"], label: "Descartar", body: { status: "rejected" }, ask: "rejection_reason" },
      { from: ["action_assigned", "triaged", "assigned"], label: "Cerrar", body: { status: "closed" } },
    ],
  },
  safety_talks: {
    help: "Registra la asistencia en «Asistencias» y luego márcala como realizada.",
    steps: [{ from: ["draft"], label: "Marcar realizada", body: { status: "closed" }, primary: true }],
  },
  ats_forms: {
    help: "Completa los pasos (peligros y controles) y los participantes; cada participante firma (fecha de firma) y luego firmas el ATS, inicias el trabajo y lo cierras.",
    steps: [
      { from: ["draft"], label: "Firmar ATS", body: { status: "signed_by_team" }, primary: true },
      { from: ["signed_by_team"], label: "Validar y activar", body: { status: "active" }, primary: true },
      { from: ["active"], label: "Cerrar ATS", body: { status: "closed" } },
    ],
  },
  risst_deliveries: {
    help: "Queda «entregado» con la firma del trabajador en la app o con el cargo firmado escaneado; sin eso sigue pendiente. Una entrega hecha no se modifica: si hubo un error, anúlala con el motivo y registra otra.",
    steps: [{ from: ["delivered", "pending"], label: "Anular entrega", body: { status: "voided" }, ask: "void_reason" }],
  },
  behavior_observations: {
    help: "Registra los comportamientos observados (seguro o en riesgo): los conteos se calculan solos. Enviada ya no se edita; la revisa otra persona.",
    steps: [
      { from: ["draft"], label: "Enviar observación", body: { status: "submitted" }, primary: true },
      { from: ["submitted"], label: "Marcar revisada", body: { status: "reviewed" }, primary: true },
    ],
  },
  drills: {
    help: "Planificado → ejecutado → evaluado (con resultado; lo observado abre su acción correctiva) → cerrado (con el informe adjunto en el campo «Informe»). Evaluado solo admite adjuntar el informe; cerrado ya no se modifica. Si está vinculado a una actividad del PASST, su ejecución se registra sola al cerrarlo.",
    steps: [
      { from: ["planned"], label: "Marcar ejecutado", body: { status: "executed" }, primary: true },
      { from: ["planned"], label: "Cancelar", body: { status: "cancelled" } },
      { from: ["executed"], label: "Evaluar: satisfactorio", body: { status: "evaluated", result: "satisfactory" }, primary: true },
      { from: ["executed"], label: "Evaluar: por mejorar", body: { status: "evaluated", result: "needs_improvement" } },
      { from: ["evaluated"], label: "Cerrar simulacro", body: { status: "closed" }, primary: true },
    ],
  },
  investigations: {
    help: "Arma el equipo (con su líder), registra las causas inmediatas y básicas y las conclusiones; pasa el informe a borrador para su revisión, apruébalo y la investigación se cierra sola cuando todas sus acciones estén verificadas.",
    steps: [
      { from: ["open", "overdue"], label: "Empezar el análisis", body: { status: "in_analysis" } },
      { from: ["open", "in_analysis", "overdue"], label: "Pasar a informe en borrador", body: { status: "report_draft" } },
      { from: ["report_draft"], label: "Volver al análisis", body: { status: "in_analysis" } },
      { from: ["open", "in_analysis", "report_draft", "overdue"], label: "Aprobar investigación", body: { status: "approved" }, primary: true },
      { from: ["approved"], label: "Cerrar investigación", body: { status: "closed" } },
    ],
  },
  sst_events: {
    help: "SST lo clasifica (tipo y, si es accidente, gravedad) y desde ahí registra acciones. Al aprobarse la investigación pasa a «Acciones en curso». El evento se cierra cuando su investigación está cerrada, tiene afectados y no quedan notificaciones pendientes.",
    steps: [
      { from: ["reported"], label: "Clasificar", body: { status: "registered" }, primary: true },
      { from: ["reported", "registered", "notified", "under_investigation", "actions_in_progress"], label: "Cerrar evento", body: { status: "closed" } },
      { from: ["reported", "registered", "under_investigation"], label: "Descartar", body: { status: "discarded" }, ask: "discarded_reason" },
    ],
  },
  annual_plans: {
    help: "Borrador → revisión → aprobado (con la sesión del comité si la empresa lo tiene) → vigente → cerrado. Al aprobarse, su PDF queda como versión en la gestión documental y sus ítems ya no cambian. Al terminar el año se cierra solo (el 1 de enero) y se genera el informe de cumplimiento; también puedes cerrarlo con «Cerrar el año».",
    steps: [
      { from: ["draft"], label: "Enviar a revisión", body: { status: "in_review" }, primary: true },
      { from: ["in_review"], label: "Aprobar", body: { status: "approved" }, primary: true },
      { from: ["in_review"], label: "Devolver a borrador", body: { status: "draft" } },
      { from: ["approved"], label: "Poner vigente", body: { status: "current" }, primary: true },
      { from: ["current"], label: "Cerrar el año", body: { status: "closed" } },
    ],
  },
  audits: {
    help: "Registra los hallazgos y sus acciones; al terminar el trabajo de campo escribe las conclusiones (y el registro MTPE del auditor si es la auditoría obligatoria): queda con el informe pendiente. Ciérrala con el informe adjunto cuando las no conformidades tengan su acción verificada.",
    steps: [
      { from: ["planned"], label: "Iniciar auditoría", body: { status: "in_progress" }, primary: true },
      { from: ["in_progress"], label: "Terminar trabajo de campo", body: { status: "report_pending" }, primary: true },
      { from: ["report_pending"], label: "Volver a en curso", body: { status: "in_progress" } },
      { from: ["report_pending"], label: "Cerrar con el informe", body: { status: "closed" }, primary: true },
    ],
  },
  psychosocial_surveys: {
    help: "Borrador → abierta (los trabajadores responden con el enlace) → cerrada (se calculan los resultados) → informada (se presentan al Comité SST y queda en el acta).",
    steps: [
      { from: ["draft"], label: "Abrir encuesta", body: { status: "open" }, primary: true },
      { from: ["open"], label: "Cerrar y calcular resultados", body: { status: "closed" }, primary: true },
      { from: ["closed"], label: "Reabrir", body: { status: "open" } },
    ],
  },
  management_reviews: {
    help: "Al iniciarla se cargan solas las entradas del año (estadísticas, auditorías, acciones, eventos y plan). Registra participantes, conclusiones y salidas (decisiones); se cierra cuando las salidas están cumplidas.",
    steps: [
      { from: ["planned"], label: "Iniciar", body: { status: "in_progress" }, primary: true },
      { from: ["in_progress"], label: "Completar", body: { status: "completed" }, primary: true },
      { from: ["completed"], label: "Cerrar", body: { status: "closed" } },
    ],
  },
  change_requests: {
    help: "Borrador → enviado → en revisión → aprobado (con una revisión que lo apruebe; si el impacto es alto, queda pendiente de gerencia y la gerencia lo aprueba o rechaza) → implementado (con su evaluación de riesgos) → verificado (cómo se comprobó que funciona) → cerrado.",
    steps: [
      { from: ["draft"], label: "Enviar", body: { status: "submitted" }, primary: true },
      { from: ["submitted"], label: "Pasar a revisión", body: { status: "under_review" } },
      { from: ["under_review"], label: "Aprobar", body: { status: "approved" }, primary: true },
      { from: ["under_review"], label: "Rechazar", body: { status: "rejected" } },
      // RN-MOC-03: el cambio de impacto alto aprobado por el Jefe SST lo aprueba o rechaza la gerencia.
      { from: ["pending_management"], label: "Aprobar (gerencia)", body: { status: "approved" }, primary: true },
      { from: ["pending_management"], label: "Rechazar (gerencia)", body: { status: "rejected" } },
      { from: ["approved"], label: "Marcar implementado", body: { status: "implemented" }, primary: true },
      { from: ["implemented"], label: "Verificar eficacia", body: { status: "verified" }, primary: true, ask: "verification_notes" },
      // MOC-03: al cerrar se indica si se actualizaron los PETS y las capacitaciones (o «No aplica»).
      { from: ["verified"], label: "Cerrar", body: { status: "closed" }, primary: true, ask: "moc_closure" },
      // RN-MOC-04: el cambio temporal se revierte (y se cierra) o se vuelve permanente con una nueva revisión.
      { from: ["implemented"], label: "Revertir y cerrar", body: { status: "closed" }, ask: "moc_closure", when: (r) => !!r.is_temporary },
      { from: ["approved", "implemented", "verified"], label: "Hacer permanente (nueva revisión)", body: { is_temporary: false }, when: (r) => !!r.is_temporary },
    ],
  },
  work_permits: {
    help: "Solicitado (borrador) → requisitos verificados (cada ejecutante con sus requisitos del puesto y del tipo de permiso; si alguno falla queda «Bloqueado» con el motivo) → por aprobar → aprobado (aprobaciones en orden, cada una firmada) → activo (vigente, con ATS firmado y gases en rango) → cerrado con el área segura.",
    steps: [
      { from: ["draft", "blocked"], label: "Verificar requisitos", body: { status: "checks_passed" } },
      { from: ["draft", "checks_passed", "blocked"], label: "Solicitar aprobación", body: { status: "pending_approval" }, primary: true },
      { from: ["checks_passed", "blocked"], label: "Volver a borrador", body: { status: "draft" } },
      // RN-PTR-03: si el tipo exige gases, la medición se registra (en rango) antes de aprobar.
      { from: ["pending_approval"], label: "Aprobar", body: { status: "approved" }, primary: true, ask: "gas_measurements" },
      { from: ["pending_approval", "approved"], label: "Rechazar", body: { status: "rejected" } },
      { from: ["approved", "suspended"], label: "Activar trabajo", body: { status: "active" }, primary: true, ask: "gas_measurements" },
      { from: ["active"], label: "Suspender", body: { status: "suspended" }, ask: "suspended_reason" },
      { from: ["active", "suspended"], label: "Cerrar (área segura)", body: { status: "closed", area_left_safe: true } },
    ],
  },
  contractor_accreditations: {
    help: "Se acredita solo con todos los requisitos obligatorios aprobados y vigentes; vence con el primer documento que venza.",
    steps: [
      { from: ["draft", "observed"], label: "Enviar a revisión", body: { status: "submitted" } },
      { from: ["submitted", "under_review", "observed"], label: "Acreditar", body: { status: "accredited" }, primary: true },
      { from: ["submitted", "under_review"], label: "Observar", body: { status: "observed" }, ask: "observations" },
      { from: ["accredited", "expiring"], label: "Suspender", body: { status: "suspended" }, ask: "suspended_reason" },
    ],
  },
  contractor_documents: {
    help: "Revisa el documento: apruébalo (si no está vencido) u obsérvalo con comentarios.",
    steps: [
      { from: ["pending", "submitted", "observed"], label: "Aprobar", body: { status: "approved" }, primary: true },
      { from: ["pending", "submitted"], label: "Observar", body: { status: "observed" }, ask: "review_comments" },
    ],
  },
  budgets: {
    help: "Envíalo a revisión para que gerencia lo apruebe. Aprobado, se registran los gastos en «Ejecuciones»; los totales se calculan solos.",
    steps: [
      { from: ["draft"], label: "Enviar a revisión", body: { status: "in_review" }, primary: true },
      { from: ["in_review"], label: "Aprobar", body: { status: "approved" }, primary: true },
      { from: ["in_review"], label: "Devolver a borrador", body: { status: "draft" } },
      { from: ["approved", "in_execution"], label: "Cerrar", body: { status: "closed" } },
    ],
  },
  credentials: {
    help: "Se evalúa contra los requisitos de su tipo (aptitud médica, capacitación, SCTR, acreditación): habilitado si cumple todo (por vencer cuando se acerca su vencimiento), no habilitado con los motivos si falta algo.",
    steps: [
      { from: ["issued", "enabled", "expiring", "not_enabled"], label: "Reevaluar requisitos", body: {}, primary: true },
      { from: ["issued", "enabled", "expiring", "not_enabled"], label: "Revocar", body: { status: "revoked" }, ask: "revoked_reason" },
    ],
  },
  medical_exam_orders: {
    help: "Creada → programada (al editar la orden y poner la fecha de la cita) → atendido → resultado registrado → cerrada (al registrar la aptitud del trabajador).",
    steps: [
      { from: ["scheduled"], label: "Marcar atendido", body: { status: "attended" }, primary: true },
      { from: ["attended"], label: "Resultado registrado", body: { status: "result_registered" } },
      { from: ["scheduled"], label: "No asistió", body: { status: "no_show" } },
      { from: ["no_show"], label: "Reprogramar", body: { status: "scheduled" } },
      { from: ["created", "scheduled", "no_show", "attended"], label: "Anular", body: { status: "cancelled" }, ask: "cancel_reason" },
    ],
  },
  committees: {
    help: "Para instalarlo, los titulares deben ser pares y mitad por cada lado; después de la instalación se activa.",
    steps: [
      { from: ["forming"], label: "Instalar comité", body: { status: "installed" }, primary: true },
      { from: ["installed"], label: "Activar comité", body: { status: "active" }, primary: true },
    ],
  },
};

function StepButtons({ code, table, row, canEdit, onChanged }: { code: string; table: string; row: RecordRow; canEdit: boolean; onChanged: () => void }) {
  const cfg = STEPS[table];
  const st = String(row.status ?? "");
  const [msg, setMsg] = useState<string | null>(null);
  const [asking, setAsking] = useState<Step | null>(null);
  const [text, setText] = useState("");
  const [moc, setMoc] = useState({ pets_review: "", training_review: "" });
  const [gas, setGas] = useState<GasValues | null>(null);
  // M-PTR: si el tipo de permiso exige medición de gases y sus rangos permitidos (parámetros de la empresa).
  const [permitCtx, setPermitCtx] = useState<{ requires_gas_test: boolean; gas_limits: GasLimit[] } | null>(null);
  useEffect(() => {
    if (table !== "work_permits") return;
    api<{ data: { requires_gas_test: boolean; gas_limits: GasLimit[] } }>(`/ptr/work-permits/${row.id}/context`, { withCompany: true })
      .then((r) => setPermitCtx(r.data))
      .catch(() => setPermitCtx(null));
  }, [table, row.id, row.permit_type_id]);
  // RN-POL-02 y similares: un paso con permiso solo se muestra a quien lo tiene (p. ej. «Aprobar con código» solo a gerencia).
  const needsPerms = cfg.steps.some((x) => x.perm);
  const [perms, setPerms] = useState<string[] | null>(null);
  useEffect(() => {
    if (!needsPerms) return;
    api<PermissionsResponse>("/me/permissions", { withCompany: true })
      .then((r) => setPerms(r.data))
      .catch(() => setPerms([]));
  }, [needsPerms]);
  const options = cfg.steps.filter((x) => x.from.includes(st) && (!x.when || x.when(row)) && (!x.perm || !!perms?.includes(x.perm)));
  const [otpSent, setOtpSent] = useState<string | null>(null);
  // M-POL RN-POL-02: gerencia aprueba la política con un código de un solo uso enviado a su correo.
  const askCode = () =>
    api<{ data: { sent_to: string; minutes: number } }>(`/pol/policies/${row.id}/approval-code`, { method: "POST", withCompany: true })
      .then((r) => { setOtpSent(`Te enviamos un código a ${r.data.sent_to}: vale ${r.data.minutes} minutos.`); setMsg(null); })
      .catch((e: ApiError) => setMsg(e.detail ?? e.title));
  const approveWithCode = () =>
    api(`/pol/policies/${row.id}/approve`, { method: "POST", withCompany: true, body: { otp: text } })
      .then(() => { setAsking(null); setText(""); setOtpSent(null); setMsg(null); onChanged(); })
      .catch((e: ApiError) => setMsg(Object.values(e.errors ?? {})[0]?.[0] ?? e.detail ?? e.title));
  const gasBody = () => (gas ? { gas_measurements: gas } : {});
  // Al aprobar o iniciar se parte de la medición registrada; al reanudar un trabajo suspendido se pide una nueva (RN-PTR-06).
  const openGas = (x: Step) => {
    if (permitCtx && !permitCtx.requires_gas_test) return run(x);
    const saved = gasValues(row.gas_measurements);
    setGas(st === "suspended" || !Object.keys(saved).length ? null : saved);
    setAsking(x);
  };
  // PETAR en campo (docs/16 §2): sin señal, iniciar, suspender o cerrar queda en la cola del equipo con la versión del permiso.
  const run = (x: Step, extra: Record<string, unknown> = {}) =>
    records
      .update(code, table, row.id, { ...x.body, ...extra }, table === "work_permits" && typeof row.version === "number" && ["active", "suspended", "closed"].includes(String(x.body.status)) ? row.version : undefined)
      .then((r) => {
        setAsking(null);
        setText("");
        setMsg((r.data as { offline_pending?: boolean }).offline_pending ? "Sin señal: el cambio quedó en el equipo y se enviará al volver la conexión." : null);
        onChanged();
      })
      .catch((e: ApiError) => setMsg(Object.values(e.errors ?? {})[0]?.[0] ?? e.detail ?? e.title));
  // La sección EventDeadline del evento se muestra junto a los pasos.
  return (
    <>
      {table === "sst_events" && <EventDeadline row={row} />}
      {table === "sst_events" && <SatSheetLink row={row} />}
      <section className="space-y-2 rounded-xl border border-line px-4 py-3 text-sm">
        <p className="text-muted">{cfg.help}</p>
        {table === "sst_events" && ["reported", "registered"].includes(String(row.status)) && (
          <details className="rounded-lg bg-bg px-3 py-2">
            <summary className="cursor-pointer font-semibold">Definiciones del reglamento (D.S. 005-2012-TR, glosario)</summary>
            <dl className="mt-2 space-y-1.5 text-[13px]">
              {EVENT_DEFINITIONS.map(([t, d]) => <div key={t}><dt className="inline font-semibold">{t}: </dt><dd className="inline text-muted">{d}</dd></div>)}
            </dl>
          </details>
        )}
        {table === "credentials" && (
          <a href={`/imprimir/fotocheck/${row.id}`} target="_blank" rel="noreferrer" className="inline-block rounded-lg border border-line px-3 py-1.5 font-semibold text-brand hover:border-brand">Imprimir fotocheck con QR</a>
        )}
        {table === "credentials" && Array.isArray(row.blocking_reasons) && row.blocking_reasons.length > 0 && (
          <p className="rounded-lg bg-bad-soft px-3 py-2 text-bad">Bloqueado por: {(row.blocking_reasons as string[]).join(", ")}.</p>
        )}
        {table === "credentials" && row.status === "enabled" && Array.isArray(row.observations) && row.observations.length > 0 && (
          <p className="rounded-lg bg-amber-soft px-3 py-2 text-amber-ink">Habilitado con observación: {(row.observations as string[]).join("; ")}.</p>
        )}
        {canEdit && options.length > 0 && (
          <div className="flex flex-wrap gap-2">
            {options.map((x) => (
              <Button key={x.label} variant={x.primary ? "primary" : "secondary"} onClick={() => { if (x.ask === "policy_otp") void askCode(); if (x.ask === "gas_measurements") void openGas(x); else if (x.ask) setAsking(x); else run(x); }}>
                {x.label}
              </Button>
            ))}
          </div>
        )}
        {asking?.ask === "policy_otp" && (
          <div className="flex flex-wrap items-end gap-2 rounded-lg border border-line p-3">
            {otpSent && <p className="w-full text-muted">{otpSent}</p>}
            <label className="text-sm"><span className="mb-1 block text-xs font-semibold text-muted">Código de 6 dígitos</span>
              <input className="input w-40" inputMode="numeric" autoComplete="one-time-code" maxLength={6} value={text} onChange={(e) => setText(e.target.value)} /></label>
            <Button variant="primary" disabled={text.replace(/\D/g, "").length !== 6} onClick={approveWithCode}>Aprobar y firmar</Button>
            <Button onClick={() => void askCode()}>Enviar otro código</Button>
            <Button onClick={() => { setAsking(null); setText(""); setOtpSent(null); }}>Cancelar</Button>
          </div>
        )}
        {asking?.ask === "gas_measurements" && (
          <div className="space-y-2 rounded-lg border border-line p-3">
            <p className="font-semibold">
              {asking.body.status === "approved" ? "Medición de gases antes de aprobar" : st === "suspended" ? "Nueva medición de gases para reanudar el trabajo" : "Medición de gases antes de iniciar"}
            </p>
            <p className="text-muted">
              {permitCtx?.requires_gas_test ? "Este tipo de permiso exige la medición de gases." : "Regístrala si este trabajo la exige."} Los valores fuera del rango permitido no dejan continuar.
            </p>
            <GasEditor value={gas} onChange={setGas} limits={permitCtx?.gas_limits} />
            <div className="flex flex-wrap gap-2">
              <Button variant="primary" disabled={!!permitCtx?.requires_gas_test && !gas} onClick={() => run(asking, gasBody())}>{asking.label}</Button>
              <Button onClick={() => { setAsking(null); setGas(null); }}>Cancelar</Button>
            </div>
          </div>
        )}
        {asking?.ask === "moc_closure" && (
          <div className="space-y-2 rounded-lg border border-line p-3">
            <p className="font-semibold">Antes de cerrar: ¿se actualizaron los documentos que el cambio afecta?</p>
            <div className="flex flex-wrap gap-3">
              {([["pets_review", "PETS"], ["training_review", "Capacitaciones"]] as const).map(([k, l]) => (
                <label key={k} className="text-sm"><span className="mb-1 block text-xs font-semibold text-muted">{l}</span>
                  <select className="input" value={moc[k]} onChange={(e) => setMoc({ ...moc, [k]: e.target.value })}>
                    <option value="">Elige…</option><option value="updated">Actualizado</option><option value="not_applicable">No aplica</option>
                  </select></label>
              ))}
            </div>
            {st === "implemented" && (
              <input className="input w-full" placeholder="Cómo se revirtió el cambio temporal" aria-label="Cómo se revirtió" value={text} onChange={(e) => setText(e.target.value)} />
            )}
            <div className="flex flex-wrap gap-2">
              <Button variant="primary" disabled={!moc.pets_review || !moc.training_review || (st === "implemented" && !text.trim())}
                onClick={() => run(asking, { ...moc, ...(st === "implemented" ? { closure_notes: text } : {}) })}>{asking.label}</Button>
              <Button onClick={() => setAsking(null)}>Cancelar</Button>
            </div>
          </div>
        )}
        {asking?.ask === "assigned_to_user_id" && (
          <div className="flex flex-wrap items-end gap-2">
            <div className="min-w-[16rem] flex-1">
              <RefSelect code={code} table={table} f={{ name: "assigned_to_user_id", label: "Responsable", type: "ref", ref: "users" }}
                value={text} disabled={false} invalid={false} onChange={(v) => setText((v as string) ?? "")} />
            </div>
            <Button variant="primary" disabled={!text} onClick={() => run(asking, { assigned_to_user_id: text })}>{asking.label}</Button>
          </div>
        )}
        {asking && asking.ask !== "gas_measurements" && asking.ask !== "policy_otp" && asking.ask !== "moc_closure" && asking.ask !== "assigned_to_user_id" && (
          <div className="flex flex-wrap gap-2">
            <input autoFocus className="input flex-1" placeholder="Motivo" aria-label="Motivo" value={text} onChange={(e) => setText(e.target.value)} />
            <Button variant="danger" disabled={!text.trim()} onClick={() => run(asking, { [asking.ask!]: text })}>
              {asking.label}
            </Button>
          </div>
        )}
        {msg && <p role="alert" className="rounded-lg bg-bad-soft px-3 py-2 text-bad">{msg}</p>}
      </section>
    </>
  );
}


// ─────────────── SUN: armar el expediente ───────────────

type DossierItem = { code: string; title: string; module: string; table: string | null; id: string | null; status: string; gap: string | null };
const DOSSIER_STATUS: Record<string, [string, string]> = {
  included: ["Incluido", "bg-ok-soft text-ok"],
  missing: ["Falta", "bg-bad-soft text-bad"],
  expired: ["Vencido", "bg-amber-soft text-amber-ink"],
  not_applicable: ["No aplica", "bg-bg text-muted"],
  pending_approval: ["Por aprobar (médico)", "bg-amber-soft text-amber-ink"],
};

function DossierBuild({ row, onChanged }: { row: RecordRow; onChanged: () => void }) {
  const [items, setItems] = useState<DossierItem[] | null>(null);
  const [busy, setBusy] = useState(false);
  const [msg, setMsg] = useState<string | null>(null);
  const scope = typeof row.scope === "string" ? (JSON.parse(row.scope || "{}") as { worker_id?: string; worker_ids?: string[]; requested_documents?: string[] }) : (row.scope as { worker_id?: string; worker_ids?: string[]; requested_documents?: string[] } | null);
  // Varios trabajadores (SCR-SUN-03): «Volver a armar» conserva los del asistente; con uno, se puede cambiar aquí.
  const several = (scope?.worker_ids?.length ?? 0) > 1;
  const savedWorker = scope?.worker_id ?? "";
  const [worker, setWorker] = useState<string>(savedWorker);
  // M-SUN §9: draft → collecting → ready → generated → shared → closed. Un expediente cerrado se consulta, ya no se arma ni se comparte.
  const closed = row.status === "closed";
  const built = ["ready", "generated", "shared", "closed"].includes(String(row.status)) || items !== null;
  const canShare = built && !closed;
  // SCR-SUN-04: ítems guardados (con su id) para excluir con motivo y reordenar; se conservan al volver a armar.
  // RN-SUN-05: cada armado es una versión congelada; la anterior queda en el historial.
  const [versions, setVersions] = useState<{ version: number; built_at: string | null; built_by: string | null; items: number; gaps: number; current: boolean }[]>([]);
  const loadItems = () => {
    api<{ data: { versions: typeof versions } }>(`/sun/dossiers/${row.id}/versions`, { withCompany: true }).then((r) => setVersions(r.data.versions)).catch(() => undefined);
    return api<{ data: (DossierItem & { id: string; item_id?: string; source_id: string | null })[] }>(`/sun/dossiers/${row.id}/items`, { withCompany: true })
      .then((r) => setItems(r.data.map((x) => ({ ...x, item_id: x.id, id: x.source_id ?? "" })) as DossierItem[])).catch(() => undefined);
  };
  useEffect(() => { if (["ready", "generated", "shared", "closed"].includes(String(row.status))) void loadItems(); }, [row.id]); // eslint-disable-line react-hooks/exhaustive-deps
  const exclude = async (it: DossierItem & { item_id?: string }) => {
    const excluded = it.status !== "excluded";
    const reason = excluded ? await promptDialog("Motivo para excluir este ítem del expediente") : null;
    if (excluded && !reason) return;
    try { await api(`/sun/dossiers/${row.id}/items/${it.item_id}`, { method: "PATCH", withCompany: true, body: { excluded, reason } }); await loadItems(); }
    catch (e) { setMsg((e as ApiError).errors ? Object.values((e as ApiError).errors ?? {})[0]?.[0] ?? "" : (e as ApiError).detail ?? (e as ApiError).title); }
  };
  // Evidencia manual: un archivo que se sube y queda como ítem del expediente (se conserva al volver a armar).
  const addEvidence = async (file: File | undefined) => {
    if (!file) return;
    const title = await promptDialog("¿Qué evidencia es?", { placeholder: "Por ejemplo: constancia de entrega de EPP firmada en papel", singleLine: true });
    if (!title) return;
    try {
      const f = await uploadFile(file, "SUN");
      await api(`/sun/dossiers/${row.id}/evidence`, { method: "POST", withCompany: true, body: { title, file_id: f.id } });
      await loadItems();
    } catch (e) { setMsg((e as ApiError).errors ? Object.values((e as ApiError).errors ?? {})[0]?.[0] ?? "" : (e as ApiError).detail ?? (e as ApiError).title); }
  };
  const move = async (i: number, dir: -1 | 1) => {
    if (!items) return;
    const list = [...items] as (DossierItem & { item_id?: string })[];
    const j = i + dir;
    if (j < 0 || j >= list.length) return;
    [list[i], list[j]] = [list[j], list[i]];
    setItems(list);
    await api(`/sun/dossiers/${row.id}/order`, { method: "PUT", withCompany: true, body: { item_ids: list.map((x) => x.item_id) } }).catch(() => void loadItems());
  };
  // docs/08 §12: el armado corre en segundo plano (202); se consulta el estado hasta que termina y la pantalla se actualiza sola.
  const finish = async (r: DossierStatus) => {
    if (r.status === "failed") { setMsg(r.error_message ?? "No se pudo armar el expediente."); return; }
    await loadItems();
    setMsg(r.gaps === 0 ? "Expediente completo: todos los puntos están incluidos." : `${r.gaps} de ${r.total} puntos con brechas. Toca cada uno para resolverlo.`);
    onChanged();
  };
  const build = async () => {
    setBusy(true);
    setMsg("Generando… el expediente se arma en segundo plano.");
    try {
      await finish(await buildDossier(row.id, several ? {} : { worker_id: worker || null }));
    } catch (e) {
      setMsg((e as ApiError).detail ?? (e as ApiError).title);
    } finally {
      setBusy(false);
    }
  };
  // Si se abrió mientras la cola lo arma, espera a que termine (uno recién registrado, sin armado pedido, no espera nada).
  useEffect(() => {
    if (row.status !== "collecting") return;
    setBusy(true);
    setMsg("Generando… el expediente se arma en segundo plano.");
    waitDossier(row.id).then(finish).catch(() => setMsg(null)).finally(() => setBusy(false));
  }, [row.id]); // eslint-disable-line react-hooks/exhaustive-deps
  return (
    <section className="space-y-3 rounded-xl border border-line p-4 text-sm">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <span>{closed ? "Expediente cerrado: puedes consultarlo y descargarlo, pero ya no se vuelve a armar." : "Revisa con los datos reales de la empresa si cada documento y registro clave existe y está vigente en el periodo."}</span>
        <span className="flex gap-2">
          {built && <Button variant="secondary" icon="download" onClick={() => downloadFile(`/sun/dossiers/${row.id}/zip`, `expediente-${row.id}.zip`).then(onChanged).catch((e: ApiError) => setMsg(e.detail ?? e.title))}>Descargar ZIP</Button>}
          {built && <a href={`/imprimir/expediente/${row.id}`} target="_blank" rel="noreferrer" className="inline-flex h-10 items-center rounded-lg border border-line px-4 font-semibold hover:border-brand">PDF único</a>}
          {!closed && <Button variant="primary" loading={busy} onClick={build}>{busy ? "Generando…" : items ? "Volver a armar (nueva versión)" : "Armar expediente"}</Button>}
        </span>
      </div>
      <div className="max-w-md">
        {several ? <p className="text-muted">{scope?.worker_ids?.length} trabajadores inspeccionados: cada uno tiene su sección en el índice y en el PDF único.</p> : <FormField label="Trabajador inspeccionado (opcional)" hint="Agrega su inducción, capacitaciones, aptitud médica, EPP, RISST, IPERC de su puesto y fotocheck.">
          <RefSelect code="SUN" table="dossier_items" f={{ name: "worker_id", type: "ref", ref: "workers", label: "Trabajador" } as never} value={worker}
            disabled={busy} invalid={false} onChange={(v) => setWorker(String(v ?? ""))} />
        </FormField>}
      </div>
      {(scope?.requested_documents?.length ?? 0) > 0 && (
        <div className="rounded-lg bg-bg p-3 text-sm">
          <p className="font-semibold">Documentos que pide el inspector</p>
          <ol className="list-decimal pl-5 text-xs">{scope?.requested_documents?.map((d, i) => <li key={i}>{d}</li>)}</ol>
        </div>
      )}
      {msg && <p className="font-semibold text-brand-strong">{msg}</p>}
      {versions.length > 0 && (
        <details className="rounded-lg bg-bg p-3 text-xs">
          <summary className="cursor-pointer font-semibold">Versión {versions.find((v) => v.current)?.version ?? versions[0].version} del expediente · {versions.length} armado(s)</summary>
          <ul className="mt-2 space-y-1">
            {versions.map((v) => (
              <li key={v.version}>
                <b>Versión {v.version}</b>{v.current ? " (vigente)" : ""} · {v.built_at ? new Date(v.built_at).toLocaleString("es-PE", { timeZone: "America/Lima" }) : "—"}
                {v.built_by ? ` · ${v.built_by}` : ""} · {v.items} puntos, {v.gaps} con brechas
              </li>
            ))}
          </ul>
        </details>
      )}
      {items && (
        <label className="inline-flex cursor-pointer items-center gap-2 text-xs font-semibold text-brand underline">
          Agregar evidencia manual (archivo)
          <input type="file" className="hidden" accept=".pdf,image/*,.doc,.docx,.xls,.xlsx" onChange={(e) => { void addEvidence(e.target.files?.[0]); e.target.value = ""; }} />
        </label>
      )}
      {items && (
        <ul className="space-y-1">
          {items.map((it, i) => {
            const [label, cls] = it.status === "excluded" ? ["Excluido", "bg-bg text-muted"] : DOSSIER_STATUS[it.status] ?? [it.status, "bg-bg"];
            const href = it.table ? recordsHref(it.module, it.table, it.id ? { open: it.id } : {}) : `/m/${it.module.toLowerCase()}`;
            const withId = it as DossierItem & { item_id?: string };
            return (
              <li key={withId.item_id ?? `${it.code}-${i}`} className="flex items-stretch gap-1">
                {withId.item_id && (
                  <span className="flex flex-col justify-center">
                    <button type="button" aria-label="Subir" className="px-1 text-xs text-muted hover:text-fg" onClick={() => void move(i, -1)}>▲</button>
                    <button type="button" aria-label="Bajar" className="px-1 text-xs text-muted hover:text-fg" onClick={() => void move(i, 1)}>▼</button>
                  </span>
                )}
                <Link href={href} className="flex flex-1 flex-wrap items-center justify-between gap-2 rounded-lg border border-line px-3 py-2 hover:border-brand">
                  <span>
                    <b>{it.code}.</b> {it.title}
                    {it.gap && <span className="block text-xs text-muted">{it.status === "excluded" ? `Excluido: ${it.gap}` : it.gap}</span>}
                    {(it as DossierItem & { source_changed?: boolean }).source_changed && <span className="block text-xs text-amber-ink">El registro cambió después de armar: el expediente conserva la copia congelada.</span>}
                  </span>
                  <span className={`rounded-md px-2 py-0.5 text-xs font-semibold ${cls}`}>{label}</span>
                </Link>
                {withId.item_id && <button type="button" className="shrink-0 px-2 text-xs font-semibold text-brand underline" onClick={() => void exclude(withId)}>{it.status === "excluded" ? "Incluir" : "Excluir"}</button>}
              </li>
            );
          })}
        </ul>
      )}
      {canShare && <DossierSharePanel dossierId={row.id} />}
    </section>
  );
}

function ShareLinkRevoke({ row, onChanged }: { row: RecordRow; onChanged: () => void }) {
  return <ShareLinkDetail dossierId={String(row.dossier_id ?? "")} linkId={row.id} onChanged={onChanged} />;
}


// ─────────────── API: secretos que se muestran una sola vez (M-API RN-API-03) ───────────────

/** Caja para copiar un secreto recién creado o rotado: después no se vuelve a mostrar. */
function SecretBox({ secret }: { secret: string }) {
  const [copied, setCopied] = useState(false);
  return (
    <div className="space-y-1 rounded-lg bg-amber-soft px-3 py-2 text-amber-ink">
      <p className="font-semibold">Cópialo ahora: no se volverá a mostrar.</p>
      <div className="flex flex-wrap items-center gap-2">
        <code className="select-all break-all">{secret}</code>
        <button type="button" className="text-xs font-semibold underline" onClick={() => navigator.clipboard?.writeText(secret).then(() => setCopied(true))}>
          {copied ? "Copiado" : "Copiar"}
        </button>
      </div>
    </div>
  );
}

/** Secreto que llega una sola vez en la respuesta de creación (cliente de API o webhook). */
export function OneTimeSecret({ table, secret, row, onClose }: { table: string; secret: string; row?: RecordRow; onClose: () => void }) {
  const api_ = table !== "webhooks";
  return (
    <Modal title={api_ ? "Llave creada: copia estos datos" : "Webhook creado: copia el secreto"} subtitle="Entrégalos al área de sistemas del otro sistema." icon="key" size="md" z={60} onClose={onClose}
      footer={<Button variant="primary" onClick={onClose}>Ya lo guardé</Button>}>
      <div className="space-y-2 text-sm">
        {api_ ? <ApiHandover row={row} secret={secret} /> : (
          <>
            <p>Con este secreto, el otro sistema comprueba que cada aviso viene de EscudoSST. Después, abre el webhook y pulsa «Enviar prueba».</p>
            <SecretBox secret={secret} />
          </>
        )}
      </div>
    </Modal>
  );
}

/** Todo lo que el otro sistema necesita para conectarse, con un solo botón de copiar. */
function ApiHandover({ row, secret }: { row?: RecordRow; secret: string }) {
  const [copied, setCopied] = useState(false);
  const data: [string, string][] = [
    ["Dirección", `${process.env.NEXT_PUBLIC_API_URL ?? ""}/api/v1/ext/v1`],
    ["Empresa (X-Company-Id)", String(row?.company_id ?? session.getCompanyId() ?? "")],
    ["Clave (X-Api-Key)", String(row?.client_key ?? "")],
    ["Secreto (X-Api-Secret)", secret],
  ];
  return (
    <div className="space-y-3">
      <p className="rounded-lg bg-amber-soft px-3 py-2 text-amber-ink"><b>El secreto no se volverá a mostrar.</b> Si se pierde, abre la llave y genera otro.</p>
      <dl className="divide-y divide-line rounded-xl border border-line">
        {data.map(([k, v]) => (
          <div key={k} className="px-3 py-2"><dt className="text-xs text-muted">{k}</dt><dd><code className="select-all break-all">{v}</code></dd></div>
        ))}
      </dl>
      <Button size="sm" icon="clipboard" onClick={() => navigator.clipboard?.writeText(data.map(([k, v]) => `${k}: ${v}`).join("\n")).then(() => setCopied(true))}>{copied ? "Copiado" : "Copiar todo"}</Button>
    </div>
  );
}

function WebhookSecret({ row, canEdit }: { row: RecordRow; canEdit: boolean }) {
  const [secret, setSecret] = useState<string | null>(null);
  const [msg, setMsg] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const fail = (e: ApiError) => setMsg(e.detail ?? e.title);
  const rotate = async () => {
    if (!await confirmDialog("Se generará un nuevo secreto de firma y el actual dejará de servir. ¿Continuar?")) return;
    setMsg(null);
    api<{ data: { secret: string } }>(`/webhooks/${row.id}/rotate-secret`, { method: "POST", withCompany: true }).then((r) => setSecret(r.data.secret)).catch(fail);
  };
  const test = () => {
    setBusy(true);
    setMsg(null);
    api<{ data: { status: string; response_status: number | null; error: string | null } }>(`/webhooks/${row.id}/test`, { method: "POST", withCompany: true })
      .then((r) => setMsg(r.data.status === "delivered" ? `Prueba entregada (respuesta ${r.data.response_status}). Queda en «Entregas».` : `La prueba no llegó${r.data.response_status ? ` (respuesta ${r.data.response_status})` : ""}${r.data.error ? `: ${r.data.error}` : "."} Queda en «Entregas».`))
      .catch(fail)
      .finally(() => setBusy(false));
  };
  return (
    <section className="space-y-2 rounded-xl border border-line px-4 py-3 text-sm">
      <p>Pulsa «Enviar prueba» para ver si el otro sistema recibe los avisos. Si se perdió el secreto, genera otro.</p>
      <details className="text-xs text-muted"><summary className="cursor-pointer font-semibold text-brand">Datos técnicos (para el área de sistemas)</summary>
      <p className="mt-1">Cada envío llega firmado: la cabecera <code>X-EscudoSST-Signature</code> es <code>sha256=</code> + HMAC-SHA256 del cuerpo con el secreto de firma, que solo se muestra al crear el webhook o al rotarlo. Eventos: event.created, action.created, action.verified, inspection.completed, report.received, worker.created, worker.terminated, worker.position_changed (lleva el puesto nuevo en «data»), training.certificate_issued y credential.status_changed (lleva el estado nuevo en «data»). Se reintenta hasta 6 veces.</p></details>
      {secret && <SecretBox secret={secret} />}
      {canEdit && (
        <div className="flex flex-wrap gap-2">
          <Button size="sm" disabled={busy} onClick={test}>{busy ? "Enviando…" : "Enviar prueba"}</Button>
          <Button size="sm" onClick={rotate}>Generar otro secreto</Button>
        </div>
      )}
      {msg && <p className="text-muted">{msg}</p>}
    </section>
  );
}

function ApiSecret({ row, canEdit, onChanged }: { row: RecordRow; canEdit: boolean; onChanged: () => void }) {
  const [secret, setSecret] = useState<string | null>(null);
  const [msg, setMsg] = useState<string | null>(null);
  const fail = (e: ApiError) => setMsg(e.detail ?? e.title);
  if (row.status === "revoked") return <p className="rounded-xl bg-bg px-4 py-3 text-sm text-muted">Cliente revocado: ya no puede usar la API.</p>;
  const rotate = async () => {
    if (!await confirmDialog("Se generará un nuevo secreto y el actual dejará de servir. ¿Continuar?")) return;
    setMsg(null);
    api<{ data: { secret: string } }>(`/api-clients/${row.id}/rotate-secret`, { method: "POST", withCompany: true }).then((r) => setSecret(r.data.secret)).catch(fail);
  };
  const revoke = async () => {
    if (!await confirmDialog("El cliente dejará de poder usar la API. No se puede deshacer. ¿Revocar?")) return;
    records.update("API", "api_clients", row.id, { status: "revoked" }).then(onChanged).catch(fail);
  };
  return (
    <section className="space-y-2 rounded-xl border border-line px-4 py-3 text-sm">
      <p>
        Clave: <code className="rounded bg-bg px-1">{String(row.client_key ?? "")}</code>. El secreto se mostró una sola vez al crearla; si se perdió, genera otro.
      </p>
      <details className="text-xs text-muted"><summary className="cursor-pointer font-semibold text-brand">Datos técnicos (para el área de sistemas)</summary>
      <p className="mt-1 rounded-lg bg-bg px-3 py-2">
        Para consultar: <code>GET {(process.env.NEXT_PUBLIC_API_URL ?? "")}/api/v1/ext/v1/workers</code> (también <code>events</code>, <code>actions</code>, <code>inspections</code>, <code>trainings</code>; opcional <code>?updated_since=</code>) con las cabeceras
        <code> X-Company-Id: {String(row.company_id ?? "")}</code>, <code>X-Api-Key</code> (la clave pública) y <code>X-Api-Secret</code> (el secreto). Puede leer o enviar solo lo que marcaste en «Permisos».
      </p>
      </details>
      {secret && <ApiHandover row={row} secret={secret} />}
      {canEdit && (
        <div className="flex flex-wrap gap-2">
          <Button onClick={rotate}>Generar otro secreto</Button>
          <Button variant="danger-ghost" onClick={revoke}>Revocar (deja de funcionar)</Button>
        </div>
      )}
      <ApiFitnessApproval row={row} onChanged={onChanged} onError={(m) => setMsg(m)} />
      {msg && <p className="text-bad">{msg}</p>}
    </section>
  );
}

/**
 * M-API RN-API-01: el permiso «fitness.read» (solo la aptitud: estado, restricciones laborales y vigencia; nunca datos médicos)
 * necesita además la aprobación del administrador de la cuenta o del médico ocupacional.
 */
function ApiFitnessApproval({ row, onChanged, onError }: { row: RecordRow; onChanged: () => void; onError: (m: string) => void }) {
  const [can, setCan] = useState(false);
  const scopes = Array.isArray(row.scopes) ? (row.scopes as string[]) : [];
  const wants = scopes.includes("fitness.read");
  useEffect(() => {
    if (!wants) return;
    api<PermissionsResponse>("/me/permissions", { withCompany: true }).then((r) => setCan(r.data.includes("api.api_clients.approve"))).catch(() => setCan(false));
  }, [wants]);
  if (!wants) return null;
  const approved = !!row.fitness_approved_at;
  const act = (method: "POST" | "DELETE") =>
    api(`/api-clients/${row.id}/fitness-approval`, { method, withCompany: true }).then(onChanged).catch((e: ApiError) => onError(e.detail ?? e.title));
  return (
    <div className="space-y-1 rounded-lg border border-line px-3 py-2 text-xs">
      <p>
        <b>Aptitud por la API (fitness.read):</b>{" "}
        {approved ? `aprobada el ${new Date(String(row.fitness_approved_at)).toLocaleDateString("es-PE")}. El cliente lee solo el estado de aptitud, las restricciones laborales y la vigencia.` : "pendiente de aprobación: hasta entonces el cliente no la puede leer."}
      </p>
      {can && (approved
        ? <Button size="sm" variant="danger-ghost" onClick={async () => { if (await confirmDialog("El cliente dejará de leer la aptitud. ¿Retirar la aprobación?")) act("DELETE"); }}>Retirar aprobación</Button>
        : <Button size="sm" onClick={async () => { if (await confirmDialog("El cliente podrá leer la aptitud (apto, apto con restricciones, no apto, vigencia) de los trabajadores. Nunca datos médicos. ¿Aprobar?")) act("POST"); }}>Aprobar lectura de la aptitud</Button>)}
    </div>
  );
}

/** Resultado clínico del EMO: solo médico ocupacional y personal de salud (los demás ven solo la aptitud). */
function EmoClinicalForRole({ orderId, readOnly, onSaved }: { orderId: string; readOnly: boolean; onSaved: () => void }) {
  const { company } = useApp();
  // Datos médicos (RN-USR-04): el resto de roles solo ve la aptitud; se dice para que no parezca que falta algo.
  if (!["occupational_doctor", "health_staff"].includes(company.role.code))
    return <p className="rounded-xl border border-line bg-bg p-3 text-xs text-muted">Los resultados y archivos clínicos del examen solo los ven el médico ocupacional y el personal de salud (con su clave médica). Aquí se muestra la aptitud.</p>;
  return <EmoClinical orderId={orderId} readOnly={readOnly} onSaved={onSaved} />;
}
