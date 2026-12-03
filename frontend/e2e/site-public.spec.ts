// Sitio público: enlaces visibles a las páginas (menú de arriba, menú ☰ del celular y pie), menú que pasa solo al ☰
// cuando no cabe (sin montarse sobre «Iniciar sesión» ni los botones) y botones flotantes que no tapan el final del pie.
// La revisión completa de todas las páginas en cinco anchos está en e2e/site-audit.mjs.

import { expect, test, type Page } from "@playwright/test";

const WIDTHS = [1440, 1280, 1024, 768, 375];

test.beforeEach(async ({ context }) => {
  // Aviso de cookies ya respondido (solo necesarias) para que no tape la página.
  await context.addInitScript(() =>
    localStorage.setItem("escudo.cookies", JSON.stringify({ categories: { preferences: false, analytics: false, marketing: false }, at: new Date().toISOString() })),
  );
});

type Box = { x: number; y: number; width: number; height: number };
const overlap = (a: Box, b: Box) => Math.min(a.x + a.width, b.x + b.width) - Math.max(a.x, b.x) > 2 && Math.min(a.y + a.height, b.y + b.height) - Math.max(a.y, b.y) > 2;

/** Cajas de lo que se ve en la cabecera: logo, opciones del menú, botones y ☰. */
async function headerBoxes(page: Page) {
  return page.$$eval("body > div header a, body > div header button, header a, header button", (els) =>
    [...new Set(els)]
      .filter((e) => !e.closest('[aria-hidden="true"]') && getComputedStyle(e).display !== "none" && e.getBoundingClientRect().width > 0 && (e as HTMLElement).offsetParent !== null)
      .map((e) => {
        const r = e.getBoundingClientRect();
        return { label: (e.textContent || e.getAttribute("aria-label") || "").trim(), x: r.x, y: r.y, width: r.width, height: r.height };
      }),
  );
}

for (const width of WIDTHS) {
  test(`cabecera a ${width} px: nada montado, sin desplazamiento horizontal y todas las opciones a mano`, async ({ page }) => {
    await page.setViewportSize({ width, height: 900 });
    await page.goto("/", { waitUntil: "networkidle" });
    await page.waitForTimeout(300);

    const boxes = await headerBoxes(page);
    for (let i = 0; i < boxes.length; i++) {
      for (let j = i + 1; j < boxes.length; j++) {
        expect(overlap(boxes[i], boxes[j]), `«${boxes[i].label}» se monta sobre «${boxes[j].label}»`).toBe(false);
      }
      expect(boxes[i].x + boxes[i].width, `«${boxes[i].label}» se sale por la derecha`).toBeLessThanOrEqual(width + 1);
    }
    expect(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)).toBeLessThanOrEqual(0);

    // Si el menú no se ve en la fila, está el ☰ y dentro están todas las opciones.
    const nav = page.getByRole("navigation", { name: "Principal" });
    const labels = ["Cómo funciona", "Planes", "Sectores", "Recursos", "Contacto"];
    if (await nav.isVisible()) {
      for (const l of labels) await expect(nav.getByRole("link", { name: l, exact: true })).toBeVisible();
    } else {
      await page.getByRole("button", { name: "Abrir menú" }).click();
      const drawer = page.getByRole("navigation", { name: "Menú del celular" });
      for (const l of labels) await expect(drawer.getByRole("link", { name: l, exact: true })).toBeVisible();
      await expect(page.getByRole("dialog", { name: "Menú" }).getByRole("link", { name: /Iniciar sesión|Ir a mi panel/ })).toBeVisible();
    }
  });
}

test("el pie enlaza contacto, demo, prueba gratis, recursos, políticas y Libro de Reclamaciones", async ({ page }) => {
  await page.goto("/", { waitUntil: "networkidle" });
  const footer = page.locator("footer");
  for (const [name, href] of [
    ["Contacto", "/demo?tipo=contacto"],
    ["Agenda una demo", "/demo"],
    ["Prueba gratis", "/prueba-gratis"],
    ["Recursos gratis", "/recursos"],
    ["Centro de ayuda", "/ayuda"],
    ["Términos y condiciones", "/legal/terminos-y-condiciones"],
  ]) {
    await expect(footer.getByRole("link", { name, exact: true })).toHaveAttribute("href", href);
  }
  await expect(footer.getByRole("link", { name: "Libro de Reclamaciones" })).toBeVisible();
});

test("en el celular los botones flotantes no tapan el final del pie", async ({ page }) => {
  await page.setViewportSize({ width: 375, height: 812 });
  await page.goto("/", { waitUntil: "networkidle" });
  await page.evaluate(() => window.scrollTo(0, document.body.scrollHeight));
  await page.waitForTimeout(400);
  const legal = await page.locator("footer").getByText(/es una marca de/).boundingBox();
  const floats = await page.$$eval("a.wa-float, button[aria-label='Abrir el chat']", (els) => els.map((e) => e.getBoundingClientRect().toJSON() as Box));
  expect(legal).not.toBeNull();
  for (const f of floats) expect(overlap(legal!, f), "un botón flotante tapa el texto legal del pie").toBe(false);
});
