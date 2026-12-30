"use client";

// App del trabajador (PWA, docs/07 §5.2): estructura simple para el celular, con su propio menú lateral (no el de gestión).
// Cabecera con la empresa y tu nombre, botón para volver y «Salir». Sin sesión: ingreso con PIN si este equipo ya se
// activó, o el ingreso normal.

import { confirmDialog } from "@/components/ui/Dialogs";
import { usePathname, useRouter } from "next/navigation";
import { useCallback, useEffect, useState } from "react";
import { AppContext, type AppState } from "@/components/AppContext";
import { useI18n } from "@/components/I18nProvider";
import { IdleGuard } from "@/components/IdleGuard";
import { LegalPendingGate } from "@/components/LegalPendingGate";
import { OfflineIndicator } from "@/components/OfflineIndicator";
import { OfflinePinGate } from "@/components/OfflinePinGate";
import { Icon } from "@/components/ui/Icon";
import { HelpButton } from "@/components/HelpButton";
import { ProductUpdatesButton } from "@/components/ProductUpdatesButton";
import { WorkerMenu } from "@/components/worker/WorkerMenu";
import { WorkerContext } from "@/components/worker/WorkerContext";
import { api, ApiError } from "@/lib/api";
import { normalizeLocale, type I18nKey } from "@/lib/i18n";
import { pendingCount } from "@/lib/offline";
import { session } from "@/lib/session";
import type { CompanyOption, ModuleItem, User } from "@/lib/types";
import { errorText, workerApi, workerDevice, type WorkerHome } from "@/lib/workerApp";

/** Nombre de cada pantalla del portal, para la ayuda contextual (WEB-32). */
const WORKER_SCREENS: Record<string, string> = {
  "/mi": "Mi espacio", "/mi/fotocheck": "Mi fotocheck", "/mi/pendientes": "Mis pendientes", "/mi/avisos": "Mis avisos", "/mi/iperc": "Mi IPERC",
  "/mi/risst": "RISST", "/mi/mapa": "Mapa de riesgos", "/mi/reportar": "Reportar", "/mi/acciones": "Mis acciones", "/mi/capacitaciones": "Mis capacitaciones",
  "/mi/epp": "Mi EPP", "/mi/salud": "Mis resultados médicos", "/mi/comite": "Elección del comité", "/mi/ficha": "Mi ficha", "/mi/accesos": "Mis accesos",
  "/mi/legajo": "Mi legajo", "/mi/privacidad": "Mis datos personales", "/mi/petar": "Mis permisos de trabajo", "/mi/simulacros": "Simulacros y mi brigada", "/mi/equipo": "Reportar un equipo",
};

export default function WorkerLayout({ children }: { children: React.ReactNode }) {
  const router = useRouter();
  const pathname = usePathname();
  const { setLocale, t } = useI18n();
  const [app, setApp] = useState<AppState | null>(null);
  const [home, setHome] = useState<WorkerHome | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [menu, setMenu] = useState(false);
  useEffect(() => setMenu(false), [pathname]);
  useEffect(() => {
    if (!menu) return;
    const esc = (e: KeyboardEvent) => e.key === "Escape" && setMenu(false);
    document.addEventListener("keydown", esc);
    return () => document.removeEventListener("keydown", esc);
  }, [menu]);

  const reload = useCallback(async () => {
    setHome(await workerApi<WorkerHome>(""));
  }, []);

  useEffect(() => {
    if (!session.getToken()) {
      router.replace(workerDevice.get() ? "/mi/ingresar" : "/login");
      return;
    }
    if (!session.getCompanyId()) {
      const d = workerDevice.get();
      if (d) session.setCompanyId(d.company_id);
      else return router.replace("/select-company");
    }
    const companyId = session.getCompanyId();
    Promise.all([api<User>("/me"), api<{ data: CompanyOption[] }>("/me/companies")])
      .then(async ([user, companies]) => {
        const company = companies.data.find((c) => c.company_id === companyId);
        if (!company) return router.replace("/select-company");
        const [modules, h] = await Promise.all([api<{ data: ModuleItem[] }>("/me/modules", { withCompany: true }), workerApi<WorkerHome>("")]);
        if (user.locale) setLocale(normalizeLocale(user.locale));
        setApp({ user, company, modules: modules.data, companiesCount: companies.data.length });
        setHome(h);
      })
      .catch((e) => {
        if (e instanceof ApiError && e.status === 401) router.replace(workerDevice.get() ? "/mi/ingresar" : "/login");
        else setError(errorText(e));
      });
  }, [router]);

  async function logout() {
    const pending = await pendingCount().catch(() => 0);
    if (pending > 0 && !await confirmDialog(`Tienes ${pending} reporte(s) sin enviar. Se guardan en este equipo y se envían cuando vuelvas a ingresar. ¿Salir igual?`)) return;
    await api("/auth/logout", { method: "POST" }).catch(() => undefined);
    session.clear();
    router.replace(workerDevice.get() ? "/mi/ingresar" : "/login");
  }

  if (error) {
    return (
      <main className="mx-auto min-h-screen max-w-lg space-y-3 bg-bg p-4">
        <p role="alert" className="rounded-2xl border border-line bg-surface p-4 text-bad">{error}</p>
        <button onClick={logout} className="h-12 w-full rounded-xl border border-line bg-surface font-semibold">{t("common.exit")}</button>
      </main>
    );
  }
  if (!app || !home) return <main className="min-h-screen bg-bg p-4 text-muted">{t("common.loading")}</main>;

  const isHome = pathname === "/mi";
  const basePath = pathname.split("/").slice(0, 3).join("/");
  const screenKey = `worker.screen.${basePath}` as I18nKey;
  const screenLabel = WORKER_SCREENS[basePath] ? t(screenKey) : undefined;
  return (
    <AppContext.Provider value={app}>
      <WorkerContext.Provider value={{ home, reload }}>
        <IdleGuard onLogout={logout} />
        <div className="flex min-h-screen bg-bg text-fg">
          <aside className="sticky top-0 hidden h-screen w-[17rem] shrink-0 bg-side text-white md:block">
            <WorkerMenu home={home} companyId={app.company.company_id} onLogout={logout} />
          </aside>
          {menu && (
            <div className="fixed inset-0 z-50 md:hidden" role="dialog" aria-modal="true" aria-label="Menú">
              <button className="absolute inset-0 bg-black/40" aria-label="Cerrar menú" onClick={() => setMenu(false)} />
              <aside className="relative h-full w-[85vw] max-w-80 bg-side pt-[env(safe-area-inset-top)] text-white">
                <WorkerMenu home={home} companyId={app.company.company_id} onClose={() => setMenu(false)} onLogout={logout} />
              </aside>
            </div>
          )}
          <div className="min-w-0 flex-1">
          <header className="sticky top-0 z-40 border-b border-line bg-surface pt-[env(safe-area-inset-top)]">
            <div className="mx-auto flex h-16 max-w-2xl items-center gap-2 px-4">
              {!isHome && (
                <button onClick={() => (window.history.length > 1 ? router.back() : router.push("/mi"))} aria-label={t("common.back")}
                  className="grid h-12 w-12 shrink-0 place-items-center rounded-xl border border-line hover:border-brand">
                  <Icon name="back" size={20} />
                </button>
              )}
              <div className="min-w-0 flex-1">
                <p className="truncate font-display font-semibold leading-tight">{home.company.name}</p>
                <p className="truncate text-sm text-muted">{home.worker.full_name}</p>
              </div>
              {/* WEB-62 y WEB-32: novedades del producto y ayuda de la pantalla, como en la app de la empresa. */}
              <ProductUpdatesButton />
              <HelpButton noSupport screenName={screenLabel} />
              <button type="button" onClick={() => setMenu(true)} aria-expanded={menu} className="inline-flex h-12 shrink-0 items-center gap-2 rounded-xl border border-line px-3 font-semibold hover:border-brand md:hidden">
                <Icon name="menu" size={18} /> Menú
              </button>
            </div>
          </header>
          <main className="mx-auto max-w-2xl space-y-4 px-4 pb-[calc(2rem+env(safe-area-inset-bottom))] pt-4">
            <OfflineIndicator />
            <OfflinePinGate />
            <LegalPendingGate />
            {children}
          </main>
          </div>
        </div>
      </WorkerContext.Provider>
    </AppContext.Provider>
  );
}
