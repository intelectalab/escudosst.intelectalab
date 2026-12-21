import { describe, expect, it } from "vitest";
import { emailProblem } from "@/lib/email";

describe("emailProblem: correo entregable, igual que el servidor", () => {
  it("acepta correos comunes", () => {
    for (const ok of ["jose@empresa.com", "jose.perez+sst@mi-empresa.com.pe", "J_Perez@EMPRESA.PE", "", "  nombre@empresa.com  "]) {
      expect(emailProblem(ok)).toBeUndefined();
    }
  });

  it("dice qué está mal", () => {
    expect(emailProblem("josé@empresa.com")).toMatch(/tildes ni ñ \(é\)/);
    expect(emailProblem("ñandu@empresa.pe")).toMatch(/ñ/);
    expect(emailProblem("jose perez@empresa.com")).toMatch(/espacios/);
    expect(emailProblem("jose.empresa.com")).toMatch(/Falta la @/);
    expect(emailProblem("jose@")).toMatch(/Falta el dominio/);
    expect(emailProblem("jose@empresa")).toMatch(/incompleto/);
    expect(emailProblem(".jose@empresa.com")).toMatch(/Antes de la @/);
    expect(emailProblem("jose..p@empresa.com")).toMatch(/Antes de la @/);
  });
});
