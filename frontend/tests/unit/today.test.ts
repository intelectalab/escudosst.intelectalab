import { describe, expect, it } from "vitest";
import { firstName, headline, phraseOf, shortcutLabel, shortcutsFor } from "@/lib/today";

const alert = (table: string, text: string, count = 1) => ({ module: "X", tone: "amber" as const, count, text, link: { table } });

describe("inicio por persona", () => {
  it("saluda por el nombre, sin el título profesional", () => {
    expect(firstName("Dra. Verónica Palomino")).toBe("Verónica");
    expect(firstName("Carla Mendoza Ríos")).toBe("Carla");
  });
  it("dice cuántas cosas hay por atender", () => {
    expect(headline("Carla", null)).toBe("Hola, Carla");
    expect(headline("Carla", 0)).toBe("Hola, Carla. Hoy no tienes pendientes");
    expect(headline("Carla", 1)).toBe("Hola, Carla. Hoy tienes una cosa por atender");
    expect(headline("Carla", 3)).toBe("Hola, Carla. Hoy tienes tres cosas por atender");
  });
  it("distingue las dos alertas de IPERC y no pierde una alerta sin frase", () => {
    expect(phraseOf(alert("iperc_matrices", "matrices IPERC con revisión vencida")).action).toBe("Revisar");
    expect(phraseOf(alert("iperc_matrices", "matrices IPERC sin versión aprobada")).action).toBe("Terminar y aprobar");
    expect(phraseOf(alert("tabla_nueva", "cosas nuevas")).many(4)).toBe("4 · cosas nuevas");
  });
  it("ofrece solo lo que el rol puede abrir, con el verbo que le toca", () => {
    expect(shortcutsFor("sst_manager", (c) => c !== "ACC")).not.toContain("ACC");
    expect(shortcutsFor("sst_manager", () => true)).toHaveLength(6);
    expect(shortcutsFor("trainer", () => true)).toEqual(["AUL", "CAP"]);
    expect(shortcutLabel("management", "INS")).toBe("Ver las inspecciones");
    expect(shortcutLabel("sst_manager", "INS")).toBe("Hacer una inspección");
  });
});
