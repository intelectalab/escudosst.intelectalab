import { describe, expect, it } from "vitest";
import { populationLabel, stateText } from "@/lib/kpiCatalog";

const base = { reason: null, required_plan: null, parameter: null, parameter_name: null };

describe("catálogo de indicadores", () => {
  it("explica por qué un indicador no se calcula", () => {
    expect(stateText({ ...base, state: "active" })).toBeNull();
    expect(stateText({ ...base, state: "pending", reason: "Se calculará cuando el aula tenga foros." })).toContain("foros");
    expect(stateText({ ...base, state: "locked", required_plan: "Corporativo" })).toContain("Corporativo");
    expect(stateText({ ...base, state: "missing_parameter", parameter: "frequency_index_factor" })).toContain("frequency_index_factor");
  });

  it("nombra la población", () => {
    expect(populationLabel("contractor")).toBe("Contratistas");
    expect(populationLabel(null)).toBe("Toda la fuerza laboral");
  });
});
