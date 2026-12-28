"use client";

// Ficha de notificación al Ministerio de Trabajo (M-ACC, ESC-ACC-05): los campos del formulario oficial (D.S. 006-2022-TR) en su orden, con lo
// que ya está en el sistema. Lo que falta se completa aquí o en su pantalla; al terminar se registra que se notificó.

import Link from "next/link";
import { useCallback, useEffect, useMemo, useState } from "react";
import { Button } from "@/components/ui/Button";
import { Chip, PageHeader } from "@/components/ui/Display";
import { FormField } from "@/components/ui/Form";
import { api, type ApiError } from "@/lib/api";
import { downloadFile, records, recordsHref, toLocalInput, uploadFile } from "@/lib/records";
import { copyText, satOptions, shownValue, type SatField, type SatNotification, type SatSheetData } from "@/lib/satSheet";

type Values = Record<string, string | boolean | null>;
const day = (v: string) => new Date(v).toLocaleString("es-PE", { dateStyle: "medium", timeStyle: "short" });

export function SatSheet({ eventId }: { eventId: string }) {
  const [data, setData] = useState<SatSheetData | null>(null);
  const [person, setPerson] = useState<string | null>(null);
  const [draft, setDraft] = useState<Values>({});
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [msg, setMsg] = useState<{ ok: boolean; text: string } | null>(null);
  const [busy, setBusy] = useState(false);
  const [onlyMissing, setOnlyMissing] = useState(false);

  const load = useCallback(
    () => api<{ data: SatSheetData }>(`/acc/events/${eventId}/sat-sheet${person ? `?person=${person}` : ""}`, { withCompany: true })
      .then((r) => setData(r.data)).catch((e: ApiError) => setMsg({ ok: false, text: e.detail ?? e.title })),
    [eventId, person]);
  useEffect(() => { void load(); }, [load]);

  const dirty = Object.keys(draft).length > 0;
  useEffect(() => {
    if (!dirty) return;
    const warn = (e: BeforeUnloadEvent) => e.preventDefault();
    window.addEventListener("beforeunload", warn);
    return () => window.removeEventListener("beforeunload", warn);
  }, [dirty]);
  const missing = useMemo(() => new Set((data?.missing ?? []).map((m) => m.key)), [data]);

  if (!data) return msg ? <p role="alert" className="rounded-xl bg-bad-soft px-4 py-3 text-bad">{msg.text}</p> : <p className="text-muted">Cargando la ficha…</p>;

  const set = (f: SatField, v: string | boolean | null) => {
    setDraft((d) => {
      const next = { ...d, [f.key]: v };
      // Al cambiar un grupo se vacían sus subgrupos.
      let level = [f.key];
      while (level.length) {
        const kids = data.sections.flatMap((s) => s.fields).filter((x) => x.parent && level.includes(x.parent)).map((x) => x.key);
        kids.forEach((k) => { next[k] = null; });
        level = kids;
      }
      return next;
    });
    setErrors((e) => ({ ...e, [f.key]: "" }));
    setMsg(null);
  };
  const save = async () => {
    setBusy(true);
    setErrors({});
    try {
      const r = await api<{ data: SatSheetData }>(`/acc/events/${eventId}/sat-sheet`, { method: "PUT", withCompany: true, body: { person: data.person_id, values: draft } });
      setData(r.data);
      setDraft({});
      setMsg({ ok: true, text: r.data.missing.length ? `Guardado. ${r.data.missing.length === 1 ? "Falta 1 dato" : `Faltan ${r.data.missing.length} datos`}.` : "Guardado. La ficha está completa." });
    } catch (e) {
      const x = e as ApiError;
      setErrors(Object.fromEntries(Object.entries(x.errors ?? {}).map(([k, v]) => [k, v[0]])));
      setMsg({ ok: false, text: x.detail ?? x.title });
    } finally {
      setBusy(false);
    }
  };
  const jump = (key: string) => {
    setOnlyMissing(false);
    setTimeout(() => {
      const el = document.getElementById(`sat-${key}`);
      el?.scrollIntoView({ block: "center" });
      el?.querySelector<HTMLElement>("input, select, textarea")?.focus({ preventScroll: true });
    }, 0);
  };

  return (
    <div className="space-y-5">
      <PageHeader
        crumbs={[["Accidentes, incidentes y enfermedades", "/m/acc"], [data.event.code, recordsHref("ACC", "sst_events", { open: eventId })], ["Ficha para el Ministerio"]]}
        icon="file"
        title={`Ficha para el Ministerio · ${data.event.code}`}
        description={`Formulario N.° ${data.form.number}: ${data.form.title.toLowerCase()} (${data.form.norm}). Los datos van en el mismo orden que en el sistema del Ministerio (SAT).`}
        aside={
          <Button icon="download" disabled={dirty} title={dirty ? "Guarda los cambios para que salgan en el PDF" : undefined}
            onClick={() => downloadFile(`/acc/events/${eventId}/sat-sheet.pdf${data.person_id ? `?person=${data.person_id}` : ""}`, `ficha-mtpe-${data.event.code}.pdf`).catch((e: ApiError) => setMsg({ ok: false, text: e.detail ?? e.title }))}>
            Ver PDF
          </Button>
        }
      />

      <p className="rounded-xl border border-line bg-bg px-4 py-3 text-sm">
        {data.form.presented_by === "medical_center"
          ? "Este formulario lo presenta el centro médico que atendió a la persona. Completa tus datos y entrégale la ficha: el diagnóstico lo llena el centro y el sistema no lo guarda."
          : "Este formulario lo presenta el empleador. La ficha no se envía sola: copia los datos en el SAT del Ministerio y después registra aquí la notificación."}
      </p>

      {data.people.length > 1 && (
        <FormField label="Persona" hint="Cada persona lleva su propia ficha.">
          <select className="input sm:!w-96" value={data.person_id ?? ""} disabled={dirty} onChange={(e) => setPerson(e.target.value)}>
            {data.people.map((p) => <option key={p.id} value={p.id}>{p.name}{p.is_fatal ? " (fallecida)" : ""}</option>)}
          </select>
        </FormField>
      )}

      {data.missing.length ? (
        <section className="space-y-2 rounded-xl border border-amber-ink/40 bg-amber-soft px-4 py-3 text-sm" aria-label="Datos que faltan">
          <div className="flex flex-wrap items-center justify-between gap-2">
            <h2 className="font-semibold text-amber-ink">{data.missing.length === 1 ? "Falta 1 dato obligatorio" : `Faltan ${data.missing.length} datos obligatorios`}{["sent", "acknowledged"].includes(data.notification?.status ?? "") ? "" : " antes de notificar"}</h2>
            <label className="flex items-center gap-2"><input type="checkbox" checked={onlyMissing} onChange={(e) => setOnlyMissing(e.target.checked)} /> Ver solo lo que falta</label>
          </div>
          <ul className="grid gap-x-4 gap-y-1 sm:grid-cols-2">
            {data.missing.map((m) => (
              <li key={m.key ?? m.label}>
                {m.key && data.editable
                  ? <button type="button" className="text-left font-semibold text-brand-strong hover:underline" onClick={() => jump(m.key!)}>{m.n ? `${m.n}. ` : ""}{m.label}</button>
                  : <span className="font-semibold">{m.n ? `${m.n}. ` : ""}{m.label}</span>}
                {m.home && <> · <Link className="text-brand hover:underline" href={m.home.href}>{m.home.label}</Link></>}
              </li>
            ))}
          </ul>
        </section>
      ) : (
        <p className="rounded-xl bg-ok-soft px-4 py-3 text-sm font-semibold text-ok">La ficha tiene todos los datos obligatorios.</p>
      )}

      {data.notification && <Notify n={data.notification} canEdit={data.editable} onDone={load} />}
      {!data.editable && <p className="rounded-xl bg-na-soft px-4 py-3 text-sm text-muted">El evento está cerrado o descartado: la ficha solo se consulta.</p>}

      {data.sections.map((s) => {
        const fields = s.fields.filter((f) => !onlyMissing || missing.has(f.key) || f.key in draft);
        if (!fields.length) return null;
        const skipped = fields.length > 5 && fields.every((f) => !f.applies);
        return (
          <section key={s.title} className="rounded-xl border border-line bg-surface">
            <h2 className="rounded-t-xl border-b border-line bg-brand-soft px-4 py-2 text-sm font-bold text-brand-strong">{s.title}</h2>
            {skipped ? <p className="px-4 py-3 text-sm text-muted">No corresponde: ocurrió en las instalaciones del propio empleador.</p> : (
              <div className="divide-y divide-line">
                {fields.map((f) => <Row key={f.key} f={f} data={data} draft={draft} missing={missing.has(f.key)} error={errors[f.key]} onSet={set} />)}
              </div>
            )}
          </section>
        );
      })}

      {(dirty || msg) && (
        <div className="sticky bottom-3 z-10 flex flex-wrap items-center gap-3 rounded-xl border border-line bg-surface px-4 py-3 shadow-lg">
          <p role="status" className={`flex-1 text-sm ${msg ? (msg.ok ? "text-ok" : "text-bad") : "text-muted"}`}>{msg?.text ?? "Hay cambios sin guardar."}</p>
          {dirty && <Button onClick={() => { setDraft({}); setErrors({}); setMsg(null); }} disabled={busy}>Descartar</Button>}
          {dirty && <Button variant="primary" loading={busy} onClick={save}>Guardar ficha</Button>}
        </div>
      )}
    </div>
  );
}

function Row({ f, data, draft, missing, error, onSet }: { f: SatField; data: SatSheetData; draft: Values; missing: boolean; error?: string; onSet: (f: SatField, v: string | boolean | null) => void }) {
  const [copied, setCopied] = useState(false);
  const changed = f.key in draft;
  const options = f.type === "code" ? satOptions(f, data, draft) : [];
  // Un subgrupo aparece apenas se elige su grupo, aunque aún no se haya guardado.
  const applies = f.parent ? options.length > 0 : f.applies;
  const above = f.parent ? data.sections.flatMap((s) => s.fields).find((x) => x.key === f.parent) : undefined;
  const waiting = !!above && data.editable && !shownValue(above, draft);
  const locked = f.origin === "system" || f.private || !data.editable || !applies;
  const id = `sat-in-${f.key}`;
  const value = shownValue(f, draft);
  return (
    <div id={`sat-${f.key}`} className={`grid gap-2 px-4 py-2.5 text-sm sm:grid-cols-[3rem_minmax(0,2fr)_minmax(0,3fr)] ${missing && !changed ? "bg-amber-soft/60" : ""}`}>
      <span className="tabular-nums text-muted">{f.n}</span>
      <label htmlFor={locked ? undefined : id} className="font-semibold">{f.label}{missing && !changed && <span className="ml-2 text-xs font-bold text-amber-ink">Falta</span>}</label>
      <div className="min-w-0 space-y-1">
        <div className="flex items-start gap-2">
          <div className="min-w-0 flex-1">
            {locked ? (
              <span className={`whitespace-pre-wrap break-words ${f.text === null ? "text-muted" : ""}`}>
                {f.text ?? (!applies ? (waiting ? "Elige primero el grupo de arriba" : "No corresponde") : f.center ? "Lo llena el centro médico" : "—")}
              </span>
            ) : f.type === "code" ? (
              <select id={id} className="input" value={value} onChange={(e) => onSet(f, e.target.value || null)}>
                <option value="">Elige…</option>
                {options.map((o) => <option key={o.c} value={o.c}>{o.p && !f.parent ? "\u00a0\u00a0" : ""}{o.c} · {o.l}</option>)}
              </select>
            ) : f.type === "bool" ? (
              <select id={id} className="input" value={value} onChange={(e) => onSet(f, e.target.value === "" ? null : e.target.value === "yes")}>
                <option value="">Elige…</option><option value="yes">Sí</option><option value="no">No</option>
              </select>
            ) : f.type === "area" ? (
              <textarea id={id} className="input" rows={3} maxLength={2000} value={value} onChange={(e) => onSet(f, e.target.value || null)} />
            ) : (
              <input id={id} className="input" type={f.type === "date" || f.type === "time" ? f.type : f.type === "int" || f.type === "money" ? "number" : "text"}
                min={0} step={f.type === "money" ? "0.01" : undefined} maxLength={f.max ?? 300} value={value} onChange={(e) => onSet(f, e.target.value || null)} />
            )}
          </div>
          {f.text !== null && !changed && (
            <button type="button" className="shrink-0 rounded-md px-2 py-1 text-xs text-muted hover:bg-brand-soft hover:text-brand-strong" aria-label={`Copiar ${f.label}`}
              onClick={() => navigator.clipboard.writeText(copyText(f)).then(() => { setCopied(true); setTimeout(() => setCopied(false), 1500); })}>
              {copied ? "Copiado" : "Copiar"}
            </button>
          )}
        </div>
        {error && <p role="alert" className="text-xs font-medium text-bad">{error}</p>}
        {!changed && f.origin === "suggested" && <p className="text-xs text-muted">Propuesto por el sistema: revísalo.</p>}
        {f.home && applies && !f.private && (f.origin === "system" || missing) && (
          <p className="text-xs text-muted">{f.origin === "system" ? "Se corrige en" : "También se completa en"} <Link className="text-brand hover:underline" href={f.home.href}>{f.home.label}</Link></p>
        )}
      </div>
    </div>
  );
}

const isLate = (local: string) => !!local && new Date(local).getTime() < Date.now() - 10 * 60_000;

/** Registrar que se notificó: fecha, hora y número o constancia. Con eso el plazo deja de correr. */
function Notify({ n, canEdit, onDone }: { n: SatNotification; canEdit: boolean; onDone: () => void }) {
  const [open, setOpen] = useState(false);
  const [at, setAt] = useState("");
  const [number, setNumber] = useState("");
  const [reason, setReason] = useState("");
  const [file, setFile] = useState<File | null>(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  if (["sent", "acknowledged"].includes(n.status)) {
    return (
      <p className="flex flex-wrap items-center gap-2 rounded-xl border border-line px-4 py-3 text-sm">
        <Chip tone={n.notification_overdue ? "bad" : "ok"} dot>{n.notification_overdue ? "Notificada fuera de plazo" : "Notificada"}</Chip>
        {n.notified_at && day(n.notified_at)}{n.notification_number && ` · N.° ${n.notification_number}`}{n.has_receipt && " · con constancia adjunta"}{n.notified_by && ` · registró ${n.notified_by}`}
      </p>
    );
  }
  if (n.status === "not_required") return null;
  const late = n.deadline_at ? new Date(n.deadline_at).getTime() < Date.now() : false;
  const send = async () => {
    setBusy(true);
    setError(null);
    try {
      const receipt = file ? (await uploadFile(file, "ACC")).id : null;
      await records.update("ACC", "event_notifications", n.id, { status: "sent", channel: "sat_online", notification_number: number.trim() || null,
        ...(receipt ? { receipt_file_id: receipt } : {}), ...(at ? { notified_at: new Date(at).toISOString() } : {}), ...(isLate(at) ? { late_reason: reason.trim() } : {}) });
      setOpen(false);
      onDone();
    } catch (e) {
      const x = e as ApiError;
      setError(Object.values(x.errors ?? {})[0]?.[0] ?? x.detail ?? x.title);
    } finally {
      setBusy(false);
    }
  };
  return (
    <section className="space-y-3 rounded-xl border border-line px-4 py-3 text-sm">
      <div className="flex flex-wrap items-center gap-3">
        <p className={`flex-1 ${late ? "font-semibold text-bad" : ""}`}>{n.deadline_at ? `${late ? "El plazo para notificar venció el" : "Plazo para notificar:"} ${day(n.deadline_at)}.` : "Aún no se registra la notificación."}</p>
        {canEdit && !open && <Button variant="primary" onClick={() => { setAt(toLocalInput(new Date().toISOString())); setOpen(true); }}>Registrar notificación</Button>}
      </div>
      {open && (
        <div className="grid gap-4 sm:grid-cols-2">
          <FormField label="Fecha y hora de la notificación"><input className="input" type="datetime-local" value={at} max={toLocalInput(new Date().toISOString())} onChange={(e) => setAt(e.target.value)} /></FormField>
          <FormField label="N.° de la notificación (SAT)" hint="Escribe el número o adjunta la constancia."><input className="input" value={number} maxLength={100} onChange={(e) => setNumber(e.target.value)} /></FormField>
          <FormField label="Constancia"><input className="input" type="file" accept=".pdf,.jpg,.jpeg,.png" onChange={(e) => setFile(e.target.files?.[0] ?? null)} /></FormField>
          {isLate(at) && <FormField label="Motivo de registrarla después" hint="La fecha no es la de ahora."><textarea className="input" rows={2} maxLength={1000} value={reason} onChange={(e) => setReason(e.target.value)} /></FormField>}
          <div className="flex items-center gap-2 sm:col-span-2">
            <Button variant="primary" loading={busy} disabled={!at || (!number.trim() && !file)} onClick={send}>Guardar notificación</Button>
            <Button onClick={() => setOpen(false)} disabled={busy}>Cancelar</Button>
            {error && <p role="alert" className="text-bad">{error}</p>}
          </div>
        </div>
      )}
    </section>
  );
}
