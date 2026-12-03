// Editor tipo Word (components/ui/RichTextEditor.tsx) en el panel: barra en español, formato en la vista previa y
// limpieza de lo peligroso al pegar. No guarda nada (solo abre el formulario de un artículo nuevo).

import { expect, settle, test } from "./fixtures";

test.use({ user: "plataforma" });

test("centro de ayuda: el artículo se escribe con la barra de formato y la vista previa no ejecuta nada", async ({ page }) => {
  await page.goto("/plataforma/sitio/ayuda", { waitUntil: "domcontentloaded" });
  await settle(page, 90_000);
  await page.getByRole("button", { name: "Nuevo artículo" }).click();

  const editor = page.getByRole("textbox", { name: "Contenido del artículo" });
  await expect(editor).toBeVisible({ timeout: 30_000 });
  const bar = page.getByLabel("Formato del texto");
  for (const name of ["Deshacer (Ctrl+Z)", "Rehacer (Ctrl+Y)", "Aumentar sangría", "Negrita (Ctrl+B)", "Cursiva (Ctrl+I)", "Subrayado (Ctrl+U)", "Lista numerada", "Lista con viñetas", "Enlace", "Imagen (desde una dirección https)", "Quitar formato"]) {
    await expect(bar.getByRole("button", { name })).toBeVisible();
  }

  // Como en el CRM: tamaño, color de letra y de fondo.
  for (const name of ["Tamaño de letra", "Color de letra", "Color de fondo (resaltar)"]) await expect(bar.locator(`[title="${name}"]`)).toBeVisible();
  if (process.env.E2E_SHOT) await page.locator(".rich-editor").first().screenshot({ path: process.env.E2E_SHOT });

  await editor.click();
  await page.keyboard.type("Pasos para invitar");
  await page.keyboard.press("Enter");
  await bar.getByRole("button", { name: "Lista con viñetas" }).click();
  await page.keyboard.type("Entra a Usuarios");
  await page.keyboard.press("Enter");
  await page.keyboard.type("Pulsa Invitar");
  // Pegado con HTML peligroso: el editor solo se queda con el texto y el formato.
  await page.evaluate(() => {
    (window as unknown as { __xss?: boolean }).__xss = false;
    const dt = new DataTransfer();
    dt.setData("text/html", '<p>Pegado <strong>seguro</strong><img src=x onerror="window.__xss=true"><a href="javascript:window.__xss=true">clic</a></p><script>window.__xss=true</script>');
    dt.setData("text/plain", "Pegado seguro clic");
    document.querySelector(".ql-editor")!.dispatchEvent(new ClipboardEvent("paste", { clipboardData: dt, bubbles: true, cancelable: true }));
  });

  await page.getByRole("button", { name: "Vista previa" }).click();
  const preview = page.locator(".rich-text").first();
  await expect(preview.locator("li")).toHaveCount(2);
  await expect(preview).toContainText("Pegado");
  await expect(preview.locator("script, [onerror], a[href^='javascript']")).toHaveCount(0);
  expect(await page.evaluate(() => (window as unknown as { __xss?: boolean }).__xss)).toBe(false);
});
