import { describe, expect, it } from "vitest";
import { byUrgency, coveredBy, dayName, onDay, roleHeadline, roleTasks, type Client, type RoleHomeData } from "@/lib/roleHome";

const today = "2026-12-23";
const person = (name: string, state: "ok" | "no" | "warn" | "unknown") => ({ id: name, name, position: null, credential_id: null, state, notes: [], until: null });

describe("inicio por rol", () => {
  it("nombra los días cercanos y pone la fecha a los lejanos", () => {
    expect(dayName("2026-12-23", today)).toBe("hoy");
    expect(onDay("2026-12-24", today)).toBe("mañana");
    expect(onDay("2026-12-28", today)).toBe("el lunes 28");
    expect(onDay("2027-01-06", today)).toBe("el 6 de enero");
    expect(onDay("2026-12-10", today)).toBe("el 10 de diciembre");
  });
  it("al jefe de área le dice cuántos están listos, salvo que no se haya comprobado a todos", () => {
    const d = (total: number): RoleHomeData => ({ code: "area_lead", today, talk: null, week: [], people: { total, checked: 3, counts: { ok: 1, warn: 1, no: 1 }, items: [person("Luis Quispe", "no"), person("Elena", "warn"), person("Ana", "ok")] } });
    expect(roleHeadline("Rosa", d(3))).toEqual({ title: "Hola, Rosa. Tienes a tres personas a tu cargo", text: "Dos están listas. Luis Quispe no puede trabajar todavía." });
    expect(roleHeadline("Rosa", d(90))?.text).toBeNull();
  });
  it("a Recursos Humanos le habla del ingreso más próximo", () => {
    const s = (name: string, hire_on: string, missing: string[]) => ({ id: name, name, position: null, hire_on, missing });
    const d: RoleHomeData = { code: "hr", today, absent: null, risst: null, sctr: null, starters: [s("Mario Vega", "2026-12-28", ["Inducción"]), s("Lucía Paz", "2026-12-28", []), s("Otro", "2027-01-04", [])] };
    expect(roleHeadline("Patricia", d)).toEqual({ title: "Hola, Patricia. Dos personas empiezan el lunes 28", text: "A Mario Vega todavía le falta algo para poder ingresar." });
  });
  it("sin nada propio que decir usa el saludo general", () => {
    expect(roleHeadline("Diana", { code: "sst_supervisor", today, route: [], blocked: null, reports: null })).toBeNull();
    expect(roleHeadline("Sandra", { code: "occupational_doctor", today, appointments: [], conclusions: null, returns: null, due: null })).toBeNull();
  });
  it("al contratista le dice cuántos de los suyos pueden entrar mañana", () => {
    const crew = (name: string, ok: boolean) => ({ id: name, name, position: null, ok, notes: ok ? [] : ["Inducción"] });
    const d = (items: ReturnType<typeof crew>[], total = items.length): RoleHomeData => ({ code: "contractor_admin", today, tomorrow: "2026-12-24", name: "Montajes", principal: "Andes", papers: null, insurance: null, contact: null,
      people: { total, checked: items.length, ready: items.filter((x) => x.ok).length, items } });
    expect(roleHeadline("Óscar", d([crew("Iván Choque", false), crew("Raúl", true), crew("Jaime", true)]))).toEqual({ title: "Óscar, mañana pueden entrar dos de tus tres trabajadores", text: "A Iván le falta algo." });
    expect(roleHeadline("Óscar", d([crew("Iván Choque", false)]))?.title).toBe("Óscar, mañana nadie de tu gente puede entrar");
    expect(roleHeadline("Óscar", d([crew("Raúl", true)], 90))?.title).toBe("Hola, Óscar. Revisa quién puede entrar mañana");
  });
  it("al participante le dice cuánto le falta", () => {
    const d: RoleHomeData = { code: "external_learner", today, certificates: [], courses: [{ id: "1", title: "Primeros auxilios", total: 8, done: 6, lessons_left: 1, exams_left: 1, next: null, exam: null, access_until: null }] };
    expect(roleHeadline("Sofía", d)).toEqual({ title: "Hola, Sofía. Te falta poco para terminar tu curso", text: "Te quedan una lección y un examen en Primeros auxilios." });
  });
  it("a Gerencia le dice si alguien salió lastimado y cuántas decisiones la esperan", () => {
    const d = (injured: number | null): RoleHomeData => ({ code: "management", today, attention: null, status: { injured, year: null, fit: null } });
    expect(roleHeadline("Jorge", d(0), 2)).toEqual({ title: "Jorge, este mes nadie salió lastimado", text: "Hay dos decisiones que te esperan." });
    expect(roleHeadline("Jorge", d(1))?.title).toBe("Jorge, este mes una persona salió lastimada");
    // Sin acceso a los accidentes no se afirma nada.
    expect(roleHeadline("Jorge", d(null))).toBeNull();
  });
  it("al Jefe de SST le nombra a la persona y no repite esa alerta", () => {
    const who = (name: string, until: string | null) => ({ id: name, name, position: null, site: null, until });
    const base = { code: "sst_manager" as const, today, areas: null };
    const d: RoleHomeData = { ...base, due: { days: 30, total: 3, can_create: true, items: [who("Luis Quispe", "2026-12-28")] }, report: { id: "r", text: "Cable pelado", name: null, area: "Almacén", on: today, photo: true, total: 3 } };
    expect(roleTasks(d).map((t) => t.title)).toEqual(["Luis Quispe y dos personas más necesitan su examen médico", "Alguien avisó en Almacén: Cable pelado"]);
    expect(roleTasks(d)[1].text).toBe("Lo envió con foto. Está esperando tu respuesta. Hay otros dos avisos sin responder.");
    expect(coveredBy(d)).toEqual(["fitness_status", "substandard_reports"]);
    // Si no hay tarea con nombre, la alerta general se conserva.
    expect(coveredBy({ ...base, due: { days: 30, total: 0, can_create: true, items: [] }, report: null })).toEqual([]);
  });
  it("a la consultora le ordena los clientes: primero lo atrasado", () => {
    const alert = (table: string, tone: "bad" | "amber") => ({ module: "X", tone, count: 1, text: "", link: { module: "X", table, filters: {} } });
    const c = (name: string, alerts: Client["alerts"]): Client => ({ company_id: name, name, is_active: false, alerts });
    const clients = [c("Bien", []), c("Por vencer", [alert("sctr_policies", "amber")]), c("Atrasada", [alert("inspections", "bad")])];
    expect(byUrgency(clients).map((x) => x.name)).toEqual(["Atrasada", "Por vencer", "Bien"]);
    expect(roleHeadline("Renzo", { code: "consultant", today, clients })).toEqual({ title: "Renzo, dos de tus clientes te necesitan hoy", text: "El otro va bien." });
  });
  it("al Comité le dice cuándo es la reunión", () => {
    const d: RoleHomeData = { code: "committee_member", today, agreements: null, meeting: { id: "m", committee: "Comité", type: "ordinary", on: "2026-12-29", at: "10:00", place: null, virtual: false, topics: ["A", "B"], proposed: [], absent: [], my_absence: false, members: 6, can_reply: true } };
    expect(roleHeadline("Elena", d)).toEqual({ title: "Elena, la reunión del Comité es el martes 29", text: "Hay dos temas por tratar." });
  });
  it("al capacitador le dice qué enseña y cuándo", () => {
    const d: RoleHomeData = { code: "trainer", today, grading: [], lagging: null, classes: [{ id: "1", title: "Trabajo en altura", on: "2026-12-28", at: "08:00", place: "Lurín", people: 14 }] };
    expect(roleHeadline("Miguel", d)?.title).toBe("Miguel, el lunes 28 enseñas Trabajo en altura");
  });
});
