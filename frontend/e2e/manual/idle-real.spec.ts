// Cierre por inactividad con tiempo real (unos 8 minutos). No entra en la corrida normal: se pide con IDLE_REAL=1.
//   IDLE_REAL=1 npx playwright test e2e/manual/idle-real.spec.ts --workers=1 --retries=0
// El Dueño pone 5 minutos en el panel y, a la vez, se observan cinco sesiones: una quieta con dos pestañas, una con dos
// pestañas y uso en una sola, una con un video en marcha, una sin conexión y la del panel, que elige «Seguir trabajando».
import { type BrowserContext, expect, type Page, test } from "@playwright/test";
import { createSession, psql, type UserKey } from "../support/auth";

test.skip(!process.env.IDLE_REAL, "Tarda unos 8 minutos: se corre a pedido");

const clean = () => psql("delete from legal_parameters where company_id is null and key in ('idle_minutes','idle_minutes_medical') and source = 'panel'; update legal_parameters set valid_to = null where company_id is null and key in ('idle_minutes','idle_minutes_medical')");
const START = Date.now();
const log = (m: string) => console.log(`[${((Date.now() - START) / 1000).toFixed(0).padStart(4)} s] ${m}`);
const warning = (p: Page) => p.getByRole("alertdialog", { name: "¿Sigues ahí?" });
const wait = (ms: number) => new Promise((r) => setTimeout(r, ms));

test("se cierra de verdad a los 5 minutos y respeta el uso, el video y la falta de conexión", async ({ browser }) => {
  test.setTimeout(20 * 60_000);
  clean();
  const contexts: BrowserContext[] = [];
  const enter = async (user: UserKey) => {
    const s = createSession(user);
    const c = await browser.newContext({ serviceWorkers: "block", locale: "es-PE", timezoneId: "America/Lima", viewport: { width: 1200, height: 800 } });
    contexts.push(c);
    await c.addInitScript(([token, company]) => {
      if (sessionStorage.getItem("escudo.e2e")) return;
      sessionStorage.setItem("escudo.e2e", "1");
      sessionStorage.setItem("escudo.token", token);
      if (company) sessionStorage.setItem("escudo.companyId", company);
      localStorage.setItem("escudo.updates.seen", String(Date.now()));
    }, [s.token, s.company_id ?? ""] as const);
    return { c, id: s.token.split("|")[0] };
  };
  const open = async (c: BrowserContext, path: string) => {
    const p = await c.newPage();
    const told = p.waitForResponse((r) => r.url().includes("/auth/activity") && r.ok(), { timeout: 180_000 });
    await p.goto(path);
    await told;
    return p;
  };
  const alive = (id: string) => psql(`select count(*) from personal_access_tokens where id = '${id}'`) === "1";

  try {
    // El Dueño cambia el valor general desde su panel.
    const panel = await enter("plataforma");
    const admin = await open(panel.c, "/plataforma/catalogos?param=idle_minutes");
    const row = admin.locator("li").filter({ has: admin.getByText("idle_minutes", { exact: true }) }).first();
    await expect(row).toContainText("30");
    await expect(row).toContainText("Valor del servidor");
    await row.getByRole("button", { name: "Cambiar valor" }).click();
    const form = admin.locator("#param-version");
    await form.getByLabel("Minutos (5 a 120)").fill("3");
    await form.getByLabel("Motivo del cambio").fill("Comprobación con tiempo real");
    await admin.getByRole("button", { name: "Guardar versión" }).click();
    await expect(form).toContainText("entre 5 y 120");
    await form.getByLabel("Minutos (5 a 120)").fill("5");
    await admin.getByRole("button", { name: "Guardar versión" }).click();
    await expect(form).toBeHidden();
    log("panel: 3 rechazado, 5 guardado");
    await wait(61_000);   // el servidor recuerda el valor anterior un minuto

    const quiet = await enter("jefe");
    const q1 = await open(quiet.c, "/inicio");
    const q2 = await open(quiet.c, "/cuenta");
    const active = await enter("aprobador");
    const a1 = await open(active.c, "/inicio");
    const a2 = await open(active.c, "/cuenta");
    const media = await enter("medico");
    const m1 = await open(media.c, "/inicio");
    const off = await enter("esencial");
    const o1 = await open(off.c, "/inicio");
    await admin.reload();
    await wait(3_000);

    // Un video de verdad, hecho en el navegador, que dura más que el límite.
    await m1.evaluate(async () => {
      const canvas = document.createElement("canvas");
      canvas.width = canvas.height = 32;
      const g = canvas.getContext("2d")!;
      const rec = new MediaRecorder(canvas.captureStream(5));
      const parts: Blob[] = [];
      rec.ondataavailable = (e) => parts.push(e.data);
      const end = new Promise((r) => { rec.onstop = r; });
      rec.start();
      for (let i = 0; i < 40; i++) { g.fillStyle = `rgb(${i * 6},0,0)`; g.fillRect(0, 0, 32, 32); await new Promise((r) => setTimeout(r, 100)); }
      rec.stop();
      await end;
      const v = document.createElement("video");
      v.id = "leccion";
      v.muted = true;
      v.src = URL.createObjectURL(new Blob(parts, { type: "video/webm" }));
      v.addEventListener("ended", () => { v.currentTime = 0; void v.play(); });
      document.body.append(v);
      await v.play();
    });
    await o1.evaluate(() => localStorage.setItem("escudo.garita.queue", JSON.stringify([{ prueba: 1 }])));
    await off.c.setOffline(true);

    let polls = 0;
    q1.on("request", (r) => { if (r.url().includes("/api/v1/") && r.headers()["x-background"] === "1") polls++; });
    const t0 = Date.now();
    const at: Record<string, number> = {};
    const mark = (k: string) => { if (!(k in at)) { at[k] = (Date.now() - t0) / 1000; log(`${k} a los ${at[k].toFixed(0)} s`); } };
    let x = 0;
    let used = 0;
    log("empieza la espera");
    while (Date.now() - t0 < 6.5 * 60_000) {
      if (Date.now() - used > 20_000) { used = Date.now(); x = (x + 37) % 600; await a1.mouse.move(100 + x, 300); }
      if (await warning(q1).isVisible()) mark("quieta: aviso");
      if (await warning(q2).isVisible()) mark("quieta, pestaña 2: aviso");
      if (q1.url().includes("/login")) mark("quieta: cerrada");
      if (q2.url().includes("/login")) mark("quieta, pestaña 2: cerrada");
      for (const [k, p] of [["en uso", a1], ["en uso, pestaña 2", a2], ["video", m1], ["sin conexión", o1]] as const) {
        if (await warning(p).isVisible()) mark(`${k}: aviso`);
        if (p.url().includes("/login")) mark(`${k}: cerrada`);
      }
      if (!("panel: sigue" in at) && await warning(admin).isVisible()) {
        mark("panel: aviso");
        await admin.screenshot({ path: "test-results/aviso-inactividad.png" });
        await wait(5_000);
        await admin.getByRole("button", { name: "Seguir trabajando" }).click();
        await expect(warning(admin)).toBeHidden();
        mark("panel: sigue");
      }
      await wait(500);
    }

    expect(at["quieta: aviso"]).toBeGreaterThan(200);
    expect(at["quieta: cerrada"] - at["quieta: aviso"]).toBeGreaterThan(50);
    expect(at["quieta: cerrada"]).toBeLessThan(310);
    expect(at["quieta, pestaña 2: cerrada"]).toBeLessThan(315);
    await expect(q1.getByText("Tu sesión se cerró por seguridad")).toBeVisible();
    expect(alive(quiet.id)).toBe(false);
    log(`consultas automáticas de la quieta: ${polls}`);
    expect(polls).toBeGreaterThan(0);

    for (const k of ["en uso", "en uso, pestaña 2", "video", "sin conexión"]) {
      expect(at[`${k}: aviso`], `${k}: aviso`).toBeUndefined();
      expect(at[`${k}: cerrada`], `${k}: cerrada`).toBeUndefined();
    }
    expect(alive(active.id)).toBe(true);
    expect(alive(media.id)).toBe(true);
    expect(await m1.evaluate(() => (document.querySelector("#leccion") as HTMLVideoElement).paused)).toBe(false);
    expect(alive(panel.id)).toBe(true);
    expect(admin.url()).toContain("/plataforma");

    // Vuelve la conexión: recién ahí se cierra, y lo guardado en el equipo sigue.
    await off.c.setOffline(false);
    await o1.waitForURL(/\/login/, { timeout: 30_000 });
    expect(await o1.evaluate(() => localStorage.getItem("escudo.garita.queue"))).toBe('[{"prueba":1}]');
    log("sin conexión: se cerró al volver la señal y conserva lo guardado");
  } finally {
    clean();
    await Promise.all(contexts.map((c) => c.close().catch(() => undefined)));
  }
});
