// Inicio de la empresa: los indicadores están siempre a la vista (SCR-DSH-01), sin un botón que los oculte.
import { render, screen } from "@testing-library/react";
import { expect, it, vi } from "vitest";

const overview = { year: 2026, period_status: "open", kpis: [], alerts: [], sites: [], areas: null, area_options: [], counts: { workers: 5, sites: 1, positions: 1 } };
vi.mock("@/lib/api", () => ({ api: vi.fn(async (url: string) => ({ data: url.startsWith("/dsh/overview") ? overview : null })), ApiError: class extends Error {} }));
vi.mock("@/components/AppContext", () => ({
  useApp: () => ({ user: { id: "u", full_name: "Ana Ruiz" }, company: { company_id: "c", name: "Empresa", role: { code: "sst_manager" } }, companiesCount: 1, companies: [], modules: [{ code: "DSH", role_can_use: true, mode: "enabled", group_number: 9 }] }),
}));
vi.mock("@/components/modules/Onboarding", () => ({ Onboarding: () => null }));
vi.mock("@/components/dsh/HomeToday", () => ({ HomeToday: () => null, useTodayTasks: () => [] }));
vi.mock("@/components/dsh/KpiHistory", () => ({ KpiHistory: () => null }));

import * as Mod from "@/components/dsh/Dashboard";

it("muestra los indicadores aunque antes se hubieran ocultado", async () => {
  window.localStorage.setItem("escudo.home.indicators", "0");
  const Dashboard = Object.values(Mod).find((x) => typeof x === "function") as React.ComponentType;
  render(<Dashboard />);
  expect(await screen.findByRole("heading", { name: /^Indicadores 2026/ })).toBeInTheDocument();
  expect(screen.getByText("Vencimientos próximos")).toBeInTheDocument();
  expect(screen.queryByRole("button", { name: /(Ocultar|Ver todos) los indicadores/ })).toBeNull();
});
