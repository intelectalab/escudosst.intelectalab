import { describe, expect, it } from "vitest";
import { copyText, satOptions, shownValue, type SatField, type SatSheetData } from "@/lib/satSheet";

const field = (over: Partial<SatField>): SatField => ({ n: "18", key: "accident_type", label: "Tipo", type: "code", table: "14", parent: null, max: null, value: null, text: null, origin: "empty",
  applies: true, required: true, center: false, private: false, home: null, ...over });
const type = field({ value: "1", text: "1 · Caídas de personas" });
const sub = field({ key: "accident_subtype", parent: "accident_type" });
const sheet = { sections: [{ title: "II", fields: [type, sub] }], tables: { "14": [{ c: "1", l: "Caídas de personas" }, { c: "11", l: "A distinto nivel", p: "1" }, { c: "2", l: "Caídas de objetos" }, { c: "21", l: "Derrumbe", p: "2" }],
  "9": [{ c: "11", l: "Indeterminado" }, { c: "111", l: "Régimen privado", p: "11" }] } } as unknown as SatSheetData;

describe("ficha para el Ministerio", () => {
  it("cada nivel de una tabla ofrece solo lo suyo y sigue lo elegido sin guardar", () => {
    expect(satOptions(type, sheet, {}).map((o) => o.c)).toEqual(["1", "2"]);
    expect(satOptions(sub, sheet, {}).map((o) => o.c)).toEqual(["11"]);
    expect(satOptions(sub, sheet, { accident_type: "2" }).map((o) => o.c)).toEqual(["21"]);
    expect(satOptions(sub, sheet, { accident_type: null })).toEqual([]);
    expect(satOptions(field({ table: "9" }), sheet, {})).toHaveLength(2);
  });
  it("copia el dato como va en el SAT", () => {
    expect(copyText(type)).toBe("Caídas de personas");
    expect(copyText(field({ type: "money", text: "S/ 1,500.50" }))).toBe("1,500.50");
    expect(copyText(field({ type: "text", text: "Av. Los Pinos · Lima" }))).toBe("Av. Los Pinos · Lima");
    expect(shownValue(field({ type: "bool", value: false }), {})).toBe("no");
    expect(shownValue(type, { accident_type: null })).toBe("");
  });
});
