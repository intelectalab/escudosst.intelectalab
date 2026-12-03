"use client";

// Cabecera del sitio público: logo, menú (con «Productos» desplegable), «Iniciar sesión» y CTA.
// Si la persona ya tiene sesión, muestra «Ir a mi panel».
// El menú no depende de un ancho fijo: se mide con copias invisibles y, si las opciones no caben en una fila
// junto al logo y los botones, pasan solas al menú ☰ (cajón lateral). Así sigue funcionando si mañana el dueño
// agrega otra opción o cambia los textos.

import Link from "next/link";
import { usePathname } from "next/navigation";
import { useCallback, useEffect, useLayoutEffect, useRef, useState } from "react";
import { SiteLogo } from "@/components/site/SiteLogo";
import { Icon } from "@/components/ui/Icon";
import { homeAnchorOf } from "@/lib/home";
import { session } from "@/lib/session";

type Props = {
  trialHref: string;
  demoHref: string;
  blogUrl: string | null;
  menu?: { label: string; url: string }[];
  /** Anclas de la portada cuya sección está apagada o sin datos: no se enlazan. */
  hiddenAnchors?: string[];
  logoUrl?: string | null;
  brandName?: string;
};

// Menú por defecto si la API no responde (el dueño lo edita en Sitio web › Marca y menú).
const DEFAULT_MENU = [
  { label: "Cómo funciona", url: "/como-funciona" },
  { label: "Planes", url: "/planes" },
  { label: "Sectores", url: "/sectores" },
  { label: "Recursos", url: "/recursos" },
  { label: "Contacto", url: "/demo?tipo=contacto" },
];

const PRODUCTS = [
  {
    href: "/producto",
    title: "Producto y módulos",
    text: "Todo lo que hace EscudoSST, por área",
    icon: "grid",
  },
  {
    href: "/complementos",
    title: "Complementos",
    text: "IA, app offline, paquetes por sector y más",
    icon: "box",
  },
  {
    href: "/planes#comparativa",
    title: "Comparativa por plan",
    text: "Qué incluye cada plan, módulo por módulo",
    icon: "check",
  },
];

/**
 * Cómo se arma la fila según el espacio: con menú y todos los botones, con menú sin «Agenda una demo»,
 * solo botones y ☰, o solo ☰. null = todavía sin medir (se usa el corte por ancho de pantalla de siempre).
 */
type Layout = { nav: boolean; demo: boolean; actions: boolean } | null;

const LINK = "whitespace-nowrap rounded-lg px-3 py-2 text-[15px] font-semibold";
const GAP = 16; // gap-4 entre logo, menú y botones

export function SiteHeader({ trialHref, demoHref, blogUrl, menu, hiddenAnchors = [], logoUrl = null, brandName = "EscudoSST" }: Props) {
  const pathname = usePathname();
  const [open, setOpen] = useState(false);
  const [products, setProducts] = useState(false);
  const [logged, setLogged] = useState(false);
  const [scrolled, setScrolled] = useState(false);
  const [layout, setLayout] = useState<Layout>(null);

  const rowRef = useRef<HTMLDivElement>(null);
  const logoRef = useRef<HTMLAnchorElement>(null);
  const navMeasure = useRef<HTMLDivElement>(null);
  const loginMeasure = useRef<HTMLSpanElement>(null);
  const demoMeasure = useRef<HTMLSpanElement>(null);
  const trialMeasure = useRef<HTMLSpanElement>(null);

  useEffect(() => setLogged(!!session.getToken()), []);
  useEffect(() => {
    setOpen(false);
    setProducts(false);
  }, [pathname]);
  useEffect(() => {
    const on = () => setScrolled(window.scrollY > 8);
    on();
    window.addEventListener("scroll", on, { passive: true });
    return () => window.removeEventListener("scroll", on);
  }, []);

  const items = menu ?? DEFAULT_MENU;
  // Fuera: anclas a secciones de la portada apagadas o sin datos. El blog se agrega solo si hay enlace
  // configurado y no está ya en el menú.
  const links = [
    ...items
      .filter((i) => {
        const a = homeAnchorOf(i.url);
        return !a || !hiddenAnchors.includes(a);
      })
      .map((i) => ({ href: homeAnchorOf(i.url) ? `/#${homeAnchorOf(i.url)}` : i.url, label: i.label })),
    ...(blogUrl && !items.some((i) => i.url === blogUrl) ? [{ href: blogUrl, label: "Blog" }] : []),
  ];
  const external = (href: string) => href.startsWith("http");
  const linksKey = links.map((l) => l.label).join("|");

  const measure = useCallback(() => {
    const row = rowRef.current;
    if (!row || !logoRef.current || !navMeasure.current) return;
    const cs = getComputedStyle(row);
    const avail = row.clientWidth - parseFloat(cs.paddingLeft) - parseFloat(cs.paddingRight);
    const w = (el: HTMLElement | null) => (el ? el.getBoundingClientRect().width : 0);
    const logo = w(logoRef.current);
    const nav = w(navMeasure.current);
    const login = w(loginMeasure.current);
    const demo = w(demoMeasure.current);
    const trial = w(trialMeasure.current);
    const burger = 44;
    const btns = (withDemo: boolean) => login + trial + (withDemo ? demo + 8 : 0) + 8;
    // Se elige la primera opción que cabe, de la más completa a la más simple (2 px de holgura por redondeo).
    const options: NonNullable<Layout>[] = [
      { nav: true, demo: true, actions: true },
      { nav: true, demo: false, actions: true },
      { nav: false, demo: true, actions: true },
      { nav: false, demo: false, actions: true },
    ];
    const need = (o: NonNullable<Layout>) => logo + GAP + (o.nav ? nav + GAP : burger + GAP) + btns(o.demo) + 2;
    const pick = options.find((o) => need(o) <= avail) ?? { nav: false, demo: false, actions: false };
    setLayout((prev) => (prev && prev.nav === pick.nav && prev.demo === pick.demo && prev.actions === pick.actions ? prev : pick));
  }, []);

  useLayoutEffect(() => {
    measure();
    const ro = new ResizeObserver(measure);
    if (rowRef.current) ro.observe(rowRef.current);
    if (logoRef.current) ro.observe(logoRef.current);
    // Las fuentes web cambian el ancho de los textos: se vuelve a medir cuando terminan de cargar.
    document.fonts?.ready.then(measure).catch(() => {});
    return () => ro.disconnect();
  }, [measure, linksKey, logged]);

  const loginLabel = logged ? "Ir a mi panel" : "Iniciar sesión";
  // Sin medir aún: el corte de siempre por ancho (lg). Ya medido: lo que de verdad cabe.
  const show = {
    nav: layout ? (layout.nav ? "flex" : "hidden") : "hidden lg:flex",
    actions: layout ? (layout.actions ? "flex" : "hidden") : "hidden lg:flex",
    demo: layout ? (layout.demo ? "inline-flex" : "hidden") : "hidden xl:inline-flex",
    burger: layout ? (layout.nav ? "hidden" : "grid") : "grid lg:hidden",
  };

  return (
    <>
      <header
        className={`sticky top-0 z-40 border-b bg-white/90 backdrop-blur transition-shadow ${scrolled ? "border-[var(--site-border)] shadow-[0_4px_20px_-8px_rgba(13,59,110,.18)]" : "border-transparent"}`}
      >
        <div ref={rowRef} className="relative mx-auto flex h-16 max-w-[1360px] items-center justify-between gap-4 px-4 lg:h-[72px] lg:px-8">
          <Link ref={logoRef} href="/" aria-label={`${brandName}, inicio`} className="shrink-0">
            <SiteLogo src={logoUrl} alt={brandName} />
          </Link>

          {/* Copias invisibles para medir cuánto ocupan el menú y los botones (no se ven ni se leen). */}
          <div aria-hidden="true" className="pointer-events-none invisible absolute left-0 top-0 h-0 w-0 overflow-hidden">
            <div ref={navMeasure} className="flex w-max items-center gap-0.5">
              <span className={`${LINK} inline-flex items-center gap-1`}>
                Productos <Icon name="chevron" size={14} />
              </span>
              {links.map((l) => (
                <span key={l.label} className={LINK}>
                  {l.label}
                </span>
              ))}
            </div>
            <div className="flex w-max">
              <span ref={loginMeasure} className={LINK}>
                {loginLabel}
              </span>
              <span ref={demoMeasure} className="site-btn site-btn-outline inline-flex min-h-[42px] px-4 py-2 text-sm">
                Agenda una demo
              </span>
              <span ref={trialMeasure} className="site-btn site-btn-primary inline-flex min-h-[42px] px-4 py-2 text-sm">
                Prueba gratis
              </span>
            </div>
          </div>

          <nav aria-label="Principal" className={`${show.nav} min-w-0 items-center gap-0.5`}>
            <div className="relative" onMouseLeave={() => setProducts(false)}>
              <button
                type="button"
                aria-expanded={products}
                onClick={() => setProducts((v) => !v)}
                onMouseEnter={() => setProducts(true)}
                className={`${LINK} inline-flex items-center gap-1 text-[var(--site-navy)] hover:bg-[var(--site-bg)]`}
              >
                Productos{" "}
                <Icon name="chevron" size={14} className={`transition-transform ${products ? "-rotate-90" : "rotate-90"}`} />
              </button>
              {products && (
                <div className="absolute left-0 top-full w-80 pt-2">
                  <div className="site-card overflow-hidden p-2">
                    {PRODUCTS.map((p) => (
                      <Link key={p.href} href={p.href} className="flex gap-3 rounded-lg p-3 hover:bg-[var(--site-surface)]">
                        <span className="grid h-10 w-10 shrink-0 place-items-center rounded-lg bg-[var(--site-surface)] text-[var(--site-action)]">
                          <Icon name={p.icon} size={18} />
                        </span>
                        <span>
                          <span className="block text-sm font-bold text-[var(--site-navy-title)]">{p.title}</span>
                          <span className="block text-xs text-[var(--site-text-2)]">{p.text}</span>
                        </span>
                      </Link>
                    ))}
                  </div>
                </div>
              )}
            </div>
            {links.map((l) => (
              <Link
                key={l.label}
                href={l.href}
                target={external(l.href) ? "_blank" : undefined}
                rel={external(l.href) ? "noopener" : undefined}
                className={`${LINK} hover:bg-[var(--site-bg)] ${pathname === l.href ? "text-[var(--site-action)]" : "text-[var(--site-navy)]"}`}
              >
                {l.label}
              </Link>
            ))}
          </nav>

          <div className="flex shrink-0 items-center gap-2">
            <div className={`${show.actions} items-center gap-2`}>
              <Link href={logged ? "/select-company" : "/login"} className={`${LINK} text-[var(--site-navy)] hover:bg-[var(--site-bg)]`}>
                {loginLabel}
              </Link>
              <a href={demoHref} data-track="cabecera-demo" className={`site-btn site-btn-outline ${show.demo} min-h-[42px] px-4 py-2 text-sm`}>
                Agenda una demo
              </a>
              <a href={trialHref} data-track="cabecera-prueba" className="site-btn site-btn-primary min-h-[42px] whitespace-nowrap px-4 py-2 text-sm">
                Prueba gratis
              </a>
            </div>

            <button
              type="button"
              onClick={() => setOpen(true)}
              aria-label="Abrir menú"
              aria-expanded={open}
              className={`${show.burger} h-11 w-11 shrink-0 place-items-center rounded-lg border border-[var(--site-border)] text-[var(--site-navy)]`}
            >
              <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" aria-hidden="true">
                <path d="M4 7h16M4 12h16M4 17h16" />
              </svg>
            </button>
          </div>
        </div>
      </header>
      {open && (
        <div className="fixed inset-0 z-50" role="dialog" aria-modal="true" aria-label="Menú">
          <button className="absolute inset-0 bg-[rgba(13,59,110,.45)] backdrop-blur-[4px]" aria-label="Cerrar menú" onClick={() => setOpen(false)} />
          <div className="absolute inset-y-0 right-0 flex w-[86%] max-w-sm flex-col bg-white shadow-2xl">
            <div className="flex items-center justify-between border-b border-[var(--site-border)] p-4">
              <SiteLogo src={logoUrl} alt={brandName} />
              <button onClick={() => setOpen(false)} aria-label="Cerrar menú" className="grid h-11 w-11 place-items-center rounded-lg text-[var(--site-navy)]">
                <Icon name="close" size={20} />
              </button>
            </div>
            <nav className="flex-1 space-y-1 overflow-y-auto p-4" aria-label="Menú del celular">
              <p className="px-3 pb-1 text-xs font-bold uppercase tracking-wider text-[var(--site-text-2)]">Productos</p>
              {PRODUCTS.map((p) => (
                <Link
                  key={p.href}
                  href={p.href}
                  className="flex items-center gap-3 rounded-lg px-3 py-3 font-semibold text-[var(--site-navy)] hover:bg-[var(--site-bg)]"
                >
                  <Icon name={p.icon} size={18} className="text-[var(--site-action)]" />
                  {p.title}
                </Link>
              ))}
              <div className="my-2 border-t border-[var(--site-border)]" />
              {links.map((l) => (
                <Link
                  key={l.label}
                  href={l.href}
                  target={external(l.href) ? "_blank" : undefined}
                  rel={external(l.href) ? "noopener" : undefined}
                  onClick={() => setOpen(false)}
                  className="block rounded-lg px-3 py-3 font-semibold text-[var(--site-navy)] hover:bg-[var(--site-bg)]"
                >
                  {l.label}
                </Link>
              ))}
            </nav>
            <div className="space-y-2 border-t border-[var(--site-border)] p-4">
              <a href={trialHref} data-track="menu-movil-prueba" className="site-btn site-btn-primary w-full">
                Prueba gratis
              </a>
              <a href={demoHref} data-track="menu-movil-demo" className="site-btn site-btn-outline w-full">
                Agenda una demo
              </a>
              <Link href={logged ? "/select-company" : "/login"} className="site-btn w-full text-[var(--site-navy)]">
                {loginLabel}
              </Link>
            </div>
          </div>
        </div>
      )}
    </>
  );
}
