// PIN de la app sin señal (docs/16 §8): entrar al sistema con internet no lo pide; preparar el equipo sí.
import { expect, settle, test } from "./fixtures";

test.use({ user: "jefe" });

// Se mira el DOM directo: las esperas normales de la prueba contestarían la ventana del PIN antes de comprobarla.
const pinOpen = () => !!document.querySelector("#pin-title");

test("el Inicio no pide el PIN; «Preparar paquete» sí", async ({ page }) => {
  test.setTimeout(240_000);
  const conflicts = page.waitForResponse((r) => r.url().includes("/sync/conflicts"), { timeout: 120_000 });
  await page.goto("/inicio");
  await conflicts;   // último paso de la sincronización de entrada, justo antes de donde se pedía el PIN
  await page.waitForTimeout(6_000);
  expect(await page.evaluate(pinOpen)).toBe(false);

  await page.goto("/m/off");
  await settle(page);
  await page.getByRole("button", { name: "Preparar paquete" }).click();
  await page.waitForFunction(pinOpen, undefined, { timeout: 60_000 });
  await expect(page.getByText("Paquete guardado en este equipo.")).toBeVisible({ timeout: 60_000 });
});
