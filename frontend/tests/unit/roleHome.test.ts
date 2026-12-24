import { describe, expect, it } from "vitest";
import { dayName, onDay, roleHeadline, type RoleHomeData } from "@/lib/roleHome";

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
});
