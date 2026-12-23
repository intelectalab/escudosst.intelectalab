"use client";

// Recomendaciones del aula (M-AUL SCR-AUL-15..18): embudo sugerida → enviada → vista → clic → convertida, bandeja de
// recomendaciones por aprobar (aprobar, editar el mensaje o descartar, una por una o en lote), «Recomendar curso» u oferta a
// una persona, puesto, área, participante externo o empresa compradora (una por destinatario; nunca a quien ya está
// matriculado, lo compró o lo aprobó; con aviso de quién no tiene consentimiento de publicidad) y las reglas automáticas con su estado, cursos y parámetros;
// cada regla tiene «Vista previa» (a quiénes alcanzaría) y «Ejecutar ahora» (el job diario también la corre).

import { confirmDialog } from "@/components/ui/Dialogs";
import { useCallback, useEffect, useState } from "react";
import { useApp } from "@/components/AppContext";
import { IaaCourses } from "@/components/addons/IaaExtras";
import { api } from "@/lib/api";
import { records } from "@/lib/records";
import { Button } from "@/components/ui/Button";
import { Chip, type ChipTone } from "@/components/ui/Display";
import { FormField } from "@/components/ui/Form";
import { Modal } from "@/components/ui/Modal";
import { Switch } from "@/components/ui/Switch";
import { Kpi } from "./Summary";
import { RefSelect } from "./RefSelect";
import { errorText } from "./Wizard";
import { AulCrumbs, type CourseCard } from "./AulAdmin";
import { ReportButton } from "./CtrExtras";

type Funnel = { total: number; suggested: number; approved: number; sent: number; viewed: number; clicked: number; converted: number; dismissed: number };
type Item = {
  id: string; status: string; source: string; target_scope: string; message: string | null; channel: string | null; sent_at: string | null; created_at: string; dismiss_reason: string | null;
  course_code: string; course_title: string; recipient: string | null; position: string | null; area: string | null; rule_name: string | null; recommended_by: string | null;
};
const RULE_STATUS: Record<string, string> = { draft: "Borrador", active: "Activa", paused: "En pausa", archived: "Archivada" };

type Rule = {
  id: string; code: string; name: string; rule_type: string; audience: string; channels: string[]; is_active: boolean; status: "draft" | "active" | "paused" | "archived"; max_sends_per_person: number; send_period_days: number;
  last_run_at: string | null; last_run_status: string | null; last_run_count: number | null; sent_total: number; course_ids: string[]; requires_consent: boolean;
  parameters: { lead_days?: number; lookback_days?: number; requires_approval?: boolean; position_ids?: string[]; after_course_ids?: string[]; match_by?: string[] };
};
type RunResult = { supported: boolean; reached: number; created: number; skipped: number; sent_external: number; portal_only: number; preview: { name: string; course: string; reason: string; channel: string }[] };
const SUPPORTED = ["certificate_expiring", "matrix_gap", "complementary", "learning_path_next", "inspection_finding", "incident_related", "similar_buyers"];
type FunnelRow = { key: string | null; label: string; total: number; suggested: number; sent: number; viewed: number; clicked: number; converted: number; enrolled: number; purchased: number; dismissed: number; conversion_pct: number | null };
type Dim = "source" | "rule" | "course" | "channel" | "area" | "buyer_company";
type Data = { funnel: Funnel; breakdown: Record<Dim, FunnelRow[]>; items: Item[]; rules: Rule[] };
const DIMS: [Dim, string][] = [["source", "Fuente"], ["rule", "Regla"], ["course", "Curso"], ["channel", "Canal"], ["area", "Área"], ["buyer_company", "Empresa compradora"]];

const STATUS: Record<string, [string, ChipTone]> = {
  suggested: ["Por aprobar", "amber"], approved: ["Aprobada, por enviar", "amber"], sent: ["Enviada", "brand"], viewed: ["Vista", "brand"], clicked: ["Clic", "brand"], converted: ["Convertida", "ok"], dismissed: ["Descartada", "na"], expired: ["Vencida", "na"],
};
const SOURCE: Record<string, string> = { rule: "Regla", manual: "Manual", ai: "Asistente" };
const RULE_TYPE: Record<string, string> = {
  matrix_gap: "Brecha de la matriz por puesto", certificate_expiring: "Certificado por vencer", learning_path_next: "Siguiente curso de la ruta", complementary: "Complementario del curso aprobado",
  inspection_finding: "Hallazgo de inspección del área", incident_related: "Accidente o incidente del área", similar_buyers: "Perfil similar de compra", manual: "Manual",
};
const AUDIENCE: Record<string, string> = { workers: "Trabajadores", external_learners: "Participantes externos", buyer_companies: "Empresas compradoras" };
const CHANNEL: Record<string, string> = { in_app: "Portal", email: "Correo", whatsapp: "WhatsApp" };
const fmtDate = (v: string | null) => (v ? new Date(v).toLocaleDateString("es-PE", { day: "2-digit", month: "2-digit", year: "numeric" }) : "—");

export function AulRecs({ readOnly }: { readOnly: boolean }) {
  // SCR-IAA-04: con el complemento IAA activo, los cursos sugeridos también se piden desde aquí (quedan en la bandeja).
  const { modules } = useApp();
  const iaaOn = modules.some((m) => m.code === "IAA" && m.mode === "enabled" && m.role_can_use);
  const [iaaOpen, setIaaOpen] = useState(false);
  const [d, setD] = useState<Data | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [tab, setTab] = useState<"items" | "rules">("items");
  const [recommend, setRecommend] = useState(false);
  const [newRule, setNewRule] = useState<Rule | "new" | null>(null);
  const [run, setRun] = useState<{ rule: Rule; dry: boolean; res: RunResult } | null>(null);
  const [msg, setMsg] = useState<string | null>(null);
  const [sel, setSel] = useState<Record<string, boolean>>({});
  const [editing, setEditing] = useState<Item | null>(null);
  const [bulkBusy, setBulkBusy] = useState(false);
  const load = useCallback(() => {
    api<{ data: Data }>("/aul/admin/recommendations", { withCompany: true }).then((r) => setD(r.data)).catch((e) => setError(errorText(e)));
  }, []);
  useEffect(load, [load]);
  const act = (id: string, what: "approve" | "dismiss") =>
    api(`/aul/admin/recommendations/${id}/${what}`, { method: "POST", withCompany: true, body: {} }).then(load).catch((e) => setError(errorText(e)));
  const runRule = (r: Rule, dry: boolean) =>
    api<{ data: RunResult }>(`/aul/admin/rules/${r.id}/run`, { method: "POST", withCompany: true, body: { dry_run: dry } })
      .then((x) => { setRun({ rule: r, dry, res: x.data }); if (!dry) load(); }).catch((e) => setError(errorText(e)));
  const toggleRule = (r: Rule, on: boolean) => records.update("AUL", "recommendation_rules", r.id, { is_active: on }).then(load).catch((e) => setError(errorText(e)));
  // M-AUL §9: la regla archivada deja de recomendar y ya no se modifica.
  const archiveRule = async (r: Rule) => {
    if (!await confirmDialog(`¿Archivar la regla «${r.name}»? Deja de recomendar y ya no se puede editar.`)) return;
    records.update("AUL", "recommendation_rules", r.id, { status: "archived" }).then(load).catch((e) => setError(errorText(e)));
  };
  const f = d?.funnel;
  const pending = (d?.items ?? []).filter((i) => i.status === "suggested");
  const chosen = pending.filter((i) => sel[i.id]).map((i) => i.id);
  // SCR-AUL-17: aprobar en lote (cada una igual que «Aprobar»).
  const approveMany = async () => {
    setBulkBusy(true);
    setError(null);
    try {
      const r = await api<{ data: { approved: number; skipped: { id: string; reason: string }[] } }>("/aul/admin/recommendations/approve", { method: "POST", withCompany: true, body: { ids: chosen } });
      setMsg(`${r.data.approved} recomendación(es) aprobada(s)${r.data.skipped.length ? `; ${r.data.skipped.length} no se aprobaron: ${r.data.skipped[0].reason}` : ""}.`);
      setSel({});
      load();
    } catch (e) {
      setError(errorText(e));
    } finally {
      setBulkBusy(false);
    }
  };

  return (
    <div className="space-y-4">
      <AulCrumbs items={[{ label: "Recomendaciones" }]} />
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div>
          <h1 className="font-display text-2xl font-bold">Recomendaciones de cursos</h1>
          <p className="text-sm text-muted">Cada recomendación muestra su motivo a la persona. Nunca se recomienda un curso que ya aprobó o en el que ya está matriculada, y no se usan datos médicos.</p>
        </div>
        {!readOnly && (
          <div className="flex flex-wrap gap-2">
            <Button icon="plus" onClick={() => setNewRule("new")}>Nueva regla</Button>
            {iaaOn && <Button icon="sparkle" onClick={() => setIaaOpen(true)}>Cursos sugeridos por la IA</Button>}
            <Button variant="primary" icon="star" onClick={() => setRecommend(true)}>Recomendar curso</Button>
          </div>
        )}
        {iaaOpen && (
          <Modal size="lg" title="Cursos sugeridos por la IA" onClose={() => { setIaaOpen(false); load(); }}>
            <IaaCourses />
          </Modal>
        )}
      </div>
      {error && <p className="rounded-lg bg-bad-soft px-4 py-2 text-sm text-bad">{error}</p>}
      {msg && <p role="status" className="rounded-lg bg-ok-soft px-4 py-2 text-sm text-ok">{msg}</p>}
      {!d || !f ? <div className="h-32 animate-pulse rounded-xl bg-surface" /> : (
        <>
          <div className="grid gap-3 sm:grid-cols-3 lg:grid-cols-6">
            <Kpi label="Por aprobar" value={String(f.suggested)} color="text-amber-ink" sub={f.approved ? `${f.approved} aprobada(s) por enviar` : undefined} />
            <Kpi label="Enviadas" value={String(f.sent)} />
            <Kpi label="Vistas" value={String(f.viewed)} />
            <Kpi label="Con clic" value={String(f.clicked)} />
            <Kpi label="Convertidas" value={String(f.converted)} color="text-ok" sub={f.sent ? `${Math.round((f.converted * 100) / f.sent)}% de las enviadas` : undefined} />
            <Kpi label="Descartadas" value={String(f.dismissed)} color="text-muted" />
          </div>
          <FunnelBreakdown data={d.breakdown} />
          <div role="tablist" aria-label="Recomendaciones" className="flex gap-1 border-b border-line">
            {([["items", `Recomendaciones${pending.length ? ` (${pending.length} por aprobar)` : ""}`], ["rules", `Reglas (${d.rules.length})`]] as const).map(([v, l]) => (
              <button key={v} type="button" role="tab" aria-selected={tab === v} onClick={() => setTab(v)}
                className={`border-b-2 px-3 py-2 text-sm font-semibold ${tab === v ? "border-brand text-brand-strong" : "border-transparent text-muted hover:text-fg"}`}>{l}</button>
            ))}
          </div>
          {tab === "items" && !readOnly && pending.length > 0 && (
            <div className="flex flex-wrap items-center gap-2 rounded-xl border border-line bg-surface px-4 py-2 text-sm">
              <label className="flex items-center gap-2">
                <input type="checkbox" checked={chosen.length === pending.length} onChange={(e) => setSel(e.target.checked ? Object.fromEntries(pending.map((i) => [i.id, true])) : {})} />
                Elegir las {pending.length} por aprobar
              </label>
              <Button size="sm" variant="primary" className="ml-auto" loading={bulkBusy} disabled={chosen.length === 0} onClick={approveMany}>Aprobar elegidas ({chosen.length})</Button>
            </div>
          )}
          {tab === "items" ? (
            d.items.length === 0 ? <div className="rounded-xl border border-line bg-surface p-8 text-center text-sm text-muted">Aún no hay recomendaciones. Usa «Recomendar curso» o activa una regla.</div> : (
              <div className="overflow-x-auto rounded-xl border border-line bg-surface">
                <table className="w-full min-w-[720px] text-sm">
                  <thead className="bg-bg text-left text-xs text-muted">
                    <tr>{["", "Curso", "Para", "Origen", "Mensaje", "Estado", "Fecha", ""].map((h, i) => <th key={i} className="px-3 py-2 font-semibold">{h}</th>)}</tr>
                  </thead>
                  <tbody className="divide-y divide-line">
                    {d.items.map((i) => {
                      const [st, tone] = STATUS[i.status] ?? [i.status, "na" as ChipTone];
                      return (
                        <tr key={i.id}>
                          <td className="px-3 py-2">{!readOnly && i.status === "suggested" && <input type="checkbox" aria-label="Elegir para aprobar" checked={!!sel[i.id]} onChange={(e) => setSel({ ...sel, [i.id]: e.target.checked })} />}</td>
                          <td className="px-3 py-2"><span className="font-mono text-[11px] text-muted">{i.course_code}</span><b className="block">{i.course_title}</b></td>
                          <td className="px-3 py-2">{i.recipient ?? "—"}<span className="block text-xs text-muted">{i.target_scope === "position" ? `Por puesto: ${i.position}` : i.target_scope === "area" ? `Por área: ${i.area}` : i.target_scope === "buyer_company" ? "Empresa compradora" : ""}</span></td>
                          <td className="px-3 py-2 text-xs">{SOURCE[i.source] ?? i.source}{i.rule_name ? ` · ${i.rule_name}` : ""}{i.recommended_by ? ` · ${i.recommended_by}` : ""}</td>
                          <td className="max-w-56 px-3 py-2 text-xs">{i.message ?? "—"}{i.dismiss_reason ? <span className="block text-muted">Motivo: {i.dismiss_reason}</span> : null}</td>
                          <td className="px-3 py-2"><Chip tone={tone}>{st}</Chip>{i.channel && <span className="block pt-0.5 text-[11px] text-muted">{CHANNEL[i.channel] ?? i.channel}</span>}</td>
                          <td className="px-3 py-2 text-xs">{fmtDate(i.sent_at ?? i.created_at)}</td>
                          <td className="px-3 py-2 text-right">
                            {!readOnly && i.status === "suggested" && <Button size="sm" variant="primary" onClick={() => act(i.id, "approve")}>Aprobar</Button>}
                            {!readOnly && (i.status === "suggested" || i.status === "approved") && <Button size="sm" variant="ghost" onClick={() => setEditing(i)}>Editar mensaje</Button>}
                            {!readOnly && !["converted", "dismissed", "expired"].includes(i.status) && <Button size="sm" variant="ghost" onClick={() => act(i.id, "dismiss")}>Descartar</Button>}
                          </td>
                        </tr>
                      );
                    })}
                  </tbody>
                </table>
              </div>
            )
          ) : d.rules.length === 0 ? <div className="rounded-xl border border-line bg-surface p-8 text-center text-sm text-muted">Aún no hay reglas de recomendación.</div> : (
            <ul className="grid gap-3 md:grid-cols-2">
              {d.rules.map((r) => (
                <li key={r.id} className="space-y-2 rounded-xl border border-line bg-surface p-4">
                  <div className="flex items-start justify-between gap-2">
                    <span><span className="font-mono text-[11px] text-muted">{r.code} · {RULE_STATUS[r.status] ?? r.status}</span><b className="block">{r.name}</b></span>
                    <Switch checked={r.is_active} disabled={readOnly || r.status === "archived"} onChange={(v) => toggleRule(r, v)} label={r.is_active ? "Pausar regla" : "Activar regla"} />
                  </div>
                  <p className="text-sm">{RULE_TYPE[r.rule_type] ?? r.rule_type} · {AUDIENCE[r.audience] ?? r.audience}</p>
                  <p className="text-xs text-muted">
                    Canales: {r.channels.map((c) => CHANNEL[c] ?? c).join(", ")} · hasta {r.max_sends_per_person} envío(s) por persona cada {r.send_period_days} días · {r.sent_total} recomendación(es)
                    {r.last_run_at ? ` · última ejecución ${fmtDate(r.last_run_at)}${r.last_run_count != null ? ` (${r.last_run_count} nueva(s))` : ""}` : ""}
                    {r.parameters?.requires_approval ? " · requiere aprobación" : ""}
                  </p>
                  {!SUPPORTED.includes(r.rule_type) && <p className="text-xs text-amber-ink">Este tipo de regla aún no se evalúa automáticamente.</p>}
                  {!readOnly && r.status !== "archived" && (
                    <div className="flex flex-wrap gap-2 pt-1">
                      <Button size="sm" icon="pen" onClick={() => setNewRule(r)}>Editar</Button>
                      <Button size="sm" variant="ghost" icon="box" onClick={() => archiveRule(r)}>Archivar</Button>
                      <Button size="sm" icon="eye" onClick={() => runRule(r, true)}>Vista previa</Button>
                      <Button size="sm" variant="primary" icon="refresh" onClick={() => runRule(r, false)}>Ejecutar ahora</Button>
                    </div>
                  )}
                </li>
              ))}
            </ul>
          )}
        </>
      )}
      {editing && <EditMessage item={editing} onClose={() => setEditing(null)} onDone={() => { setEditing(null); load(); }} />}
      {recommend && <RecommendModal onClose={() => setRecommend(false)} onDone={(t) => { setRecommend(false); setMsg(t); load(); }} />}
      {newRule && <RuleModal rule={newRule === "new" ? null : newRule} onClose={() => setNewRule(null)} onDone={() => { setNewRule(null); setTab("rules"); load(); }} />}
      {run && (
        <Modal title={`${run.dry ? "Vista previa" : "Ejecución"} · ${run.rule.name}`} icon={run.dry ? "eye" : "refresh"} size="md" onClose={() => setRun(null)}
          footer={<div className="flex w-full justify-end"><Button onClick={() => setRun(null)}>Cerrar</Button></div>}>
          {!run.res.supported ? <p className="text-sm text-muted">Este tipo de regla aún no se evalúa automáticamente.</p> : (
            <div className="space-y-3 text-sm">
              <p>{run.dry ? "Se crearían" : "Se crearon"} <b>{run.res.created}</b> recomendación(es) de {run.res.reached} persona(s) alcanzada(s); {run.res.skipped} ya matriculada(s), aprobada(s) o con la recomendación vigente.</p>
              <p className="text-muted">{run.res.sent_external} por correo o WhatsApp · {run.res.portal_only} solo en el portal (sin consentimiento de publicidad o con el límite de envíos alcanzado).</p>
              {run.dry && run.res.preview.length > 0 && (
                <ul className="max-h-64 divide-y divide-line overflow-y-auto rounded-xl border border-line" tabIndex={0} aria-label="Vista previa de las recomendaciones">
                  {run.res.preview.map((x, i) => <li key={i} className="px-3 py-2"><b>{x.name}</b> · {x.course}<span className="block text-xs text-muted">{x.reason} · {CHANNEL[x.channel] ?? x.channel}</span></li>)}
                </ul>
              )}
            </div>
          )}
        </Modal>
      )}
    </div>
  );
}

type Plan = { reached: number; to_create: number; created?: number; approved: string[]; enrolled: string[]; duplicated: string[]; no_consent: string[] };
type Targets = { offers: { id: string; course_id: string; title: string; course_code: string }[]; buyers: { ruc: string; name: string | null }[] };
const SCOPES = [["person", "Una persona"], ["position", "Un puesto"], ["area", "Un área"], ["learner", "Participante externo"], ["buyer_company", "Empresa compradora"]] as const;

function RecommendModal({ onClose, onDone }: { onClose: () => void; onDone: (msg: string) => void }) {
  const [courses, setCourses] = useState<CourseCard[] | null>(null);
  const [targets, setTargets] = useState<Targets>({ offers: [], buyers: [] });
  const [f, setF] = useState({ what: "course", course_id: "", course_offer_id: "", target_scope: "person", worker_id: "", position_id: "", area_id: "", external_learner_id: "", buyer_company_ruc: "", message: "", channel: "in_app" });
  const [plan, setPlan] = useState<Plan | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  useEffect(() => {
    api<{ data: { courses: CourseCard[] } }>("/aul/admin/overview", { withCompany: true }).then((r) => setCourses(r.data.courses.filter((c) => c.status === "published"))).catch(() => setCourses([]));
    api<{ data: Targets }>("/aul/admin/recommendations/targets", { withCompany: true }).then((r) => setTargets(r.data)).catch(() => undefined);
  }, []);
  const set = (p: Partial<typeof f>) => setF((x) => ({ ...x, ...p }));
  const external = f.target_scope === "learner" || f.target_scope === "buyer_company";
  const body = () => ({
    course_id: f.what === "course" ? f.course_id || null : null, course_offer_id: f.what === "offer" ? f.course_offer_id || null : null, target_scope: f.target_scope,
    worker_id: f.worker_id || null, position_id: f.position_id || null, area_id: f.area_id || null, external_learner_id: f.external_learner_id || null,
    buyer_company_ruc: f.buyer_company_ruc || null, message: f.message || null, channel: f.channel,
  });
  const target = { person: f.worker_id, position: f.position_id, area: f.area_id, learner: f.external_learner_id, buyer_company: f.buyer_company_ruc }[f.target_scope] ?? "";
  const ready = (f.what === "course" ? !!f.course_id : !!f.course_offer_id) && !!target;
  // SCR-AUL-16: antes de enviar, a quiénes alcanzaría y quiénes no la recibirían o solo la verían en su portal.
  useEffect(() => {
    if (!ready) { setPlan(null); return; }
    const t = setTimeout(() => {
      api<{ data: Plan }>("/aul/admin/recommendations/preview", { method: "POST", withCompany: true, body: body() }).then((r) => { setPlan(r.data); setError(null); }).catch((e) => { setPlan(null); setError(errorText(e)); });
    }, 300);
    return () => clearTimeout(t);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [ready, f.what, f.course_id, f.course_offer_id, f.target_scope, target, f.channel]);
  const go = async () => {
    setBusy(true);
    setError(null);
    try {
      if (external) {
        const r = await api<{ data: Plan }>("/aul/admin/recommendations/external", { method: "POST", withCompany: true, body: body() });
        const x = r.data;
        onDone(`Recomendación enviada a ${x.created ?? 0} destinatario(s)${x.no_consent.length ? `; ${x.no_consent.length} sin consentimiento de publicidad: solo la verán en su portal` : ""}${x.enrolled.length + x.duplicated.length ? `; no se envió a ${x.enrolled.length + x.duplicated.length} (ya la compró, está matriculado o ya la tenía)` : ""}.`);
        return;
      }
      const r = await api<{ data: { created: number; enrolled: number; approved: number; duplicated: number; reached: number } }>("/aul/admin/recommendations", {
        method: "POST", withCompany: true,
        body: { course_id: f.what === "offer" ? targets.offers.find((o) => o.id === f.course_offer_id)?.course_id : f.course_id, target_scope: f.target_scope, worker_id: f.worker_id || null,
          position_id: f.position_id || null, area_id: f.area_id || null, message: f.message || null, channel: f.channel },
      });
      const x = r.data;
      const skipped = [x.enrolled && `${x.enrolled} ya matriculado(s)`, x.approved && `${x.approved} ya aprobado(s)`, x.duplicated && `${x.duplicated} ya la tenía(n)`].filter(Boolean).join(", ");
      onDone(`Recomendación enviada a ${x.created} persona(s)${skipped ? `; no se envió a ${skipped}` : ""}.`);
    } catch (e) {
      setError(errorText(e));
      setBusy(false);
    }
  };
  const names = (l: string[]) => l.join(", ");
  return (
    <Modal title="Recomendar curso" subtitle="Se crea una recomendación por destinatario, con su propio seguimiento." icon="star" size="md" onClose={onClose}
      footer={<div className="flex w-full justify-end gap-2"><Button onClick={onClose}>Cancelar</Button><Button variant="primary" loading={busy} disabled={!ready || plan?.to_create === 0} onClick={go}>Recomendar{plan ? ` (${plan.to_create})` : ""}</Button></div>}>
      <div className="space-y-3">
        <FormField label="Recomendar">
          <div role="radiogroup" className="flex flex-wrap gap-1.5">
            {([["course", "Un curso"], ["offer", "Una oferta de venta"]] as const).map(([v, l]) => (
              <button key={v} type="button" role="radio" aria-checked={f.what === v} onClick={() => set({ what: v })}
                className={`rounded-lg border px-3 py-1.5 text-sm font-semibold ${f.what === v ? "border-brand bg-brand text-white" : "border-line hover:border-brand"}`}>{l}</button>
            ))}
          </div>
        </FormField>
        {f.what === "course" ? (
          <FormField label="Curso *">
            <select className="input" value={f.course_id} onChange={(e) => set({ course_id: e.target.value })}>
              <option value="">{courses === null ? "Cargando…" : courses.length ? "Elige un curso publicado" : "No hay cursos publicados"}</option>
              {(courses ?? []).map((c) => <option key={c.id} value={c.id}>{c.code} · {c.title}</option>)}
            </select>
          </FormField>
        ) : (
          <FormField label="Oferta *" hint="Ofertas publicadas de la venta de cursos: el participante externo la ve con «Ver curso y comprar».">
            <select className="input" value={f.course_offer_id} onChange={(e) => set({ course_offer_id: e.target.value })}>
              <option value="">{targets.offers.length ? "Elige una oferta publicada" : "No hay ofertas publicadas"}</option>
              {targets.offers.map((o) => <option key={o.id} value={o.id}>{o.course_code} · {o.title}</option>)}
            </select>
          </FormField>
        )}
        <FormField label="Para">
          <div role="radiogroup" className="flex flex-wrap gap-1.5">
            {SCOPES.map(([v, l]) => (
              <button key={v} type="button" role="radio" aria-checked={f.target_scope === v} onClick={() => set({ target_scope: v })}
                className={`rounded-lg border px-3 py-1.5 text-sm font-semibold ${f.target_scope === v ? "border-brand bg-brand text-white" : "border-line hover:border-brand"}`}>{l}</button>
            ))}
          </div>
        </FormField>
        {f.target_scope === "person" && <FormField label="Trabajador *"><RefSelect module="AUL" table="course_recommendations" field="worker_id" label="Trabajador" value={f.worker_id} onChange={(v) => set({ worker_id: v })} /></FormField>}
        {f.target_scope === "position" && <FormField label="Puesto *"><RefSelect module="AUL" table="course_recommendations" field="target_position_id" label="Puesto" value={f.position_id} onChange={(v) => set({ position_id: v })} /></FormField>}
        {f.target_scope === "area" && <FormField label="Área *"><RefSelect module="AUL" table="course_recommendations" field="target_area_id" label="Área" value={f.area_id} onChange={(v) => set({ area_id: v })} /></FormField>}
        {f.target_scope === "learner" && <FormField label="Participante externo *"><RefSelect module="AUL" table="course_recommendations" field="external_learner_id" label="Participante externo" value={f.external_learner_id} onChange={(v) => set({ external_learner_id: v })} /></FormField>}
        {f.target_scope === "buyer_company" && (
          <FormField label="Empresa compradora *" hint="Se crea una recomendación para la empresa; la ve quien gestiona sus cupos en su portal.">
            <select className="input" value={f.buyer_company_ruc} onChange={(e) => set({ buyer_company_ruc: e.target.value })}>
              <option value="">{targets.buyers.length ? "Elige la empresa" : "Aún no hay empresas compradoras"}</option>
              {targets.buyers.map((b) => <option key={b.ruc} value={b.ruc}>{b.name ?? "Sin razón social"} · RUC {b.ruc}</option>)}
            </select>
          </FormField>
        )}
        <FormField label="Mensaje (opcional)" hint="Se muestra junto al motivo de la recomendación."><textarea className="input min-h-16" maxLength={500} value={f.message} onChange={(e) => set({ message: e.target.value })} /></FormField>
        <FormField label="Canal">
          <select className="input" value={f.channel} onChange={(e) => set({ channel: e.target.value })}>{Object.entries(CHANNEL).map(([k, l]) => <option key={k} value={k}>{l}</option>)}</select>
        </FormField>
        {plan && (
          <div className="space-y-1.5 rounded-xl border border-line bg-bg px-3 py-2 text-sm">
            <p><b>{plan.to_create}</b> de {plan.reached} destinatario(s) la recibirán.</p>
            {plan.approved.length > 0 && <p className="text-muted">Ya lo aprobaron (certificado vigente): {names(plan.approved)}.</p>}
            {plan.enrolled.length > 0 && <p className="text-muted">Ya matriculados o ya lo compraron: {names(plan.enrolled)}.</p>}
            {plan.duplicated.length > 0 && <p className="text-muted">Ya tienen esta recomendación: {names(plan.duplicated)}.</p>}
            {plan.no_consent.length > 0 && <p className="text-amber-ink">Sin consentimiento de publicidad (no se les envía por {CHANNEL[f.channel] ?? f.channel}; solo la verán en su portal): {names(plan.no_consent)}.</p>}
          </div>
        )}
        {error && <p className="text-sm text-bad">{error}</p>}
      </div>
    </Modal>
  );
}

/** SCR-AUL-17: editar el mensaje de una recomendación por aprobar antes de aprobarla. */
function EditMessage({ item, onClose, onDone }: { item: Item; onClose: () => void; onDone: () => void }) {
  const [text, setText] = useState(item.message ?? "");
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const save = async () => {
    setBusy(true);
    setError(null);
    try {
      await api(`/aul/admin/recommendations/${item.id}/message`, { method: "PUT", withCompany: true, body: { message: text } });
      onDone();
    } catch (e) {
      setError(errorText(e));
      setBusy(false);
    }
  };
  return (
    <Modal title="Editar mensaje" subtitle={`${item.course_title} · para ${item.recipient ?? "—"}`} icon="pen" size="sm" onClose={onClose}
      footer={<div className="flex w-full justify-end gap-2"><Button onClick={onClose}>Cancelar</Button><Button variant="primary" loading={busy} disabled={!text.trim()} onClick={save}>Guardar mensaje</Button></div>}>
      <FormField label="Mensaje *" hint="Lo verá la persona junto al motivo de la recomendación." error={error ?? undefined}>
        <textarea className="input min-h-24" maxLength={500} value={text} onChange={(e) => setText(e.target.value)} />
      </FormField>
    </Modal>
  );
}

function RuleModal({ rule, onClose, onDone }: { rule: Rule | null; onClose: () => void; onDone: () => void }) {
  const [courses, setCourses] = useState<CourseCard[] | null>(null);
  const [f, setF] = useState({
    code: rule?.code ?? "", name: rule?.name ?? "", rule_type: rule?.rule_type ?? "certificate_expiring", audience: rule?.audience ?? "workers", channels: rule?.channels ?? ["in_app"],
    max_sends_per_person: String(rule?.max_sends_per_person ?? 1), send_period_days: String(rule?.send_period_days ?? 30), lead_days: String(rule?.parameters?.lead_days ?? 30), lookback_days: String(rule?.parameters?.lookback_days ?? 30),
    requires_approval: !!rule?.parameters?.requires_approval, requires_consent: rule?.requires_consent ?? true, course_ids: rule?.course_ids ?? [], after_course_ids: rule?.parameters?.after_course_ids ?? [],
    match_by: rule?.parameters?.match_by ?? ["previous_course", "position"],
  });
  const [errors, setErrors] = useState<Record<string, string[]>>({});
  const [busy, setBusy] = useState(false);
  useEffect(() => {
    api<{ data: { courses: CourseCard[] } }>("/aul/admin/overview", { withCompany: true }).then((r) => setCourses(r.data.courses)).catch(() => setCourses([]));
  }, []);
  const set = (p: Partial<typeof f>) => setF((x) => ({ ...x, ...p }));
  const chained = f.rule_type === "complementary" || f.rule_type === "learning_path_next";
  const byArea = f.rule_type === "inspection_finding" || f.rule_type === "incident_related";
  const save = async () => {
    setBusy(true);
    setErrors({});
    try {
      await api(rule ? `/aul/admin/rules/${rule.id}` : "/aul/admin/rules", {
        method: rule ? "PUT" : "POST", withCompany: true,
        body: {
          code: f.code, name: f.name, rule_type: f.rule_type, audience: f.audience, channels: f.channels, max_sends_per_person: Number(f.max_sends_per_person) || 1,
          send_period_days: Number(f.send_period_days) || 30, requires_consent: f.requires_consent, is_active: rule?.is_active ?? false, course_ids: f.course_ids,
          parameters: { requires_approval: f.requires_approval, ...(f.rule_type === "certificate_expiring" ? { lead_days: Number(f.lead_days) || 30 } : {}), ...(byArea ? { lookback_days: Number(f.lookback_days) || 30 } : {}), ...(chained ? { after_course_ids: f.after_course_ids } : {}), ...(f.rule_type === "similar_buyers" ? { match_by: f.match_by } : {}) },
        },
      });
      onDone();
    } catch (e) {
      setErrors((e as { errors?: Record<string, string[]> }).errors ?? { name: [errorText(e)] });
      setBusy(false);
    }
  };
  return (
    <Modal title={rule ? "Editar regla de recomendación" : "Nueva regla de recomendación"} subtitle={rule ? undefined : "Se crea en pausa; actívala cuando la revises."} icon={rule ? "pen" : "plus"} size="md" onClose={onClose}
      footer={<div className="flex w-full justify-end gap-2"><Button onClick={onClose}>Cancelar</Button><Button variant="primary" loading={busy} onClick={save}>{rule ? "Guardar regla" : "Crear regla"}</Button></div>}>
      <div className="space-y-3">
        <div className="grid gap-3 sm:grid-cols-2">
          <FormField label="Código *" error={errors.code?.[0]}><input className="input" value={f.code} onChange={(e) => set({ code: e.target.value.toUpperCase() })} placeholder="REC-01" /></FormField>
          <FormField label="Nombre *" error={errors.name?.[0]}><input className="input" value={f.name} onChange={(e) => set({ name: e.target.value })} /></FormField>
          <FormField label="Tipo de regla" error={errors.rule_type?.[0]}>
            <select className="input" value={f.rule_type} onChange={(e) => set({ rule_type: e.target.value })}>{Object.entries(RULE_TYPE).filter(([k]) => k !== "manual").map(([k, l]) => <option key={k} value={k}>{l}{SUPPORTED.includes(k) ? "" : " (próximamente)"}</option>)}</select>
          </FormField>
          <FormField label="Audiencia" error={errors.audience?.[0]}>
            <select className="input" value={f.audience} onChange={(e) => set({ audience: e.target.value })}>{Object.entries(AUDIENCE).map(([k, l]) => <option key={k} value={k}>{l}</option>)}</select>
          </FormField>
          {byArea && <FormField label="Hallazgos o eventos de los últimos (días)"><input className="input" inputMode="numeric" value={f.lookback_days} onChange={(e) => set({ lookback_days: e.target.value })} /></FormField>}
          {f.rule_type === "certificate_expiring" && <FormField label="Anticipación (días)"><input className="input" inputMode="numeric" value={f.lead_days} onChange={(e) => set({ lead_days: e.target.value })} /></FormField>}
          <FormField label="Envíos por persona"><input className="input" inputMode="numeric" value={f.max_sends_per_person} onChange={(e) => set({ max_sends_per_person: e.target.value })} /></FormField>
          <FormField label="Cada (días)"><input className="input" inputMode="numeric" value={f.send_period_days} onChange={(e) => set({ send_period_days: e.target.value })} /></FormField>
        </div>
        {f.rule_type === "similar_buyers" && (
          <FormField label="Mismo perfil por" hint="Participantes externos con el mismo perfil que quienes ya tomaron o compraron el curso." error={errors["parameters.match_by"]?.[0]}>
            <div className="flex flex-wrap gap-3 text-sm">
              {([["previous_course", "Curso previo en común"], ["position", "Cargo declarado"]] as const).map(([k, l]) => (
                <label key={k} className="flex items-center gap-1.5">
                  <input type="checkbox" checked={f.match_by.includes(k)} onChange={(e) => set({ match_by: e.target.checked ? [...f.match_by, k] : f.match_by.filter((x) => x !== k) })} /> {l}
                </label>
              ))}
            </div>
          </FormField>
        )}
        {chained && <FormField label="Para quienes aprobaron *" hint="Curso o cursos ya aprobados."><CoursePick courses={courses} value={f.after_course_ids} onChange={(v) => set({ after_course_ids: v })} /></FormField>}
        <FormField label={chained || byArea || f.rule_type === "similar_buyers" ? "Cursos que se recomiendan *" : "Cursos de la regla (opcional)"} hint={chained ? undefined : f.rule_type === "matrix_gap" ? "Vacío: todos los cursos que exige cada puesto." : "Vacío: todos los cursos con certificado."} error={errors.course_ids?.[0]}>
          <CoursePick courses={courses} value={f.course_ids} onChange={(v) => set({ course_ids: v })} />
        </FormField>
        <FormField label="Canales" error={errors.channels?.[0]}>
          <div className="flex flex-wrap gap-3 text-sm">
            {Object.entries(CHANNEL).map(([k, l]) => (
              <label key={k} className="flex items-center gap-1.5">
                <input type="checkbox" checked={f.channels.includes(k)} onChange={(e) => set({ channels: e.target.checked ? [...f.channels, k] : f.channels.filter((x) => x !== k) })} /> {l}
              </label>
            ))}
          </div>
        </FormField>
        <label className="flex items-center gap-2 text-sm"><input type="checkbox" checked={f.requires_approval} onChange={(e) => set({ requires_approval: e.target.checked })} /> Requiere aprobación antes de publicarse</label>
        <label className="flex items-center gap-2 text-sm"><input type="checkbox" checked={f.requires_consent} onChange={(e) => set({ requires_consent: e.target.checked })} /> Correo o WhatsApp a externos solo con consentimiento de publicidad</label>
        <p className="text-xs text-muted">Los filtros admitidos son puesto, área, sede, temas, certificados, matrículas y hallazgos; nunca datos médicos.</p>
      </div>
    </Modal>
  );
}

function CoursePick({ courses, value, onChange }: { courses: CourseCard[] | null; value: string[]; onChange: (v: string[]) => void }) {
  return (
    <div className="max-h-36 space-y-1 overflow-y-auto rounded-lg border border-line p-2 text-sm">
      {courses === null ? <span className="text-xs text-muted">Cargando…</span> : courses.length === 0 ? <span className="text-xs text-muted">No hay cursos.</span> : courses.map((c) => (
        <label key={c.id} className="flex items-center gap-2">
          <input type="checkbox" checked={value.includes(c.id)} onChange={(e) => onChange(e.target.checked ? [...value, c.id] : value.filter((x) => x !== c.id))} /> {c.code} · {c.title}
        </label>
      ))}
    </div>
  );
}

/** M-AUL §11: embudo de conversión por fuente, regla, curso, canal, área y empresa compradora, con su Excel. */
function FunnelBreakdown({ data }: { data: Record<Dim, FunnelRow[]> | undefined }) {
  const [dim, setDim] = useState<Dim>("source");
  const rows = data?.[dim] ?? [];
  return (
    <section className="space-y-2 rounded-xl border border-line bg-surface p-4 text-sm">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <p className="font-semibold">Conversión por</p>
        <div className="flex flex-wrap items-center gap-2">
          <select className="input !w-52" aria-label="Agrupar el embudo por" value={dim} onChange={(e) => setDim(e.target.value as Dim)}>
            {DIMS.map(([v, l]) => <option key={v} value={v}>{l}</option>)}
          </select>
          <ReportButton path="/aul/admin/reports/conversion.xlsx" file="aula-conversion-recomendaciones.xlsx" label="Embudo en Excel" />
        </div>
      </div>
      {rows.length === 0 ? <p className="text-muted">Aún no hay recomendaciones.</p> : (
        <div className="overflow-x-auto">
          <table className="w-full min-w-[640px] text-left">
            <thead className="text-xs text-muted">
              <tr>{["Grupo", "Enviadas", "Vistas", "Con clic", "Matrícula", "Compra", "Descartadas", "Tasa"].map((h) => <th key={h} className="py-1 pr-3 font-semibold">{h}</th>)}</tr>
            </thead>
            <tbody className="divide-y divide-line">
              {rows.map((r) => (
                <tr key={r.key ?? "none"}>
                  <td className="py-1 pr-3">{r.label}{r.suggested ? <span className="block text-xs text-muted">{r.suggested} por aprobar</span> : null}</td>
                  <td className="pr-3">{r.sent}</td><td className="pr-3">{r.viewed}</td><td className="pr-3">{r.clicked}</td>
                  <td className="pr-3">{r.enrolled}</td><td className="pr-3">{r.purchased}</td><td className="pr-3">{r.dismissed}</td>
                  <td className="pr-3 font-semibold">{r.conversion_pct == null ? "—" : `${r.conversion_pct}%`}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
    </section>
  );
}
