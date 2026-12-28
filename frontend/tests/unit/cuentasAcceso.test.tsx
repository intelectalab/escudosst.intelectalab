// Cuentas y acceso: cambio de correo con código, y los métodos de verificación que se ofrecen al ingresar.
import { fireEvent, render, screen, waitFor } from "@testing-library/react";
import { beforeEach, describe, expect, it, vi } from "vitest";

const api = vi.fn();
vi.mock("@/lib/api", () => ({ api: (...a: unknown[]) => api(...a), ApiError: class extends Error {} }));
vi.mock("next/navigation", () => ({ useRouter: () => ({ push: vi.fn() }) }));

import LoginPage from "@/app/login/page";
import { AccountEditor } from "@/components/AccountEditor";

beforeEach(() => api.mockReset());

describe("cambiar de correo", () => {
  it("pide la contraseña, después el código del correo nuevo, y recién ahí cambia", async () => {
    api.mockResolvedValueOnce(undefined).mockResolvedValueOnce({ data: { email: "nuevo@empresa.com" } });
    render(<AccountEditor name="Ana Pérez" email="ana@empresa.com" roleLabel="Rol" roleValue="Jefe SST" platform={false} />);
    fireEvent.click(screen.getAllByRole("button", { name: "Cambiar" })[0]);
    fireEvent.change(screen.getByLabelText(/Correo nuevo/), { target: { value: "nuevo@empresa.com" } });
    fireEvent.change(screen.getByLabelText(/Tu contraseña actual/), { target: { value: "clave-de-prueba" } });
    fireEvent.click(screen.getByRole("button", { name: "Enviar código" }));
    await waitFor(() => expect(screen.getByText(/revisa la carpeta de spam/)).toBeInTheDocument());
    expect(api).toHaveBeenLastCalledWith("/me/email", { method: "POST", body: { email: "nuevo@empresa.com", current_password: "clave-de-prueba" } });
    expect(screen.getByText(/sigues ingresando con ana@empresa.com/)).toBeInTheDocument();
    fireEvent.change(screen.getByLabelText("Código de 6 dígitos"), { target: { value: "123456" } });
    fireEvent.click(screen.getByRole("button", { name: "Confirmar correo" }));
    await waitFor(() => expect(screen.getByText(/Desde ahora ingresas con nuevo@empresa.com/)).toBeInTheDocument());
    expect(api).toHaveBeenLastCalledWith("/me/email/confirm", { method: "POST", body: { code: "123456" } });
  });
});

describe("verificación en dos pasos al ingresar", () => {
  async function ingresar(emailAllowed: boolean) {
    api.mockResolvedValueOnce({ mfa_required: true, mfa_setup_required: false, mfa_challenge_id: "x", mfa_email_allowed: emailAllowed, expires_in: 600 });
    const { container } = render(<LoginPage />);
    fireEvent.change(container.querySelector('input[autocomplete="username"]')!, { target: { value: "ana@empresa.com" } });
    fireEvent.change(container.querySelector('input[type="password"]')!, { target: { value: "clave-de-prueba" } });
    fireEvent.submit(container.querySelector("form")!);
    await waitFor(() => expect(screen.getByText("Código de recuperación")).toBeInTheDocument());
  }

  it("a una persona de empresa le ofrece el código por correo", async () => {
    await ingresar(true);
    expect(screen.getByText("Código por correo")).toBeInTheDocument();
  });

  it("al superadmin no le ofrece un método que el servidor no acepta", async () => {
    await ingresar(false);
    expect(screen.queryByText("Código por correo")).toBeNull();
  });
});
