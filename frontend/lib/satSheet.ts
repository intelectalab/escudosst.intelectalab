// Ficha de notificación al MTPE (M-ACC, ESC-ACC-05): tipos y ayudas sin pantalla.

export type SatOption = { c: string; l: string; p?: string };
export type SatField = {
  n: string; key: string; label: string; type: "text" | "area" | "date" | "time" | "int" | "money" | "bool" | "code";
  table: string | null; parent: string | null; max: number | null; value: string | number | boolean | null; text: string | null;
  origin: "system" | "suggested" | "saved" | "empty"; applies: boolean; required: boolean; center: boolean; private: boolean;
  home: { label: string; href: string } | null;
};
export type SatSection = { title: string; fields: SatField[] };
export type SatNotification = {
  id: string; status: string; deadline_at: string | null; notified_at: string | null; notification_number: string | null;
  notification_overdue: boolean; has_receipt: boolean; notified_by: string | null;
};
export type SatSheetData = {
  event: { id: string; code: string; event_type: string; status: string };
  form: { number: number; title: string; presented_by: "employer" | "medical_center"; norm: string; version: number };
  editable: boolean; people: { id: string; name: string; is_fatal: boolean }[]; person_id: string | null;
  sections: SatSection[]; missing: { n: string | null; key: string | null; label: string; section: string; home: { label: string; href: string } | null }[];
  tables: Record<string, SatOption[]>; notification: SatNotification | null;
};

/** Eventos que se notifican al Ministerio de Trabajo y tienen ficha. */
export const SAT_EVENTS = ["fatal_accident", "dangerous_incident", "disabling_accident", "minor_accident", "occupational_disease"];

type Values = Record<string, string | boolean | null>;

/** Lo que se ve en el control: lo escrito y aún sin guardar, o el valor de la ficha. */
export const shownValue = (f: SatField, draft: Values): string => {
  const v = f.key in draft ? draft[f.key] : f.value;
  return v === null || v === undefined ? "" : typeof v === "boolean" ? (v ? "yes" : "no") : String(v);
};

/** Opciones de un campo de lista: las del nivel que toca. Un subgrupo depende de lo elegido arriba; las demás listas van completas. */
export function satOptions(f: SatField, sheet: SatSheetData, draft: Values): SatOption[] {
  const all = (f.table && sheet.tables[f.table]) || [];
  if (f.parent) {
    const parent = sheet.sections.flatMap((s) => s.fields).find((x) => x.key === f.parent);
    const code = parent ? shownValue(parent, draft) : "";
    return code ? all.filter((o) => o.p === code) : [];
  }
  // La tabla 9 (contratos) se elige completa: sus subniveles son la respuesta. Las tablas 14 y 15 tienen un campo por nivel.
  return f.table === "14" || f.table === "15" ? all.filter((o) => !o.p) : all;
}

/** Texto para copiar al SAT: las fechas y montos como se leen; de una lista, solo el nombre de la opción. */
export const copyText = (f: SatField): string => (f.text ?? "").replace(f.type === "code" ? /^\S+ · / : /^S\/ /, "");
