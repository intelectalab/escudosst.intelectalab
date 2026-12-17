// Pantalla del PIN (components/OfflinePinGate.tsx): valida antes de enviar y muestra el aviso que llega de la cola.
import { act, fireEvent, render, screen } from "@testing-library/react";
import { beforeEach, describe, expect, it, vi } from "vitest";
import type { PinRequest } from "@/lib/offline";

let push: (r: PinRequest | null) => void = () => {};
const submitPin = vi.fn();
const cancelPin = vi.fn();

vi.mock("@/lib/offline", async (orig) => {
  const real = await orig<typeof import("@/lib/offline")>();
  return {
    pinProblem: real.pinProblem,
    subscribePin: (l: (r: PinRequest | null) => void) => { push = l; l(null); return () => {}; },
    submitPin: (p: string) => submitPin(p),
    cancelPin: () => cancelPin(),
    forgetPin: vi.fn(async () => {}),
    storedCount: vi.fn(async () => 2),
  };
});

import { OfflinePinGate } from "@/components/OfflinePinGate";

beforeEach(() => {
  submitPin.mockClear();
  cancelPin.mockClear();
});

describe("pantalla del PIN", () => {
  it("no aparece hasta que la cola pide el PIN", () => {
    render(<OfflinePinGate />);
    expect(screen.queryByRole("dialog")).toBeNull();
    act(() => push({ mode: "create" }));
    expect(screen.getByRole("dialog")).toBeInTheDocument();
    expect(screen.getByText("Crea tu PIN para la app sin señal")).toBeInTheDocument();
  });

  it("al crear, rechaza un PIN de números seguidos y que los dos no coincidan", () => {
    render(<OfflinePinGate />);
    act(() => push({ mode: "create" }));
    const [pin, pin2] = screen.getAllByDisplayValue("");
    fireEvent.change(pin, { target: { value: "123456" } });
    fireEvent.change(pin2, { target: { value: "123456" } });
    fireEvent.click(screen.getByRole("button", { name: "Crear PIN" }));
    expect(screen.getByRole("alert")).toHaveTextContent("repetidos ni seguidos");
    fireEvent.change(pin, { target: { value: "482913" } });
    fireEvent.change(pin2, { target: { value: "482914" } });
    fireEvent.click(screen.getByRole("button", { name: "Crear PIN" }));
    expect(screen.getByRole("alert")).toHaveTextContent("Los dos PIN no coinciden.");
    fireEvent.change(pin2, { target: { value: "482913" } });
    fireEvent.click(screen.getByRole("button", { name: "Crear PIN" }));
    expect(submitPin).toHaveBeenCalledWith("482913");
  });

  it("al abrir muestra el aviso de intentos, solo acepta números y «Ahora no» cancela", () => {
    render(<OfflinePinGate />);
    act(() => push({ mode: "unlock", error: "PIN incorrecto. Te quedan 4 intentos." }));
    expect(screen.getByRole("alert")).toHaveTextContent("Te quedan 4 intentos");
    const input = screen.getByLabelText("PIN");
    fireEvent.change(input, { target: { value: "48a29b13" } });
    expect(input).toHaveValue("482913");
    fireEvent.click(screen.getByRole("button", { name: "Ahora no" }));
    expect(cancelPin).toHaveBeenCalled();
  });

  it("con demasiados intentos deja esperar y no deja enviar", () => {
    render(<OfflinePinGate />);
    act(() => push({ mode: "unlock", lockedUntil: Date.now() + 10 * 60_000 }));
    expect(screen.getByText(/vuelve a intentarlo en 10 minuto/)).toBeInTheDocument();
    expect(screen.getByRole("button", { name: "Abrir" })).toBeDisabled();
  });

  it("«Olvidé mi PIN» avisa cuántos registros sin enviar se borrarán", async () => {
    render(<OfflinePinGate />);
    act(() => push({ mode: "unlock" }));
    await act(async () => fireEvent.click(screen.getByRole("button", { name: "Olvidé mi PIN" })));
    expect(screen.getByText(/incluidos 2 registro\(s\) o firma\(s\)/)).toBeInTheDocument();
  });
});
