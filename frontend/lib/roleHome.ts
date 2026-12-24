// Bloque «role» de /dsh/home (App\Modules\DSH\Services\RoleHome): lo que cada rol necesita ver hoy. Aquí están los tipos y
// las frases; los datos llegan ya recortados por permisos y sede. Un bloque en null no se muestra.

import { inWords } from "@/lib/today";

export type Person = { id: string; name: string; position: string | null; credential_id: string | null; state: "no" | "warn" | "ok" | "unknown" | "away"; notes: string[]; until: string | null };
type Exam = { id: string; name: string; exam: string; clinic: string | null; days: number | null };
type Appointment = { id: string; name: string; at: string; exam: string; attended: boolean };
export type Due = { days: number; total: number; can_create: boolean; items: { id: string; name: string; position: string | null; site: string | null; until: string | null }[] };
export type RouteStop = { kind: "permit_pending" | "permit_active" | "inspection" | "verify"; module: string; table: string; id: string; at: string | null; title: string; place: string | null; text: string | null; person: string | null; crew: number };

export type Crew = { id: string; name: string; position: string | null; ok: boolean; notes: string[] };
export type Paper = { id: string; name: string; state: "pending" | "observed" | "rejected" | "expired" | "expiring"; expires_on: string | null; comment: string | null };
export type LearnerCourse = {
  id: string; title: string; total: number; done: number; lessons_left: number; exams_left: number;
  next: { title: string; number: number; minutes: number | null; exam: boolean } | null;
  exam: { title: string; attempts_left: number | null; open: boolean; reason: string | null; waiting: boolean } | null; access_until: string | null;
};

/** Roles que no ven el tablero de la empresa: su inicio llega de /dsh/home/mine y solo trae lo suyo. */
export const OWN_HOME = ["contractor_admin", "trainer", "external_learner"];

export type RoleHomeData = { today: string } & (
  | { code: "area_lead"; people: { total: number; checked: number; counts: Partial<Record<Person["state"], number>>; items: Person[] } | null; talk: { id: string | null; topic: string | null; done: boolean; can_create: boolean } | null; week: { module: string; table: string; id: string; title: string; due: string }[] }
  | { code: "sst_supervisor"; route: RouteStop[]; blocked: { total: number; items: { id: string; name: string; credential_id: string; note: string; more: number }[] } | null; reports: { recent: number; unassigned: number } | null }
  | { code: "occupational_doctor"; appointments: Appointment[] | null; conclusions: { total: number; items: Exam[] } | null; returns: { id: string; name: string; back_on: string }[] | null; due: Due | null }
  | { code: "health_staff"; schedule: Due | null; certificates: { total: number; items: { id: string; name: string; starts_on: string; ends_on: string; received: boolean }[] } | null; appointments: Appointment[] | null; clinic: { total: number; items: Exam[] } | null }
  | { code: "contractor_admin"; name: string; principal: string | null; tomorrow: string; people: { total: number; checked: number; ready: number; items: Crew[] } | null; papers: Paper[] | null; insurance: { items: { kind: string; state: "missing" | "expired" | "expiring"; until: string | null }[]; blocks_entry: boolean } | null; contact: { name: string; role: string; email: string } | null }
  | { code: "trainer"; grading: { id: string; title: string; count: number }[] | null; classes: { id: string; title: string; on: string; at: string; place: string | null; people: number }[] | null; lagging: { days: number; courses: { id: string; title: string; names: string[]; total: number; can_message: boolean }[] } | null }
  | { code: "external_learner"; courses: LearnerCourse[] | null; certificates: { id: string; title: string; issued_on: string | null; expires_on: string | null; status: string }[] | null }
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
  if (d.code === "contractor_admin" && d.people && d.people.total > 0) {
    const { total, checked, ready, items } = d.people;
    if (checked < total) return { title: `Hola, ${first}. Revisa quién puede entrar mañana`, text: null };
    const out = items.filter((p) => !p.ok);
    const title = ready === total ? `${first}, mañana ${total === 1 ? "puede entrar tu trabajador" : `pueden entrar ${total === 2 ? "tus dos" : `tus ${inWords(total)}`} trabajadores`}`
      : ready === 0 ? `${first}, mañana nadie de tu gente puede entrar`
      : `${first}, mañana ${ready === 1 ? "puede entrar uno" : `pueden entrar ${inWords(ready)}`} de tus ${inWords(total)} trabajadores`;
    return { title, text: out.length === 0 ? "Todos tienen sus documentos al día." : out.length === 1 ? `A ${out[0].name.split(" ")[0]} le falta algo.` : `A ${people(out.length)} les falta algo.` };
  }
  if (d.code === "trainer" && d.classes?.length) {
    const c = d.classes[0];
    return { title: `${first}, ${onDay(c.on, d.today)} enseñas ${c.title}`, text: c.people > 0 ? `En la lista ${c.people === 1 ? "hay una persona" : `hay ${people(c.people)}`}.` : "Todavía no hay nadie en la lista." };
  }
  if (d.code === "external_learner" && d.courses?.length) {
    const c = d.courses[0];
    const parts = [c.lessons_left > 0 ? `${c.lessons_left === 1 ? "una lección" : `${inWords(c.lessons_left)} lecciones`}` : null, c.exams_left > 0 ? (c.exams_left === 1 ? "un examen" : `${inWords(c.exams_left)} exámenes`) : null].filter(Boolean);
    const left = c.lessons_left + c.exams_left;
    if (left === 0) return null;
    return { title: left <= 2 && c.done > 0 ? `Hola, ${first}. Te falta poco para terminar tu curso` : `Hola, ${first}. Sigue con tu curso`, text: `${left === 1 ? "Te queda" : "Te quedan"} ${parts.join(" y ")} en ${c.title}.` };
  }
  return null;
}

/** Alertas del tablero que el bloque del rol ya muestra con más detalle: no se repiten en «Lo que depende de ti». */
export const COVERED: Partial<Record<RoleHomeData["code"], string[]>> = {
  sst_supervisor: ["substandard_reports"],
  occupational_doctor: ["fitness_status"],
  health_staff: ["fitness_status"],
};
