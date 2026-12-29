// Primeros pasos de la empresa: tarjetas que mandan a su módulo, con «Ya lo hice».
import { fireEvent, render, screen } from "@testing-library/react";
import { beforeEach, describe, expect, it, vi } from "vitest";

const api = vi.fn();
vi.mock("@/lib/api", () => ({ api: (...a: unknown[]) => api(...a), ApiError: class extends Error {} }));
vi.mock("@/components/AppContext", () => ({ useApp: () => ({ user: { id: "u" }, company: { company_id: "c", name: "Don Guando" } }) }));
vi.mock("@/components/modules/TrbImport", () => ({ TrbImport: () => <p>Asistente de Excel</p> }));

import { Onboarding } from "@/components/modules/Onboarding";

const codes = ["company", "sites", "positions", "workers", "users", "baseline"];
const state = {
  company: { ruc: "20000000001", legal_name: "Empresa S.A.C.", trade_name: "Empresa", ciiu_code: null, economic_sector: null, risk_level: null, headcount_declared: 5, fiscal_address: null, phone: null, email: null },
  counts: { sites: 1, areas: 1, positions: 0, workers: 0, users: 1, assessments: 0 },
  steps: codes.map((code) => ({ code, done: code === "sites", auto: code === "sites" })),
  completed: false, dismissed_at: null, is_new: true,
  can: { company: true, sites: true, positions: true, workers: true, users: true, baseline: true },
};
const step = (name: RegExp) => screen.findByRole("button", { name });

describe("primeros pasos de la empresa", () => {
  beforeEach(() => {
    window.localStorage.clear();
    api.mockReset().mockResolvedValue({ data: state });
  });

  it("muestra los seis pasos en tarjetas, con el avance y el hecho sin «Ir ahora»", async () => {
    render(<Onboarding />);
    expect(await screen.findByText(/1 de 6 listos/)).toBeInTheDocument();
    expect(screen.getAllByText("Ir ahora")).toHaveLength(5);
    expect(await screen.findByRole("link", { name: /^Abrir: Sedes \(hecho\)/ })).toBeInTheDocument();
  });

  it("cada tarjeta manda a su módulo y en el inicio no se abre ningún formulario", async () => {
    render(<Onboarding />);
    const href = async (name: RegExp) => (await screen.findByRole("link", { name })).getAttribute("href");
    expect(await href(/^Ir ahora: Datos de la empresa/)).toBe("/m/ten");
    expect(await href(/^Abrir: Sedes/)).toBe("/m/ten?t=sites#registros");
    expect(await href(/^Ir ahora: Áreas y puestos/)).toBe("/m/ten?t=positions#registros");
    expect(await href(/^Ir ahora: Trabajadores/)).toBe("/m/trb?t=workers");
    expect(await href(/^Ir ahora: Invitar usuarios/)).toBe("/m/usr");
    expect(await href(/^Ir ahora: Diagnóstico/)).toBe("/m/lba");
    expect(screen.queryByRole("textbox")).toBeNull();
  });

  it("marca y desmarca a mano", async () => {
    const marked = { ...state, steps: state.steps.map((x) => (x.code === "users" ? { ...x, done: true } : x)) };
    render(<Onboarding />);
    fireEvent.click(await step(/^Ya lo hice: Invitar usuarios/));   // la primera respuesta es la del avance
    expect(api).toHaveBeenLastCalledWith("/ten/onboarding/steps/users", { method: "PUT", withCompany: true });
    api.mockResolvedValueOnce({ data: marked });
    fireEvent.click(await step(/^Ya lo hice: Trabajadores/));
    expect(await screen.findByText(/2 de 6 listos/)).toBeInTheDocument();
    expect(screen.getByText(/Marcado a mano/)).toBeInTheDocument();
    fireEvent.click(await step(/^Desmarcar: Invitar usuarios/));
    expect(await screen.findByText(/1 de 6 listos/)).toBeInTheDocument();
    expect(api).toHaveBeenLastCalledWith("/ten/onboarding/steps/users", { method: "DELETE", withCompany: true });
  });

  it("ofrece tres formas de registrar a la gente y envía el enlace a Recursos Humanos", async () => {
    render(<Onboarding />);
    expect(await screen.findByRole("link", { name: "Crear un puesto" })).toHaveAttribute("href", "/m/ten?t=positions#registros");
    expect(screen.getByRole("link", { name: "Agregar a una persona" })).toBeInTheDocument();
    fireEvent.click(screen.getByRole("button", { name: "Enviar enlace" }));
    fireEvent.change(screen.getByLabelText("Nombre completo"), { target: { value: "Ana Ruiz" } });
    fireEvent.change(screen.getAllByLabelText("Correo")[0], { target: { value: "ana@example.com" } });
    fireEvent.submit(screen.getByRole("form", { name: "Enviar enlace a Recursos Humanos" }));
    expect(await screen.findByText(/Enviamos el enlace a ana@example.com/)).toBeInTheDocument();
    expect(api).toHaveBeenCalledWith("/company/users", expect.objectContaining({ body: { full_name: "Ana Ruiz", email: "ana@example.com", role_code: "hr" } }));
  });
});
