// Registros de los módulos SST (motor común del backend: /records/{módulo}/{tabla}).
// El backend describe cada tabla (campos, tipos, opciones y permisos) y esta app arma la pantalla.

import { htmlToText, isRichField } from "@/lib/richText";
import { api } from "./api";
import { createOrQueue, offlineOptions, updateOrQueue } from "./offline";

export type FieldType = "text" | "longtext" | "int" | "number" | "date" | "datetime" | "time" | "bool" | "enum" | "ref" | "refs" | "tags" | "json" | "source" | "file";

export type RecordField = {
  name: string;
  label: string;
  type: FieldType;
  required?: boolean;
  readonly?: boolean;
  encrypted?: boolean;
  list?: boolean;
  default?: string | number | boolean;
  max?: number;
  options?: { value: string; label: string; disabled?: boolean }[];
  ref?: string;
  item?: string;
  /** Qué se pone en el campo, en una frase. */
  help?: string;
  /** Si se deja vacío, el sistema lo genera. */
  auto?: boolean;
  /** Estados con los que puede empezar un registro nuevo; si hay uno solo, el campo no se muestra al crear. */
  start?: string[];
};

export type RecordResource = {
  table: string;
  /** Nombre corto para la pestaña. */
  tab: string;
  /** Para qué sirve el registro (de la ficha del módulo). */
  title: string;
  hybrid: boolean;
  immutable: boolean;
  label: string;
  /** Columnas de la lista en el orden del prototipo. */
  columns?: string[];
  /** Para qué sirve este registro, en palabras simples. */
  intro?: string | null;
  /** Se puede importar desde Excel con plantilla. */
  importable?: boolean;
  fields: RecordField[];
  can: { read: boolean; create: boolean; update: boolean; delete: boolean; export: boolean; approve?: boolean };
};

export type ModuleSchema = { module: string; mode: string | null; resources: RecordResource[] };

export type RecordRow = { id: string; own: boolean; updated_at?: string } & Record<string, unknown>;

export type RecordPage = { data: RecordRow[]; meta: { page: number; per_page: number; total: number; pages: number } };

const base = (code: string, table?: string) => `/records/${code.toUpperCase()}${table ? `/${table}` : ""}`;

export const records = {
  schema: (code: string) => api<ModuleSchema>(base(code), { withCompany: true }),
  list: (code: string, table: string, params: { q?: string; page?: number; filters?: Record<string, string>; exporting?: boolean }) => {
    const qs = new URLSearchParams();
    if (params.exporting) qs.set("export", "1");
    if (params.q) qs.set("q", params.q);
    if (params.page) qs.set("page", String(params.page));
    Object.entries(params.filters ?? {}).forEach(([k, v]) => v && qs.set(`f[${k}]`, v));
    return api<RecordPage>(`${base(code, table)}?${qs}`, { withCompany: true });
  },
  get: (code: string, table: string, id: string) => api<{ data: RecordRow }>(`${base(code, table)}/${id}`, { withCompany: true }),
  // Sin señal y con el complemento OFF, los registros de campo quedan en la cola del dispositivo (lib/offline.ts).
  // Con idempotencyKey (docs/08 §8), reintentar el mismo alta devuelve el registro ya creado en vez de duplicarlo.
  create: (code: string, table: string, body: Record<string, unknown>, idempotencyKey?: string) =>
    createOrQueue(table, () => api<{ data: RecordRow }>(base(code, table), { method: "POST", body, withCompany: true,
      ...(idempotencyKey ? { headers: { "Idempotency-Key": idempotencyKey } } : {}) }), body),
  // Con la versión del registro (baseVersion), una edición de campo sin señal queda en la cola (PETAR en campo, docs/16 §2).
  update: (code: string, table: string, id: string, body: Record<string, unknown>, baseVersion?: number | null) =>
    updateOrQueue(table, id, () => api<{ data: RecordRow }>(`${base(code, table)}/${id}`, { method: "PATCH", body, withCompany: true }), body, baseVersion),
  remove: (code: string, table: string, id: string) => api<void>(`${base(code, table)}/${id}`, { method: "DELETE", withCompany: true }),
  options: async (code: string, table: string, field: string, params: { q?: string; id?: string }, ref?: string) => {
    const qs = new URLSearchParams();
    if (params.q) qs.set("q", params.q);
    if (params.id) qs.set("id", params.id);
    try {
      return await api<{ data: { id: string; label: string }[] }>(`${base(code, table)}/options/${field}?${qs}`, { withCompany: true });
    } catch (e) {
      // Sin señal: trabajadores, plantillas y EPP salen del paquete guardado en el equipo (M-OFF SCR-OFF-02).
      if ((e as { status?: number }).status !== 0) throw e;
      const local = await offlineOptions(ref, field, params);
      if (!local) throw e;
      return local;
    }
  },
};

const pad = (n: number) => String(n).padStart(2, "0");

/** Campo que el servidor no muestra a este rol (llega vacío y listado en «_reserved»). */
export function isReserved(row: RecordRow | null | undefined, name: string): boolean {
  const r = row?._reserved;
  return Array.isArray(r) && r.includes(name);
}

/** Texto para mostrar un valor en la lista o en modo lectura. */
export function displayValue(f: RecordField, row: RecordRow): string {
  // RN-ACT-08: el servidor oculta la identidad de quien reporta a los roles que no son SST.
  if (isReserved(row, f.name)) return "Reservado";
  const v = row[f.name];
  if (v === null || v === undefined || v === "") return "—";
  // Texto con formato (editor tipo Word): en listas y búsquedas se muestra sin etiquetas.
  if (f.type === "longtext" && isRichField(f.name)) return htmlToText(String(v)) || "—";
  switch (f.type) {
    case "enum":
      return f.options?.find((o) => o.value === v)?.label ?? String(v);
    case "bool":
      return v ? "Sí" : "No";
    case "ref":
    case "file":
      return (row[`${f.name}__label`] as string) || "—";
    case "refs": {
      const l = row[`${f.name}__labels`] as { label: string }[] | null | undefined;
      return Array.isArray(l) && l.length ? l.map((x) => x.label).join(", ") : "—";
    }
    case "date": {
      const [y, m, d] = String(v).slice(0, 10).split("-");
      return `${d}/${m}/${y}`;
    }
    case "datetime": {
      const d = new Date(String(v));
      return Number.isNaN(d.getTime()) ? String(v) : `${pad(d.getDate())}/${pad(d.getMonth() + 1)}/${d.getFullYear()} ${pad(d.getHours())}:${pad(d.getMinutes())}`;
    }
    case "number":
      return Number(v).toLocaleString("es-PE", { maximumFractionDigits: 2 });
    case "tags":
      return Array.isArray(v) ? v.join(", ") : String(v);
    case "json":
      return Array.isArray(v) ? `${v.length} elemento(s)` : "Datos";
    default:
      return String(v);
  }
}

/** Valor de un <input type="datetime-local"> a partir de una fecha ISO. */
export function toLocalInput(v: unknown): string {
  if (!v) return "";
  const d = new Date(String(v));
  if (Number.isNaN(d.getTime())) return "";
  return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}T${pad(d.getHours())}:${pad(d.getMinutes())}`;
}

/** Tono del chip según el estado (verde vigente, ámbar en curso, rojo vencido, gris cerrado). */
export function statusTone(value: string): "ok" | "na" | "amber" | "brand" | "bad" {
  if (/^(active|approved|completed|valid|done|closed_ok|published|in_force|current|effective|fit|compliant|accredited|signed|paid|delivered|executed|met|operational|complete|enabled)$/.test(value)) return "ok";
  if (/^(overdue|expired|rejected|cancelled|failed|unfit|non_compliant|suspended|blocked|terminated|critical|high|very_high|out_of_service|expired_items|not_enabled)$/.test(value)) return "bad";
  if (/^(in_progress|pending|pending_management|scheduled|draft|under_review|open|planned|on_leave|partial|medium|requested|submitted|observed|incomplete|expiring|result_registered|results_loaded)$/.test(value)) return "amber";
  return "na";
}

/** Días antes del vencimiento en que una fecha de equipo de emergencia pasa a «por vencer» (valor por defecto de equipment_due_notice_days). */
export const EQE_DUE_NOTICE_DAYS = 15;
/** Fechas de vigencia que llevan semáforo en la lista (M-EQE SCR-EQE-01: recarga, prueba, inspección mensual, mantenimiento, vencimiento). */
const VALIDITY_DATES: Record<string, string[]> = {
  emergency_equipment: ["next_recharge_on", "next_hydrostatic_test_on", "next_inspection_on", "next_maintenance_on", "expires_on"],
  first_aid_kit_items: ["expires_on"],
};

/** Semáforo de vigencia de una fecha: vencido (rojo), por vencer (ámbar) o vigente (verde); null si la columna no lleva semáforo. */
export function validityTone(table: string, field: string, value: unknown, today: Date = new Date()): { tone: "ok" | "amber" | "bad"; label: string } | null {
  if (!VALIDITY_DATES[table]?.includes(field) || !value) return null;
  const [y, m, d] = String(value).slice(0, 10).split("-").map(Number);
  if (!y || !m || !d) return null;
  const t0 = Date.UTC(today.getFullYear(), today.getMonth(), today.getDate());
  const days = Math.round((Date.UTC(y, m - 1, d) - t0) / 86400000);
  if (days < 0) return { tone: "bad", label: "Vencido" };
  if (days <= EQE_DUE_NOTICE_DAYS) return { tone: "amber", label: "Por vencer" };
  return { tone: "ok", label: "Vigente" };
}

export type TraceNode = { module: string; table: string; tab: string; id: string; label: string; via: string };
export type TraceGroup = { module: string; table: string; tab: string; count: number; filter: Record<string, string> };

/** Trazabilidad de un registro: de dónde viene y qué generó (en cualquier módulo). */
export const traceOf = (code: string, table: string, id: string) =>
  api<{ data: { parents: TraceNode[]; children: TraceGroup[] } }>(`/records/${code.toUpperCase()}/${table}/${id}/trace`, { withCompany: true });

/** Enlace a una lista filtrada o a un registro de cualquier módulo. */
export function recordsHref(module: string, table: string, opts: { filters?: Record<string, string>; open?: string } = {}): string {
  const q = new URLSearchParams({ t: table });
  Object.entries(opts.filters ?? {}).forEach(([k, v]) => q.set(`f[${k}]`, v));
  if (opts.open) q.set("open", opts.open);
  return `/m/${module.toLowerCase()}?${q}`;
}

/** Descarga un archivo de la API (Excel, PDF) con la sesión y la empresa activas. */
export async function downloadFile(path: string, filename: string, extraHeaders: Record<string, string> = {}, post?: unknown) {
  const { session } = await import("./session");
  const { API_URL, ApiError } = await import("./api");
  const headers: Record<string, string> = { Accept: "*/*" };
  const token = session.getToken();
  const company = session.getCompanyId();
  if (token) headers.Authorization = `Bearer ${token}`;
  if (company) headers["X-Company-Id"] = company;
  Object.assign(headers, extraHeaders);
  if (post !== undefined) headers["Content-Type"] = "application/json";
  const init = post === undefined ? { headers } : { method: "POST", headers, body: JSON.stringify(post) };
  // Un adjunto médico de /files pide la clave médica (401 reauth_required): se pide en una ventana y se repite la descarga.
  const res = path.startsWith("/files/")
    ? await (await import("@/components/modules/MedicalGate")).fetchMedicalAware(`${API_URL}/api/v1${path}`, init)
    : await fetch(`${API_URL}/api/v1${path}`, init);
  if (!res.ok) {
    const data = await res.json().catch(() => ({}));
    throw new ApiError(res.status, data.type ?? "error", data.title ?? "Error", data.detail ?? Object.values((data.errors ?? {}) as Record<string, string[]>)[0]?.[0]);
  }
  const blob = await res.blob();
  // Un PDF se ve primero en la vista previa del sistema, con su botón «Descargar PDF»; los demás archivos bajan directo.
  if (blob.type.includes("application/pdf") || (/\.pdf$/i.test(filename) && !blob.type.startsWith("image/"))) {
    const { openPdfPreview } = await import("@/components/DocumentPreview");
    const name = /\.pdf$/i.test(filename) ? filename : `${filename}.pdf`;
    const title = name.replace(/\.pdf$/i, "").replace(/[-_]+/g, " ");
    openPdfPreview(blob, name, title.charAt(0).toUpperCase() + title.slice(1));
    return;
  }
  const url = URL.createObjectURL(blob);
  const a = document.createElement("a");
  a.href = url;
  a.download = filename;
  a.click();
  URL.revokeObjectURL(url);
}

/** Sube un archivo de la empresa; devuelve su id para guardarlo en el campo. */
export async function uploadFile(file: File, module?: string): Promise<{ id: string; original_name: string }> {
  const { session } = await import("./session");
  const { API_URL, ApiError } = await import("./api");
  const body = new FormData();
  body.append("file", file);
  if (module) body.append("module", module);
  const headers: Record<string, string> = { Accept: "application/json" };
  const token = session.getToken();
  const company = session.getCompanyId();
  if (token) headers.Authorization = `Bearer ${token}`;
  if (company) headers["X-Company-Id"] = company;
  const res = await fetch(`${API_URL}/api/v1/files`, { method: "POST", headers, body });
  const data = await res.json().catch(() => ({}));
  if (!res.ok) throw new ApiError(res.status, data.type ?? "error", data.title ?? "Error", data.detail, data.errors);
  return data.data;
}
