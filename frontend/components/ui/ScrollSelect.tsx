"use client";

// Selector desplegable compacto con altura controlada (~6 ítems visibles con scroll) y búsqueda cuando la lista es larga.
// Evita que los menús nativos del navegador se abran de extremo a extremo de la pantalla.

import { useEffect, useMemo, useRef, useState } from "react";
import { Icon } from "./Icon";

export type SelectOption = {
  value: string;
  label: string;
  sub?: string;
};

export function ScrollSelect({
  id,
  value,
  options,
  onChange,
  placeholder = "Elige…",
  ariaLabel,
  className = "",
  compact = false,
  searchable,
  align = "left",
}: {
  id?: string;
  value: string;
  options: SelectOption[];
  onChange: (value: string) => void;
  placeholder?: string;
  ariaLabel?: string;
  className?: string;
  compact?: boolean;
  searchable?: boolean;
  align?: "left" | "right";
}) {
  const [open, setOpen] = useState(false);
  const [query, setQuery] = useState("");
  const rootRef = useRef<HTMLDivElement>(null);
  const searchRef = useRef<HTMLInputElement>(null);

  const selected = options.find((o) => o.value === value);
  const showSearch = searchable ?? options.length > 7;

  const filtered = useMemo(() => {
    const q = query.trim().toLowerCase();
    if (!q) return options;
    return options.filter((o) => o.label.toLowerCase().includes(q) || (o.sub?.toLowerCase().includes(q) ?? false));
  }, [options, query]);

  useEffect(() => {
    if (!open) {
      setQuery("");
      return;
    }
    if (showSearch) {
      requestAnimationFrame(() => searchRef.current?.focus());
    }
    const onDocClick = (e: MouseEvent) => {
      if (!rootRef.current?.contains(e.target as Node)) setOpen(false);
    };
    const onKey = (e: KeyboardEvent) => {
      if (e.key === "Escape") setOpen(false);
    };
    document.addEventListener("mousedown", onDocClick);
    document.addEventListener("keydown", onKey);
    return () => {
      document.removeEventListener("mousedown", onDocClick);
      document.removeEventListener("keydown", onKey);
    };
  }, [open, showSearch]);

  return (
    <div ref={rootRef} className={`relative inline-block ${className}`}>
      <button
        id={id}
        type="button"
        aria-label={ariaLabel}
        aria-haspopup="listbox"
        aria-expanded={open}
        onClick={() => setOpen((o) => !o)}
        className={`flex w-full items-center justify-between gap-2 rounded-lg border border-line bg-surface text-left transition hover:border-brand/60 focus:border-brand focus:outline-none focus:ring-2 focus:ring-brand/20 ${
          compact ? "h-8 px-2.5 text-xs" : "h-10 px-3 text-sm"
        }`}
      >
        <span className={`min-w-0 flex-1 truncate ${selected ? "text-fg" : "text-muted"}`}>
          {selected?.label ?? placeholder}
        </span>
        <Icon name="chevronDown" size={compact ? 13 : 15} className={`shrink-0 text-muted transition-transform ${open ? "rotate-180" : ""}`} />
      </button>

      {open && (
        <div
          role="listbox"
          aria-label={ariaLabel ?? placeholder}
          className={`absolute top-full z-50 mt-1 w-max min-w-full max-w-[22rem] overflow-hidden rounded-xl border border-line bg-surface shadow-xl ${
            align === "right" ? "right-0" : "left-0"
          }`}
        >
          {showSearch && (
            <div className="border-b border-line p-2">
              <input
                ref={searchRef}
                type="search"
                value={query}
                onChange={(e) => setQuery(e.target.value)}
                placeholder="Buscar…"
                aria-label="Buscar opción"
                className="w-full rounded-lg border border-line bg-bg px-2.5 py-1.5 text-xs text-fg focus:border-brand focus:outline-none"
              />
            </div>
          )}
          <ul className="max-h-56 overflow-y-auto py-1 text-sm">
            {filtered.length === 0 ? (
              <li className="px-3 py-2 text-xs text-muted">Sin coincidencias</li>
            ) : (
              filtered.map((o) => {
                const active = o.value === value;
                return (
                  <li key={o.value} role="option" aria-selected={active}>
                    <button
                      type="button"
                      onClick={() => {
                        onChange(o.value);
                        setOpen(false);
                      }}
                      className={`flex w-full items-center justify-between gap-2 px-3 py-2 text-left transition ${
                        active ? "bg-brand-soft font-semibold text-brand-strong" : "text-fg hover:bg-bg"
                      }`}
                    >
                      <span className="min-w-0 flex-1">
                        <span className="block truncate">{o.label}</span>
                        {o.sub && <span className="block truncate text-[11px] font-normal text-muted">{o.sub}</span>}
                      </span>
                      {active && <Icon name="check" size={14} className="shrink-0 text-brand" />}
                    </button>
                  </li>
                );
              })
            )}
          </ul>
        </div>
      )}
    </div>
  );
}
