"use client";

// Botón de crear. Con una sola forma de crear es un botón normal; con varias (formulario, Excel…) abre un menú que
// explica cada una. Se usa igual en todas las listas.

import { useEffect, useRef, useState } from "react";
import { Button } from "./Button";
import { Icon } from "./Icon";

export type CreateOption = { key: string; title: string; detail: string; icon: string; onSelect: () => void };

export function CreateMenu({ label, options, compact = false }: { label: string; options: CreateOption[]; compact?: boolean }) {
  const [open, setOpen] = useState(false);
  const box = useRef<HTMLDivElement>(null);
  useEffect(() => {
    if (!open) return;
    box.current?.querySelector<HTMLButtonElement>("[role=menuitem]")?.focus();
    const out = (e: MouseEvent) => !box.current?.contains(e.target as Node) && setOpen(false);
    document.addEventListener("mousedown", out);
    return () => document.removeEventListener("mousedown", out);
  }, [open]);

  if (options.length === 0) return null;
  const style = { variant: compact ? ("secondary" as const) : ("primary" as const), size: compact ? ("sm" as const) : ("md" as const), icon: "plus" };
  if (options.length === 1) return <Button {...style} onClick={options[0].onSelect}>{label}</Button>;

  // Dentro de una ventana, Esc cierra solo el menú; con las flechas se pasa de una opción a otra.
  const onKey = (e: React.KeyboardEvent) => {
    if (!open) return;
    if (e.key === "Escape") {
      e.stopPropagation();
      e.nativeEvent.stopImmediatePropagation();
      setOpen(false);
      box.current?.querySelector("button")?.focus();
    }
    if (e.key === "ArrowDown" || e.key === "ArrowUp") {
      e.preventDefault();
      const items = [...(box.current?.querySelectorAll<HTMLButtonElement>("[role=menuitem]") ?? [])];
      const i = items.indexOf(document.activeElement as HTMLButtonElement);
      items[(i + (e.key === "ArrowDown" ? 1 : -1) + items.length) % items.length]?.focus();
    }
  };

  return (
    <div ref={box} className="relative" onKeyDown={onKey}>
      <Button {...style} aria-haspopup="menu" aria-expanded={open} onClick={() => setOpen((o) => !o)}>
        {label}
        <Icon name="chevronDown" size={15} />
      </Button>
      {open && (
        <div role="menu" aria-label={label} className="absolute right-0 z-30 mt-2 w-80 max-w-[calc(100vw-2rem)] overflow-hidden rounded-xl border border-line bg-surface p-1.5 shadow-xl">
          {options.map((o) => (
            <button key={o.key} type="button" role="menuitem" onClick={() => { setOpen(false); o.onSelect(); }}
              className="flex w-full items-start gap-3 rounded-lg p-3 text-left hover:bg-brand-soft/60 focus-visible:bg-brand-soft/60 focus-visible:outline-none">
              <span className="grid h-9 w-9 shrink-0 place-items-center rounded-lg bg-brand-soft text-brand-strong" aria-hidden="true"><Icon name={o.icon} size={18} /></span>
              <span className="min-w-0">
                <span className="block text-sm font-semibold text-fg">{o.title}</span>
                <span className="mt-0.5 block text-xs leading-relaxed text-muted">{o.detail}</span>
              </span>
            </button>
          ))}
        </div>
      )}
    </div>
  );
}
