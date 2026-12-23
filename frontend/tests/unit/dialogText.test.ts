import { describe, expect, it } from "vitest";
import { splitMessage } from "@/lib/dialogText";

describe("splitMessage", () => {
  it("separa la pregunta, el detalle y el verbo del botón", () => {
    expect(splitMessage("¿Archivar 3 registros? Salen de las listas.")).toEqual({ title: "¿Archivar 3 registros?", body: "Salen de las listas.", confirmLabel: "Sí, archivar", danger: true });
    expect(splitMessage("El cliente dejará de usar la API. ¿Revocar?")).toEqual({ title: "¿Revocar?", body: "El cliente dejará de usar la API.", confirmLabel: "Sí, revocar", danger: true });
  });
  it("con «¿Continuar?» o sin pregunta usa un texto neutro", () => {
    expect(splitMessage("Se borra el dato. ¿Continuar?")).toEqual({ title: "Antes de continuar", body: "Se borra el dato.", confirmLabel: "Sí, continuar", danger: false });
    expect(splitMessage("Motivo para revocar")).toMatchObject({ title: "Motivo para revocar", body: "" });
  });
});
