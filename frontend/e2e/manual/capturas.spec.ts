// Capturas para el manual de uso de la empresa y revisión visual de todas las pantallas del administrador de cuenta.
// No es una prueba del sistema: recorre cada módulo como lo ve el administrador, guarda las capturas y anota en
// revision.json lo que se ve mal (contenido que se sale de la pantalla, textos «undefined», «NaN» u «[object Object]»,
// errores en la consola o avisos de error visibles).
//
// Uso (desde frontend/):
//   MANUAL_EMAIL=admin.huaylas@escudo.test MANUAL_COMPANY=<id> MANUAL_OUT=<carpeta> E2E_BASE_URL=... E2E_API_URL=...
//   E2E_API_CONTAINER=escudo_api E2E_DB_CONTAINER=escudo_pg_main npx playwright test e2e/manual --workers=1 --retries=0

import fs from "node:fs";
import path from "node:path";
import type { Page } from "@playwright/test";
import { expect, settle, test } from "../fixtures";
import { openAs, whoByEmail, type Who } from "../journeys/helpers";

const OUT = process.env.MANUAL_OUT ?? "test-results/manual";
const ONLY = (process.env.MANUAL_ONLY ?? "").split(",").map((s) => s.trim().toUpperCase()).filter(Boolean);

test.use({ user: null });
test.describe.configure({ mode: "default" });

type Finding = { screen: string; kind: string; detail: string };

function save(file: string, data: unknown) {
  fs.mkdirSync(OUT, { recursive: true });
  fs.writeFileSync(path.join(OUT, file), JSON.stringify(data, null, 2));
}

function append(findings: Finding[]) {
  const f = path.join(OUT, "revision.json");
  const prev: Finding[] = fs.existsSync(f) ? JSON.parse(fs.readFileSync(f, "utf8")) : [];
  save("revision.json", [...prev, ...findings]);
}

/** Lo que se ve mal en la pantalla actual. */
async function inspect(page: Page, screen: string, consoleErrors: string[]): Promise<Finding[]> {
  const out: Finding[] = [];
  const r = await page.evaluate(() => {
    const vw = document.documentElement.clientWidth;
    const doc = document.documentElement.scrollWidth > vw + 2;
    const over: string[] = [];
    for (const el of Array.from(document.querySelectorAll<HTMLElement>("main *"))) {
      const b = el.getBoundingClientRect();
      if (b.width === 0 || b.height === 0) continue;
      // Algo que se sale por la derecha de la ventana sin estar dentro de una caja con desplazamiento.
      if (b.right > vw + 2) {
        let p: HTMLElement | null = el.parentElement;
        let scroll = false;
        while (p) {
          const s = getComputedStyle(p);
          if (/(auto|scroll|hidden)/.test(s.overflowX)) { scroll = true; break; }
          p = p.parentElement;
        }
        if (!scroll) over.push(`${el.tagName.toLowerCase()}.${String(el.className).split(" ").slice(0, 3).join(".")} «${(el.textContent ?? "").trim().slice(0, 40)}»`);
      }
    }
    const text = document.querySelector("main")?.innerText ?? "";
    const bad = (text.match(/\b(undefined|NaN|null|\[object Object\]|Invalid Date)\b/g) ?? []).slice(0, 5);
    const alerts = Array.from(document.querySelectorAll<HTMLElement>('main [role="alert"]')).map((a) => a.innerText.trim()).filter(Boolean).slice(0, 3);
    return { doc, over: over.slice(0, 5), bad, alerts };
  });
  if (r.doc) out.push({ screen, kind: "desborde", detail: "la página es más ancha que la ventana (barra horizontal)" });
  for (const o of r.over) out.push({ screen, kind: "se sale", detail: o });
  for (const b of r.bad) out.push({ screen, kind: "texto", detail: b });
  for (const a of r.alerts) out.push({ screen, kind: "aviso", detail: a.slice(0, 160) });
  for (const c of consoleErrors) out.push({ screen, kind: "consola", detail: c.slice(0, 200) });
  return out;
}

/** Como en un navegador normal, que concede el almacenamiento permanente (el navegador automático lo niega y la app lo avisa). */
async function asUsualBrowser(page: Page) {
  await page.context().addInitScript(() => {
    if (navigator.storage) {
      Object.defineProperty(navigator.storage, "persisted", { value: () => Promise.resolve(true) });
      Object.defineProperty(navigator.storage, "persist", { value: () => Promise.resolve(true) });
    }
  });
}

async function shot(page: Page, name: string) {
  fs.mkdirSync(OUT, { recursive: true });
  await page.screenshot({ path: path.join(OUT, `${name}.png`) });
  await page.screenshot({ path: path.join(OUT, "completa", `${name}.png`), fullPage: true });
}

let who: Who;
let modules: { code: string; name: string; mode: string; role_can_use: boolean }[] = [];

test.beforeAll(async ({ playwright }) => {
  who = whoByEmail(process.env.MANUAL_EMAIL ?? "admin.huaylas@escudo.test", process.env.MANUAL_COMPANY ?? "01900000-0000-7000-8000-000000000102");
  const api = process.env.E2E_API_URL ?? "http://localhost:8000/api/v1";
  const req = await playwright.request.newContext();
  const r = await req.get(`${api}/me/modules`, { headers: { Authorization: `Bearer ${who.token}`, "X-Company-Id": who.company ?? "", Accept: "application/json" } });
  const body = (await r.json()) as { data: typeof modules | { modules: typeof modules } };
  modules = Array.isArray(body.data) ? body.data : body.data.modules;
  modules = modules.filter((m) => m.role_can_use && m.mode !== "disabled_by_company");
  await req.dispose();
  fs.mkdirSync(path.join(OUT, "completa"), { recursive: true });
  save("modulos.json", modules);
});

const GENERAL: [string, string][] = [
  ["00-inicio", "/inicio"],
  ["00-cuenta", "/cuenta"],
  ["00-suscripcion", "/cuenta/suscripcion"],
  ["00-soporte", "/soporte"],
  ["00-garita", "/garita"],
];

test("pantallas generales", async ({ browser }) => {
  test.setTimeout(15 * 60_000);
  const { context, page } = await openAs(browser, who);
  await asUsualBrowser(page);
  const errors: string[] = [];
  page.on("console", (m) => { if (m.type() === "error") errors.push(m.text()); });
  try {
    for (const [name, url] of GENERAL) {
      if (ONLY.length && !ONLY.includes(name.toUpperCase())) continue;
      errors.length = 0;
      await page.goto(url, { waitUntil: "domcontentloaded" });
      await settle(page, 120_000);
      await page.waitForTimeout(1500);
      await shot(page, name);
      append(await inspect(page, name, [...errors]));
    }
  } finally {
    await context.close();
  }
});

test("cada módulo y sus pestañas", async ({ browser }) => {
  test.setTimeout(180 * 60_000);
  const { context, page } = await openAs(browser, who);
  await asUsualBrowser(page);
  const errors: string[] = [];
  page.on("console", (m) => { if (m.type() === "error") errors.push(m.text()); });
  try {
    for (const m of modules) {
      if (ONLY.length && !ONLY.includes(m.code)) continue;
      const code = m.code.toLowerCase();
      errors.length = 0;
      await page.goto(`/m/${code}`, { waitUntil: "domcontentloaded" });
      await settle(page, 120_000);
      await page.waitForTimeout(1500);
      await shot(page, `${m.code}`);
      append(await inspect(page, m.code, [...errors]));
      // Cada pestaña de registros del módulo.
      const tabs = page.getByRole("tablist", { name: "Registros del módulo" }).getByRole("tab");
      // MANUAL_TABS=0: solo la primera pantalla de cada módulo (más rápido).
      const n = process.env.MANUAL_TABS === "0" ? 1 : await tabs.count();
      for (let i = 1; i < n; i++) {
        errors.length = 0;
        const label = ((await tabs.nth(i).innerText()).trim().split("\n")[0] ?? `t${i}`).replace(/[^\p{L}\p{N} ]/gu, "").trim();
        await tabs.nth(i).click();
        await settle(page, 60_000);
        await page.waitForTimeout(1200);
        const section = page.getByRole("tablist", { name: "Registros del módulo" });
        await section.scrollIntoViewIfNeeded();
        await shot(page, `${m.code}-t${String(i).padStart(2, "0")}`);
        append(await inspect(page, `${m.code} › ${label}`, [...errors]));
      }
      await expect(page.locator("body")).toBeVisible();
    }
  } finally {
    await context.close();
  }
});

// Segunda pasada (MANUAL_FORMS=1): en cada módulo, el formulario «Nuevo…» y la ficha del primer registro de cada pestaña.
test("formularios y fichas", async ({ browser }) => {
  test.skip(!process.env.MANUAL_FORMS, "solo con MANUAL_FORMS=1");
  test.setTimeout(240 * 60_000);
  const { context, page } = await openAs(browser, who);
  await asUsualBrowser(page);
  const errors: string[] = [];
  page.on("console", (m) => { if (m.type() === "error") errors.push(m.text()); });
  const close = async () => {
    await page.keyboard.press("Escape");
    const discard = page.getByRole("button", { name: /^(Descartar|Salir sin guardar|Sí, descartar)/ });
    if (await discard.isVisible().catch(() => false)) await discard.click();
    await page.getByRole("dialog").last().waitFor({ state: "hidden", timeout: 5_000 }).catch(() => undefined);
  };
  try {
    for (const m of modules) {
      if (ONLY.length && !ONLY.includes(m.code)) continue;
      await page.goto(`/m/${m.code.toLowerCase()}`, { waitUntil: "domcontentloaded" });
      await settle(page, 120_000);
      await page.waitForTimeout(1200);
      const tabs = page.getByRole("tablist", { name: "Registros del módulo" }).getByRole("tab");
      const n = Math.max(1, await tabs.count());
      for (let i = 0; i < n; i++) {
        if (await tabs.count()) { await tabs.nth(i).click(); await settle(page, 60_000); await page.waitForTimeout(800); }
        const suffix = `${m.code}-t${String(i).padStart(2, "0")}`;
        // El botón principal «Nuevo…» / «Nueva…» de la lista.
        const add = page.locator("main").getByRole("button", { name: /^\+?\s*Nuev[oa]s?\b/ }).last();
        if (await add.isVisible().catch(() => false)) {
          errors.length = 0;
          await add.click();
          // Con varias formas de crear, el botón abre un menú: se elige el formulario.
          const form = page.getByRole("menuitem", { name: /formulario/i }).first();
          if (await form.isVisible({ timeout: 500 }).catch(() => false)) await form.click();
          const dlg = page.getByRole("dialog").last();
          if (await dlg.waitFor({ state: "visible", timeout: 10_000 }).then(() => true, () => false)) {
            await page.waitForTimeout(800);
            await page.screenshot({ path: path.join(OUT, `${suffix}-nuevo.png`) });
            append(await inspect(page, `${suffix} › nuevo`, [...errors]));
          }
          await close();
        }
        // La ficha del primer registro.
        const row = page.locator("main table tbody tr").first();
        if (await row.isVisible().catch(() => false)) {
          errors.length = 0;
          await row.locator("td").nth(1).click().catch(() => undefined);
          const dlg = page.getByRole("dialog").last();
          if (await dlg.waitFor({ state: "visible", timeout: 10_000 }).then(() => true, () => false)) {
            await settle(page, 30_000).catch(() => undefined);
            await page.waitForTimeout(1200);
            await page.screenshot({ path: path.join(OUT, `${suffix}-ficha.png`) });
            append(await inspect(page, `${suffix} › ficha`, [...errors]));
            await close();
          } else if (!page.url().includes(`/m/${m.code.toLowerCase()}`)) {
            // Algunas filas abren su propia pantalla (curso, trabajador, procedimiento).
            await settle(page, 60_000).catch(() => undefined);
            await page.waitForTimeout(1200);
            await page.screenshot({ path: path.join(OUT, `${suffix}-ficha.png`) });
            append(await inspect(page, `${suffix} › ficha`, [...errors]));
            await page.goBack();
            await settle(page, 60_000).catch(() => undefined);
          }
        }
      }
    }
  } finally {
    await context.close();
  }
});

// Tercera pasada (MANUAL_EXTRAS=1): pantallas comunes de la cabecera y el ingreso al sistema.
test("pantallas comunes", async ({ browser }) => {
  test.skip(!process.env.MANUAL_EXTRAS, "solo con MANUAL_EXTRAS=1");
  test.setTimeout(20 * 60_000);
  // Ingreso (sin sesión).
  const anon = await openAs(browser, null);
  await anon.page.goto("/login", { waitUntil: "domcontentloaded" });
  await anon.page.waitForTimeout(2500);
  await anon.page.screenshot({ path: path.join(OUT, "x-login.png") });
  await anon.page.goto("/recuperar", { waitUntil: "domcontentloaded" });
  await anon.page.waitForTimeout(2000);
  await anon.page.screenshot({ path: path.join(OUT, "x-recuperar.png") });
  await anon.context.close();

  const { context, page } = await openAs(browser, who);
  await asUsualBrowser(page);
  try {
    const home = async () => { await page.goto("/inicio", { waitUntil: "domcontentloaded" }); await settle(page, 120_000); await page.waitForTimeout(1500); };
    await home();
    await page.getByRole("button", { name: /^Avisos/ }).click();
    await page.waitForTimeout(1500);
    await page.screenshot({ path: path.join(OUT, "x-avisos.png") });
    await page.keyboard.press("Escape");
    await home();
    await page.locator("header").getByRole("button", { name: /Carla Mendoza/ }).click();
    await page.waitForTimeout(800);
    await page.screenshot({ path: path.join(OUT, "x-menu-usuario.png") });
    await page.keyboard.press("Escape");
    await home();
    await page.getByRole("button", { name: "Ayuda" }).first().click();
    await page.waitForTimeout(1500);
    await page.screenshot({ path: path.join(OUT, "x-ayuda.png") });
    await page.keyboard.press("Escape");
    await home();
    const search = page.getByPlaceholder("Buscar trabajador, módulo o registro");
    await search.click();
    await search.fill("ruido");
    await page.waitForTimeout(2500);
    await page.screenshot({ path: path.join(OUT, "x-busqueda.png") });
    await page.keyboard.press("Escape");
    await home();
    const ia = page.locator("header").getByRole("button").filter({ hasNot: page.getByText(/Carla/) }).nth(1);
    await ia.click().catch(() => undefined);
    await page.waitForTimeout(1500);
    await page.screenshot({ path: path.join(OUT, "x-boton-2.png") });
    // Indicador con su explicación «?».
    await home();
    await page.getByRole("button", { name: /^\?$|Cómo se calcula|Explicación/ }).first().click().catch(() => undefined);
    await page.waitForTimeout(1200);
    await page.screenshot({ path: path.join(OUT, "x-indicador.png") });
    // Una lista con filtros aplicados y la ficha de un trabajador.
    await page.goto("/m/trb", { waitUntil: "domcontentloaded" });
    await settle(page, 120_000);
    await page.waitForTimeout(1500);
    await page.locator("main table tbody tr").first().locator("td").nth(1).click();
    await page.waitForTimeout(3000);
    await page.screenshot({ path: path.join(OUT, "x-ficha-trabajador.png") });
  } finally {
    await context.close();
  }
});

// Cuarta pasada (MANUAL_DETALLES=1): las acciones clave que el manual explica paso a paso.
type Step = { name: string; url: string; tab?: string; click?: RegExp; item?: RegExp; row?: boolean; text?: string; full?: boolean };
const DETALLES: Step[] = [
  { name: "d-ipc-matriz", url: "/m/ipc", text: "IPERC Estructuras", full: true },
  { name: "d-acc-registrar", url: "/m/acc", click: /^Registrar evento$/ },
  { name: "d-acr-ficha", url: "/m/acr", row: true },
  { name: "d-ins-ficha", url: "/m/ins", tab: "Inspecciones", row: true },
  { name: "d-cap-ficha", url: "/m/cap", tab: "Capacitaciones", row: true },
  { name: "d-cap-certificados", url: "/m/cap", tab: "Certificados" },
  { name: "d-emo-ordenes", url: "/m/emo", tab: "Órdenes de examen" },
  { name: "d-usr-invitar", url: "/m/usr", click: /^Invitar usuario$/ },
  { name: "d-usr-lista", url: "/m/usr", text: "Invitar usuario", full: false },
  { name: "d-sun-expediente", url: "/m/sun", click: /Generar expediente/ },
  { name: "d-fot-ficha", url: "/m/fot", tab: "Fotochecks", row: true },
  { name: "d-doc-subir", url: "/m/doc", click: /^Subir documento$/ },
  { name: "d-aul-curso", url: "/m/aul", text: "Inducción virtual", full: true },
  { name: "d-pas-programa", url: "/m/pas", text: "Programa Anual de SST 2026 (PASST)", full: true },
  { name: "d-inv-ficha", url: "/m/inv", row: true },
  { name: "d-act-ficha", url: "/m/act", tab: "Bandeja de reportes", row: true },
  { name: "d-epp-entregas", url: "/m/epp", tab: "Entregas" },
  { name: "d-reg-vista", url: "/m/reg", full: true },
  { name: "d-trb-carga", url: "/m/trb", click: /^Nuevo trabajador$/, item: /^Importar desde Excel/ },
];

test("detalles", async ({ browser }) => {
  test.skip(!process.env.MANUAL_DETALLES, "solo con MANUAL_DETALLES=1");
  test.setTimeout(60 * 60_000);
  const { context, page } = await openAs(browser, who);
  await asUsualBrowser(page);
  try {
    for (const s of DETALLES) {
      if (ONLY.length && !ONLY.includes(s.name.toUpperCase())) continue;
      try {
        await page.goto(s.url, { waitUntil: "domcontentloaded" });
        await settle(page, 120_000);
        await page.waitForTimeout(1500);
        if (s.tab) {
          await page.getByRole("tablist", { name: "Registros del módulo" }).getByRole("tab", { name: new RegExp(`^${s.tab}`) }).click();
          await settle(page, 60_000);
          await page.waitForTimeout(1200);
          await page.getByRole("tablist", { name: "Registros del módulo" }).scrollIntoViewIfNeeded();
        }
        if (s.click) {
          await page.locator("main").getByRole("button", { name: s.click }).first().click();
          if (s.item) await page.getByRole("menuitem", { name: s.item }).click();
          await page.waitForTimeout(2000);
        }
        if (s.text) {
          const t = page.locator("main").getByText(s.text, { exact: false }).first();
          if (s.full === false) await t.scrollIntoViewIfNeeded();
          else { await t.click(); await settle(page, 60_000).catch(() => undefined); await page.waitForTimeout(2500); }
        }
        if (s.row) {
          // La lista de registros es la última tabla de la página (arriba puede haber tableros con tablas).
          const row = page.locator("main table").last().locator("tbody tr").first();
          await row.locator("td").nth(1).click();
          await page.waitForTimeout(2500);
        }
        await page.screenshot({ path: path.join(OUT, `${s.name}.png`) });
        if (s.full) await page.screenshot({ path: path.join(OUT, "completa", `${s.name}.png`), fullPage: true });
      } catch (e) {
        append([{ screen: s.name, kind: "detalle", detail: String(e).slice(0, 200) }]);
      }
    }
  } finally {
    await context.close();
  }
});
