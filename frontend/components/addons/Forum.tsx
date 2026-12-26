"use client";

// Foros del curso (M-AUL SCR-AUL-28 y 30): «Mis foros», los temas de un foro y la conversación. La misma pantalla sirve a quien
// participa y al capacitador, que además responde primero lo que vence, marca la respuesta, fija, cierra, mueve y modera.
// El texto de los mensajes se muestra siempre como texto. Endpoints: /aul/forums/…

import Link from "next/link";
import { useRouter, useSearchParams } from "next/navigation";
import { useCallback, useEffect, useState } from "react";
import { api } from "@/lib/api";
import { downloadFile, uploadFile } from "@/lib/records";
import { AUTHOR_KIND, FORUM_STATUS, FORUM_TYPE, POST_STATUS, REPORT_REASON, dueText, fmtWhen } from "@/lib/forums";
import { Button } from "@/components/ui/Button";
import { Chip, EmptyState } from "@/components/ui/Display";
import { FormField } from "@/components/ui/Form";
import { Icon } from "@/components/ui/Icon";
import { Modal } from "@/components/ui/Modal";
import { errorText } from "@/components/modules/Wizard";

type Participation = { min_posts: number; min_replies: number | null; posts: number; replies: number; complete: boolean; text: string } | null;
type Subscription = { frequency: "instant" | "daily" | "none"; muted: boolean; own: boolean };
type Card = {
  id: string; course_id: string; course_title: string; title: string; forum_type: string; status: string; who_can_post: string; threads_count: number; posts_count: number;
  last_post_at: string | null; participation: Participation; subscription: Subscription;
};
type StaffCan = { moderate: boolean; manage_threads: boolean; mark_answer: boolean };
type ThreadRow = {
  id: string; number: number; title: string; pinned: boolean; closed: boolean; status: string; posts_count: number; views_count: number; created_at: string; last_post_at: string | null;
  author?: string; author_kind?: string; last_author?: string | null; answered?: boolean; mine?: boolean; due_at?: string | null;
};
type ForumData = {
  forum: Card & { description: string | null; allow_attachments: boolean; attachment_max_mb: number; moderation: string; staff: boolean; can: StaffCan & { open_thread: boolean }; closed_reason: string | null };
  threads: ThreadRow[]; meta: { page: number; pages: number; total: number };
};
type Post = {
  id: string; first: boolean; created_at: string; status: string; removed: boolean; parent_post_id?: string | null; author?: string; author_kind?: string; mine?: boolean; body?: string;
  file?: { id: string; name: string; mime: string } | null; staff_answer?: boolean; is_answer?: boolean; edited_at?: string | null; edit_seconds_left?: number; reason?: string | null; reported_by_me?: boolean;
  original_body?: string | null; edit_count?: number; reports_count?: number; moderator?: string | null;
};
type ThreadData = {
  forum: { id: string; title: string; course_id: string; course_title: string; forum_type: string; moderation: string; allow_attachments: boolean; attachment_max_mb: number; staff: boolean };
  thread: ThreadRow & { subscription: Subscription }; posts: Post[]; can: StaffCan & { reply: boolean; report: boolean }; closed_reason: string | null; other_forums: { id: string; title: string }[];
};
type Msg = { ok: boolean; text: string } | null;

const BOX = "rounded-2xl border border-line bg-surface";
const FREQ: [string, string][] = [["instant", "Avisarme de cada mensaje"], ["daily", "Un resumen al día"], ["none", "No avisarme"]];

export function Notice({ msg }: { msg: Msg }) {
  return msg && <p role={msg.ok ? "status" : "alert"} className={`rounded-lg px-4 py-2 text-sm ${msg.ok ? "bg-ok-soft text-ok" : "bg-bad-soft text-bad"}`}>{msg.text}</p>;
}

/** Foros de mis cursos. `hideEmpty`: no ocupa lugar en la portada de quien no tiene foros. */
export function MyForums({ base, hideEmpty }: { base: string; hideEmpty?: boolean }) {
  const [rows, setRows] = useState<Card[] | null>(null);
  const [error, setError] = useState<string | null>(null);
  useEffect(() => {
    api<{ data: Card[] }>("/aul/forums/mine", { withCompany: true }).then((r) => setRows(r.data)).catch((e) => setError(errorText(e)));
  }, []);
  if (hideEmpty && !rows?.length) return null;
  if (error) return <Notice msg={{ ok: false, text: error }} />;
  if (!rows) return <div className="h-32 animate-pulse rounded-xl bg-surface" />;
  return (
    <section className={`${BOX} space-y-3 p-4`}>
      {hideEmpty && <h2 className="font-display text-lg font-semibold">Mis foros</h2>}
      {rows.length === 0 ? <EmptyState icon="chat" text="Tus cursos aún no tienen foros." /> : (
        <ul className="grid gap-2 md:grid-cols-2">
          {rows.map((f) => (
            <li key={f.id}>
              <Link href={`${base}/${f.id}`} className="block h-full space-y-1.5 rounded-xl border border-line p-3 hover:border-brand">
                <span className="flex items-start justify-between gap-2"><b className="leading-snug">{f.title}</b>{f.status !== "open" && <Chip tone="na">{FORUM_STATUS[f.status]?.[0]}</Chip>}</span>
                <span className="block text-sm text-muted">{f.course_title}</span>
                <span className="block text-xs text-muted">{f.threads_count} tema(s) · {f.posts_count} mensaje(s){f.last_post_at ? ` · último: ${fmtWhen(f.last_post_at)}` : ""}</span>
                {f.participation && <span className={`block text-xs font-semibold ${f.participation.complete ? "text-ok" : "text-amber-ink"}`}>{f.participation.text}</span>}
              </Link>
            </li>
          ))}
        </ul>
      )}
    </section>
  );
}

/** Un foro (`base/<id>`) o uno de sus temas (`?tema=<id>`). */
export function ForumView({ id, base }: { id: string; base: string }) {
  const thread = useSearchParams().get("tema");
  return thread ? <Conversation key={thread} id={thread} base={base} /> : <ThreadList id={id} base={base} />;
}

function Attachment({ max, onChange, onError }: { max: number; onChange: (id: string | null) => void; onError: (t: string) => void }) {
  const [name, setName] = useState("");
  const [busy, setBusy] = useState(false);
  const pick = async (file: File | undefined) => {
    if (!file) return;
    if (file.size > max * 1024 * 1024) { onError(`El archivo pesa más de ${max} MB.`); return; }
    setBusy(true);
    try {
      const r = await uploadFile(file, "AUL");
      setName(r.original_name);
      onChange(r.id);
    } catch (e) {
      onError(errorText(e));
    } finally {
      setBusy(false);
    }
  };
  return name ? (
    <p className="flex flex-wrap items-center gap-2 text-sm"><Icon name="file" size={16} /> {name}
      <button type="button" className="font-semibold text-bad hover:underline" onClick={() => { setName(""); onChange(null); }}>Quitar</button></p>
  ) : (
    <FormField label="Adjuntar un archivo (opcional)" hint={busy ? "Subiendo…" : `Foto o documento de hasta ${max} MB.`}>
      <input type="file" className="input" disabled={busy} accept="image/*,.pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx" onChange={(e) => void pick(e.target.files?.[0])} />
    </FormField>
  );
}

/** RN-AUL-61: el aviso va siempre junto al cuadro donde se escribe. */
function PrivacyNote({ moderated }: { moderated: boolean }) {
  return (
    <p className="text-xs text-muted">No escribas datos de salud ni datos personales de otras personas: lo leen todos los del curso.
      {moderated && " Tu mensaje se verá cuando lo apruebe un moderador."}</p>
  );
}

function Follow({ forumId, threadId, value, onChanged }: { forumId: string; threadId?: string; value: Subscription; onChanged: (s: Subscription) => void }) {
  const [error, setError] = useState<string | null>(null);
  const save = (frequency: string, muted: boolean) =>
    api<{ data: Subscription }>(`/aul/forums/${forumId}/subscription`, { method: "PUT", withCompany: true, body: { frequency, muted, thread_id: threadId ?? null } })
      .then((r) => { setError(null); onChanged(r.data); }).catch((e) => setError(errorText(e)));
  const options = threadId ? FREQ.filter(([k]) => k !== "daily") : FREQ;
  // Un tema hereda el resumen diario del foro: se muestra como «no avisarme de este tema» hasta que se elija.
  const shown = value.muted ? "none" : options.some(([k]) => k === value.frequency) ? value.frequency : "none";
  return (
    <label className="flex flex-wrap items-center gap-2 text-sm">
      <Icon name="bell" size={16} /> <span className="font-semibold">{threadId ? "Avisos de este tema" : "Avisos del foro"}</span>
      <select className="input !w-auto" value={shown} onChange={(e) => void save(e.target.value, e.target.value === "none")}>
        {options.map(([k, l]) => <option key={k} value={k}>{l}</option>)}
      </select>
      {error && <span className="text-bad">{error}</span>}
    </label>
  );
}

function ThreadList({ id, base }: { id: string; base: string }) {
  const router = useRouter();
  const [d, setD] = useState<ForumData | null>(null);
  const [msg, setMsg] = useState<Msg>(null);
  const [q, setQ] = useState("");
  const [search, setSearch] = useState("");
  const [only, setOnly] = useState(false);
  const [page, setPage] = useState(1);
  const [writing, setWriting] = useState(false);
  const load = useCallback(() => {
    const p = new URLSearchParams({ page: String(page) });
    if (search) p.set("q", search);
    if (only) p.set("only", "unanswered");
    api<{ data: ForumData }>(`/aul/forums/${id}?${p}`, { withCompany: true }).then((r) => setD(r.data)).catch((e) => setMsg({ ok: false, text: errorText(e) }));
  }, [id, page, search, only]);
  useEffect(load, [load]);
  if (!d) return msg ? <Notice msg={msg} /> : <div className="h-48 animate-pulse rounded-xl bg-surface" />;
  const f = d.forum;
  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div className="min-w-0 space-y-1">
          <Link href={f.staff ? `/m/aul/${f.course_id}` : base} className="text-sm font-semibold text-brand hover:underline">‹ {f.staff ? f.course_title : "Mis foros"}</Link>
          <h1 className="font-display text-2xl font-bold leading-tight">{f.title}</h1>
          <p className="text-sm text-muted">{f.course_title} · {FORUM_TYPE[f.forum_type]}{f.status !== "open" ? ` · ${FORUM_STATUS[f.status]?.[0]}` : ""}</p>
          {f.description && <p className="whitespace-pre-line text-sm">{f.description}</p>}
        </div>
        {f.can.open_thread && <Button variant="primary" icon="plus" onClick={() => setWriting(true)}>{f.forum_type === "questions" && !f.staff ? "Hacer una consulta" : "Abrir un tema"}</Button>}
      </div>
      <Notice msg={msg} />
      {f.closed_reason && <p className="rounded-xl bg-amber-soft px-4 py-3 text-sm text-amber-ink">{f.closed_reason}</p>}
      {f.participation && <p className={`rounded-xl px-4 py-3 text-sm font-semibold ${f.participation.complete ? "bg-ok-soft text-ok" : "bg-amber-soft text-amber-ink"}`}>{f.participation.text}</p>}
      <div className="flex flex-wrap items-center justify-between gap-3">
        <form className="flex flex-1 basis-60 gap-2" onSubmit={(e) => { e.preventDefault(); setPage(1); setSearch(q.trim()); }}>
          <input className="input max-w-xs" type="search" placeholder="Buscar un tema" aria-label="Buscar un tema" value={q} onChange={(e) => setQ(e.target.value)} />
          <Button type="submit" icon="search">Buscar</Button>
        </form>
        {f.staff && f.forum_type === "questions" && (
          <label className="flex items-center gap-2 text-sm"><input type="checkbox" checked={only} onChange={(e) => { setPage(1); setOnly(e.target.checked); }} /> Solo sin responder</label>
        )}
        <Follow forumId={f.id} value={f.subscription} onChanged={(s) => setD({ ...d, forum: { ...f, subscription: s } })} />
      </div>
      <div className={BOX}>
        {d.threads.length === 0 ? <EmptyState icon="chat" text={search || only ? "Ningún tema coincide." : "Todavía no hay temas."} /> : (
          <ul className="divide-y divide-line">
            {d.threads.map((t) => {
              const due = t.due_at ? dueText(t.due_at) : null;
              return (
                <li key={t.id}>
                  <Link href={`${base}/${f.id}?tema=${t.id}`} className="flex flex-wrap items-center gap-x-4 gap-y-1 px-4 py-3 hover:bg-bg">
                    <span className="min-w-0 flex-1 basis-64">
                      <b className="flex items-center gap-1.5 leading-snug">{t.pinned && <Icon name="flag" size={14} className="shrink-0 text-brand" />}{t.closed && <Icon name="lock" size={14} className="shrink-0 text-muted" />}{t.title}</b>
                      <span className="block text-xs text-muted">{t.author} · {fmtWhen(t.created_at)}{t.last_author && t.posts_count > 1 ? ` · último: ${t.last_author}, ${fmtWhen(t.last_post_at)}` : ""}</span>
                    </span>
                    <span className="flex flex-wrap items-center gap-1.5">
                      {t.status !== "published" && <Chip tone={POST_STATUS[t.status]?.[1] ?? "na"}>{POST_STATUS[t.status]?.[0] ?? t.status}</Chip>}
                      {due && <Chip tone={due.overdue ? "bad" : due.soon ? "amber" : "na"}>{due.text}</Chip>}
                      {t.answered && <Chip tone="ok">Respondida</Chip>}
                      <span className="text-xs text-muted">{Math.max(0, t.posts_count - 1)} respuesta(s)</span>
                    </span>
                  </Link>
                </li>
              );
            })}
          </ul>
        )}
      </div>
      {d.meta.pages > 1 && (
        <div className="flex items-center justify-center gap-3 text-sm">
          <Button size="sm" disabled={page <= 1} onClick={() => setPage(page - 1)}>Anterior</Button> Página {d.meta.page} de {d.meta.pages}
          <Button size="sm" disabled={page >= d.meta.pages} onClick={() => setPage(page + 1)}>Siguiente</Button>
        </div>
      )}
      {writing && <NewThread forum={f} onClose={() => setWriting(false)} onSaved={(tid, status) => {
        setWriting(false);
        if (status === "published") router.push(`${base}/${f.id}?tema=${tid}`);
        else { setMsg({ ok: true, text: "Tu tema se envió. Se verá cuando lo apruebe un moderador." }); load(); }
      }} />}
    </div>
  );
}

function NewThread({ forum, onClose, onSaved }: { forum: ForumData["forum"]; onClose: () => void; onSaved: (id: string, status: string) => void }) {
  const [title, setTitle] = useState("");
  const [body, setBody] = useState("");
  const [file, setFile] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const save = async () => {
    setBusy(true);
    setError(null);
    try {
      const r = await api<{ data: { id: string; status: string } }>(`/aul/forums/${forum.id}/threads`, { method: "POST", withCompany: true, body: { title, body, attachment_file_id: file } });
      onSaved(r.data.id, r.data.status);
    } catch (e) {
      setError(errorText(e));
      setBusy(false);
    }
  };
  const q = forum.forum_type === "questions" && !forum.staff;
  return (
    <Modal title={q ? "Hacer una consulta" : "Abrir un tema"} subtitle={forum.title} icon="chat" size="lg" onClose={onClose}
      footer={<div className="flex w-full justify-end gap-2"><Button onClick={onClose}>Cancelar</Button><Button variant="primary" loading={busy} disabled={!title.trim() || !body.trim()} onClick={() => void save()}>Publicar</Button></div>}>
      <div className="space-y-3">
        <FormField label={q ? "Tu pregunta en una línea *" : "Título *"}><input className="input" maxLength={200} value={title} onChange={(e) => setTitle(e.target.value)} /></FormField>
        <FormField label="Mensaje *" counter={`${body.length}/5000`}><textarea className="input min-h-32" maxLength={5000} value={body} onChange={(e) => setBody(e.target.value)} /></FormField>
        <PrivacyNote moderated={forum.moderation === "before" && !forum.staff} />
        {forum.allow_attachments && <Attachment max={forum.attachment_max_mb} onChange={setFile} onError={setError} />}
        <Notice msg={error ? { ok: false, text: error } : null} />
      </div>
    </Modal>
  );
}

type Dialog = { kind: "edit" | "report" | "hide" | "reject" | "redact" | "history"; post: Post } | { kind: "move" };

function Conversation({ id, base }: { id: string; base: string }) {
  const router = useRouter();
  const [d, setD] = useState<ThreadData | null>(null);
  const [msg, setMsg] = useState<Msg>(null);
  const [body, setBody] = useState("");
  const [parent, setParent] = useState<Post | null>(null);
  const [file, setFile] = useState<string | null>(null);
  const [round, setRound] = useState(0);   // reinicia el adjunto al enviar
  const [busy, setBusy] = useState(false);
  const [dialog, setDialog] = useState<Dialog | null>(null);
  const load = useCallback(() => {
    api<{ data: ThreadData }>(`/aul/forums/threads/${id}`, { withCompany: true }).then((r) => setD(r.data)).catch((e) => { setD(null); setMsg({ ok: false, text: errorText(e) }); });
  }, [id]);
  useEffect(load, [load]);
  const act = async (path: string, payload: object, ok: string) => {
    setBusy(true);
    setMsg(null);
    try {
      await api(path, { method: "POST", withCompany: true, body: payload });
      setMsg({ ok: true, text: ok });
      load();
    } catch (e) {
      setMsg({ ok: false, text: errorText(e) });
    } finally {
      setBusy(false);
    }
  };
  if (!d) return <div className="space-y-3">{msg ? <Notice msg={msg} /> : <div className="h-48 animate-pulse rounded-xl bg-surface" />}{msg && <Link href={base} className="text-sm font-semibold text-brand hover:underline">‹ Volver a los foros</Link>}</div>;
  const { forum: f, thread: t } = d;
  const reply = async () => {
    setBusy(true);
    setMsg(null);
    try {
      const r = await api<{ data: { status: string } }>(`/aul/forums/threads/${id}/posts`, { method: "POST", withCompany: true, body: { body, parent_post_id: parent?.id ?? null, attachment_file_id: file } });
      setBody(""); setParent(null); setFile(null); setRound(round + 1);
      setMsg({ ok: true, text: r.data.status === "pending" ? "Tu respuesta se envió. Se verá cuando la apruebe un moderador." : "Respuesta publicada." });
      load();
    } catch (e) {
      setMsg({ ok: false, text: errorText(e) });
    } finally {
      setBusy(false);
    }
  };
  const state = (action: string, ok: string) => void act(`/aul/forums/threads/${id}/state`, { action }, ok);
  const nameOf = (pid?: string | null) => d.posts.find((p) => p.id === pid)?.author;

  return (
    <div className="space-y-4">
      <div className="space-y-1">
        <Link href={`${base}/${f.id}`} className="text-sm font-semibold text-brand hover:underline">‹ {f.title}</Link>
        <h1 className="font-display text-2xl font-bold leading-tight">{t.title}</h1>
        <div className="flex flex-wrap items-center gap-1.5 text-sm text-muted">
          {f.course_title} · Tema {t.number}
          {t.pinned && <Chip tone="brand">Fijado</Chip>}{t.closed && <Chip tone="na">Cerrado</Chip>}
          {t.status !== "published" && <Chip tone={POST_STATUS[t.status]?.[1] ?? "na"}>{POST_STATUS[t.status]?.[0]}</Chip>}
        </div>
      </div>
      <div className="flex flex-wrap items-center justify-between gap-3">
        <Follow forumId={f.id} threadId={t.id} value={t.subscription} onChanged={(s) => setD({ ...d, thread: { ...t, subscription: s } })} />
        {d.can.manage_threads && (
          <span className="flex flex-wrap gap-2">
            <Button size="sm" icon="flag" disabled={busy} onClick={() => state(t.pinned ? "unpin" : "pin", t.pinned ? "El tema ya no está fijado." : "Tema fijado arriba de la lista.")}>{t.pinned ? "Dejar de fijar" : "Fijar"}</Button>
            <Button size="sm" icon="lock" disabled={busy} onClick={() => state(t.closed ? "open" : "close", t.closed ? "Tema abierto otra vez." : "Tema cerrado: ya no recibe respuestas.")}>{t.closed ? "Abrir tema" : "Cerrar tema"}</Button>
            {d.other_forums.length > 0 && <Button size="sm" icon="swap" disabled={busy} onClick={() => setDialog({ kind: "move" })}>Mover a otro foro</Button>}
          </span>
        )}
      </div>
      <Notice msg={msg} />
      <ol className="space-y-3">
        {d.posts.map((p) => p.removed ? (
          <li key={p.id} className="rounded-2xl border border-dashed border-line px-4 py-3 text-sm text-muted">Mensaje retirado por moderación.</li>
        ) : (
          <li key={p.id} className={`${BOX} space-y-2 p-4 ${p.is_answer ? "!border-ok" : ""}`}>
            <div className="flex flex-wrap items-center gap-x-2 gap-y-1 text-sm">
              <b>{p.author}</b>{p.mine && <span className="text-muted">(tú)</span>}
              {AUTHOR_KIND[p.author_kind ?? ""] && <Chip tone={p.staff_answer || p.author_kind === "trainer" || p.author_kind === "sst_manager" ? "brand" : "na"}>{AUTHOR_KIND[p.author_kind ?? ""]}</Chip>}
              {p.is_answer && <Chip tone="ok">Respuesta del capacitador</Chip>}
              {p.status !== "published" && <Chip tone={POST_STATUS[p.status]?.[1] ?? "na"}>{POST_STATUS[p.status]?.[0]}</Chip>}
              <span className="text-xs text-muted">{fmtWhen(p.created_at)}{p.edited_at ? " · editado" : ""}{p.parent_post_id && nameOf(p.parent_post_id) ? ` · responde a ${nameOf(p.parent_post_id)}` : ""}</span>
            </div>
            <p className="whitespace-pre-wrap break-words text-[15px]">{p.body}</p>
            {p.file && <button type="button" className="inline-flex items-center gap-1.5 rounded-lg border border-line px-3 py-1.5 text-sm font-semibold hover:border-brand" onClick={() => downloadFile(`/files/${p.file!.id}`, p.file!.name).catch((e) => setMsg({ ok: false, text: errorText(e) }))}><Icon name="download" size={15} /> {p.file.name}</button>}
            {p.reason && p.status !== "published" && <p className="rounded-lg bg-bad-soft px-3 py-2 text-sm text-bad">Motivo: {p.reason}{p.moderator ? ` (${p.moderator})` : ""}</p>}
            {!!p.reports_count && f.staff && <p className="text-xs font-semibold text-amber-ink">{p.reports_count} reporte(s)</p>}
            <div className="flex flex-wrap gap-1">
              {d.can.reply && !p.first && p.status === "published" && <Button size="sm" variant="ghost" icon="chat" onClick={() => { setParent(p); document.getElementById("respuesta")?.focus(); }}>Responder a {p.mine ? "mi mensaje" : p.author}</Button>}
              {!!p.edit_seconds_left && <Button size="sm" variant="ghost" icon="pen" onClick={() => setDialog({ kind: "edit", post: p })}>Corregir ({Math.ceil(p.edit_seconds_left / 60)} min)</Button>}
              {d.can.mark_answer && !p.first && p.status === "published" && f.forum_type === "questions" && (
                <Button size="sm" variant="ghost" icon="check" disabled={busy} onClick={() => void act(`/aul/forums/posts/${p.id}/answer`, {}, p.is_answer ? "Se quitó la marca." : "Marcada como respuesta.")}>{p.is_answer ? "Quitar marca de respuesta" : "Marcar como respuesta"}</Button>
              )}
              {d.can.moderate && p.status === "pending" && <Button size="sm" variant="ghost" icon="check" disabled={busy} onClick={() => void act(`/aul/forums/posts/${p.id}/moderate`, { decision: "approve" }, "Mensaje aprobado.")}>Aprobar</Button>}
              {d.can.moderate && p.status === "pending" && <Button size="sm" variant="danger-ghost" icon="close" onClick={() => setDialog({ kind: "reject", post: p })}>Rechazar</Button>}
              {d.can.moderate && p.status === "published" && <Button size="sm" variant="danger-ghost" icon="eye" onClick={() => setDialog({ kind: "hide", post: p })}>Ocultar</Button>}
              {d.can.moderate && <Button size="sm" variant="ghost" icon="shield" onClick={() => setDialog({ kind: "redact", post: p })}>Retirar un dato personal</Button>}
              {f.staff && p.original_body != null && <Button size="sm" variant="ghost" icon="history" onClick={() => setDialog({ kind: "history", post: p })}>Ver original</Button>}
              {d.can.report && !p.mine && p.status === "published" && (p.reported_by_me ? <span className="px-3 py-1.5 text-sm text-muted">Ya lo reportaste</span>
                : <Button size="sm" variant="ghost" icon="flag" onClick={() => setDialog({ kind: "report", post: p })}>Reportar</Button>)}
            </div>
          </li>
        ))}
      </ol>
      {d.closed_reason ? <p className="rounded-xl bg-amber-soft px-4 py-3 text-sm text-amber-ink">{d.closed_reason}</p> : d.can.reply && (
        <section className={`${BOX} space-y-3 p-4`}>
          <FormField label={parent ? `Respuesta a ${parent.author}` : "Tu respuesta"} counter={`${body.length}/5000`}>
            <textarea id="respuesta" className="input min-h-24" maxLength={5000} value={body} onChange={(e) => setBody(e.target.value)} />
          </FormField>
          {parent && <button type="button" className="text-sm font-semibold text-brand hover:underline" onClick={() => setParent(null)}>Responder a todo el tema</button>}
          <PrivacyNote moderated={f.moderation === "before" && !f.staff} />
          {f.allow_attachments && <Attachment key={round} max={f.attachment_max_mb} onChange={setFile} onError={(text) => setMsg({ ok: false, text })} />}
          <Button variant="primary" loading={busy} disabled={!body.trim()} onClick={() => void reply()}>Publicar respuesta</Button>
        </section>
      )}
      {dialog?.kind === "move" && <MoveThread id={id} forums={d.other_forums} onClose={() => setDialog(null)} onMoved={(fid) => router.replace(`${base}/${fid}?tema=${id}`)} />}
      {dialog && dialog.kind !== "move" && <PostDialog kind={dialog.kind} post={dialog.post} onClose={() => setDialog(null)} onDone={(text) => { setDialog(null); setMsg({ ok: true, text }); load(); }} />}
    </div>
  );
}

function MoveThread({ id, forums, onClose, onMoved }: { id: string; forums: { id: string; title: string }[]; onClose: () => void; onMoved: (forumId: string) => void }) {
  const [to, setTo] = useState(forums[0].id);
  const [error, setError] = useState<string | null>(null);
  const save = () => api(`/aul/forums/threads/${id}/state`, { method: "POST", withCompany: true, body: { action: "move", forum_id: to } }).then(() => { onClose(); onMoved(to); }).catch((e) => setError(errorText(e)));
  return (
    <Modal title="Mover el tema" icon="swap" size="sm" onClose={onClose} footer={<div className="flex w-full justify-end gap-2"><Button onClick={onClose}>Cancelar</Button><Button variant="primary" onClick={() => void save()}>Mover</Button></div>}>
      <div className="space-y-3">
        <FormField label="Foro de destino" hint="El tema pasa con todos sus mensajes."><select className="input" value={to} onChange={(e) => setTo(e.target.value)}>{forums.map((f) => <option key={f.id} value={f.id}>{f.title}</option>)}</select></FormField>
        <Notice msg={error ? { ok: false, text: error } : null} />
      </div>
    </Modal>
  );
}

const DIALOG = {
  edit: ["Corregir mi mensaje", "pen", "Guardar"], report: ["Reportar el mensaje", "flag", "Enviar reporte"], hide: ["Ocultar el mensaje", "eye", "Ocultar"],
  reject: ["Rechazar el mensaje", "close", "Rechazar"], redact: ["Retirar un dato personal", "shield", "Retirar"], history: ["Texto original", "history", ""],
} as const;

/** Ventanas de un mensaje: corregir, reportar, ocultar o rechazar con motivo, retirar un dato personal y ver el texto original. */
export function PostDialog({ kind, post, onClose, onDone }: {
  kind: keyof typeof DIALOG; post: Pick<Post, "id" | "body" | "original_body" | "edit_count" | "file">; onClose: () => void; onDone: (text: string) => void;
}) {
  const [body, setBody] = useState(post.body ?? "");
  const [reason, setReason] = useState("");
  const [detail, setDetail] = useState("");
  const [fragment, setFragment] = useState("");
  const [dropFile, setDropFile] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const [title, icon, action] = DIALOG[kind];
  const save = async () => {
    setBusy(true);
    setError(null);
    const url = `/aul/forums/posts/${post.id}`;
    try {
      if (kind === "edit") await api(url, { method: "PUT", withCompany: true, body: { body } });
      else if (kind === "report") await api(`${url}/report`, { method: "POST", withCompany: true, body: { reason, detail: detail || null } });
      else if (kind === "redact") await api(`${url}/redact`, { method: "POST", withCompany: true, body: { fragment: fragment || null, remove_attachment: dropFile, reason } });
      else await api(`${url}/moderate`, { method: "POST", withCompany: true, body: { decision: kind, reason } });
      onDone({ edit: "Mensaje corregido.", report: "Gracias: un moderador lo revisará.", hide: "Mensaje oculto. Se avisó al autor con el motivo.", reject: "Mensaje rechazado. Se avisó al autor con el motivo.", redact: "Dato retirado.", history: "" }[kind]);
    } catch (e) {
      setError(errorText(e));
      setBusy(false);
    }
  };
  return (
    <Modal title={title} icon={icon} onClose={onClose}
      footer={<div className="flex w-full justify-end gap-2"><Button onClick={onClose}>{kind === "history" ? "Cerrar" : "Cancelar"}</Button>{kind !== "history" && <Button variant={kind === "hide" || kind === "reject" ? "danger" : "primary"} loading={busy} onClick={() => void save()}>{action}</Button>}</div>}>
      <div className="space-y-3 text-sm">
        {kind === "edit" && <FormField label="Mensaje" hint="Se guarda también el texto original."><textarea className="input min-h-32" maxLength={5000} value={body} onChange={(e) => setBody(e.target.value)} /></FormField>}
        {kind === "report" && (
          <>
            <fieldset className="space-y-1.5"><legend className="mb-1 font-semibold">¿Qué pasa con este mensaje?</legend>
              {Object.entries(REPORT_REASON).map(([k, l]) => <label key={k} className="flex items-center gap-2"><input type="radio" name="motivo" checked={reason === k} onChange={() => setReason(k)} /> {l}</label>)}
            </fieldset>
            <FormField label={reason === "other" ? "Cuenta el motivo *" : "Detalle (opcional)"} hint="Los moderadores no ven quién reportó."><textarea className="input min-h-16" maxLength={500} value={detail} onChange={(e) => setDetail(e.target.value)} /></FormField>
          </>
        )}
        {kind === "redact" && (
          <>
            <p className="text-muted">El dato se borra del mensaje y en su lugar queda «[dato personal retirado]». No se puede deshacer.</p>
            <blockquote className="whitespace-pre-wrap rounded-lg bg-bg p-3">{post.body}</blockquote>
            <FormField label="Texto que se retira" hint="Cópialo tal como aparece en el mensaje."><input className="input" value={fragment} onChange={(e) => setFragment(e.target.value)} /></FormField>
            {post.file && <label className="flex items-center gap-2"><input type="checkbox" checked={dropFile} onChange={(e) => setDropFile(e.target.checked)} /> Retirar también el archivo «{post.file.name}»</label>}
          </>
        )}
        {(kind === "hide" || kind === "reject" || kind === "redact") && (
          <FormField label="Motivo *" hint={kind === "redact" ? "Queda en la bitácora: no repitas el dato." : "Lo verá el autor del mensaje."}><textarea className="input min-h-16" maxLength={300} value={reason} onChange={(e) => setReason(e.target.value)} /></FormField>
        )}
        {kind === "history" && (
          <>
            <p className="font-semibold">Como se escribió</p><blockquote className="whitespace-pre-wrap rounded-lg bg-bg p-3">{post.original_body}</blockquote>
            <p className="font-semibold">Como quedó ({post.edit_count} corrección(es))</p><blockquote className="whitespace-pre-wrap rounded-lg bg-bg p-3">{post.body}</blockquote>
          </>
        )}
        <Notice msg={error ? { ok: false, text: error } : null} />
      </div>
    </Modal>
  );
}
