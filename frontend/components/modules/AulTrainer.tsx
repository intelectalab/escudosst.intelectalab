"use client";

// Pantallas propias del capacitador (M-AUL):
//  - «Mi disponibilidad» (SCR-AUL-12): calendario semanal con sus franjas por modalidad y sede, con vigencia; agrega y quita
//    las suyas (sin superponerse, RN-AUL-19). Endpoints: GET /aul/admin/my/availability, POST /aul/admin/trainers/availability,
//    DELETE /aul/admin/my/availability/{id}.
//  - «Mis cursos» (SCR-AUL-13): cursos asignados con evaluaciones por calificar, participantes rezagados (sin actividad
//    durante aul_inactive_learner_days) y mensajes a los participantes (solo con el permiso «Enviar mensajes»).
//    Endpoints: GET /aul/admin/my/courses, GET y POST /aul/admin/courses/{id}/messages.

import Link from "next/link";
import { useCallback, useEffect, useState } from "react";
import { api } from "@/lib/api";
import { Button } from "@/components/ui/Button";
import { Chip } from "@/components/ui/Display";
import { FormField } from "@/components/ui/Form";
import { Bar } from "./Summary";
import { RefSelect } from "./RefSelect";
import { errorText } from "./Wizard";
import { Unanswered } from "./AulForums";
import { AulCrumbs, MODALITY, WEEKDAYS, hm } from "./AulAdmin";
import { ReportButton } from "./CtrExtras";

type Slot = { id: string; weekday: number; start_time: string; end_time: string; modality: string | null; site_id: string | null; site: string | null; date_from: string | null; date_to: string | null };

const FROM_H = 6;
const TO_H = 22;
const PX = 28; // alto de una hora en el calendario
const TONE: Record<string, string> = { virtual: "bg-brand-soft text-brand-strong border-brand/40", in_person: "bg-amber-soft text-amber-ink border-amber-ink/30", both: "bg-ok-soft text-ok border-ok/40" };
const mins = (t: string) => { const [h, m] = t.split(":").map(Number); return h * 60 + m; };
const fmtDate = (v: string | null) => (v ? new Date(`${v}T12:00:00`).toLocaleDateString("es-PE", { day: "2-digit", month: "2-digit", year: "numeric" }) : null);

export function AulMyAvailability({ readOnly }: { readOnly: boolean }) {
  const [data, setData] = useState<{ trainer_user_id: string; slots: Slot[] } | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [f, setF] = useState({ weekday: "1", start_time: "08:00", end_time: "12:00", modality: "virtual", site_id: "", date_from: "", date_to: "" });
  const [busy, setBusy] = useState(false);
  const [msg, setMsg] = useState<{ ok: boolean; text: string } | null>(null);
  const load = useCallback(() => {
    api<{ data: { trainer_user_id: string; slots: Slot[] } }>("/aul/admin/my/availability", { withCompany: true }).then((r) => setData(r.data)).catch((e) => setError(errorText(e)));
  }, []);
  useEffect(load, [load]);
  const add = async () => {
    if (!data) return;
    setBusy(true);
    setMsg(null);
    try {
      await api("/aul/admin/trainers/availability", {
        method: "POST", withCompany: true,
        body: { trainer_user_id: data.trainer_user_id, weekday: Number(f.weekday), start_time: f.start_time, end_time: f.end_time, modality: f.modality, site_id: f.site_id || null, date_from: f.date_from || null, date_to: f.date_to || null },
      });
      setMsg({ ok: true, text: "Franja agregada." });
      load();
    } catch (e) {
      setMsg({ ok: false, text: errorText(e) });
    } finally {
      setBusy(false);
    }
  };
  const remove = (s: Slot) => api(`/aul/admin/my/availability/${s.id}`, { method: "DELETE", withCompany: true }).then(load).catch((e) => setMsg({ ok: false, text: errorText(e) }));

  return (
    <div className="space-y-4">
      <AulCrumbs items={[{ label: "Mi disponibilidad" }]} />
      <div>
        <h1 className="font-display text-2xl font-bold">Mi disponibilidad</h1>
        <p className="text-sm text-muted">Tus franjas semanales para programar sesiones y tutorías. Es informativa: no reserva horarios. Dos franjas del mismo día no pueden superponerse.</p>
      </div>
      {error && <p className="rounded-lg bg-bad-soft px-4 py-2 text-sm text-bad">{error}</p>}
      {!data ? <div className="h-64 animate-pulse rounded-xl bg-surface" /> : (
        <>
          <div className="overflow-x-auto rounded-xl border border-line bg-surface">
            <div className="grid min-w-[760px]" style={{ gridTemplateColumns: `48px repeat(7, minmax(0, 1fr))` }}>
              <div />
              {WEEKDAYS.slice(1).map((d) => <div key={d} className="border-b border-l border-line px-2 py-2 text-center text-xs font-semibold">{d}</div>)}
              <div className="relative" style={{ height: (TO_H - FROM_H) * PX }}>
                {Array.from({ length: TO_H - FROM_H }, (_, i) => (
                  <span key={i} className="absolute right-1 text-[10px] text-muted" style={{ top: i * PX - 6 }}>{String(FROM_H + i).padStart(2, "0")}:00</span>
                ))}
              </div>
              {WEEKDAYS.slice(1).map((d, di) => (
                <div key={d} className="relative border-l border-line" style={{ height: (TO_H - FROM_H) * PX }}>
                  {Array.from({ length: TO_H - FROM_H }, (_, i) => <div key={i} className="absolute inset-x-0 border-t border-line/60" style={{ top: i * PX }} />)}
                  {data.slots.filter((s) => s.weekday === di + 1).map((s) => {
                    const top = Math.max(0, (mins(s.start_time) - FROM_H * 60) * PX / 60);
                    const height = Math.max(18, (Math.min(mins(s.end_time), TO_H * 60) - Math.max(mins(s.start_time), FROM_H * 60)) * PX / 60);
                    const valid = [fmtDate(s.date_from) && `desde ${fmtDate(s.date_from)}`, fmtDate(s.date_to) && `hasta ${fmtDate(s.date_to)}`].filter(Boolean).join(" ");
                    return (
                      <div key={s.id} className={`absolute inset-x-1 overflow-hidden rounded-md border px-1.5 py-0.5 text-[11px] leading-tight ${TONE[s.modality ?? ""] ?? "bg-bg"}`} style={{ top, height }}
                        title={`${s.start_time}–${s.end_time} · ${MODALITY[s.modality ?? ""] ?? ""}${s.site ? ` · ${s.site}` : ""}${valid ? ` · ${valid}` : ""}`}>
                        <b className="block">{s.start_time}–{s.end_time}</b>
                        <span className="block truncate">{MODALITY[s.modality ?? ""] ?? "—"}{s.site ? ` · ${s.site}` : ""}</span>
                        {valid && <span className="block truncate opacity-80">{valid}</span>}
                      </div>
                    );
                  })}
                </div>
              ))}
            </div>
          </div>
          {data.slots.length > 0 && (
            <ul className="divide-y divide-line rounded-xl border border-line bg-surface text-sm">
              {data.slots.map((s) => (
                <li key={s.id} className="flex flex-wrap items-center justify-between gap-2 px-4 py-2">
                  <span>
                    <b>{WEEKDAYS[s.weekday]}</b> {s.start_time}–{s.end_time} · {MODALITY[s.modality ?? ""] ?? "—"}{s.site ? ` · ${s.site}` : ""}
                    {(s.date_from || s.date_to) && <span className="text-xs text-muted"> · vigente {fmtDate(s.date_from) ? `desde ${fmtDate(s.date_from)}` : ""} {fmtDate(s.date_to) ? `hasta ${fmtDate(s.date_to)}` : ""}</span>}
                  </span>
                  {!readOnly && <button type="button" className="text-xs font-semibold text-bad hover:underline" onClick={() => remove(s)}>Quitar</button>}
                </li>
              ))}
            </ul>
          )}
          {!readOnly && (
            <section className="space-y-3 rounded-xl border border-line bg-surface p-4">
              <h2 className="font-display font-semibold">Agregar franja</h2>
              <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                <FormField label="Día"><select className="input" value={f.weekday} onChange={(e) => setF({ ...f, weekday: e.target.value })}>{WEEKDAYS.slice(1).map((d, i) => <option key={d} value={i + 1}>{d}</option>)}</select></FormField>
                <FormField label="Desde"><input className="input" type="time" value={f.start_time} onChange={(e) => setF({ ...f, start_time: e.target.value })} /></FormField>
                <FormField label="Hasta"><input className="input" type="time" value={f.end_time} onChange={(e) => setF({ ...f, end_time: e.target.value })} /></FormField>
                <FormField label="Modalidad"><select className="input" value={f.modality} onChange={(e) => setF({ ...f, modality: e.target.value })}>{Object.entries(MODALITY).map(([k, l]) => <option key={k} value={k}>{l}</option>)}</select></FormField>
                <FormField label="Sede (opcional)">
                  <RefSelect module="AUL" table="trainer_availability" field="site_id" label="Sede" value={f.site_id} onChange={(v) => setF({ ...f, site_id: v })} placeholder="Sin sede" />
                </FormField>
                <FormField label="Vigente desde (opcional)"><input className="input" type="date" value={f.date_from} onChange={(e) => setF({ ...f, date_from: e.target.value })} /></FormField>
                <FormField label="Vigente hasta (opcional)"><input className="input" type="date" value={f.date_to} onChange={(e) => setF({ ...f, date_to: e.target.value })} /></FormField>
                <div className="flex items-end"><Button variant="primary" icon="plus" loading={busy} onClick={add}>Agregar franja</Button></div>
              </div>
              {msg && <p className={`text-sm ${msg.ok ? "text-ok" : "text-bad"}`}>{msg.text}</p>}
            </section>
          )}
        </>
      )}
    </div>
  );
}

type Lagging = { enrollment_id: string; name: string; progress_pct: number; since: string; idle_days: number };
type MyCourse = {
  id: string; code: string; title: string; enrolled: number; to_grade: number; avg_progress: number | null; passed: number; not_started: number; pass_rate: number | null; first_attempt_pass_rate: number | null; avg_active_seconds: number;
  can_message: boolean; can_grade: boolean; lagging: Lagging[];
};
const pc = (v: number | null) => (v === null ? "—" : `${v.toLocaleString("es-PE", { maximumFractionDigits: 1 })} %`);
type Msg = { at: string; author: string | null; body: string; recipients: number };

export function AulMyCourses({ readOnly }: { readOnly: boolean }) {
  const [data, setData] = useState<{ inactive_days: number; start_days: number | null; courses: MyCourse[] } | null>(null);
  const [error, setError] = useState<string | null>(null);
  const load = useCallback(() => {
    api<{ data: { inactive_days: number; start_days: number | null; courses: MyCourse[] } }>("/aul/admin/my/courses", { withCompany: true }).then((r) => setData(r.data)).catch((e) => setError(errorText(e)));
  }, []);
  useEffect(load, [load]);
  return (
    <div className="space-y-4">
      <AulCrumbs items={[{ label: "Mis cursos" }]} />
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div className="flex-1 basis-80">
          <h1 className="font-display text-2xl font-bold">Mis cursos</h1>
          <p className="text-sm text-muted">Cómo va cada curso publicado y lo pendiente del día: evaluaciones por calificar, participantes rezagados y mensajes.</p>
        </div>
        {!!data?.courses.length && <ReportButton path="/aul/admin/my/courses.xlsx" file="mis-cursos.xlsx" label="Descargar en Excel" />}
      </div>
      {error && <p className="rounded-lg bg-bad-soft px-4 py-2 text-sm text-bad">{error}</p>}
      <Unanswered compact />
      {!data ? <div className="h-48 animate-pulse rounded-xl bg-surface" /> : data.courses.length === 0 ? (
        <div className="rounded-xl border border-line bg-surface p-8 text-center text-sm text-muted">No tienes cursos publicados asignados.</div>
      ) : (
        <div className="space-y-3">
          {data.courses.map((c) => <CourseWork key={c.id} c={c} inactiveDays={data.inactive_days} startDays={data.start_days} readOnly={readOnly} />)}
        </div>
      )}
    </div>
  );
}

function CourseWork({ c, inactiveDays, startDays, readOnly }: { c: MyCourse; inactiveDays: number; startDays: number | null; readOnly: boolean }) {
  const [open, setOpen] = useState(false);
  const [picked, setPicked] = useState<Record<string, boolean>>({});
  const [body, setBody] = useState("");
  const [to, setTo] = useState<"all" | "picked">("picked");
  const [history, setHistory] = useState<Msg[] | null>(null);
  const [busy, setBusy] = useState(false);
  const [msg, setMsg] = useState<{ ok: boolean; text: string } | null>(null);
  const loadHistory = useCallback(() => {
    api<{ data: Msg[] }>(`/aul/admin/courses/${c.id}/messages`, { withCompany: true }).then((r) => setHistory(r.data)).catch(() => setHistory([]));
  }, [c.id]);
  useEffect(() => { if (open) loadHistory(); }, [open, loadHistory]);
  const ids = Object.keys(picked).filter((k) => picked[k]);
  const send = async () => {
    setBusy(true);
    setMsg(null);
    try {
      const r = await api<{ data: { sent: number; without_account: number } }>(`/aul/admin/courses/${c.id}/messages`, {
        method: "POST", withCompany: true, body: { body, enrollment_ids: to === "picked" ? ids : null },
      });
      setMsg({ ok: true, text: `Mensaje enviado a ${r.data.sent} participante(s)${r.data.without_account ? `; ${r.data.without_account} sin cuenta en la app no lo recibe(n)` : ""}.` });
      setBody("");
      setPicked({});
      loadHistory();
    } catch (e) {
      setMsg({ ok: false, text: errorText(e) });
    } finally {
      setBusy(false);
    }
  };
  return (
    <section className="rounded-xl border border-line bg-surface">
      <div className="flex flex-wrap items-center gap-2 px-4 py-3">
        <Link href={`/m/aul/${c.id}`} className="min-w-0 flex-1 hover:text-brand"><span className="font-mono text-xs text-muted">{c.code}</span> <b>{c.title}</b></Link>
        <Chip tone="na">{c.enrolled} matriculado(s)</Chip>
        {c.can_grade && (c.to_grade > 0 ? <Link href="/m/aul/calificar"><Chip tone="amber">{c.to_grade} por calificar</Chip></Link> : <Chip tone="ok">Nada por calificar</Chip>)}
        <Chip tone={c.lagging.length ? "bad" : "ok"}>{c.lagging.length} rezagado(s)</Chip>
        <Button size="sm" variant="ghost" aria-expanded={open} onClick={() => setOpen(!open)}>{open ? "Ocultar" : "Ver rezagados y mensajes"}</Button>
      </div>
      {c.enrolled > 0 && (
        <dl className="grid grid-cols-2 gap-3 border-t border-line px-4 py-3 text-sm sm:grid-cols-3 lg:grid-cols-6">
          {([["Avance promedio", pc(c.avg_progress)], ["Completaron", `${c.passed} de ${c.enrolled}`], ["Aprobación", pc(c.pass_rate)], ["Aprobó al primer intento", pc(c.first_attempt_pass_rate)], ["Tiempo real promedio", hm(c.avg_active_seconds)], ["Sin empezar", String(c.not_started)]] as const)
            .map(([k, v]) => <div key={k}><dt className="text-xs text-muted">{k}</dt><dd className="font-semibold tabular-nums">{v}</dd></div>)}
        </dl>
      )}
      {open && (
        <div className="space-y-4 border-t border-line px-4 py-3 text-sm">
          <div className="space-y-2">
            <p className="font-semibold">Participantes rezagados <span className="font-normal text-muted">(sin actividad en {inactiveDays} días o más{startDays ? `; quien no empezó, en ${startDays}` : ""})</span></p>
            {c.lagging.length === 0 ? <p className="text-muted">Nadie está rezagado.</p> : (
              <ul className="divide-y divide-line rounded-lg border border-line">
                {c.lagging.map((l) => (
                  <li key={l.enrollment_id} className="flex flex-wrap items-center gap-3 px-3 py-2">
                    {c.can_message && !readOnly && <input type="checkbox" aria-label={`Elegir a ${l.name}`} checked={!!picked[l.enrollment_id]} onChange={(e) => setPicked({ ...picked, [l.enrollment_id]: e.target.checked })} />}
                    <span className="min-w-0 flex-1"><b>{l.name}</b><span className="block text-xs text-muted">Sin actividad hace {l.idle_days} día(s)</span></span>
                    <span className="w-28"><Bar pct={l.progress_pct} /><span className="text-xs tabular-nums">{Math.round(l.progress_pct)}%</span></span>
                  </li>
                ))}
              </ul>
            )}
          </div>
          <div className="space-y-2">
            <p className="font-semibold">Mensajes a los participantes</p>
            {!c.can_message ? <p className="rounded-lg bg-bg px-3 py-2 text-muted">No tienes el permiso «Enviar mensajes» en este curso. Lo da el administrador del aula en «Capacitadores».</p> : !readOnly && (
              <div className="space-y-2">
                <div role="radiogroup" aria-label="Destinatarios" className="flex flex-wrap gap-3">
                  <label className="flex items-center gap-1.5"><input type="radio" checked={to === "picked"} onChange={() => setTo("picked")} /> Rezagados elegidos ({ids.length})</label>
                  <label className="flex items-center gap-1.5"><input type="radio" checked={to === "all"} onChange={() => setTo("all")} /> Todos los participantes</label>
                </div>
                <textarea className="input min-h-20" maxLength={1000} placeholder="Escribe el mensaje: lo verán en su app o portal." value={body} onChange={(e) => setBody(e.target.value)} aria-label="Mensaje" />
                <Button variant="primary" icon="mail" loading={busy} disabled={!body.trim() || (to === "picked" && ids.length === 0)} onClick={send}>Enviar mensaje</Button>
              </div>
            )}
            {msg && <p className={msg.ok ? "text-ok" : "text-bad"}>{msg.text}</p>}
            {history && history.length > 0 && (
              <ul className="divide-y divide-line rounded-lg border border-line">
                {history.map((h, i) => (
                  <li key={i} className="px-3 py-2">
                    <span className="block text-xs text-muted">{new Date(h.at).toLocaleString("es-PE", { timeZone: "America/Lima", dateStyle: "short", timeStyle: "short" })} · {h.author ?? "—"} · {h.recipients} destinatario(s)</span>
                    {h.body}
                  </li>
                ))}
              </ul>
            )}
          </div>
        </div>
      )}
    </section>
  );
}
