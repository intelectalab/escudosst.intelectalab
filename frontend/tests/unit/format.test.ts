// Formato de dinero, límites, periodos, fechas y estados (lo que se ve en tarjetas de plan y listas de registros).
import { describe, expect, it } from "vitest";
import { formatLimit, formatPrice, offeredMonths, periodLabel, periodsText } from "@/lib/plans";

type PlanSummary = Parameters<typeof periodsText>[0];
type RecordRow = Parameters<typeof displayValue>[1];
import { displayValue, statusTone, toLocalInput, validityTone } from "@/lib/records";

describe("dinero y límites de los planes", () => {
  it("precio en soles con dos decimales, o «Por definir» si el plan aún no tiene precio (RN-SUS-01)", () => {
    expect(formatPrice("1250")).toMatch(/^S\/ 1.?250[.,]00$/);
    expect(formatPrice("0")).toMatch(/^S\/ 0[.,]00$/);
    expect(formatPrice(null)).toBe("Por definir");
    expect(formatPrice("")).toBe("Por definir");
  });

  it("límite con unidad o «Sin límite»", () => {
    expect(formatLimit(null)).toBe("Sin límite");
    expect(formatLimit(50, "trabajadores")).toBe("50 trabajadores");
  });

  it("nombres de los periodos y lista de periodos que ofrece el plan", () => {
    expect([1, 3, 6, 12, 4].map(periodLabel)).toEqual(["Mensual", "Trimestral (cada 3 meses)", "Semestral (cada 6 meses)", "Anual", "Cada 4 meses"]);
    const plan = { billing_periods: ["annual", "monthly"], extra_periods: [{ months: 3 }, { months: 3 }] } as unknown as PlanSummary;
    expect(offeredMonths(plan)).toEqual([1, 3, 12]);
    expect(periodsText(plan)).toBe("mensual, trimestral y anual");
    expect(periodsText({ billing_periods: ["annual"], extra_periods: [] } as unknown as PlanSummary)).toBe("anual");
  });
});

describe("valores en las listas de registros", () => {
  const row: RecordRow = { id: "1", own: true, fecha: "2026-12-05", ok: true, estado: "open", resp: "u1", resp__label: "Ana Ríos", total: 1234.567, tags: ["a", "b"], reporter: "x", _reserved: ["reporter"] };

  it("fecha dd/mm/aaaa, sí/no, etiqueta de la referencia, número con separador y listas", () => {
    expect(displayValue({ name: "fecha", type: "date" } as never, row)).toBe("05/12/2026");
    expect(displayValue({ name: "ok", type: "bool" } as never, row)).toBe("Sí");
    expect(displayValue({ name: "resp", type: "ref" } as never, row)).toBe("Ana Ríos");
    expect(displayValue({ name: "total", type: "number" } as never, row)).toMatch(/^1.?234[.,]57$/);
    expect(displayValue({ name: "tags", type: "tags" } as never, row)).toBe("a, b");
    expect(displayValue({ name: "vacio", type: "text" } as never, row)).toBe("—");
  });

  it("opción por su nombre en español y dato reservado (RN-ACT-08) sin mostrar el valor", () => {
    const f = { name: "estado", type: "enum", options: [{ value: "open", label: "Abierta" }] };
    expect(displayValue(f as never, row)).toBe("Abierta");
    expect(displayValue({ name: "reporter", type: "text" } as never, row)).toBe("Reservado");
  });

  it("fecha y hora para el campo de fecha y hora del formulario (hora local)", () => {
    const d = new Date(2026, 11, 5, 8, 7);
    expect(toLocalInput(d.toISOString())).toBe("2026-12-05T08:07");
    expect(toLocalInput("no es fecha")).toBe("");
    expect(toLocalInput(null)).toBe("");
  });

  it("color del estado: vigente verde, vencido rojo, en curso ámbar, otro gris", () => {
    expect(statusTone("approved")).toBe("ok");
    expect(statusTone("expired")).toBe("bad");
    expect(statusTone("in_progress")).toBe("amber");
    expect(statusTone("archived")).toBe("na");
  });

  it("semáforo de vigencia del equipo de emergencia (vencido, por vencer a 15 días, vigente)", () => {
    const hoy = new Date(2026, 11, 16);
    expect(validityTone("emergency_equipment", "expires_on", "2026-12-15", hoy)).toEqual({ tone: "bad", label: "Vencido" });
    expect(validityTone("emergency_equipment", "expires_on", "2026-12-31", hoy)).toEqual({ tone: "amber", label: "Por vencer" });
    expect(validityTone("emergency_equipment", "expires_on", "2027-01-01", hoy)).toEqual({ tone: "ok", label: "Vigente" });
    expect(validityTone("workers", "expires_on", "2026-12-15", hoy)).toBeNull();
  });
});
