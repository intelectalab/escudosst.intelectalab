import { describe, expect, it } from "vitest";
import { add, cents, cmp, dec, divide, formatSoles, num, percent, sub, times } from "@/lib/money";
import { periodPrice } from "@/lib/site";

// docs/02 §9: en TypeScript el dinero se calcula en céntimos enteros, nunca sumando decimales con number.
describe("dinero exacto", () => {
  it("suma y resta sin errores de coma flotante", () => {
    expect(add(0.1, 0.2)).toBe("0.30");
    expect(add("19.90", "19.90", "19.90")).toBe("59.70");
    expect(sub("118.00", "50.01")).toBe("67.99");
    expect(times("33.33", 3)).toBe("99.99");
    expect(cents("118.5")).toBe(11850);
    expect(dec("10.005")).toBe("10.01");
    expect(num("1078.92")).toBe(1078.92);
  });

  it("compara al céntimo", () => {
    expect(cmp("100.00", 100)).toBe(0);
    expect(cmp("99.99", "100")).toBe(-1);
    expect(cmp(add(0.1, 0.2), "0.3")).toBe(0);
  });

  it("calcula porcentajes y divisiones redondeando al céntimo", () => {
    expect(percent("199.90", 15)).toBe("29.99");
    expect(percent("1198.80", 10)).toBe("119.88");
    expect(divide("1078.92", 12)).toBe("89.91");
    expect(divide("100", 3)).toBe("33.33");
  });

  it("da formato de soles", () => {
    expect(formatSoles("1234.5")).toBe("S/ 1,234.50");
    expect(formatSoles(-5)).toBe("− S/ 5.00");
  });

  it("precio anual con descuento igual que el servidor", () => {
    expect(periodPrice("99.90", "annual", 10)).toBe(1078.92);
    expect(periodPrice("99.90", "monthly", 10)).toBe(99.9);
  });
});
