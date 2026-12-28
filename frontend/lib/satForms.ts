// Formularios del MTPE por versión (Catálogos globales › Formularios MTPE): tipos y cambios sobre el borrador, sin pantalla.

export type FormField = { key: string; n: string; label: string; type: string; table?: string; parent?: string; optional?: boolean; center?: boolean; private?: boolean; off?: boolean };
export type FormSection = { title: string; fields: FormField[] };
export type FormDef = { title: string; presented_by: "employer" | "medical_center"; sections: FormSection[] };
export type FormOption = { c: string; l: string; p?: string; off?: boolean };
export type FormTable = { name: string; rows: FormOption[] };
export type FormContent = { forms: Record<string, FormDef>; tables: Record<string, FormTable> };
export type FormVersion = {
  id: string; version_no: number; norm: string; norm_published_on: string | null; valid_from: string | null; effective_at: string | null; note: string | null;
  status: "draft" | "published"; state: "draft" | "current" | "scheduled" | "replaced"; published_at: string | null; published_by: string | null;
};
export type FormReview = { last: { reviewed_at: string; outcome: string; note: string | null; next_review_on: string; reviewed_by: string | null } | null; due: boolean };
export type FormDetail = Pick<FormVersion, "id" | "version_no" | "norm" | "norm_published_on" | "valid_from" | "note" | "status"> & { content: FormContent; changes: string[]; fixed: { fields: Record<string, string[]>; options: Record<string, number> } };

export const TYPE_LABELS: Record<string, string> = {
  text: "Texto corto", area: "Texto largo", int: "Número", money: "Monto en soles", date: "Fecha", time: "Hora", bool: "Sí o no", code: "Lista de opciones",
};
export const STATE_LABELS: Record<FormVersion["state"], string> = { draft: "Borrador", current: "Vigente", scheduled: "Programada", replaced: "Reemplazada" };

/** Clave nueva para una pregunta o una lista agregada. */
export const newKey = (prefix: "x_" | "x") => prefix + Math.random().toString(36).slice(2, 10).padEnd(6, "0");
export const isAdded = (f: FormField) => f.key.startsWith("x_");

const mapForm = (c: FormContent, form: string, fn: (f: FormDef) => FormDef): FormContent => ({ ...c, forms: { ...c.forms, [form]: fn(c.forms[form]) } });
const mapSection = (c: FormContent, form: string, i: number, fn: (s: FormSection) => FormSection) =>
  mapForm(c, form, (f) => ({ ...f, sections: f.sections.map((s, k) => (k === i ? fn(s) : s)) }));

export const editForm = (c: FormContent, form: string, more: Partial<FormDef>) => mapForm(c, form, (f) => ({ ...f, ...more }));
export const editSection = (c: FormContent, form: string, i: number, title: string) => mapSection(c, form, i, (s) => ({ ...s, title }));
export const editField = (c: FormContent, form: string, i: number, key: string, more: Partial<FormField>) =>
  mapSection(c, form, i, (s) => ({ ...s, fields: s.fields.map((f) => (f.key === key ? { ...f, ...more } : f)) }));
export const addField = (c: FormContent, form: string, i: number, field: FormField) => mapSection(c, form, i, (s) => ({ ...s, fields: [...s.fields, field] }));
export const removeField = (c: FormContent, form: string, i: number, key: string) => mapSection(c, form, i, (s) => ({ ...s, fields: s.fields.filter((f) => f.key !== key) }));

/** Mueve una pregunta un lugar; al llegar al borde pasa a la sección vecina. */
export function moveField(c: FormContent, form: string, i: number, key: string, step: -1 | 1): FormContent {
  const sections = c.forms[form].sections.map((s) => ({ ...s, fields: [...s.fields] }));
  const at = sections[i].fields.findIndex((f) => f.key === key);
  if (at < 0) return c;
  const [field] = sections[i].fields.splice(at, 1);
  const to = at + step;
  if (to >= 0 && to <= sections[i].fields.length) sections[i].fields.splice(to, 0, field);
  else {
    const next = sections[i + step];
    if (!next) return c;
    next.fields.splice(step < 0 ? next.fields.length : 0, 0, field);
  }
  return editForm(c, form, { sections });
}

export const editTable = (c: FormContent, code: string, more: Partial<FormTable>): FormContent => ({ ...c, tables: { ...c.tables, [code]: { ...c.tables[code], ...more } } });
export const editOption = (c: FormContent, code: string, at: number, more: Partial<FormOption>) =>
  editTable(c, code, { rows: c.tables[code].rows.map((r, k) => (k === at ? { ...r, ...more } : r)) });

/** Nombre de una lista con su número del decreto. */
export const tableName = (code: string, t: FormTable) => (code.startsWith("x") ? t.name : `Tabla ${code} · ${t.name}`);
/** Las listas en el orden del decreto; las agregadas, al final. */
export const tableCodes = (c: FormContent) => Object.keys(c.tables).sort((a, b) => Number(a.startsWith("x")) - Number(b.startsWith("x")) || a.localeCompare(b, "es", { numeric: true }));
