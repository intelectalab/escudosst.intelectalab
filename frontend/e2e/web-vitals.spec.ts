// Prueba de rendimiento del sitio público (M-WEB criterio 19, RN-WEB-10): cada plantilla pública, abierta en un
// celular de gama media con red lenta simulada, cumple los umbrales de Core Web Vitals que están como parámetros
// (web.cwv_lcp_target, web.cwv_inp_target, web.cwv_cls_target; los mismos que usa el reporte de Web Vitals del sitio).
//
// Condiciones (las de Lighthouse para celular): pantalla 412×823, «Slow 4G» (562,5 ms de latencia, 1,6 Mbps de bajada,
// 750 kbps de subida) y CPU 4 veces más lenta. Mide en el navegador: LCP y CLS con PerformanceObserver al cargar la
// página; INP con un toque real (abrir el menú del celular) y la duración del evento más lento.
// Solo tiene sentido contra el frontend compilado (next build), no contra el servidor de desarrollo:
//   E2E_BASE_URL=http://localhost:3100 npx playwright test e2e/web-vitals.spec.ts
// Las páginas a medir se pueden cambiar con E2E_VITALS_PATHS="/,/planes" y el informe queda en test-results/web-vitals.json.

import { test, expect, type Page } from "@playwright/test";
import fs from "node:fs";
import { psql } from "./support/auth";

const PATHS = (process.env.E2E_VITALS_PATHS ?? "/,/producto,/planes,/como-funciona,/casos,/novedades,/preguntas-frecuentes,/herramientas/calculadora-multas,/demo,/ayuda")
  .split(",").map((p) => p.trim()).filter(Boolean);

function target(key: string, fallback: number): number {
  try {
    const v = psql(`select value from legal_parameters where key = '${key}' and company_id is null and deleted_at is null order by valid_from desc nulls last limit 1`).trim();
    return v ? Number(v) : fallback;
  } catch {
    return fallback;
  }
}

const LIMITS = { lcp: target("web.cwv_lcp_target", 2500), inp: target("web.cwv_inp_target", 200), cls: target("web.cwv_cls_target", 0.1) };
const results: Array<{ path: string; lcp: number; cls: number; inp: number | null }> = [];

test.use({ viewport: { width: 412, height: 823 }, deviceScaleFactor: 1.75, isMobile: true, hasTouch: true, serviceWorkers: "block",
  userAgent: "Mozilla/5.0 (Linux; Android 11; moto g power (2022)) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Mobile Safari/537.36" });
// Cada página es independiente: si una supera un límite, las demás se miden igual. Cada resultado se agrega al informe
// al terminar su prueba (un fallo reinicia el proceso de Playwright y perdería lo que estuviera solo en memoria).
const REPORT = "test-results/web-vitals.json";
// Una página a la vez (en orden, sin otra prueba al lado que comparta el procesador y altere la medición). Playwright vacía
// test-results al empezar, así que el informe empieza limpio en cada corrida.
test.describe.configure({ mode: "default" });
function save(r: { path: string; lcp: number; cls: number; inp: number | null }) {
  fs.mkdirSync("test-results", { recursive: true });
  const prev = fs.existsSync(REPORT) ? (JSON.parse(fs.readFileSync(REPORT, "utf8")) as { results: typeof results }) : { results: [] };
  const all = [...prev.results.filter((x) => x.path !== r.path), r];
  fs.writeFileSync(REPORT, JSON.stringify({ limits: LIMITS, results: all }, null, 2));
}

async function throttle(page: Page) {
  const cdp = await page.context().newCDPSession(page);
  await cdp.send("Network.enable");
  await cdp.send("Network.emulateNetworkConditions", { offline: false, latency: 562.5, downloadThroughput: (1638.4 * 1024) / 8, uploadThroughput: (750 * 1024) / 8 });
  await cdp.send("Emulation.setCPUThrottlingRate", { rate: 4 });
}

async function observe(page: Page) {
  await page.addInitScript(() => {
    const w = window as unknown as { __v: { lcp: number; cls: number; inp: number } };
    w.__v = { lcp: 0, cls: 0, inp: 0 };
    new PerformanceObserver((l) => { for (const e of l.getEntries()) w.__v.lcp = e.startTime; }).observe({ type: "largest-contentful-paint", buffered: true });
    new PerformanceObserver((l) => {
      for (const e of l.getEntries() as Array<PerformanceEntry & { value: number; hadRecentInput: boolean }>) if (!e.hadRecentInput) w.__v.cls += e.value;
    }).observe({ type: "layout-shift", buffered: true });
    new PerformanceObserver((l) => { for (const e of l.getEntries()) w.__v.inp = Math.max(w.__v.inp, e.duration); })
      .observe({ type: "event", buffered: true, durationThreshold: 16 } as PerformanceObserverInit);
  });
}

for (const path of PATHS) {
  test(`rendimiento en celular con red lenta: ${path}`, async ({ page }) => {
    test.setTimeout(180_000);
    await observe(page);
    // Primero sin limitar, para que el servidor ya tenga la página lista (mide al visitante, no la primera compilación).
    await page.goto(path, { waitUntil: "load" });
    await throttle(page);
    await page.goto(path, { waitUntil: "load" });
    await page.waitForTimeout(3000);   // el LCP puede llegar después del evento «load»
    const menu = page.getByRole("button", { name: "Abrir menú" });
    let inp: number | null = null;
    if (await menu.isVisible().catch(() => false)) {
      await menu.tap();
      await page.getByRole("dialog", { name: "Menú" }).waitFor({ state: "visible", timeout: 15_000 });
      await page.waitForTimeout(500);
    }
    const v = await page.evaluate(() => (window as unknown as { __v: { lcp: number; cls: number; inp: number } }).__v);
    if (await menu.count()) inp = Math.round(v.inp);
    const r = { path, lcp: Math.round(v.lcp), cls: Math.round(v.cls * 1000) / 1000, inp };
    results.push(r);
    save(r);
    console.log(`${path}: LCP ${r.lcp} ms (máx. ${LIMITS.lcp}) · CLS ${r.cls} (máx. ${LIMITS.cls}) · INP ${r.inp ?? "—"} ms (máx. ${LIMITS.inp})`);

    expect.soft(r.lcp, `LCP de ${path}`).toBeGreaterThan(0);
    expect.soft(r.lcp, `LCP de ${path}`).toBeLessThanOrEqual(LIMITS.lcp);
    expect.soft(r.cls, `CLS de ${path}`).toBeLessThanOrEqual(LIMITS.cls);
    if (r.inp !== null) expect.soft(r.inp, `INP de ${path}`).toBeLessThanOrEqual(LIMITS.inp);
  });
}

