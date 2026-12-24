// Bloque «role» de /dsh/home (App\Modules\DSH\Services\RoleHome): lo que cada rol necesita ver hoy. Aquí están los tipos y
// las frases; los datos llegan ya recortados por permisos y sede. Un bloque en null no se muestra.

import { inWords } from "@/lib/today";

export type Person = { id: string; name: string; position: string | null; credential_id: string | null; state: "no" | "warn" | "ok" | "unknown" | "away"; notes: string[]; until: string | null };
type Exam = { id: string; name: string; exam: string; clinic: string | null; days: number | null };
type Appointment = { id: string; name: string; at: string; exam: string; attended: boolean };
export type Due = { days: number; total: number; can_create: boolean; items: { id: string; name: string; position: string | null; site: string | null; until: string | null }[] };
export type RouteStop = { kind: "permit_pending" | "permit_active" | "inspection" | "verify"; module: string; table: string; id: string; at: string | null; title: string; place: string | null; text: string | null; person: string | null; crew: number };

export type RoleHomeData = { today: string } & (
  | { code: "area_lead"; people: { total: number; checked: number; counts: Partial<Record<Person["state"], number>>; items: Person[] } | null; talk: { id: string | null; topic: string | null; done: boolean; can_create: boolean } | null; week: { module: string; table: string; id: string; title: string; due: string }[] }
  | { code: "sst_supervisor"; route: RouteStop[]; blocked: { total: number; items: { id: string; name: string; credential_id: string; note: string; more: number }[] } | null; reports: { recent: number; unassigned: number } | null }
  | { code: "occupational_doctor"; appointments: Appointment[] | null; conclusions: { total: number; items: Exam[] } | null; returns: { id: string; name: string; back_on: string }[] | null; due: Due | null }
  | { code: "health_staff"; schedule: Due | null; certificates: { total: number; items: { id: string; name: string; starts_on: string; ends_on: string; received: boolean }[] } | null; appointments: Appointment[] | null; clinic: { total: number; items: Exam[] } | null }
  | { code: "hr"; starters: { id: string; name: string; position: string | null; hire_on: string; missing: string[] }[] | null; absent: { total: number; items: { id: string; name: string; back_on: string }[] } | null; risst: { pending: number; recent: number; can_deliver: boolean } | null; sctr: { policy: { id: string; kind: string; ends_on: string; people: number } | null } | null }
);

const utc = (iso: string) => new Date(`${iso.slice(0, 10)}T00:00:00Z`);
/** «lunes 28» cerca de hoy; «6 de enero» si faltan más de siete días o ya pasó. */
export function dayName(iso: string, today: string): string {
  const diff = Math.round((utc(iso).getTime() - utc(today).getTime()) / 86_400_000);
  if (diff === 0) return "hoy";
  if (diff === 1) return "mañana";
  if (diff === -1) return "ayer";
  const near = diff > 1 && diff <= 7;
  return new Intl.DateTimeFormat("es-PE", near ? { weekday: "long", day: "numeric", timeZone: "UTC" } : { day: "numeric", month: "long", timeZone: "UTC" }).format(utc(iso)).replace(",", "");
}
/** «el lunes 28», pero «hoy», «mañana» y «ayer» sin artículo. */
export const onDay = (iso: string, today: string) => {
  const d = dayName(iso, today);
  return /^(hoy|mañana|ayer)$/.test(d) ? d : `el ${d}`;
};
export const people = (n: number) => `${inWords(n)} ${n === 1 ? "persona" : "personas"}`;
const cap = (s: string) => s.charAt(0).toUpperCase() + s.slice(1);

/** Titular propio del rol; null = usar el saludo general (no hay nada propio que decir hoy). */
export function roleHeadline(first: string, d: RoleHomeData): { title: string; text: string | null } | null {
  if (d.code === "area_lead" && d.people && d.people.total > 0) {
    const { total, checked, counts } = d.people;
    const ok = (counts.ok ?? 0) + (counts.warn ?? 0);
    const no = d.people.items.filter((p) => p.state === "no");
    // Con más personas de las que se comprueban en vivo no se afirma cuántas están listas.
    const text = checked < total ? null
      : ok === total ? (total === 1 ? "Está lista para trabajar." : "Todas están listas para trabajar.")
      : [ok > 0 ? `${cap(inWords(ok))} ${ok === 1 ? "está lista" : "están listas"}.` : null, no.length === 1 ? `${no[0].name} no puede trabajar todavía.` : no.length > 1 ? `${cap(inWords(no.length))} no pueden trabajar todavía.` : null].filter(Boolean).join(" ") || null;
    return { title: `Hola, ${first}. Tienes a ${people(total)} a tu cargo`, text };
  }
  if (d.code === "sst_supervisor" && d.route.length > 0) {
    const n = d.route.length;
    const permits = d.route.filter((r) => r.kind === "permit_pending").length;
    return { title: `Hola, ${first}. Hoy tienes ${inWords(n)} ${n === 1 ? "cosa" : "cosas"} en tu recorrido`, text: permits > 0 ? `Empieza por ${permits === 1 ? "el permiso que espera" : "los permisos que esperan"} autorización.` : null };
  }
  if (d.code === "occupational_doctor" && d.appointments?.length) {
    return { title: `Hola, ${first}. Hoy atiendes a ${people(d.appointments.length)}`, text: `La primera cita es a las ${d.appointments[0].at}.` };
  }
  if (d.code === "health_staff" && d.schedule && d.schedule.total > 0) {
    return { title: `Hola, ${first}. Te falta citar a ${people(d.schedule.total)}`, text: `No tienen aptitud vigente o les vence en los próximos ${d.schedule.days} días.` };
  }
  if (d.code === "hr" && d.starters?.length) {
    const next = d.starters[0].hire_on;
    const same = d.starters.filter((s) => s.hire_on === next);
    const missing = same.filter((s) => s.missing.length > 0);
    return {
      title: `Hola, ${first}. ${cap(people(same.length))} ${same.length === 1 ? "empieza" : "empiezan"} ${onDay(next, d.today)}`,
      text: missing.length === 0 ? "Tienen todo listo." : missing.length === 1 ? `A ${missing[0].name} todavía le falta algo para poder ingresar.` : `A ${people(missing.length)} todavía les falta algo para poder ingresar.`,
    };
  }
  return null;
}

/** Alertas del tablero que el bloque del rol ya muestra con más detalle: no se repiten en «Lo que depende de ti». */
export const COVERED: Partial<Record<RoleHomeData["code"], string[]>> = {
  sst_supervisor: ["substandard_reports"],
  occupational_doctor: ["fitness_status"],
  health_staff: ["fitness_status"],
};
