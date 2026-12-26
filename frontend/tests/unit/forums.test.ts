import { describe, expect, it } from "vitest";
import { dueText, forumDate, limaInput } from "@/lib/forums";

describe("fechas de los foros", () => {
  const now = new Date("2026-12-26T10:00:00Z");
  it("lee la fecha de la base y la ISO", () => {
    expect(forumDate("2026-12-26 10:00:00+00").getTime()).toBe(now.getTime());
    expect(forumDate("2026-12-26T05:00:00-05:00").getTime()).toBe(now.getTime());
  });
  it("dice cuánto queda o hace cuánto venció", () => {
    expect(dueText("2026-12-26T15:00:00Z", now)).toEqual({ text: "Vence en 5 h", overdue: false, soon: true });
    expect(dueText("2026-12-28T09:00:00Z", now)).toEqual({ text: "Vence en 47 h", overdue: false, soon: false });
    expect(dueText("2026-12-26T09:30:00Z", now)).toEqual({ text: "Venció hace 30 min", overdue: true, soon: false });
    expect(dueText("2026-12-23T10:00:00Z", now).text).toBe("Venció hace 3 días");
  });
  it("el campo de fecha muestra la hora de Lima", () => {
    expect(limaInput("2026-12-26 03:30:00+00")).toBe("2026-12-25T22:30");
    expect(limaInput(null)).toBe("");
  });
});
