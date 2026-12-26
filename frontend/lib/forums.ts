// Foros del aula: nombres, fechas y plazos que comparten la vista de quien participa y la de quien atiende (M-AUL SCR-AUL-27 a 30).

/** La base manda «2026-12-26 10:00:00+00»: se pasa al formato que entienden todos los navegadores. */
export const forumDate = (v: string): Date => new Date(v.replace(" ", "T").replace(/([+-]\d{2})$/, "$1:00"));

export const fmtWhen = (v: string | null | undefined): string =>
  v ? forumDate(v).toLocaleString("es-PE", { timeZone: "America/Lima", day: "2-digit", month: "2-digit", year: "numeric", hour: "2-digit", minute: "2-digit" }) : "—";

/** Tiempo que queda para responder: «Vence en 5 h», «Venció hace 2 días». */
export function dueText(due: string, now: Date = new Date()): { text: string; overdue: boolean; soon: boolean } {
  const min = Math.round((forumDate(due).getTime() - now.getTime()) / 60_000);
  const a = Math.abs(min);
  const span = a < 60 ? `${a} min` : a < 48 * 60 ? `${Math.floor(a / 60)} h` : `${Math.floor(a / 1440)} días`;
  return { text: min > 0 ? `Vence en ${span}` : `Venció hace ${span}`, overdue: min <= 0, soon: min > 0 && min <= 12 * 60 };
}

/** Fecha y hora de Lima para un campo datetime-local (el servidor la lee como hora de Lima). */
export const limaInput = (v: string | null | undefined): string =>
  v ? new Intl.DateTimeFormat("sv-SE", { timeZone: "America/Lima", year: "numeric", month: "2-digit", day: "2-digit", hour: "2-digit", minute: "2-digit" }).format(forumDate(v)).replace(" ", "T") : "";

export const FORUM_TYPE: Record<string, string> = { questions: "Consultas", general: "Conversación general", announcements: "Avisos", activity: "Actividad del curso" };
export const FORUM_STATUS: Record<string, [string, "ok" | "na" | "amber"]> = { draft: ["Borrador", "amber"], open: ["Abierto", "ok"], closed: ["Cerrado", "na"], archived: ["Archivado", "na"] };
export const MODERATION: Record<string, string> = { after: "Se publica y se puede ocultar después", before: "Cada mensaje espera aprobación", none: "Sin moderación: solo se oculta lo que reportan" };
export const POST_STATUS: Record<string, [string, "ok" | "amber" | "bad"]> = { published: ["Publicado", "ok"], pending: ["Esperando aprobación", "amber"], hidden: ["Oculto", "bad"], rejected: ["Rechazado", "bad"] };
export const REPORT_REASON: Record<string, string> = { offensive: "Es ofensivo", personal_data: "Muestra datos personales o de salud", off_topic: "Está fuera de tema", spam: "Es publicidad", other: "Otro motivo" };
export const AUTHOR_KIND: Record<string, string> = { trainer: "Capacitador", sst_manager: "Área de SST", other: "Administración", contractor_worker: "Contratista", external_learner: "Participante externo" };
