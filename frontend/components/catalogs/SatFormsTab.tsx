"use client";

// Formularios de notificación de accidentes del Ministerio de Trabajo (RN-ACC-16 y 17): el Dueño los cambia por versiones cuando sale una norma
// nueva. La ficha de las empresas y su PDF salen de la versión vigente; lo ya notificado conserva la suya.

import { useCallback, useEffect, useState } from "react";
import { Button } from "@/components/ui/Button";
import { confirmDialog } from "@/components/ui/Dialogs";
import { Chip, type ChipTone } from "@/components/ui/Display";
import { FormField as Field } from "@/components/ui/Form";
import { Modal } from "@/components/ui/Modal";
import { api, type ApiError } from "@/lib/api";
import { downloadFile } from "@/lib/records";
import {
  addField, editField, editForm, editOption, editSection, editTable, isAdded, moveField, newKey, removeField, STATE_LABELS, tableCodes, tableName, TYPE_LABELS,
  type FormContent, type FormDetail, type FormField, type FormReview, type FormVersion,
} from "@/lib/satForms";

const BASE = "/internal/catalogs/sat-forms";
const TONES: Record<FormVersion["state"], ChipTone> = { draft: "amber", current: "ok", scheduled: "brand", replaced: "na" };
const day = (v: string | null) => (v ? new Date(v.length === 10 ? `${v}T12:00:00` : v).toLocaleDateString("es-PE") : "—");
const errText = (e: unknown) => {
  const x = e as ApiError;
  return Object.values(x.errors ?? {})[0]?.[0] ?? x.detail ?? x.title ?? "No se pudo completar.";
};

export function SatFormsTab({ canEdit, onChanged }: { canEdit: boolean; onChanged: (msg: string) => void }) {
  const [data, setData] = useState<{ versions: FormVersion[]; review: FormReview } | null>(null);
  const [open, setOpen] = useState<string | null>(null);
  const [reviewing, setReviewing] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);

  const load = useCallback(() => api<{ data: { versions: FormVersion[]; review: FormReview } }>(BASE).then((r) => { setData(r.data); setError(null); }).catch((e) => setError(errText(e))), []);
  useEffect(() => { void load(); }, [load]);

  if (open) return <VersionEditor id={open} canEdit={canEdit} onChanged={onChanged} onBack={() => { setOpen(null); void load(); }} />;
  if (!data) return error ? <p role="alert" className="rounded-xl bg-bad-soft p-4 text-bad">{error}</p> : <p className="text-muted">Cargando los formularios…</p>;

  const draft = data.versions.find((v) => v.status === "draft");
  const create = async () => {
    setBusy(true);
    try {
      setOpen((await api<{ data: FormDetail }>(BASE, { method: "POST" })).data.id);
    } catch (e) {
      setError(errText(e));
    } finally {
      setBusy(false);
    }
  };
  const last = data.review.last;
  return (
    <div className="space-y-4">
      <section className={`flex flex-wrap items-center gap-3 rounded-xl border px-4 py-3 text-sm ${data.review.due ? "border-amber-ink/40 bg-amber-soft" : "border-line bg-surface"}`}>
        <div className="min-w-0 flex-1">
          <p className="font-semibold">{data.review.due ? "Toca revisar si salió una norma nueva" : `Próxima revisión de la norma: ${day(last!.next_review_on)}`}</p>
          <p className="text-muted">
            {last ? `Última revisión: ${day(last.reviewed_at)}${last.reviewed_by ? `, ${last.reviewed_by}` : ""}. ${last.outcome === "new_norm" ? "Había una norma nueva." : "Sin cambios."}${last.note ? ` ${last.note}` : ""}` : "Todavía no se ha registrado ninguna revisión."}
          </p>
        </div>
        {canEdit && <Button onClick={() => setReviewing(true)}>Registrar revisión</Button>}
      </section>

      <section className="rounded-xl border border-line bg-surface shadow-sm">
        <div className="flex flex-wrap items-center gap-3 border-b border-line px-4 py-3">
          <div className="min-w-0 flex-1">
            <h2 className="font-semibold">Versiones del formulario</h2>
            <p className="text-sm text-muted">La ficha de las empresas y su PDF salen de la versión vigente. Lo ya notificado conserva la suya.</p>
          </div>
          {canEdit && (draft ? <Button variant="primary" onClick={() => setOpen(draft.id)}>Continuar el borrador</Button> : <Button variant="primary" icon="plus" loading={busy} onClick={create}>Nueva versión</Button>)}
        </div>
        {error && <p role="alert" className="px-4 py-2 text-sm text-bad">{error}</p>}
        <ul className="divide-y divide-line">
          {data.versions.map((v) => (
            <li key={v.id} className="flex flex-wrap items-center gap-x-4 gap-y-2 px-4 py-3 text-sm">
              <Chip tone={TONES[v.state]} dot>{STATE_LABELS[v.state]}</Chip>
              <div className="min-w-0 flex-1">
                <p className="font-semibold">Versión {v.version_no} · {v.norm}</p>
                <p className="text-muted">
                  {v.valid_from ? `Rige desde el ${day(v.valid_from)}` : v.id === "base" ? "La que trae el sistema" : "Sin fecha de vigencia"}
                  {v.norm_published_on && ` · norma publicada el ${day(v.norm_published_on)}`}{v.published_by && ` · la publicó ${v.published_by}`}
                </p>
              </div>
              <Button size="sm" onClick={() => setOpen(v.id)}>{v.status === "draft" && canEdit ? "Editar" : "Ver"}</Button>
            </li>
          ))}
        </ul>
      </section>
      {reviewing && <ReviewModal onClose={() => setReviewing(false)} onDone={(msg) => { setReviewing(false); onChanged(msg); void load(); }} />}
    </div>
  );
}

function ReviewModal({ onClose, onDone }: { onClose: () => void; onDone: (msg: string) => void }) {
  const [outcome, setOutcome] = useState("no_change");
  const [months, setMonths] = useState("3");
  const [note, setNote] = useState("");
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const save = async () => {
    setBusy(true);
    try {
      await api(`${BASE}/reviews`, { method: "POST", body: { outcome, months: Number(months), note: note.trim() || null } });
      onDone(outcome === "new_norm" ? "Revisión registrada. Crea una versión nueva con los cambios." : "Revisión registrada.");
    } catch (e) {
      setError(errText(e));
      setBusy(false);
    }
  };
  return (
    <Modal title="Registrar revisión de la norma" subtitle="Busca en El Peruano o en la web del Ministerio si cambió el formulario." icon="file" size="sm" onClose={onClose}
      footer={<><Button onClick={onClose} disabled={busy}>Cancelar</Button><Button variant="primary" loading={busy} onClick={save}>Guardar</Button></>}>
      <div className="space-y-4">
        <Field label="Resultado">
          <select className="input" value={outcome} onChange={(e) => setOutcome(e.target.value)}><option value="no_change">No hay cambios</option><option value="new_norm">Hay una norma nueva</option></select>
        </Field>
        <Field label="Recordármelo en (meses)"><input className="input" type="number" min={1} max={24} value={months} onChange={(e) => setMonths(e.target.value)} /></Field>
        <Field label="Nota (opcional)"><textarea className="input" rows={2} maxLength={500} value={note} onChange={(e) => setNote(e.target.value)} /></Field>
        {error && <p role="alert" className="text-sm text-bad">{error}</p>}
      </div>
    </Modal>
  );
}

function VersionEditor({ id, canEdit, onChanged, onBack }: { id: string; canEdit: boolean; onChanged: (msg: string) => void; onBack: () => void }) {
  const [data, setData] = useState<FormDetail | null>(null);
  const [dirty, setDirty] = useState(false);
  const [part, setPart] = useState("1");
  const [adding, setAdding] = useState<number | null>(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

  const put = useCallback((d: FormDetail) => { setData(d); setDirty(false); setError(null); }, []);
  useEffect(() => { api<{ data: FormDetail }>(`${BASE}/${id}`).then((r) => put(r.data)).catch((e) => setError(errText(e))); }, [id, put]);
  useEffect(() => {
    if (!dirty) return;
    const warn = (e: BeforeUnloadEvent) => e.preventDefault();
    window.addEventListener("beforeunload", warn);
    return () => window.removeEventListener("beforeunload", warn);
  }, [dirty]);

  if (!data) return error ? <p role="alert" className="rounded-xl bg-bad-soft p-4 text-bad">{error}</p> : <p className="text-muted">Cargando la versión…</p>;
  const edit = canEdit && data.status === "draft";
  const change = (more: Partial<FormDetail>) => { setData({ ...data, ...more }); setDirty(true); };
  const content = data.content;
  const setContent = (c: FormContent) => change({ content: c });
  const back = async () => {
    if (!dirty || (await confirmDialog("¿Salir sin guardar? Se pierden los cambios de esta pantalla.", { confirmLabel: "Salir sin guardar", danger: true }))) onBack();
  };
  const save = async () => {
    const r = await api<{ data: FormDetail }>(`${BASE}/${id}`, { method: "PUT", body: { norm: data.norm, norm_published_on: data.norm_published_on || null, valid_from: data.valid_from || null, note: data.note || null, content } });
    put(r.data);
    return r.data;
  };
  const run = async (fn: () => Promise<void>) => {
    setBusy(true);
    setError(null);
    try { await fn(); } catch (e) { setError(errText(e)); } finally { setBusy(false); }
  };
  const publish = () => run(async () => {
    const d = dirty ? await save() : data;
    const when = d.valid_from ? `el ${day(d.valid_from)}` : "hoy";
    if (!(await confirmDialog(`¿Publicar la versión ${d.version_no}? Las fichas sin notificar de todas las empresas la usarán desde ${when}. Después de esa fecha no se edita.`, { confirmLabel: "Publicar" }))) return;
    await api(`${BASE}/${id}/publish`, { method: "POST" });
    onChanged(`Versión ${d.version_no} publicada.`);
    onBack();
  });
  const discard = () => run(async () => {
    if (!(await confirmDialog("¿Descartar el borrador? Se borran sus cambios y no se pueden recuperar.", { confirmLabel: "Descartar", danger: true }))) return;
    await api(`${BASE}/${id}`, { method: "DELETE" });
    onChanged("Borrador descartado.");
    onBack();
  });
  const unpublish = () => run(async () => {
    await api(`${BASE}/${id}/unpublish`, { method: "POST" });
    onChanged("La versión volvió a borrador.");
    onBack();
  });
  const scheduled = data.status === "published" && !!data.valid_from && data.valid_from > new Date().toLocaleDateString("en-CA", { timeZone: "America/Lima" });
  const form = content.forms[part];
  const codes = tableCodes(content);

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-center gap-2">
        <Button size="sm" icon="back" onClick={back}>Versiones</Button>
        <h2 className="min-w-0 flex-1 text-lg font-semibold">Versión {data.version_no} · {data.norm}</h2>
        {part !== "tables" && <Button size="sm" icon="download" disabled={dirty} title={dirty ? "Guarda para ver los cambios en el PDF" : undefined}
          onClick={() => downloadFile(`${BASE}/${id}/form.pdf?form=${part}`, `formulario-mtpe-${part}.pdf`).catch((e) => setError(errText(e)))}>Ver PDF</Button>}
        {edit && <Button size="sm" variant="danger-ghost" disabled={busy} onClick={discard}>Descartar borrador</Button>}
        {canEdit && scheduled && <Button size="sm" disabled={busy} onClick={unpublish}>Volver a borrador</Button>}
      </div>

      {edit ? (
        <section className="grid gap-4 rounded-xl border border-line bg-surface p-4 sm:grid-cols-2 xl:grid-cols-4">
          <Field label="Norma que lo aprueba"><input className="input" value={data.norm} maxLength={150} onChange={(e) => change({ norm: e.target.value })} /></Field>
          <Field label="Fecha de publicación"><input className="input" type="date" value={data.norm_published_on ?? ""} onChange={(e) => change({ norm_published_on: e.target.value || null })} /></Field>
          <Field label="Rige desde" hint="Vacío: desde que la publiques."><input className="input" type="date" value={data.valid_from ?? ""} onChange={(e) => change({ valid_from: e.target.value || null })} /></Field>
          <Field label="Nota (opcional)"><input className="input" value={data.note ?? ""} maxLength={500} onChange={(e) => change({ note: e.target.value })} /></Field>
        </section>
      ) : data.note && <p className="rounded-xl border border-line bg-surface px-4 py-3 text-sm">{data.note}</p>}

      {data.changes.length > 0 && (
        <details className="rounded-xl border border-line bg-surface px-4 py-3 text-sm">
          <summary className="cursor-pointer font-semibold">{data.changes.length === 1 ? "1 cambio" : `${data.changes.length} cambios`} frente a la versión anterior{dirty ? " (sin contar lo que falta guardar)" : ""}</summary>
          <ul className="mt-2 list-disc space-y-1 pl-5">{data.changes.map((c, i) => <li key={i}>{c}</li>)}</ul>
        </details>
      )}

      <div role="tablist" aria-label="Partes" className="flex flex-wrap gap-2">
        {[...Object.keys(content.forms).map((k) => [k, `Formulario ${k}`]), ["tables", "Listas de opciones"]].map(([k, l]) => (
          <button key={k} role="tab" aria-selected={part === k} onClick={() => setPart(k)} className={`rounded-lg border px-3 py-1.5 text-sm font-semibold ${part === k ? "border-brand bg-brand text-white" : "border-line bg-surface hover:border-brand"}`}>{l}</button>
        ))}
      </div>

      {part === "tables" ? <TablesEditor content={content} fixed={data.fixed.options} edit={edit} onChange={setContent} /> : (
        <>
          <section className="grid gap-4 rounded-xl border border-line bg-surface p-4 sm:grid-cols-2">
            <Field label="Título del formulario"><input className="input" value={form.title} disabled={!edit} maxLength={200} onChange={(e) => setContent(editForm(content, part, { title: e.target.value }))} /></Field>
            <Field label="Lo presenta">
              <select className="input" value={form.presented_by} disabled={!edit} onChange={(e) => setContent(editForm(content, part, { presented_by: e.target.value as "employer" }))}>
                <option value="employer">El empleador</option><option value="medical_center">El centro médico</option>
              </select>
            </Field>
          </section>
          {form.sections.map((s, i) => (
            <section key={i} className="rounded-xl border border-line bg-surface">
              <div className="flex flex-wrap items-center gap-2 rounded-t-xl border-b border-line bg-brand-soft px-4 py-2">
                {edit ? <input className="input min-w-0 flex-1 font-semibold" aria-label={`Título de la sección ${i + 1}`} value={s.title} maxLength={200} onChange={(e) => setContent(editSection(content, part, i, e.target.value))} />
                  : <h3 className="flex-1 text-sm font-bold text-brand-strong">{s.title}</h3>}
                {edit && <Button size="sm" icon="plus" onClick={() => setAdding(i)}>Agregar pregunta</Button>}
              </div>
              <ul className="divide-y divide-line">
                {s.fields.map((f, k) => (
                  <FieldRow key={f.key} f={f} content={content} edit={edit}
                    first={i === 0 && k === 0} last={i === form.sections.length - 1 && k === s.fields.length - 1}
                    removable={!data.fixed.fields[part].includes(f.key)}
                    onEdit={(more) => setContent(editField(content, part, i, f.key, more))}
                    onMove={(step) => setContent(moveField(content, part, i, f.key, step))}
                    onRemove={() => setContent(removeField(content, part, i, f.key))} />
                ))}
              </ul>
            </section>
          ))}
        </>
      )}

      {adding !== null && <AddField content={content} codes={codes} onClose={() => setAdding(null)} onAdd={(f, c) => { setContent(addField(c, part, adding, f)); setAdding(null); }} />}

      {(edit || error) && (
        <div className="sticky bottom-3 z-10 flex flex-wrap items-center gap-3 rounded-xl border border-line bg-surface px-4 py-3 shadow-lg">
          <p role="status" className={`min-w-0 basis-full text-sm sm:flex-1 sm:basis-0 ${error ? "text-bad" : "text-muted"}`}>{error ?? (dirty ? "Hay cambios sin guardar." : "Borrador guardado. Las empresas no lo ven hasta que lo publiques.")}</p>
          {edit && <Button loading={busy} disabled={!dirty} onClick={() => run(async () => { await save(); onChanged("Borrador guardado."); })}>Guardar borrador</Button>}
          {edit && <Button variant="primary" loading={busy} onClick={publish}>Publicar</Button>}
        </div>
      )}
    </div>
  );
}

const icon = "rounded-md border border-line px-2 py-1 text-xs font-semibold hover:border-brand disabled:opacity-40";

function FieldRow({ f, content, edit, first, last, removable, onEdit, onMove, onRemove }: {
  f: FormField; content: FormContent; edit: boolean; first: boolean; last: boolean; removable: boolean;
  onEdit: (more: Partial<FormField>) => void; onMove: (step: -1 | 1) => void; onRemove: () => void;
}) {
  const kind = `${TYPE_LABELS[f.type] ?? f.type}${f.table && content.tables[f.table] ? `: ${tableName(f.table, content.tables[f.table])}` : ""}`;
  return (
    <li className={`grid items-start gap-2 px-4 py-2.5 text-sm lg:grid-cols-[5rem_minmax(0,1fr)_auto] ${f.off ? "bg-na-soft/60" : ""}`}>
      {edit ? <input className="input" aria-label={`Número de «${f.label}»`} value={f.n} maxLength={8} onChange={(e) => onEdit({ n: e.target.value })} /> : <span className="tabular-nums text-muted">{f.n}</span>}
      <div className="min-w-0 space-y-1">
        {edit ? <input className="input" aria-label={`Texto de la pregunta ${f.n || f.label}`} value={f.label} maxLength={300} onChange={(e) => onEdit({ label: e.target.value })} /> : <p className={f.off ? "text-muted line-through" : "font-semibold"}>{f.label}</p>}
        <p className="text-xs text-muted">{kind}{f.center ? " · la llena el centro médico" : f.optional ? " · opcional" : " · obligatoria"}{isAdded(f) ? " · agregada: se llena a mano" : ""}{f.off ? " · oculta" : ""}</p>
      </div>
      {edit && (
        <div className="flex flex-wrap items-center gap-1.5">
          {!f.center && <label className="mr-2 flex items-center gap-1.5 text-xs"><input type="checkbox" checked={!f.optional} onChange={(e) => onEdit({ optional: !e.target.checked })} /> Obligatoria</label>}
          <button type="button" className={icon} disabled={first} aria-label={`Subir «${f.label}»`} onClick={() => onMove(-1)}>↑</button>
          <button type="button" className={icon} disabled={last} aria-label={`Bajar «${f.label}»`} onClick={() => onMove(1)}>↓</button>
          {removable ? <button type="button" className={`${icon} text-bad`} onClick={onRemove}>Quitar</button>
            : <button type="button" className={icon} onClick={() => onEdit({ off: !f.off })}>{f.off ? "Mostrar" : "Ocultar"}</button>}
        </div>
      )}
    </li>
  );
}

function AddField({ content, codes, onClose, onAdd }: { content: FormContent; codes: string[]; onClose: () => void; onAdd: (f: FormField, c: FormContent) => void }) {
  const [f, setF] = useState({ label: "", n: "", type: "text", table: "new", listName: "", options: "", required: true, center: false });
  const [error, setError] = useState<string | null>(null);
  const add = () => {
    if (!f.label.trim()) return setError("Escribe la pregunta.");
    let c = content;
    let table: string | undefined;
    if (f.type === "code") {
      table = f.table;
      if (table === "new") {
        const rows = f.options.split("\n").map((l) => l.trim()).filter(Boolean).map((l, i) => ({ c: String(i + 1), l }));
        if (!f.listName.trim() || !rows.length) return setError("Escribe el nombre de la lista y al menos una opción.");
        table = newKey("x");
        c = { ...content, tables: { ...content.tables, [table]: { name: f.listName.trim(), rows } } };
      }
    }
    onAdd({ key: newKey("x_"), n: f.n.trim(), label: f.label.trim(), type: f.type, ...(table ? { table } : {}), ...(f.required ? {} : { optional: true }), ...(f.center ? { center: true, private: true } : {}) }, c);
  };
  return (
    <Modal title="Agregar pregunta" subtitle="Se llena a mano en la ficha." icon="plus" onClose={onClose} footer={<><Button onClick={onClose}>Cancelar</Button><Button variant="primary" onClick={add}>Agregar</Button></>}>
      <div className="grid gap-4 sm:grid-cols-[1fr_7rem]">
        <Field label="Pregunta"><input className="input" autoFocus value={f.label} maxLength={300} onChange={(e) => setF({ ...f, label: e.target.value })} /></Field>
        <Field label="Número"><input className="input" value={f.n} maxLength={8} onChange={(e) => setF({ ...f, n: e.target.value })} /></Field>
        <div className="space-y-4 sm:col-span-2">
          <Field label="Tipo de respuesta"><select className="input" value={f.type} onChange={(e) => setF({ ...f, type: e.target.value })}>{Object.entries(TYPE_LABELS).map(([k, l]) => <option key={k} value={k}>{l}</option>)}</select></Field>
          {f.type === "code" && (
            <Field label="Lista"><select className="input" value={f.table} onChange={(e) => setF({ ...f, table: e.target.value })}><option value="new">Lista nueva</option>{codes.map((k) => <option key={k} value={k}>{tableName(k, content.tables[k])}</option>)}</select></Field>
          )}
          {f.type === "code" && f.table === "new" && (
            <>
              <Field label="Nombre de la lista"><input className="input" value={f.listName} maxLength={150} onChange={(e) => setF({ ...f, listName: e.target.value })} /></Field>
              <Field label="Opciones" hint="Una por línea. Llevan el código 1, 2, 3…; después puedes agregar más."><textarea className="input" rows={4} value={f.options} onChange={(e) => setF({ ...f, options: e.target.value })} /></Field>
            </>
          )}
          <label className="flex items-center gap-2 text-sm"><input type="checkbox" checked={f.required} onChange={(e) => setF({ ...f, required: e.target.checked })} /> Es obligatoria</label>
          <label className="flex items-start gap-2 text-sm"><input type="checkbox" className="mt-1" checked={f.center} onChange={(e) => setF({ ...f, center: e.target.checked })} /> <span>La llena el centro médico. Sale en blanco y el sistema no la guarda: úsalo para diagnósticos y datos de salud.</span></label>
          {error && <p role="alert" className="text-sm text-bad">{error}</p>}
        </div>
      </div>
    </Modal>
  );
}

function TablesEditor({ content, fixed, edit, onChange }: { content: FormContent; fixed: Record<string, number>; edit: boolean; onChange: (c: FormContent) => void }) {
  const codes = tableCodes(content);
  const [code, setCode] = useState(codes[0]);
  const t = content.tables[code];
  // Las opciones ya publicadas van primero y no se quitan; las de este borrador, al final.
  const published = fixed[code] ?? 0;
  const groups = t.rows.some((r) => r.p);
  return (
    <section className="space-y-3 rounded-xl border border-line bg-surface p-4">
      <div className="grid gap-4 sm:grid-cols-2">
        <Field label="Lista"><select className="input" value={code} onChange={(e) => setCode(e.target.value)}>{codes.map((k) => <option key={k} value={k}>{tableName(k, content.tables[k])}</option>)}</select></Field>
        <Field label="Nombre"><input className="input" value={t.name} disabled={!edit} maxLength={150} onChange={(e) => onChange(editTable(content, code, { name: e.target.value }))} /></Field>
      </div>
      <p className="text-sm text-muted">El código de una opción publicada no cambia porque hay fichas que lo usan. Si la norma cambia un código, oculta la opción y agrega otra.</p>
      <ul className="divide-y divide-line border-y border-line">
        {t.rows.map((r, i) => (
          <li key={i} className={`grid items-center gap-2 py-2 text-sm ${edit ? (groups ? "sm:grid-cols-[6rem_6rem_minmax(0,1fr)_auto]" : "sm:grid-cols-[6rem_minmax(0,1fr)_auto]") : "grid-cols-[4rem_minmax(0,1fr)]"} ${r.off ? "bg-na-soft/60" : ""}`}>
            {edit && i >= published ? <input className="input" aria-label="Código" value={r.c} maxLength={10} onChange={(e) => onChange(editOption(content, code, i, { c: e.target.value }))} /> : <span className="px-2 tabular-nums text-muted">{r.c}</span>}
            {edit && groups && (i < published ? <span className="text-xs text-muted">{r.p ? `del grupo ${r.p}` : "grupo"}</span>
              : <input className="input" aria-label="Grupo" placeholder="Grupo" value={r.p ?? ""} maxLength={10} onChange={(e) => onChange(editOption(content, code, i, { p: e.target.value || undefined }))} />)}
            {edit ? <input className="input" aria-label={`Texto de la opción ${r.c}`} value={r.l} maxLength={300} onChange={(e) => onChange(editOption(content, code, i, { l: e.target.value }))} /> : <span className={r.off ? "text-muted line-through" : r.p ? "pl-4" : ""}>{r.l}</span>}
            {edit && (i < published ? <button type="button" className={icon} aria-label={`${r.off ? "Mostrar" : "Ocultar"} ${r.l}`} onClick={() => onChange(editOption(content, code, i, { off: !r.off }))}>{r.off ? "Mostrar" : "Ocultar"}</button>
              : <button type="button" className={`${icon} text-bad`} onClick={() => onChange(editTable(content, code, { rows: t.rows.filter((_, k) => k !== i) }))}>Quitar</button>)}
          </li>
        ))}
      </ul>
      {edit && <Button size="sm" icon="plus" onClick={() => onChange(editTable(content, code, { rows: [...t.rows, { c: "", l: "" }] }))}>Agregar opción</Button>}
    </section>
  );
}
