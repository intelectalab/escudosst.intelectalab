// Revisor del sitio público: recorre las páginas a las que se llega con un clic (menú, menú del celular y pie) y,
// en cada ancho, avisa de textos o botones montados unos sobre otros, cosas que se salen por la derecha y
// desplazamiento horizontal. Guarda capturas de página completa para mirarlas a ojo.
// Uso (con el frontend en http://localhost:3000):  node e2e/site-audit.mjs [carpeta-de-capturas] [ruta ...]
import { chromium } from "playwright";
import fs from "node:fs";
import path from "node:path";

const BASE = process.env.E2E_BASE_URL ?? "http://localhost:3000";
const WIDTHS = [1440, 1280, 1024, 768, 375];
const OUT = process.argv[2] ?? "audit-shots";
const ONLY = process.argv.slice(3);
fs.mkdirSync(OUT, { recursive: true });

// Revisión dentro de la página: devuelve problemas encontrados en la posición de desplazamiento actual.
function check() {
  const W = document.documentElement.clientWidth;
  const res = { hscroll: document.documentElement.scrollWidth - W, offRight: [], overlaps: [] };
  const style = (e) => getComputedStyle(e);
  const visible = (e) => {
    // Dentro de una pregunta cerrada (<details> sin abrir) solo se ve el <summary>.
    const det = e.closest("details");
    if (det && !det.open && !e.closest("summary")) return false;
    for (let p = e; p && p !== document.body; p = p.parentElement) {
      const s = style(p);
      if (s.display === "none" || s.visibility === "hidden" || Number(s.opacity) === 0) return false;
    }
    const r = e.getBoundingClientRect();
    return r.width > 1 && r.height > 1;
  };
  const clipAncestor = (e) => {
    for (let p = e.parentElement; p && p !== document.body; p = p.parentElement) {
      if (/(hidden|clip|auto|scroll)/.test(style(p).overflowX)) return p;
    }
    return null;
  };
  const label = (e) => `${e.tagName.toLowerCase()}${e.id ? "#" + e.id : ""} «${(e.innerText || e.getAttribute("aria-label") || e.getAttribute("alt") || "").trim().replace(/\s+/g, " ").slice(0, 50)}»`;
  // Las maquetas de pantallas y adornos (aria-hidden o data-mock) se montan a propósito: no se revisan por dentro.
  const skip = (e) => e.closest('[aria-hidden="true"], [data-audit-skip], [role="dialog"], svg');
  const all = [...document.body.querySelectorAll("*")].filter((e) => !skip(e) && visible(e));
  for (const e of all) {
    const r = e.getBoundingClientRect();
    if (r.right > W + 1 && !clipAncestor(e)) res.offRight.push(`${label(e)} termina en ${Math.round(r.right)} px (ancho ${W})`);
  }
  const leaves = all.filter(
    (e) =>
      /^(A|BUTTON|INPUT|SELECT|TEXTAREA|IMG)$/.test(e.tagName) ||
      [...e.childNodes].some((n) => n.nodeType === 3 && n.textContent.trim().length > 0),
  );
  // Elementos fijos (botones flotantes): position fixed en ellos o en un antepasado.
  const isFixed = (e) => {
    for (let p = e; p && p !== document.body; p = p.parentElement) if (style(p).position === "fixed") return true;
    return false;
  };
  const header = document.querySelector("body header");
  const rects = leaves.map((e) => {
    // Para textos se usan las cajas de cada línea (no la del bloque): un texto que pasa a otra línea no «choca»
    // con el de al lado y un párrafo ancho no choca con lo que tiene a su costado.
    let boxes = [e.getBoundingClientRect()];
    if (!/^(A|BUTTON|INPUT|SELECT|TEXTAREA|IMG)$/.test(e.tagName)) {
      const range = document.createRange();
      range.selectNodeContents(e);
      const list = [...range.getClientRects()].filter((r) => r.width > 0 && r.height > 0);
      if (list.length) boxes = list;
    }
    return { e, boxes, box: e.getBoundingClientRect(), fixed: isFixed(e), inHeader: !!header && header.contains(e) };
  });
  const hit = (A, B) => {
    for (const a of A) for (const b of B) {
      const x = Math.min(a.right, b.right) - Math.max(a.left, b.left);
      const y = Math.min(a.bottom, b.bottom) - Math.max(a.top, b.top);
      if (x > 3 && y > 3) return [x, y];
    }
    return null;
  };
  for (let i = 0; i < rects.length; i++) {
    for (let j = i + 1; j < rects.length; j++) {
      const a = rects[i], b = rects[j];
      if (a.e.contains(b.e) || b.e.contains(a.e)) continue;
      // La cabecera queda pegada arriba y el contenido pasa por debajo al bajar: eso no es un choque.
      if (a.inHeader !== b.inHeader) continue;
      // Botón dentro de un campo (p. ej. «Mostrar contraseña»): adorno a propósito.
      const inside = (o, i) => /^(INPUT|TEXTAREA|SELECT)$/.test(o.e.tagName) && i.box.left >= o.box.left - 1 && i.box.right <= o.box.right + 1 && i.box.top >= o.box.top - 1 && i.box.bottom <= o.box.bottom + 1;
      if (inside(a, b) || inside(b, a)) continue;
      // Botón que cubre toda una tarjeta o maqueta (p. ej. «reproducir» sobre la vista previa del video): a propósito.
      const covers = (o, i) => /^(A|BUTTON)$/.test(o.e.tagName) && o.box.width * o.box.height > 4 * i.box.width * i.box.height && i.box.left >= o.box.left - 1 && i.box.right <= o.box.right + 1 && i.box.top >= o.box.top - 1 && i.box.bottom <= o.box.bottom + 1;
      if (covers(a, b) || covers(b, a)) continue;
      const h = hit(a.boxes, b.boxes);
      if (h) {
        const [x, y] = h;
        // Solo lo que está a la vista importa para los elementos fijos (botones flotantes, cabecera).
        if ((a.fixed || b.fixed) && (Math.max(a.box.top, b.box.top) > innerHeight || Math.min(a.box.bottom, b.box.bottom) < 0)) continue;
        // Dos elementos del mismo flotante (p. ej. ícono y texto del botón de WhatsApp) no cuentan.
        if (a.fixed && b.fixed) continue;
        // Los botones flotantes siempre pasan por encima del contenido al bajar; lo que importa es que no tapen el
        // final del pie de página (que no tiene nada debajo para seguir bajando).
        // Por eso solo se cuentan con la página bajada hasta el final.
        const atEnd = scrollY + innerHeight >= document.documentElement.scrollHeight - 2;
        if (a.fixed !== b.fixed && (!atEnd || !(a.fixed ? b : a).e.closest("footer"))) continue;
        // Líneas de un mismo título con interlineado ajustado: se tocan unos píxeles de alto, no se montan.
        const minH = Math.min(...a.boxes.map((r) => r.height), ...b.boxes.map((r) => r.height));
        const ctrl = (o) => /^(A|BUTTON|INPUT|SELECT|TEXTAREA|IMG)$/.test(o.e.tagName);
        if (y < minH * 0.35 && !ctrl(a) && !ctrl(b)) continue;
        res.overlaps.push(`${label(a.e)} ⟷ ${label(b.e)} (${Math.round(x)}×${Math.round(y)} px)`);
      }
    }
  }
  return res;
}

const browser = await chromium.launch({ channel: "chrome" });
const ctx = await browser.newContext({ reducedMotion: "reduce", locale: "es-PE" });
// Aviso de cookies ya respondido (solo necesarias) para que no tape las páginas.
await ctx.addInitScript(() => {
  localStorage.setItem("escudo.cookies", JSON.stringify({ categories: { preferences: false, analytics: false, marketing: false }, at: new Date().toISOString() }));
});
const page = await ctx.newPage();

async function open(url, width) {
  await page.setViewportSize({ width, height: 900 });
  const r = await page.goto(BASE + url, { waitUntil: "load", timeout: 180_000 });
  await page.waitForLoadState("networkidle", { timeout: 30_000 }).catch(() => {});
  await page.waitForTimeout(400);
  return r?.status() ?? 0;
}

// 1) Páginas a las que se llega con un clic desde cabecera, menú del celular y pie.
let pages = ONLY;
const linked = new Set();
if (!pages.length) {
  for (const w of [1440, 375]) {
    await open("/", w);
    if (w === 375) {
      await page.getByRole("button", { name: "Abrir menú" }).click();
      await page.waitForTimeout(300);
    }
    const hrefs = await page.$$eval("header a, footer a, [role=dialog] a", (as) => as.map((a) => a.getAttribute("href") || ""));
    for (const h of hrefs) if (h.startsWith("/") && !h.startsWith("//")) linked.add(h.split("#")[0].split("?")[0] || "/");
  }
  pages = [...linked].sort();
  fs.writeFileSync(path.join(OUT, "enlazadas.json"), JSON.stringify(pages, null, 1));
}

// 2) Revisión en cada ancho, arriba y al final de la página (allí se ven los botones flotantes sobre el pie).
const report = [];
for (const url of pages) {
  for (const w of WIDTHS) {
    const status = await open(url, w);
    const top = await page.evaluate(check);
    // Se baja de a poco para que carguen las imágenes y bloques que aparecen al llegar.
    await page.evaluate(async () => {
      for (let y = 0; y < document.body.scrollHeight; y += 600) {
        window.scrollTo(0, y);
        await new Promise((r) => setTimeout(r, 40));
      }
      window.scrollTo(0, document.body.scrollHeight);
    });
    await page.waitForTimeout(300);
    const bottom = await page.evaluate(check);
    const name = `${(url === "/" ? "portada" : url.slice(1).replace(/\//g, "_"))}-${w}`;
    await page.screenshot({ path: path.join(OUT, name + ".png"), fullPage: true });
    const issues = {
      hscroll: Math.max(top.hscroll, bottom.hscroll),
      offRight: [...new Set([...top.offRight, ...bottom.offRight])],
      overlaps: [...new Set([...top.overlaps, ...bottom.overlaps])],
    };
    report.push({ url, width: w, status, ...issues });
    const bad = issues.hscroll > 0 || issues.offRight.length || issues.overlaps.length || status >= 400;
    console.log(`${bad ? "✗" : "✓"} ${url} @${w}${status >= 400 ? ` HTTP ${status}` : ""}${issues.hscroll > 0 ? ` desplazamiento horizontal ${issues.hscroll}px` : ""}${issues.offRight.length ? ` fuera:${issues.offRight.length}` : ""}${issues.overlaps.length ? ` montados:${issues.overlaps.length}` : ""}`);
  }
}
fs.writeFileSync(path.join(OUT, "reporte.json"), JSON.stringify(report, null, 1));
await browser.close();
const total = report.filter((r) => r.hscroll > 0 || r.offRight.length || r.overlaps.length || r.status >= 400).length;
console.log(`\n${report.length} revisiones, ${total} con problemas. Detalle en ${path.join(OUT, "reporte.json")}`);
process.exit(total ? 1 : 0);
