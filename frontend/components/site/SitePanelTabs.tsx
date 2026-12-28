"use client";

// Navegación de «Sitio web» en el panel: columna vertical a la izquierda en pantallas grandes (agrupada, con lo
// pendiente de cada sección y solo lo que el rol puede abrir) y fila deslizable arriba en tablet y celular. La usa plataforma/sitio/layout.tsx.

import Link from "next/link";
import { usePathname } from "next/navigation";
import { useNotices } from "@/components/platform/NotificationsBell";
import { usePlatformUser } from "@/components/PlatformContext";
import { Icon } from "@/components/ui/Icon";
import { isOnScreen, visibleSiteGroups } from "@/lib/siteScreens";

export function SiteSideNav() {
  const pathname = usePathname();
  const { items } = useNotices();
  const groups = visibleSiteGroups(usePlatformUser());   // cada rol, solo lo suyo
  const all = groups.flatMap((g) => g.items);

  // Pendientes por sección (los mismos avisos de la campana). Rojo si hay reclamos vencidos.
  const pending = (href: string) => (items ?? []).filter((n) => n.href === href).reduce((a, n) => a + n.count, 0);
  const urgent = (href: string) => (items ?? []).some((n) => n.href === href && n.tone === "bad");

  return (
    <>
      {/* Tablet y celular: fila deslizable */}
      <nav aria-label="Secciones del sitio web" className="flex w-full gap-1 overflow-x-auto rounded-xl border border-line bg-surface p-1 shadow-sm [scrollbar-width:thin] xl:hidden">
        {all.map((s) => ({ ...s, on: isOnScreen(pathname, s) })).map(({ href, label, icon, on }) => (
          <Link
            key={href}
            href={href}
            aria-current={on ? "page" : undefined}
            className={`inline-flex shrink-0 items-center gap-2 rounded-lg px-3 py-1.5 text-sm font-semibold transition-colors ${on ? "bg-brand text-white shadow-sm" : "text-muted hover:bg-bg hover:text-fg"}`}
          >
            <Icon name={icon} size={15} />
            {label}
            {pending(href) > 0 && <span className={`rounded-full px-1.5 text-[11px] font-bold ${on ? "bg-white/25" : urgent(href) ? "bg-bad text-white" : "bg-brand-soft text-brand-strong"}`}>{pending(href)}</span>}
          </Link>
        ))}
      </nav>

      {/* Escritorio: columna vertical */}
      <nav aria-label="Secciones del sitio web" className="hidden overflow-hidden rounded-2xl border border-line bg-surface shadow-sm xl:block">
        <div className="relative overflow-hidden bg-gradient-to-br from-side to-brand px-4 py-3.5 text-white">
          <div className="absolute -right-6 -top-8 h-24 w-24 rounded-full bg-white/10" aria-hidden="true" />
          <p className="relative text-[11px] font-semibold uppercase tracking-wider text-white/70">Panel del sitio</p>
          <a href="/" target="_blank" rel="noopener" className="relative mt-1 inline-flex items-center gap-1.5 text-sm font-semibold hover:underline">
            <Icon name="eye" size={15} /> Ver el sitio público ↗
          </a>
        </div>
        <div className="space-y-3 p-2">
          {groups.map((g) => (
            <div key={g.title}>
              <p className="px-2.5 pb-1 pt-1 text-[10.5px] font-bold uppercase tracking-[0.12em] text-muted">{g.title}</p>
              <ul className="space-y-px">
                {g.items.map((s) => {
                  const { href, label, icon } = s;
                  const on = isOnScreen(pathname, s);
                  const n = pending(href);
                  return (
                    <li key={href}>
                      <Link
                        href={href}
                        aria-current={on ? "page" : undefined}
                        className={`group relative flex items-center gap-2.5 rounded-lg py-1.5 pl-1.5 pr-2 text-[13.5px] transition-colors ${on ? "bg-brand-soft font-semibold text-brand-strong" : "text-fg/80 hover:bg-bg hover:text-fg"}`}
                      >
                        {on && <span className="absolute -left-2 top-1/2 h-5 w-1 -translate-y-1/2 rounded-r-full bg-brand" aria-hidden="true" />}
                        <span className={`grid h-7 w-7 shrink-0 place-items-center rounded-md transition-colors ${on ? "bg-brand text-white shadow-sm shadow-brand/40" : "bg-bg text-muted group-hover:bg-brand-soft group-hover:text-brand-strong"}`}>
                          <Icon name={icon} size={15} />
                        </span>
                        <span className="flex-1 truncate">{label}</span>
                        {n > 0 && (
                          <span className={`grid h-5 min-w-5 place-items-center rounded-full px-1.5 text-[11px] font-bold ${urgent(href) ? "bg-bad text-white" : "bg-brand text-white"}`} title={`${n} pendiente${n === 1 ? "" : "s"}`}>
                            {n}
                          </span>
                        )}
                      </Link>
                    </li>
                  );
                })}
              </ul>
            </div>
          ))}
        </div>
      </nav>
    </>
  );
}
