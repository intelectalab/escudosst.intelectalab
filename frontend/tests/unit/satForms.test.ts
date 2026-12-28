import { describe, expect, it } from "vitest";
import { addField, editField, moveField, newKey, removeField, tableCodes, type FormContent } from "@/lib/satForms";

const f = (key: string) => ({ key, n: "", label: key, type: "text" });
const content = { forms: { "1": { title: "t", presented_by: "employer", sections: [{ title: "I", fields: [f("a"), f("b")] }, { title: "II", fields: [f("c")] }] } },
  tables: { x1: { name: "Clima", rows: [] }, "10": { name: "d", rows: [] }, "9": { name: "n", rows: [] }, "12S": { name: "s", rows: [] } } } as unknown as FormContent;
const keys = (c: FormContent) => c.forms["1"].sections.map((s) => s.fields.map((x) => x.key).join(""));

describe("formularios del Ministerio", () => {
  it("mueve una pregunta dentro de su sección y a la vecina, sin perder ninguna", () => {
    expect(keys(moveField(content, "1", 0, "a", 1))).toEqual(["ba", "c"]);
    expect(keys(moveField(content, "1", 0, "b", 1))).toEqual(["a", "bc"]);
    expect(keys(moveField(content, "1", 1, "c", -1))).toEqual(["abc", ""]);
    expect(moveField(content, "1", 0, "a", -1)).toBe(content);
    expect(keys(content)).toEqual(["ab", "c"]);
  });
  it("agrega, cambia y quita sin tocar el original", () => {
    const added = addField(content, "1", 1, f("x_nueva"));
    expect(keys(added)).toEqual(["ab", "cx_nueva"]);
    expect(keys(removeField(added, "1", 1, "x_nueva"))).toEqual(["ab", "c"]);
    expect(editField(content, "1", 0, "a", { off: true }).forms["1"].sections[0].fields[0].off).toBe(true);
    expect(content.forms["1"].sections[0].fields[0].off).toBeUndefined();
    expect(newKey("x_")).toMatch(/^x_[a-z0-9]{4,20}$/);
    expect(tableCodes(content)).toEqual(["9", "10", "12S", "x1"]);
  });
});
