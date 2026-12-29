// Primeros pasos de la empresa: cada tarjeta manda a su módulo (toda la tarjeta se presiona) y en el Inicio no se abre nada.
import { expect, test } from "./fixtures";

test.use({ user: "esencial" });

const STEPS: [string, RegExp][] = [
  ["Datos de la empresa", /\/m\/ten$/],
  ["Sedes", /\/m\/ten\?t=sites#registros$/],
  ["Áreas y puestos", /\/m\/ten\?t=positions#registros$/],
  ["Trabajadores", /\/m\/trb\?t=workers$/],
  ["Invitar usuarios", /\/m\/usr$/],
  ["Diagnóstico de línea base", /\/m\/lba$/],
];

test("las tarjetas de primeros pasos llevan a su módulo", async ({ page }) => {
  test.setTimeout(240_000);
  await page.goto("/inicio", { waitUntil: "domcontentloaded" });
  const box = page.getByRole("region", { name: "Primeros pasos", exact: true });
  await expect(box).toBeVisible({ timeout: 90_000 });
  await expect(page.getByRole("heading", { name: /^Indicadores \d{4}/ })).toBeVisible({ timeout: 60_000 });
  await expect(box.getByRole("textbox")).toHaveCount(0);
  for (const [name, url] of STEPS) {
    const card = box.getByRole("listitem").filter({ has: page.getByRole("link", { name: new RegExp(`: ${name}`) }) });
    const size = (await card.boundingBox())!;
    await card.click({ position: { x: size.width - 15, y: size.height / 2 } });   // una zona vacía, no el texto
    await expect(page).toHaveURL(url, { timeout: 60_000 });
    if (name === "Sedes") {
      await expect(page.getByRole("tab", { name: "Sedes", exact: true })).toBeInViewport({ timeout: 60_000 });
      await expect(page.getByRole("tab", { name: "Sedes", exact: true })).toHaveAttribute("aria-selected", "true");
    }
    await page.goto("/inicio", { waitUntil: "domcontentloaded" });
    await expect(box).toBeVisible({ timeout: 60_000 });
  }
});
