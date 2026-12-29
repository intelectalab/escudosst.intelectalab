// Primeros pasos de la empresa: tarjetas con «Ir ahora» y «Ya lo hice»; cada paso se abre debajo sin perder lo escrito.
import { fireEvent, render, screen } from "@testing-library/react";
import { beforeEach, describe, expect, it, vi } from "vitest";

const api = vi.fn();
vi.mock("@/lib/api", () => ({ api: (...a: unknown[]) => api(...a), ApiError: class extends Error {} }));
vi.mock("@/components/AppContext", () => ({ useApp: () => ({ user: { id: "u" }, company: { company_id: "c", name: "Don Guando" } }) }));
vi.mock("@/components/modules/TrbImport", () => ({ TrbImport: () => <p>Asistente de Excel</p> }));
vi.mock("@/components/modules/LbaWizard", () => ({ LbaWizard: () => <p>Asistente de diagnóstico</p> }));
vi.mock("@/components/modules/RefSelect", () => ({ RefSelect: () => null }));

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
    Element.prototype.scrollIntoView = vi.fn();   // jsdom no la trae
    api.mockReset().mockResolvedValue({ data: state });
  });

  it("muestra los seis pasos en tarjetas, con el avance y el hecho sin «Ir ahora»", async () => {
    render(<Onboarding />);
    expect(await screen.findByText(/1 de 6 listos/)).toBeInTheDocument();
    expect(screen.getAllByText("Ir ahora")).toHaveLength(5);
    expect(await step(/^Abrir: Sedes \(hecho\)/)).toBeInTheDocument();
    expect(screen.queryByLabelText("Código CIIU")).toBeNull();
  });

  it("abre un paso, pasa a otro y vuelve sin perder lo escrito", async () => {
    render(<Onboarding />);
    fireEvent.click(await step(/^Ir ahora: Datos de la empresa/));
    fireEvent.change(screen.getByLabelText("Código CIIU"), { target: { value: "0141" } });
    fireEvent.click(await step(/^Abrir: Sedes/));
    expect(screen.getByText("Agregar sede")).toBeVisible();
    expect(screen.getByLabelText("Código CIIU")).not.toBeVisible();
    fireEvent.click(await step(/^Ir ahora: Datos de la empresa/));
    expect(screen.getByLabelText("Código CIIU")).toHaveValue("0141");
    fireEvent.click(screen.getAllByRole("button", { name: "Cerrar" })[0]);
    expect(screen.getByLabelText("Código CIIU")).not.toBeVisible();
  });

  it("cada tarjeta lleva a su módulo o a su formulario", async () => {
    render(<Onboarding />);
    expect(await screen.findByRole("link", { name: /^Ir ahora: Invitar usuarios/ })).toHaveAttribute("href", "/m/usr");
    fireEvent.click(await step(/^Ir ahora: Trabajadores/));   // sin puestos: dice qué falta y lleva a crearlo
    expect(screen.getByText(/Primero crea al menos una sede y un puesto/)).toBeVisible();
    fireEvent.click(await step(/^Ir ahora: Diagnóstico/));
    expect(screen.getByText("Asistente de diagnóstico")).toBeInTheDocument();
  });

  it("con sedes y puestos, Trabajadores abre la carga de Excel; si ya hay, va a su módulo", async () => {
    api.mockResolvedValue({ data: { ...state, counts: { ...state.counts, positions: 1 } } });
    const { unmount } = render(<Onboarding />);
    fireEvent.click(await step(/^Ir ahora: Trabajadores/));
    expect(screen.getByText("Asistente de Excel")).toBeInTheDocument();
    unmount();
    api.mockResolvedValue({ data: { ...state, counts: { ...state.counts, workers: 3 }, steps: state.steps.map((x) => (x.code === "workers" ? { ...x, done: true, auto: true } : x)) } });
    render(<Onboarding />);
    expect(await screen.findByRole("link", { name: /^Abrir: Trabajadores/ })).toHaveAttribute("href", "/m/trb");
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
    fireEvent.click(await screen.findByRole("button", { name: "Crear un puesto" }));
    expect(screen.getByText("Áreas y puestos", { selector: "h3" })).toBeVisible();
    expect(screen.getByRole("link", { name: "Agregar a una persona" })).toBeInTheDocument();
    fireEvent.click(screen.getByRole("button", { name: "Enviar enlace" }));
    fireEvent.change(screen.getByLabelText("Nombre completo"), { target: { value: "Ana Ruiz" } });
    fireEvent.change(screen.getAllByLabelText("Correo")[0], { target: { value: "ana@example.com" } });
    fireEvent.submit(screen.getByRole("form", { name: "Enviar enlace a Recursos Humanos" }));
    expect(await screen.findByText(/Enviamos el enlace a ana@example.com/)).toBeInTheDocument();
    expect(api).toHaveBeenCalledWith("/company/users", expect.objectContaining({ body: { full_name: "Ana Ruiz", email: "ana@example.com", role_code: "hr" } }));
  });
});
