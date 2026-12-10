"use client";

// Buscador de la cabecera del panel de la plataforma: secciones del menú y de «Sitio web» (en la pantalla) más empresas,
// consultas de empresas e interesados (GET /internal/search). Solo muestra lo que el rol puede ver.
// Atajo «/»; flechas, Enter y Esc. Bajo 1024 px queda detrás de una lupa y se abre a todo lo ancho.

import { useRouter } from "next/navigation";
import { useEffect, useId, useRef, useState } from "react";
import { canView, type PlatformSection } from "@/components/PlatformContext";
import type { User as PlatformUser } from "@/lib/types";
import { SITE_GROUPS } from "@/components/site/SitePanelTabs";
import { Icon } from "@/components/ui/Icon";
import { api } from "@/lib/api";

export type SearchSection = { href: string; label: string; icon: string; section: PlatformSection; group: string };

type Results = {
  companies: { id: string; account_id: string; name: string; legal_name: string; ruc: string; account_name: string }[];
  tickets: { id: string; code: string; subject: string; status: string; company: string }[];
  leads: { id: string; full_name: string | null; company_name: string | null; email: string; status: string }[];
};
type Item = { key: string; group: string; href: string; icon: string; title: string; detail?: string };

const TICKET: Record<string, string> = { open: "Sin responder", answered: "Respondida", closed: "Cerrada" };
const norm = (t: string) => t.toLowerCase().normalize("NFD").replace(/[̀-ͯ]/g, "");

// Palabras con las que también se encuentra cada sección (además de su nombre).
const ALIASES: Record<string, string> = {
  "/plataforma/consultas": "soporte ayuda tickets mensajes preguntas",
  "/plataforma/cuentas": "empresas clientes suscripciones",
  "/plataforma/bitacora": "auditoria movimientos historial registros",
  "/plataforma/salud": "copias respaldo backup disco servidor",
  "/plataforma/sitio/interesados": "leads contactos prospectos",
  "/plataforma/sitio/reclamos": "libro reclamaciones quejas",
};

export function PlatformSearch({ user, sections }: { user: PlatformUser; sections: SearchSection[] }) {
  const router = useRouter();
  const id = useId();
  const inputRef = useRef<HTMLInputElement>(null);
  const boxRef = useRef<HTMLDivElement>(null);
  const [q, setQ] = useState("");
  const [remote, setRemote] = useState<Item[] | null>(null);
  const [loading, setLoading] = useState(false);
  const [active, setActive] = useState(0);
  const [open, setOpen] = useState(false);
  const [mobile, setMobile] = useState(false);

  const site = canView(user, "site")
    ? SITE_GROUPS.flatMap((g) => g.items.map(([href, label, icon]) => ({ href, label, icon, section: "site" as PlatformSection, group: `Sitio web · ${g.title}` })))
    : [];
  const term = norm(q.trim());
  const local: Item[] = term.length < 2 ? [] : [...sections.filter((s) => canView(user, s.section)), ...site]
    .filter((s) => norm(`${s.label} ${s.group} ${ALIASES[s.href] ?? ""}`).split(/\s+/).some((w) => term.split(/\s+/).every((t) => w.startsWith(t) || norm(s.label).includes(t))))
    .slice(0, 8)
    .map((s) => ({ key: `s-${s.href}`, group: "Secciones", href: s.href, icon: s.icon, title: s.label, detail: s.group }));
  const items = [...local, ...(remote ?? [])];

  useEffect(() => {
    const t = q.trim();
    if (t.length < 2) {
      setRemote(null);
      setLoading(false);
      return;
    }
    let cancelled = false;
    setLoading(true);
    const timer = setTimeout(() => {
      api<{ data: Results }>(`/internal/search?q=${encodeURIComponent(t)}`)
        .then(({ data: r }) => {
          if (cancelled) return;
          setRemote([
            ...(canView(user, "accounts") ? r.companies.map((c) => ({ key: `c-${c.id}`, group: "Empresas", href: `/plataforma/cuentas/${c.account_id}`, icon: "building", title: c.name, detail: `RUC ${c.ruc} · cuenta ${c.account_name}` })) : []),
            ...(canView(user, "tickets") ? r.tickets.map((x) => ({ key: `t-${x.id}`, group: "Consultas de empresas", href: `/plataforma/consultas?open=${x.id}`, icon: "chat", title: `${x.code} · ${x.subject}`, detail: `${x.company} · ${TICKET[x.status] ?? x.status}` })) : []),
            ...(canView(user, "site") ? r.leads.map((l) => ({ key: `l-${l.id}`, group: "Interesados", href: `/plataforma/sitio/interesados?open=${l.id}`, icon: "people", title: l.full_name || l.email, detail: [l.company_name, l.email].filter(Boolean).join(" · ") })) : []),
          ]);
          setActive(0);
        })
        .catch(() => !cancelled && setRemote([]))
        .finally(() => !cancelled && setLoading(false));
    }, 250);
    return () => {
      cancelled = true;
      clearTimeout(timer);
    };
  }, [q, user]);

  useEffect(() => {
    const onKey = (e: KeyboardEvent) => {
      if (e.key !== "/" || e.ctrlKey || e.metaKey || e.altKey) return;
      const el = e.target as HTMLElement | null;
      if (el && (el.isContentEditable || ["INPUT", "TEXTAREA", "SELECT"].includes(el.tagName))) return;
      e.preventDefault();
      if (window.innerWidth < 1024) setMobile(true);
      setOpen(true);
      setTimeout(() => inputRef.current?.focus(), 0);
    };
    const onDown = (e: MouseEvent) => {
      if (boxRef.current && !boxRef.current.contains(e.target as Node)) {
        setOpen(false);
        setMobile(false);
      }
    };
    document.addEventListener("keydown", onKey);
    document.addEventListener("mousedown", onDown);
    return () => {
      document.removeEventListener("keydown", onKey);
      document.removeEventListener("mousedown", onDown);
    };
  }, []);

  const close = () => {
    setOpen(false);
    setMobile(false);
    setQ("");
    setRemote(null);
  };
  const go = (it: Item) => {
    close();
    inputRef.current?.blur();
    // Misma pantalla con otro ?open=: se recarga para que la pantalla lo lea.
    if (it.href.split("?")[0] === window.location.pathname && it.href.includes("?")) window.location.assign(it.href);
    else router.push(it.href);
  };
  const onKeyDown = (e: React.KeyboardEvent<HTMLInputElement>) => {
    if (e.key === "Escape") {
      e.preventDefault();
      close();
      inputRef.current?.blur();
      return;
    }
    if (!items.length) return;
    if (e.key === "ArrowDown") {
      e.preventDefault();
      setActive((a) => (a + 1) % items.length);
    } else if (e.key === "ArrowUp") {
      e.preventDefault();
      setActive((a) => (a - 1 + items.length) % items.length);
    } else if (e.key === "Enter") {
      e.preventDefault();
      const it = items[active];
      if (it) go(it);
    }
  };

  const showPanel = open && q.trim().length >= 2;
  const listId = `${id}-results`;

  return (
    <div ref={boxRef} className="relative ml-auto shrink-0 lg:min-w-[15rem] lg:max-w-md lg:flex-1 lg:shrink">
      <button type="button" className="grid h-10 w-10 place-items-center rounded-xl text-muted hover:bg-bg hover:text-fg lg:hidden" aria-label="Buscar empresa, consulta o sección" title="Buscar"
        onClick={() => {
          setMobile(true);
          setOpen(true);
          setTimeout(() => inputRef.current?.focus(), 0);
        }}>
        <Icon name="search" size={19} />
      </button>
      <div className={mobile ? "fixed inset-x-0 top-0 z-50 flex h-16 items-center gap-2 border-b border-line bg-surface px-3" : "hidden lg:block"}>
        <span className="relative block w-full">
          <Icon name="search" size={16} className="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-muted" />
          <input ref={inputRef} type="search" role="combobox" aria-expanded={showPanel} aria-controls={listId} aria-autocomplete="list"
            aria-activedescendant={showPanel && items.length ? `${id}-${active}` : undefined} aria-label="Búsqueda en el panel" autoComplete="off"
            placeholder="Buscar empresa, consulta o sección" value={q}
            onChange={(e) => {
              setQ(e.target.value);
              setOpen(true);
              setActive(0);
            }}
            onFocus={() => setOpen(true)} onKeyDown={onKeyDown} className="input h-10 w-full pl-9 pr-9" />
          <kbd className="pointer-events-none absolute right-2.5 top-1/2 hidden -translate-y-1/2 rounded border border-line px-1.5 text-xs text-muted lg:inline">/</kbd>
        </span>
        {mobile && <button type="button" className="shrink-0 rounded-lg px-2 py-2 text-sm font-semibold text-brand" onClick={close}>Cerrar</button>}
      </div>
      {showPanel && (
        <div className={`${mobile ? "fixed inset-x-0 top-16" : "absolute left-0 right-0 top-full mt-1"} z-50 max-h-[70vh] overflow-y-auto rounded-b-xl border border-line bg-surface p-1.5 shadow-lg lg:rounded-xl`}>
          {items.length === 0 ? (
            <p className="px-3 py-4 text-sm text-muted">{loading ? "Buscando…" : `Sin resultados para «${q.trim()}». Prueba con el nombre o RUC de una empresa, un código CON-… o una sección.`}</p>
          ) : (
            <ul id={listId} role="listbox" aria-label="Resultados de la búsqueda">
              {items.map((it, i) => (
                <li key={it.key} role="presentation">
                  {(i === 0 || items[i - 1].group !== it.group) && <p className="px-3 pb-1 pt-2 text-xs font-semibold uppercase tracking-wide text-muted" role="presentation">{it.group}</p>}
                  <a id={`${id}-${i}`} role="option" aria-selected={i === active} href={it.href} onMouseEnter={() => setActive(i)}
                    onClick={(e) => {
                      e.preventDefault();
                      go(it);
                    }}
                    className={`flex items-start gap-2.5 rounded-lg px-3 py-2 text-sm ${i === active ? "bg-bg" : ""}`}>
                    <Icon name={it.icon} size={16} className="mt-0.5 shrink-0 text-muted" />
                    <span className="min-w-0">
                      <span className="block truncate font-medium">{it.title}</span>
                      {it.detail && <span className="block truncate text-xs text-muted">{it.detail}</span>}
                    </span>
                  </a>
                </li>
              ))}
              {loading && <li className="px-3 py-2 text-xs text-muted">Buscando más…</li>}
            </ul>
          )}
        </div>
      )}
    </div>
  );
}
