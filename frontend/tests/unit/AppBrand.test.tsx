// Logo del menú: contraído muestra el escudo completo, no un pedazo del logo largo.
import { render, waitFor } from "@testing-library/react";
import { beforeEach, describe, expect, it, vi } from "vitest";
import { AppBrand } from "@/components/AppBrand";

beforeEach(() => {
  window.sessionStorage.clear();
  vi.stubGlobal("fetch", vi.fn(async () => new Response(JSON.stringify({ data: { settings: { logo_file_id: "abc", trade_name: "EscudoSST" } } }))));
});

describe("logo del menú", () => {
  it("contraído, el escudo; abierto, el logo que subió el dueño", async () => {
    const mini = render(<AppBrand light compact />);
    await waitFor(() => expect(window.sessionStorage.getItem("escudo.brand")).not.toBeNull());
    expect(mini.container.querySelector("img")?.getAttribute("src")).toBe("/marca/escudo.png");
    const full = render(<AppBrand light />);
    await waitFor(() => expect(full.container.querySelector("img")?.getAttribute("src")).toContain("abc"));
  });
});
