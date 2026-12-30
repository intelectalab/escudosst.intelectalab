"use client";

// EscudoSST · Panel de la plataforma (docs/07-pantallas-y-ux.md §1.11, SUS).
// Solo para el equipo de EscudoSST (users.is_platform_staff). No muestra datos de negocio de las empresas.
// El menú sigue al prototipo; lo que aún no se construye aparece deshabilitado («Próximamente»).
// En escritorio el menú se puede contraer: quedan los íconos y, al pasar el mouse, se despliega con los nombres.
// La preferencia se guarda en este navegador.

import Link from "next/link";
import { usePathname, useRouter } from "next/navigation";
import { useEffect, useState } from "react";
import { AppBrand } from "@/components/AppBrand";
import { IdleGuard } from "@/components/IdleGuard";
import { NotificationsBell } from "@/components/platform/NotificationsBell";
import { UserMenu } from "@/components/platform/UserMenu";
import { canManage, canView, type PlatformSection, PlatformUserContext, roleLabel } from "@/components/PlatformContext";
import { PlatformSearch } from "@/components/platform/PlatformSearch";
import { Icon } from "@/components/ui/Icon";
import { api, ApiError } from "@/lib/api";
import { session } from "@/lib/session";
import { canOpenScreen, SITE, siteEntry, siteScreenOf } from "@/lib/siteScreens";
import type { User } from "@/lib/types";

type Item = { href: string; label: string; icon: string; ready: boolean; section: PlatformSection | null };

const HOME = "/plataforma";

// Menú del panel del dueño según docs/07-pantallas-y-ux.md §5.6 y docs/03 §11:
// Cuentas (y suscripciones), Facturación, Planes, Catálogos, Métricas, Soporte, Salud; más Bitácora y Sitio web.
const SECTIONS: { title: string; items: Item[] }[] = [
  {
    title: "Clientes",
    items: [
      { href: "/plataforma/cuentas", label: "Cuentas y suscripciones", icon: "building", ready: true, section: "accounts" },
      { href: "/plataforma/facturacion", label: "Facturación", icon: "file", ready: true, section: "billing" },
      { href: "/plataforma/metricas", label: "Métricas", icon: "grid", ready: true, section: "metrics" },
      { href: "/plataforma/consultas", label: "Consultas de empresas", icon: "chat", ready: true, section: "tickets" },
      { href: "/plataforma/soporte", label: "Accesos de soporte", icon: "shield", ready: true, section: "support_access" },
    ],
  },
  {
    title: "Configuración",
    items: [
      { href: "/plataforma/planes", label: "Planes y módulos", icon: "tag", ready: true, section: "plans" },
      { href: "/plataforma/catalogos", label: "Catálogos globales", icon: "box", ready: true, section: "catalogs" },
      { href: "/plataforma/roles-empresas", label: "Roles de las empresas", icon: "shield", ready: true, section: "catalogs" },
      { href: "/plataforma/proveedores", label: "Proveedores y claves", icon: "plug", ready: true, section: "providers" },
      { href: "/plataforma/asistente", label: "Asistente IA", icon: "sparkle", ready: true, section: "assistant" },
      { href: SITE, label: "Sitio web", icon: "globe", ready: true, section: null },
    ],
  },
  {
    title: "Operación",
    items: [
      { href: "/plataforma/equipo", label: "Equipo de la plataforma", icon: "people", ready: true, section: "team" },
      { href: "/plataforma/bitacora", label: "Bitácora de auditoría", icon: "history", ready: true, section: "audit" },
      { href: "/plataforma/salud", label: "Salud del sistema", icon: "heart", ready: true, section: "health" },
    ],
  },
];

const COLLAPSE_KEY = "escudo.sidebar";

const EXTRA: Record<string, [string, string]> = {
  [HOME]: ["Inicio", "home"],
  "/plataforma/cuenta": ["Mi cuenta", "user"],
  "/plataforma/avisos": ["Avisos", "bell"],
};

/** Sección actual (para la barra superior). */
function current(pathname: string): [string, string] | null {
  const i = itemOf(pathname);
  return i ? [i.label, i.icon] : (EXTRA[pathname] ?? null);
}

/**
 * El menú de cada rol: solo sus secciones. «Sitio web» abre su primera pantalla del sitio y, si solo tiene una (Cobranzas:
 * Cotizaciones), lleva el nombre de esa pantalla.
 */
function menuFor(user: User): typeof SECTIONS {
  const site = siteEntry(user);
  return SECTIONS.map((s) => ({
    ...s,
    items: s.items.flatMap((i) => {
      if (i.section) return canView(user, i.section) ? [i] : [];
      return site ? [{ ...i, href: site.href, ...(site.only ? { label: site.label, icon: site.icon } : {}) }] : [];
    }),
  })).filter((s) => s.items.length > 0);
}

/** Secciones donde solo se mira: no hace falta avisar que no hay botones para cambiar. */
const ONLY_READ: PlatformSection[] = ["metrics", "audit"];

function itemOf(pathname: string): Item | null {
  for (const s of SECTIONS) for (const i of s.items) if (pathname === i.href || pathname.startsWith(i.href + "/")) return i;
  return null;
}

export default function PlatformLayout({ children }: { children: React.ReactNode }) {
  const router = useRouter();
  const pathname = usePathname();
  const [user, setUser] = useState<User | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [drawer, setDrawer] = useState(false);
  const [collapsed, setCollapsed] = useState(false);

  useEffect(() => {
    if (!session.getToken()) return router.replace("/login");
    api<User>("/me")
      .then((u) => (u.is_platform_staff ? setUser(u) : router.replace("/inicio")))
      .catch((err) => {
        if (err instanceof ApiError && err.status === 401) router.replace("/login");
        else setError(err instanceof Error ? err.message : "No pudimos cargar el panel.");
      });
  }, [router]);

  useEffect(() => setCollapsed(window.localStorage.getItem(COLLAPSE_KEY) === "collapsed"), []);
  // «Sitio web» en las migas lleva a Contacto, que es solo del Dueño: los demás van a su primera pantalla del sitio.
  useEffect(() => {
    if (!user || pathname !== SITE || canView(user, "site_settings")) return;
    const mine = siteEntry(user);
    if (mine) router.replace(mine.href);
  }, [user, pathname, router]);
  useEffect(() => setDrawer(false), [pathname]);

  function toggle() {
    setCollapsed((c) => {
      window.localStorage.setItem(COLLAPSE_KEY, c ? "open" : "collapsed");
      return !c;
    });
  }

  async function logout() {
    await api("/auth/logout", { method: "POST" }).catch(() => undefined);
    session.clear();
    router.replace("/login");
  }

  if (error) return <p className="p-8 text-bad">{error}</p>;
  if (!user) return <p className="p-8 text-muted">Cargando…</p>;

  const visible = menuFor(user);
  const moving = pathname === SITE && !canView(user, "site_settings") && siteEntry(user) !== null; // va camino a su primera pantalla

  // Con el menú contraído, los textos se ocultan y aparecen al pasar el mouse (el menú se despliega encima).
  const fade = (mini: boolean) => (mini ? "opacity-0 transition-opacity duration-150 group-hover/side:opacity-100" : "");

  const nav = (mini: boolean) => (
    <nav className="flex-1 space-y-3 overflow-y-auto overflow-x-hidden px-2.5 py-3 text-[13.5px] [scrollbar-width:none] [&::-webkit-scrollbar]:hidden" aria-label="Panel de la plataforma">
      <Link
        href={HOME}
        aria-current={pathname === HOME ? "page" : undefined}
        title={mini ? "Inicio" : undefined}
        className={`flex items-center gap-3 whitespace-nowrap rounded-xl py-1.5 pl-[7px] pr-3 transition-colors ${pathname === HOME ? "bg-white/[0.12] font-semibold text-white" : "text-white/75 hover:bg-white/[0.06] hover:text-white"}`}
      >
        <span className={`grid h-8 w-8 shrink-0 place-items-center rounded-lg ${pathname === HOME ? "bg-gradient-to-br from-brand to-[#3a9bea] text-white shadow-md shadow-brand/40" : "bg-white/[0.06]"}`}><Icon name="home" size={17} /></span>
        <span className={fade(mini)}>Inicio</span>
      </Link>
      {visible.map((s) => (
        <div key={s.title}>
          <div className="relative h-5">
            <p className={`absolute inset-x-0 top-0 whitespace-nowrap px-3 text-[10.5px] font-bold uppercase tracking-[0.12em] text-white/65 ${fade(mini)}`}>{s.title}</p>
            {mini && <span className="absolute left-4 right-4 top-2 h-px bg-white/10 transition-opacity group-hover/side:opacity-0" aria-hidden="true" />}
          </div>
          <ul className="space-y-0.5">
            {s.items.map((item) => {
              const base = item.section ? item.href : SITE;
              const active = pathname === base || pathname.startsWith(base + "/");
              const tile = `grid h-8 w-8 shrink-0 place-items-center rounded-lg transition-colors ${active ? "bg-gradient-to-br from-brand to-[#3a9bea] text-white shadow-md shadow-brand/40" : "bg-white/[0.06] text-white/75 group-hover/item:bg-white/15 group-hover/item:text-white"}`;
              return (
                <li key={item.href}>
                  {item.ready ? (
                    <Link
                      href={item.href}
                      aria-current={active ? "page" : undefined}
                      title={mini ? item.label : undefined}
                      className={`group/item relative flex items-center gap-3 whitespace-nowrap rounded-xl py-1.5 pl-[7px] pr-3 transition-colors ${active ? "bg-white/[0.12] font-semibold text-white" : "text-white/75 hover:bg-white/[0.06] hover:text-white"}`}
                    >
                      {active && <span className="absolute -left-2.5 top-1/2 h-6 w-1 -translate-y-1/2 rounded-r-full bg-[#5fb4f5]" aria-hidden="true" />}
                      <span className={tile}>
                        <Icon name={item.icon} size={17} />
                      </span>
                      <span className={fade(mini)}>{item.label}</span>
                    </Link>
                  ) : (
                    <span className="flex cursor-not-allowed items-center gap-3 whitespace-nowrap rounded-xl py-1.5 pl-[7px] pr-3 text-white/35" title="Próximamente">
                      <span className="grid h-8 w-8 shrink-0 place-items-center rounded-lg bg-white/[0.04]">
                        <Icon name={item.icon} size={17} />
                      </span>
                      <span className={`flex-1 ${fade(mini)}`}>{item.label}</span>
                      <Icon name="lock" size={13} />
                    </span>
                  )}
                </li>
              );
            })}
          </ul>
        </div>
      ))}
    </nav>
  );

  const brand = (mini: boolean) => (
    <div className="overflow-hidden whitespace-nowrap border-b border-white/10 px-[17px] py-4">
      {/* Contraído queda solo el escudo; al pasar el mouse, el logo completo. */}
      {mini && <div className="-ml-2 w-[50px] group-hover/side:hidden"><AppBrand light compact /></div>}
      <div className={mini ? "hidden group-hover/side:block" : ""}>
        <AppBrand light />
      </div>
      <div
        className={`overflow-hidden transition-all duration-200 ${mini ? "mt-0 max-h-0 opacity-0 group-hover/side:mt-3 group-hover/side:max-h-16 group-hover/side:opacity-100" : "mt-3 max-h-16"}`}
      >
        <p className="flex items-center gap-2 rounded-lg bg-white/[0.08] px-3 py-1.5 text-xs text-white/70 ring-1 ring-white/10">
          <span className="h-1.5 w-1.5 rounded-full bg-[#4ade80] shadow-[0_0_8px_#4ade80]" aria-hidden="true" />
          <span>
            <b className="font-semibold text-white">Plataforma</b> · panel interno
          </span>
        </p>
      </div>
    </div>
  );

  const here = current(pathname);
  const hereItem = itemOf(pathname);
  const siteScreen = siteScreenOf(pathname);
  const mine: PlatformSection[] = siteScreen?.sections ?? (hereItem?.section ? [hereItem.section] : []);
  const blocked = siteScreen ? !canOpenScreen(user, siteScreen) : mine.length > 0 && !canView(user, mine);
  const onlyLooks = !blocked && mine.length > 0 && user.platform_role !== "support" && !canManage(user, mine) && !mine.some((s) => ONLY_READ.includes(s));
  const toggleLabel = collapsed ? "Fijar el menú abierto" : "Contraer el menú";

  return (
    <PlatformUserContext.Provider value={user}>
      <IdleGuard onLogout={logout} />
      <div className="flex min-h-screen">
        {/* Hueco que ocupa el menú en escritorio; el menú va fijo encima para poder desplegarse sobre el contenido. */}
        <div className={`hidden shrink-0 transition-[width] duration-200 md:block ${collapsed ? "w-[68px]" : "w-60"}`} aria-hidden="true" />
        <aside
          className={`group/side fixed inset-y-0 left-0 z-40 hidden flex-col overflow-hidden bg-gradient-to-b from-side via-side to-[#082848] text-white/90 transition-[width,box-shadow] duration-200 md:flex ${
            collapsed ? "w-[68px] hover:w-60 hover:shadow-2xl" : "w-60"
          }`}
        >
          {brand(collapsed)}
          {nav(collapsed)}
          <div className="border-t border-white/10 px-2.5 py-2.5">
            <button type="button" onClick={toggle} className="group/item flex w-full items-center gap-3 whitespace-nowrap rounded-xl py-1.5 pl-[7px] pr-3 text-[13px] text-white/60 hover:bg-white/[0.06] hover:text-white" aria-label={toggleLabel}>
              <span className="grid h-8 w-8 shrink-0 place-items-center rounded-lg bg-white/[0.06]">
                <Icon name={collapsed ? "chevron" : "back"} size={16} />
              </span>
              <span className={fade(collapsed)}>{toggleLabel}</span>
            </button>
          </div>
        </aside>

        {drawer && (
          <div className="fixed inset-0 z-50 md:hidden" role="dialog" aria-modal="true" aria-label="Menú">
            <button className="absolute inset-0 bg-black/40" aria-label="Cerrar menú" onClick={() => setDrawer(false)} />
            <aside className="relative flex h-full w-72 flex-col bg-gradient-to-b from-side to-[#082848] text-white/90">
              {brand(false)}
              {nav(false)}
            </aside>
          </div>
        )}

        <div className="flex min-w-0 flex-1 flex-col">
          <header className="sticky top-0 z-30 flex h-16 items-center justify-between gap-3 border-b border-line bg-surface/90 px-4 backdrop-blur md:px-6">
            <div className="flex min-w-0 items-center gap-2">
              <button className="grid h-10 w-10 place-items-center rounded-xl text-muted hover:bg-bg hover:text-fg md:hidden" aria-label="Abrir menú" onClick={() => setDrawer(true)}>
                <Icon name="menu" size={20} />
              </button>
              <button className="hidden h-10 w-10 place-items-center rounded-xl text-muted hover:bg-bg hover:text-fg md:grid" aria-label={toggleLabel} title={toggleLabel} onClick={toggle}>
                <Icon name="sidebar" size={19} />
              </button>
              {here && (
                <p className="flex min-w-0 items-center gap-2 font-display font-semibold">
                  <span className="grid h-8 w-8 shrink-0 place-items-center rounded-lg bg-brand-soft text-brand-strong">
                    <Icon name={here[1]} size={16} />
                  </span>
                  <span className="truncate">{here[0]}</span>
                </p>
              )}
            </div>
            <PlatformSearch user={user} sections={visible.flatMap((sec) => sec.items.map((i) => ({ href: i.href, label: i.label, icon: i.icon, group: sec.title })))} />
            <div className="flex shrink-0 items-center gap-1.5">
              <NotificationsBell />
              <span className="mx-1 hidden h-8 w-px bg-line sm:block" aria-hidden="true" />
              <UserMenu name={user.full_name} email={user.email} role={roleLabel(user)} accountHref="/plataforma/cuenta" noticesHref="/plataforma/avisos" onLogout={logout} />
            </div>
          </header>
          <main className="flex-1 p-3 text-sm sm:p-4 xl:p-5">
            {moving ? (
              <p className="text-muted">Cargando…</p>
            ) : blocked ? (
              <div className="mx-auto mt-10 max-w-lg rounded-2xl border border-line bg-surface p-8 text-center shadow-sm">
                <Icon name="lock" size={24} className="mx-auto text-muted" />
                <p className="mt-2 font-semibold">«{siteScreen?.label ?? hereItem?.label}» no es parte de tu rol</p>
                <p className="mt-1 text-sm text-muted">Tu rol es {roleLabel(user)}. Si necesitas entrar aquí, pídeselo a un Dueño de la plataforma.</p>
                <Link href={HOME} className="mt-5 inline-flex h-11 items-center gap-2 rounded-lg bg-brand px-5 text-sm font-semibold text-white hover:bg-brand-strong">
                  <Icon name="back" size={16} /> Volver al inicio
                </Link>
              </div>
            ) : (
              <>
                {onlyLooks && (
                  <p className="mb-4 flex items-start gap-2 rounded-xl border border-line bg-surface px-4 py-2.5 text-sm text-muted">
                    <Icon name="eye" size={16} className="mt-0.5 shrink-0" /> Tu rol puede ver esta sección, pero no hacer cambios.
                  </p>
                )}
                {children}
              </>
            )}
          </main>
        </div>
      </div>
    </PlatformUserContext.Provider>
  );
}
