// Primeros pasos del inicio de la plataforma: avance, destino exacto, marcar a mano, ocultar y volver a abrir.
import { fireEvent, render, screen, waitFor } from "@testing-library/react";
import { beforeEach, describe, expect, it, vi } from "vitest";
import { missingText, setupView, type SetupStep } from "@/lib/setupSteps";

const api = vi.fn();
vi.mock("@/lib/api", () => ({ api: (...a: unknown[]) => api(...a), ApiError: class extends Error {} }));

import { SetupSteps } from "@/components/platform/SetupSteps";

const step = (key: string, x: Partial<SetupStep> = {}): SetupStep => ({ key, optional: false, done: false, auto: false, marked_by: null, marked_at: null, missing: [], ...x });
const base = [step("contact", { missing: ["correo de ventas", "teléfono"] }), step("mail", { done: true, auto: true }), step("mfa", { missing: ["1 persona sin activarla"] }), step("ai", { optional: true, missing: ["encenderlo"] })];

beforeEach(() => {
  window.localStorage.clear();
  api.mockReset();
});

describe("primeros pasos", () => {
  it("cuenta solo los obligatorios y lleva a la primera casilla que falta", () => {
    const v = setupView(base);
    expect([v.done, v.total, v.optional.length]).toEqual([1, 3, 1]);
    expect(v.main[0].href).toBe("/plataforma/sitio#sales_email");
    expect(missingText(["a", "b", "c"])).toBe("Falta: a, b y c.");
    expect(missingText([])).toBeNull();
  });

  it("marca y desmarca a mano, y el avance se actualiza", async () => {
    const marked = base.map((s) => (s.key === "mfa" ? { ...s, done: true, marked_by: "Rosa" } : s));
    api.mockResolvedValueOnce({ data: marked }).mockResolvedValueOnce({ data: base });
    render(<SetupSteps initial={base} />);
    expect(screen.getByText(/1 de 3 listos/)).toBeInTheDocument();
    fireEvent.click(screen.getByRole("button", { name: /^Ya lo hice: Activa la verificación/ }));
    await waitFor(() => expect(screen.getByText(/2 de 3 listos/)).toBeInTheDocument());
    expect(api).toHaveBeenLastCalledWith("/internal/setup/mfa", { method: "PUT" });
    expect(screen.getByText(/Marcado a mano por Rosa/)).toBeInTheDocument();
    fireEvent.click(screen.getByText(/Desmarcar/));
    await waitFor(() => expect(screen.getByText(/1 de 3 listos/)).toBeInTheDocument());
    expect(api).toHaveBeenLastCalledWith("/internal/setup/mfa", { method: "DELETE" });
  });

  it("se oculta, lo recuerda y se vuelve a abrir", () => {
    const { unmount } = render(<SetupSteps initial={base} />);
    fireEvent.click(screen.getByRole("button", { name: "Ocultar" }));
    expect(screen.queryByText("Ocultar")).toBeNull();
    unmount();
    render(<SetupSteps initial={base} />);
    fireEvent.click(screen.getByRole("button", { name: /Primeros pasos/ }));
    expect(screen.getByRole("button", { name: "Ocultar" })).toBeInTheDocument();
  });
});
