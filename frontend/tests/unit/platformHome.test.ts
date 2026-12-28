import { describe, expect, it } from "vitest";
import { platformHeadline, platformTasks, waiting, type PlatformHome } from "@/lib/platformHome";

const now = new Date("2026-12-24T12:00:00Z").getTime();
const empty: PlatformHome = { setup: null, requests: null, payments: null, late: null, idle: null, trials: null, month: null, tickets: null, topics: null };
const list = <T,>(...items: T[]) => ({ total: items.length, items });

describe("inicio del panel", () => {
  it("dice cuánto lleva esperando cada persona", () => {
    expect(waiting("2026-12-24T11:20:00Z", now)).toBe("Hace 40 minutos");
    expect(waiting("2026-12-24T10:00:00Z", now)).toBe("Hace 2 horas");
    expect(waiting("2026-12-23T11:00:00Z", now)).toBe("Hace un día");
  });
  it("al Dueño le ordena: pagos, solicitudes, atrasos y quien dejó de entrar", () => {
    const d: PlatformHome = { ...empty,
      requests: list({ id: "1", type: "quote" as const, name: "Clínica Santa Rosa", plan: "Corporativo", headcount: 140, at: "2026-12-23T11:00:00Z" }),
      payments: list({ id: "2", name: "AgroExport", at: "2026-12-24T10:00:00Z" }),
      idle: { ...list({ account_id: "a", name: "Imprenta Lux", plan: "Profesional", trial: false, phone: null, days: 20 }), after_days: 14 } };
    expect(platformTasks(d, false, now).map((t) => t.title)).toEqual(["AgroExport envió su constancia de pago", "Clínica Santa Rosa quiere el plan Corporativo", "Imprenta Lux no entra hace 20 días"]);
    expect(platformHeadline("Marcela", d, false, now)).toEqual({ title: "Marcela, dos solicitudes esperan tu respuesta", text: "Una empresa dejó de entrar y podría irse." });
  });
  it("a un rol que no atiende solicitudes solo lo saluda, y a quien no prepara cotizaciones lo lleva a la solicitud", () => {
    expect(platformHeadline("Rosa", empty, false, now)).toEqual({ title: "Hola, Rosa", text: "Elige en el menú con qué quieres empezar." });
    const d: PlatformHome = { ...empty, requests: list({ id: "1", type: "quote" as const, name: "Andes", plan: null, headcount: null, at: "2026-12-24T10:00:00Z" }) };
    expect(platformTasks(d, false, now, false)[0].href).toBe("/plataforma/sitio/solicitudes");
    expect(platformTasks(d, false, now, true)[0].href).toBe("/plataforma/sitio/cotizaciones/nueva?solicitud=1");
  });
  it("a Soporte le dice quién espera más", () => {
    const d: PlatformHome = { ...empty, tickets: list({ id: "1", topic: "question", subject: "Excel", person: "Patricia", name: "Andes", at: "2026-12-24T10:00:00Z" }, { id: "2", topic: "problem", subject: "Logo", person: "Renzo", name: "Prevencia", at: "2026-12-24T11:20:00Z" }) };
    expect(platformHeadline("Iván", d, true, now)).toEqual({ title: "Iván, dos personas esperan ayuda", text: "La que más espera es Patricia, desde hace 2 horas." });
    expect(platformHeadline("Iván", empty, true, now).title).toBe("Hola, Iván. Nadie espera ayuda ahora");
  });
});
