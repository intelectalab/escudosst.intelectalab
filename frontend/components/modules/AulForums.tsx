"use client";

// Gestión de los foros del aula: la pestaña «Foros» del curso (SCR-AUL-27) y la página /m/aul/foros con lo que falta responder,
// la moderación (SCR-AUL-29), todos los foros y la actividad (M-AUL §11). Endpoints: /aul/admin/forums…, /aul/admin/reports/forums.

import Link from "next/link";
import { useRouter, useSearchParams } from "next/navigation";
import { useCallback, useEffect, useState } from "react";
import { api } from "@/lib/api";
import { downloadFile } from "@/lib/records";
import { limaDay } from "@/lib/limaDay";
import { FORUM_STATUS, FORUM_TYPE, MODERATION, POST_STATUS, dueText, fmtWhen, limaInput } from "@/lib/forums";
import { Button } from "@/components/ui/Button";
import { Chip, EmptyState } from "@/components/ui/Display";
import { FormField, SwitchRow } from "@/components/ui/Form";
import { Icon } from "@/components/ui/Icon";
import { Modal } from "@/components/ui/Modal";
import { Notice, PostDialog } from "@/components/addons/Forum";
import { AulCrumbs } from "./AulAdmin";
import { ReportButton } from "./CtrExtras";
import { fmtNum } from "./Summary";
import { errorText } from "./Wizard";

export type Forum = {
  id: string; code: string; course_id: string; course_title: string; course_code: string; lesson_id: string | null; lesson_title: string | null; title: string; description: string | null; forum_type: string;
  who_can_post: string; moderation: string; allow_attachments: boolean; allow_replies: boolean; subscribed_by_default: boolean; counts_for_completion: boolean;
  min_posts_for_completion: number | null; min_replies_for_completion: number | null; answer_sla_hours: number | null; sla_hours: number; opens_at: string | null; closes_at: string | null; status: string;
  threads_count: number; posts_count: number; last_post_at: string | null; pending: number;
};
type Meta = { defaults: { moderation: string; answer_sla_hours: number }; can: { create: boolean; close: boolean; delete: boolean; moderate: boolean; export: boolean } };
type Msg = { ok: boolean; text: string } | null;
const TH = "px-3 py-2 font-semibold";

function useForums(courseId?: string) {
  const [d, setD] = useState<{ data: Forum[]; meta: Meta } | null>(null);
  const [error, setError] = useState<string | null>(null);
  const load = useCallback(() => {
    api<{ data: Forum[]; meta: Meta }>(`/aul/admin/forums${courseId ? `?course_id=${courseId}` : ""}`, { withCompany: true }).then(setD).catch((e) => setError(errorText(e)));
  }, [courseId]);
  useEffect(load, [load]);
  return { d, error, load };
}

/** Pestaña «Foros» del curso: crear, configurar, abrir, cerrar y archivar. */
export function CourseForums({ courseId, canEdit, onChanged }: { courseId: string; canEdit: boolean; onChanged: () => void }) {
  const { d, error, load } = useForums(courseId);
  const [form, setForm] = useState<Forum | "new" | null>(null);
  const [msg, setMsg] = useState<Msg>(null);
  const done = (text: string) => { setForm(null); setMsg({ ok: true, text }); load(); onChanged(); };
  const run = (f: Forum, status: string | null, text: string) =>
    api(`/aul/admin/forums/${f.id}${status ? "/status" : ""}`, { method: status ? "POST" : "DELETE", withCompany: true, body: status ? { status } : undefined }).then(() => done(text)).catch((e) => setMsg({ ok: false, text: errorText(e) }));
  if (error) return <Notice msg={{ ok: false, text: error }} />;
  if (!d) return <div className="h-32 animate-pulse rounded-xl bg-surface" />;
  const can = d.meta.can;
  return (
    <div className="space-y-3">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <p className="flex-1 basis-80 rounded-xl border border-line bg-surface px-4 py-3 text-sm text-muted">Aquí los participantes preguntan y conversan sobre el curso. Solo entran los matriculados, el capacitador asignado y la administración del aula.</p>
        {canEdit && can.create && <Button variant="primary" icon="plus" onClick={() => setForm("new")}>Nuevo foro</Button>}
      </div>
      <Notice msg={msg} />
      {d.data.length === 0 ? <div className="rounded-xl border border-line bg-surface"><EmptyState icon="chat" text="Este curso aún no tiene foros." /></div> : d.data.map((f) => {
        const [st, tone] = FORUM_STATUS[f.status];
        return (
          <section key={f.id} className="space-y-2 rounded-xl border border-line bg-surface p-4">
            <div className="flex flex-wrap items-center gap-2">
              <Link href={`/m/aul/foros/${f.id}`} className="font-display font-semibold hover:text-brand">{f.title}</Link>
              <Chip tone={tone}>{st}</Chip><Chip tone="na">{FORUM_TYPE[f.forum_type]}</Chip>
              {f.lesson_title && <Chip tone="brand">Lección: {f.lesson_title}</Chip>}
              {f.pending > 0 && <Link href="/m/aul/foros?ver=moderacion"><Chip tone="amber">{f.pending} por aprobar</Chip></Link>}
            </div>
            <p className="text-sm text-muted">{f.threads_count} tema(s) · {f.posts_count} mensaje(s) · {f.last_post_at ? `último movimiento ${fmtWhen(f.last_post_at)}` : "sin movimiento"}</p>
            <p className="text-xs text-muted">{MODERATION[f.moderation]}.{f.forum_type === "questions" ? ` Plazo para responder: ${f.sla_hours} h.` : ""}
              {f.counts_for_completion ? ` Para completar se piden ${f.min_posts_for_completion} mensaje(s)${f.min_replies_for_completion ? `, ${f.min_replies_for_completion} de ellos en temas de otros` : ""}.` : ""}</p>
            <div className="flex flex-wrap gap-2">
              <Link href={`/m/aul/foros/${f.id}`} className="inline-flex h-8 items-center gap-1.5 rounded-lg bg-brand-soft px-3 text-sm font-semibold text-brand-strong hover:bg-brand hover:text-white"><Icon name="chat" size={15} /> Entrar</Link>
              {canEdit && f.status !== "archived" && <Button size="sm" icon="pen" onClick={() => setForm(f)}>Configurar</Button>}
              {canEdit && can.close && (f.status === "draft" || f.status === "closed") && <Button size="sm" icon="check" onClick={() => void run(f, "open", "Foro abierto.")}>Abrir</Button>}
              {canEdit && can.close && f.status === "open" && <Button size="sm" icon="lock" onClick={() => void run(f, "closed", "Foro cerrado: se lee, pero no recibe mensajes.")}>Cerrar</Button>}
              {canEdit && can.close && f.status === "closed" && <Button size="sm" icon="box" onClick={() => void run(f, "archived", "Foro archivado.")}>Archivar</Button>}
              {canEdit && can.delete && f.threads_count === 0 && !f.lesson_title && <Button size="sm" variant="danger-ghost" icon="trash" onClick={() => void run(f, null, "Foro eliminado.")}>Eliminar</Button>}
            </div>
          </section>
        );
      })}
      {form && <ForumForm courseId={courseId} forum={form === "new" ? null : form} defaults={d.meta.defaults} onClose={() => setForm(null)} onSaved={() => done(form === "new" ? "Foro creado." : "Cambios guardados.")} />}
    </div>
  );
}

function ForumForm({ courseId, forum, defaults, onClose, onSaved }: { courseId: string; forum: Forum | null; defaults: Meta["defaults"]; onClose: () => void; onSaved: () => void }) {
  const [f, setF] = useState({
    title: forum?.title ?? "", description: forum?.description ?? "", forum_type: forum?.forum_type ?? "questions", who_can_post: forum?.who_can_post ?? "all", moderation: forum?.moderation ?? defaults.moderation,
    allow_attachments: forum?.allow_attachments ?? true, allow_replies: forum?.allow_replies ?? true, subscribed_by_default: forum?.subscribed_by_default ?? true, counts_for_completion: forum?.counts_for_completion ?? false,
    min_posts: String(forum?.min_posts_for_completion ?? ""), min_replies: String(forum?.min_replies_for_completion ?? ""), sla: String(forum?.answer_sla_hours ?? ""), opens_at: limaInput(forum?.opens_at), closes_at: limaInput(forum?.closes_at), draft: false,
  });
  const [errors, setErrors] = useState<Record<string, string[]>>({});
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const set = (p: Partial<typeof f>) => setF((x) => ({ ...x, ...p }));
  const err = (k: string) => errors[k]?.[0];
  const num = (v: string) => (v.trim() ? Number(v) : null);
  const save = async () => {
    setBusy(true);
    setErrors({});
    setError(null);
    try {
      await api(forum ? `/aul/admin/forums/${forum.id}` : `/aul/admin/courses/${courseId}/forums`, {
        method: forum ? "PUT" : "POST", withCompany: true,
        body: {
          title: f.title, description: f.description.trim() || null, forum_type: f.forum_type, who_can_post: f.who_can_post, moderation: f.moderation, allow_attachments: f.allow_attachments, allow_replies: f.allow_replies,
          subscribed_by_default: f.subscribed_by_default, counts_for_completion: f.counts_for_completion, min_posts_for_completion: f.counts_for_completion ? num(f.min_posts) : null,
          min_replies_for_completion: f.counts_for_completion ? num(f.min_replies) : null, answer_sla_hours: num(f.sla), opens_at: f.opens_at || null, closes_at: f.closes_at || null, ...(forum ? {} : { status: f.draft ? "draft" : "open" }),
        },
      });
      onSaved();
    } catch (e) {
      setErrors((e as { errors?: Record<string, string[]> }).errors ?? {});
      setError(errorText(e));
      setBusy(false);
    }
  };
  return (
    <Modal title={forum ? "Configurar el foro" : "Nuevo foro"} icon="chat" size="lg" onClose={onClose}
      footer={<div className="flex w-full justify-end gap-2"><Button onClick={onClose}>Cancelar</Button><Button variant="primary" loading={busy} onClick={() => void save()}>{forum ? "Guardar" : "Crear foro"}</Button></div>}>
      <div className="space-y-4">
        <Notice msg={error ? { ok: false, text: error } : null} />
        <FormField label="Nombre *" error={err("title")}><input className="input" maxLength={200} value={f.title} onChange={(e) => set({ title: e.target.value })} /></FormField>
        <FormField label="Para qué es (opcional)"><textarea className="input min-h-16" maxLength={2000} value={f.description} onChange={(e) => set({ description: e.target.value })} /></FormField>
        <div className="grid gap-3 sm:grid-cols-2">
          <FormField label="Tipo" hint="En «Consultas» se mide el plazo de respuesta."><select className="input" value={f.forum_type} onChange={(e) => set({ forum_type: e.target.value })}>{Object.entries(FORUM_TYPE).map(([k, l]) => <option key={k} value={k}>{l}</option>)}</select></FormField>
          <FormField label="Quién abre temas"><select className="input" value={f.who_can_post} onChange={(e) => set({ who_can_post: e.target.value })}><option value="all">Todos los participantes</option><option value="trainers_only">Solo el capacitador</option></select></FormField>
          <FormField label="Moderación"><select className="input" value={f.moderation} onChange={(e) => set({ moderation: e.target.value })}>{Object.entries(MODERATION).map(([k, l]) => <option key={k} value={k}>{l}</option>)}</select></FormField>
          {f.forum_type === "questions" && <FormField label="Horas para responder" hint={`Vacío: ${defaults.answer_sla_hours} horas.`} error={err("answer_sla_hours")}><input className="input" inputMode="numeric" value={f.sla} onChange={(e) => set({ sla: e.target.value })} /></FormField>}
          <FormField label="Se abre el (opcional)" error={err("opens_at")}><input className="input" type="datetime-local" value={f.opens_at} onChange={(e) => set({ opens_at: e.target.value })} /></FormField>
          <FormField label="Se cierra el (opcional)" error={err("closes_at")}><input className="input" type="datetime-local" value={f.closes_at} onChange={(e) => set({ closes_at: e.target.value })} /></FormField>
        </div>
        <div className="grid gap-3 sm:grid-cols-2">
          <SwitchRow label="Permitir respuestas" hint="Los participantes responden en los temas." checked={f.allow_replies} onChange={(v) => set({ allow_replies: v })} />
          <SwitchRow label="Permitir adjuntos" hint="Fotos y documentos en los mensajes." checked={f.allow_attachments} onChange={(v) => set({ allow_attachments: v })} />
          <SwitchRow label="Avisar a todos" hint="Los participantes reciben avisos salvo que los apaguen." checked={f.subscribed_by_default} onChange={(v) => set({ subscribed_by_default: v })} />
          <SwitchRow label="Pedir participación" hint="Exige una cantidad mínima de mensajes publicados." checked={f.counts_for_completion} onChange={(v) => set({ counts_for_completion: v })} />
          {!forum && <SwitchRow label="Guardar como borrador" hint="Los participantes no lo ven hasta que lo abras." checked={f.draft} onChange={(v) => set({ draft: v })} />}
        </div>
        {f.counts_for_completion && (
          <div className="grid gap-3 sm:grid-cols-2">
            <FormField label="Mensajes que se piden *" error={err("min_posts_for_completion")}><input className="input" inputMode="numeric" value={f.min_posts} onChange={(e) => set({ min_posts: e.target.value })} /></FormField>
            <FormField label="De ellos, respuestas en temas de otros" hint="Vacío: no se piden." error={err("min_replies_for_completion")}><input className="input" inputMode="numeric" value={f.min_replies} onChange={(e) => set({ min_replies: e.target.value })} /></FormField>
            {!forum?.lesson_title && <p className="text-xs text-muted sm:col-span-2">Para que esta participación complete una parte del curso, agrega el foro como lección en la pestaña Contenido.</p>}
          </div>
        )}
      </div>
    </Modal>
  );
}

// ─────────────── /m/aul/foros ───────────────

const VIEWS = [["pendientes", "Sin responder"], ["moderacion", "Moderación"], ["todos", "Todos los foros"], ["actividad", "Actividad"]] as const;

export function AulForumsHome({ readOnly }: { readOnly: boolean }) {
  const router = useRouter();
  const ver = useSearchParams().get("ver") ?? "pendientes";
  return (
    <div className="space-y-4">
      <AulCrumbs items={[{ label: "Foros" }]} />
      <div>
        <h1 className="font-display text-2xl font-bold">Foros de los cursos</h1>
        <p className="text-sm text-muted">Las consultas que esperan respuesta, los mensajes por revisar y la actividad de los foros de tus cursos.</p>
      </div>
      <div role="tablist" aria-label="Vistas de los foros" className="flex gap-1 overflow-x-auto border-b border-line">
        {VIEWS.map(([k, l]) => (
          <button key={k} type="button" role="tab" aria-selected={ver === k} onClick={() => router.replace(`/m/aul/foros?ver=${k}`)}
            className={`shrink-0 border-b-2 px-3 py-2 text-sm font-semibold ${ver === k ? "border-brand text-brand-strong" : "border-transparent text-muted hover:text-fg"}`}>{l}</button>
        ))}
      </div>
      {ver === "moderacion" ? <Moderation readOnly={readOnly} /> : ver === "todos" ? <AllForums /> : ver === "actividad" ? <Activity /> : <Unanswered />}
    </div>
  );
}

type Waiting = { id: string; title: string; created_at: string; forum_id: string; forum_title: string; course_title: string; author: string; due_at: string; overdue: boolean };

/** Consultas sin responder, primero las que vencen antes. `compact`: bloque en «Mis cursos» del capacitador, solo si hay alguna. */
export function Unanswered({ compact }: { compact?: boolean }) {
  const [rows, setRows] = useState<Waiting[] | null>(null);
  const [error, setError] = useState<string | null>(null);
  useEffect(() => { api<{ data: Waiting[] }>("/aul/admin/forums/unanswered", { withCompany: true }).then((r) => setRows(r.data)).catch((e) => setError(errorText(e))); }, []);
  if (compact && !rows?.length) return null;
  if (error) return <Notice msg={{ ok: false, text: error }} />;
  if (!rows) return <div className="h-32 animate-pulse rounded-xl bg-surface" />;
  const shown = compact ? rows.slice(0, 5) : rows;
  return (
    <section className="rounded-xl border border-line bg-surface">
      {compact && <div className="flex items-center justify-between gap-2 border-b border-line px-4 py-3"><h2 className="font-display font-semibold">Consultas de los foros sin responder ({rows.length})</h2><Link href="/m/aul/foros" className="text-sm font-semibold text-brand hover:underline">Ver todas</Link></div>}
      {shown.length === 0 ? <EmptyState icon="check" text="No hay consultas esperando respuesta." /> : (
        <ul className="divide-y divide-line">
          {shown.map((r) => {
            const due = dueText(r.due_at);
            return (
              <li key={r.id}>
                <Link href={`/m/aul/foros/${r.forum_id}?tema=${r.id}`} className="flex flex-wrap items-center gap-x-4 gap-y-1 px-4 py-3 hover:bg-bg">
                  <span className="min-w-0 flex-1 basis-64"><b className="block leading-snug">{r.title}</b><span className="block text-xs text-muted">{r.author} · {fmtWhen(r.created_at)} · {r.course_title} · {r.forum_title}</span></span>
                  <Chip tone={due.overdue ? "bad" : due.soon ? "amber" : "na"}>{due.text}</Chip>
                </Link>
              </li>
            );
          })}
        </ul>
      )}
    </section>
  );
}

type Flagged = {
  id: string; body: string; original_body: string | null; edit_count: number; created_at: string; status: string; reason: string | null; moderated_at: string | null; moderator: string | null; attachment_file_id: string | null;
  file_name: string | null; author: string; thread_id: string; thread_title: string; forum_id: string; forum_title: string; course_title: string; reports: { reason: string; detail: string | null; at: string }[];
};
type Tray = { pending: Flagged[]; reported: Flagged[]; hidden: Flagged[] };

function Moderation({ readOnly }: { readOnly: boolean }) {
  const [d, setD] = useState<{ data: Tray; meta: { can_moderate: boolean } } | null>(null);
  const [msg, setMsg] = useState<Msg>(null);
  const [dialog, setDialog] = useState<{ kind: "hide" | "reject" | "redact" | "history"; post: Flagged } | null>(null);
  const load = useCallback(() => {
    api<{ data: Tray; meta: { can_moderate: boolean } }>("/aul/admin/forums/moderation", { withCompany: true }).then(setD).catch((e) => setMsg({ ok: false, text: errorText(e) }));
  }, []);
  useEffect(load, [load]);
  if (!d) return msg ? <Notice msg={msg} /> : <div className="h-32 animate-pulse rounded-xl bg-surface" />;
  const can = d.meta.can_moderate && !readOnly;
  const approve = (p: Flagged) => api(`/aul/forums/posts/${p.id}/moderate`, { method: "POST", withCompany: true, body: { decision: "approve" } })
    .then(() => { setMsg({ ok: true, text: "Mensaje aprobado: ya lo ven los participantes." }); load(); }).catch((e) => setMsg({ ok: false, text: errorText(e) }));
  const group = (title: string, empty: string, rows: Flagged[]) => (
    <section className="rounded-xl border border-line bg-surface">
      <h2 className="border-b border-line px-4 py-3 font-display font-semibold">{title} ({rows.length})</h2>
      {rows.length === 0 ? <p className="px-4 py-4 text-sm text-muted">{empty}</p> : (
        <ul className="divide-y divide-line">
          {rows.map((p) => (
            <li key={p.id} className="space-y-2 px-4 py-3 text-sm">
              <p className="text-xs text-muted"><b className="text-fg">{p.author}</b> · {fmtWhen(p.created_at)} · {p.course_title} · <Link className="font-semibold text-brand hover:underline" href={`/m/aul/foros/${p.forum_id}?tema=${p.thread_id}`}>{p.thread_title}</Link></p>
              <p className="whitespace-pre-wrap break-words">{p.body}</p>
              {p.file_name && <button type="button" className="inline-flex items-center gap-1.5 font-semibold text-brand hover:underline" onClick={() => downloadFile(`/files/${p.attachment_file_id}`, p.file_name!).catch((e) => setMsg({ ok: false, text: errorText(e) }))}><Icon name="download" size={15} /> {p.file_name}</button>}
              {p.reports.length > 0 && <ul className="rounded-lg bg-amber-soft px-3 py-2 text-amber-ink">{p.reports.map((r, i) => <li key={i}>{r.reason}{r.detail ? `: ${r.detail}` : ""} · {fmtWhen(r.at)}</li>)}</ul>}
              {(p.status === "hidden" || p.status === "rejected") && <p className="text-muted"><Chip tone="bad">{POST_STATUS[p.status][0]}</Chip> {p.reason} · {p.moderator} · {fmtWhen(p.moderated_at)}</p>}
              <div className="flex flex-wrap gap-2">
                {can && p.status === "pending" && <Button size="sm" variant="primary" icon="check" onClick={() => void approve(p)}>Aprobar</Button>}
                {can && p.status === "pending" && <Button size="sm" variant="danger-ghost" icon="close" onClick={() => setDialog({ kind: "reject", post: p })}>Rechazar</Button>}
                {can && p.status === "published" && <Button size="sm" variant="danger-ghost" icon="eye" onClick={() => setDialog({ kind: "hide", post: p })}>Ocultar</Button>}
                {can && <Button size="sm" variant="ghost" icon="shield" onClick={() => setDialog({ kind: "redact", post: p })}>Retirar un dato personal</Button>}
                {p.original_body != null && <Button size="sm" variant="ghost" icon="history" onClick={() => setDialog({ kind: "history", post: p })}>Ver original</Button>}
              </div>
            </li>
          ))}
        </ul>
      )}
    </section>
  );
  return (
    <div className="space-y-4">
      <Notice msg={msg} />
      {group("Reportados", "Nadie reportó mensajes.", d.data.reported)}
      {group("Por aprobar", "No hay mensajes esperando aprobación.", d.data.pending)}
      {group("Ocultos y rechazados", "No hay mensajes retirados.", d.data.hidden)}
      {dialog && <PostDialog kind={dialog.kind} post={{ ...dialog.post, file: dialog.post.file_name ? { id: dialog.post.attachment_file_id!, name: dialog.post.file_name, mime: "" } : null }} onClose={() => setDialog(null)} onDone={(text) => { setDialog(null); setMsg({ ok: true, text }); load(); }} />}
    </div>
  );
}

function AllForums() {
  const { d, error } = useForums();
  if (error) return <Notice msg={{ ok: false, text: error }} />;
  if (!d) return <div className="h-32 animate-pulse rounded-xl bg-surface" />;
  if (!d.data.length) return <div className="rounded-xl border border-line bg-surface"><EmptyState icon="chat" text="Aún no hay foros. Se crean en la pestaña «Foros» de cada curso." /></div>;
  return (
    <div className="overflow-x-auto rounded-xl border border-line bg-surface">
      <table className="w-full min-w-[720px] text-sm">
        <thead className="bg-bg text-left text-xs text-muted"><tr>{["Foro", "Curso", "Tipo", "Temas", "Mensajes", "Último movimiento", "Estado"].map((h) => <th key={h} className={TH}>{h}</th>)}</tr></thead>
        <tbody className="divide-y divide-line">
          {d.data.map((f) => (
            <tr key={f.id}>
              <td className="px-3 py-2"><Link href={`/m/aul/foros/${f.id}`} className="font-semibold hover:text-brand">{f.title}</Link></td>
              <td className="px-3 py-2"><Link href={`/m/aul/${f.course_id}`} className="hover:text-brand">{f.course_title}</Link></td>
              <td className="px-3 py-2">{FORUM_TYPE[f.forum_type]}</td><td className="px-3 py-2 tabular-nums">{f.threads_count}</td><td className="px-3 py-2 tabular-nums">{f.posts_count}</td>
              <td className="px-3 py-2">{fmtWhen(f.last_post_at)}</td><td className="px-3 py-2"><Chip tone={FORUM_STATUS[f.status][1]}>{FORUM_STATUS[f.status][0]}</Chip></td>
            </tr>
          ))}
        </tbody>
      </table>
    </div>
  );
}

type ActivityData = {
  courses: { course_id: string; course: string; threads: number; posts: number; first_answer_hours: number | null; questions: number; in_sla: number; in_sla_pct: number | null; moderated: number; reported: number; enrolled: number; participants: number; participation_pct: number | null }[];
  by: Record<"area" | "position", { group: string; enrolled: number; participants: number; pct: number | null }[]>;
};
const pct = (v: number | null) => (v === null ? "—" : `${fmtNum(v, v % 1 ? 1 : 0)} %`);

function Activity() {
  const [d, setD] = useState<ActivityData | null>(null);
  const [error, setError] = useState<string | null>(null);
  useEffect(() => { api<{ data: ActivityData }>("/aul/admin/reports/forums", { withCompany: true }).then((r) => setD(r.data)).catch((e) => setError(errorText(e))); }, []);
  if (error) return <Notice msg={{ ok: false, text: error }} />;
  if (!d) return <div className="h-32 animate-pulse rounded-xl bg-surface" />;
  if (!d.courses.length) return <div className="rounded-xl border border-line bg-surface"><EmptyState icon="chart" text="Todavía no hay foros con actividad." /></div>;
  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <p className="text-sm text-muted">Las consultas que aún están en plazo no se cuentan hasta que se respondan o venzan.</p>
        <ReportButton path="/aul/admin/reports/forums.xlsx" file={`aula-actividad-foros-${limaDay()}.xlsx`} label="Descargar en Excel" />
      </div>
      <div className="overflow-x-auto rounded-xl border border-line bg-surface">
        <table className="w-full min-w-[860px] text-sm">
          <thead className="bg-bg text-left text-xs text-muted"><tr>{["Curso", "Temas", "Mensajes", "Primera respuesta (horas)", "Consultas en plazo", "Moderados", "Reportados", "Participación"].map((h) => <th key={h} className={TH}>{h}</th>)}</tr></thead>
          <tbody className="divide-y divide-line tabular-nums">
            {d.courses.map((r) => (
              <tr key={r.course_id}>
                <td className="px-3 py-2 font-semibold">{r.course}</td><td className="px-3 py-2">{r.threads}</td><td className="px-3 py-2">{r.posts}</td><td className="px-3 py-2">{r.first_answer_hours === null ? "—" : fmtNum(r.first_answer_hours, 1)}</td>
                <td className="px-3 py-2">{pct(r.in_sla_pct)} <span className="text-xs text-muted">({r.in_sla} de {r.questions})</span></td><td className="px-3 py-2">{r.moderated}</td><td className="px-3 py-2">{r.reported}</td>
                <td className="px-3 py-2">{pct(r.participation_pct)} <span className="text-xs text-muted">({r.participants} de {r.enrolled})</span></td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>
      <div className="grid gap-4 md:grid-cols-2">
        {(["area", "position"] as const).map((k) => (
          <section key={k} className="rounded-xl border border-line bg-surface p-4 text-sm">
            <h2 className="mb-2 font-display font-semibold">Participación por {k === "area" ? "área" : "cargo"}</h2>
            {d.by[k].length === 0 ? <p className="text-muted">Sin matriculados.</p> : <ul className="divide-y divide-line">{d.by[k].map((r) => <li key={r.group} className="flex justify-between gap-3 py-1.5"><span>{r.group}</span><span className="tabular-nums">{pct(r.pct)} <span className="text-xs text-muted">({r.participants} de {r.enrolled})</span></span></li>)}</ul>}
          </section>
        ))}
      </div>
    </div>
  );
}
