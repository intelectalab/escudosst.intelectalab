// Primeros pasos de la empresa: un paso a la vez, con Anterior y Siguiente, sin perder lo escrito.
import { fireEvent, render, screen } from "@testing-library/react";
import { beforeEach, describe, expect, it, vi } from "vitest";

const api = vi.fn();
vi.mock("@/lib/api", () => ({ api: (...a: unknown[]) => api(...a), ApiError: class extends Error {} }));
vi.mock("@/components/AppContext", () => ({ useApp: () => ({ user: { id: "u" }, company: { company_id: "c", name: "Don Guando" } }) }));
vi.mock("@/components/modules/TrbImport", () => ({ TrbImport: () => null }));
vi.mock("@/components/modules/LbaWizard", () => ({ LbaWizard: () => null }));
vi.mock("@/components/modules/RefSelect", () => ({ RefSelect: () => null }));

import { Onboarding } from "@/components/modules/Onboarding";

const codes = ["company", "sites", "positions", "workers", "users", "baseline"];
const state = {
  company: { ruc: "20000000001", legal_name: "Empresa S.A.C.", trade_name: "Empresa", ciiu_code: null, economic_sector: null, risk_level: null, headcount_declared: 5, fiscal_address: null, phone: null, email: null },
  counts: { sites: 1, areas: 1, positions: 0, workers: 0, users: 1, assessments: 0 },
  steps: codes.map((code) => ({ code, done: code === "sites" })),
  completed: false, dismissed_at: null, is_new: true,
  can: { company: true, sites: true, positions: true, workers: true, users: true, baseline: true },
};
const step = (name: RegExp) => screen.getByRole("button", { name });

describe("primeros pasos de la empresa", () => {
  beforeEach(() => {
    window.localStorage.clear();
    api.mockReset().mockResolvedValue({ data: state });
  });

  it("abre el primero que falta y muestra solo ese", async () => {
    render(<Onboarding />);
    expect(await screen.findByText("Paso 1 de 6")).toBeInTheDocument();
    expect(screen.getByLabelText("Código CIIU")).toBeVisible();
    expect(screen.queryByText("Agregar sede")).toBeNull();
    expect(step(/^Anterior$/)).toBeDisabled();
    expect(step(/Sedes\s*\(listo\)/)).toBeInTheDocument();
  });

  it("va y vuelve sin perder lo escrito", async () => {
    render(<Onboarding />);
    fireEvent.change(await screen.findByLabelText("Código CIIU"), { target: { value: "0141" } });
    fireEvent.click(step(/^Siguiente$/));
    expect(screen.getByText("Paso 2 de 6")).toBeInTheDocument();
    expect(screen.getByText("Agregar sede")).toBeVisible();
    expect(screen.getByLabelText("Código CIIU")).not.toBeVisible();
    fireEvent.click(step(/Datos de la empresa/));
    expect(screen.getByLabelText("Código CIIU")).toHaveValue("0141");
  });

  it("en el último paso no hay siguiente", async () => {
    render(<Onboarding />);
    fireEvent.click(await screen.findByRole("button", { name: /Diagnóstico de línea base/ }));
    expect(screen.getByText("Paso 6 de 6")).toBeInTheDocument();
    expect(step(/^Siguiente$/)).toBeDisabled();
  });
});
