"use client";

// Tarjetas pequeñas de lo que falta completar antes de salir en vivo; cada una lleva a su lugar en el panel.
// Lo urgente (sin eso no se atiende un reclamo, una venta o un pedido de datos personales) siempre está a la vista.

import Link from "next/link";
import { Icon } from "@/components/ui/Icon";
import { setupCards, type SetupItem } from "@/lib/platformHome";

type Card = ReturnType<typeof setupCards>[number];

function Cards({ cards }: { cards: Card[] }) {
  return (
    <ul className="grid grid-cols-2 gap-2 sm:grid-cols-3 lg:gap-3 xl:grid-cols-4">
      {cards.map((c) => {
        const tone = c.done ? "ok" : c.urgent ? "danger" : "amber";
        return (
          <li key={c.key}>
            <Link href={c.href} className="flex h-full min-h-11 flex-col items-start gap-2 rounded-md border border-line bg-surface p-3 hover:border-brand lg:flex-row lg:gap-3">
              <span className={`grid h-8 w-8 shrink-0 place-items-center rounded ${{ ok: "bg-ok-soft text-ok", danger: "bg-bad-soft text-bad", amber: "bg-amber-soft text-amber-ink" }[tone]}`}>
                <Icon name={c.done ? "check" : c.icon} size={16} />
              </span>
              <span className="min-w-0">
                <b className="block font-semibold leading-snug">{c.title}</b>
                <span className={`line-clamp-3 break-words text-sm ${{ ok: "text-muted", danger: "text-bad", amber: "text-amber-ink" }[tone]}`}>{c.text}</span>
              </span>
            </Link>
          </li>
        );
      })}
    </ul>
  );
}

export function SetupCards({ items }: { items: SetupItem[] }) {
  const cards = setupCards(items);
  const done = cards.filter((c) => c.done).length;
  if (cards.length === 0 || done === cards.length) return null;
  const urgent = cards.filter((c) => c.urgent && !c.done);
  const rest = cards.filter((c) => !c.urgent && !c.done);
  const ready = cards.filter((c) => c.done);
  return (
    <section aria-labelledby="completar" className="space-y-3">
      <div className="flex flex-wrap items-baseline justify-between gap-x-6">
        <h2 id="completar" className="font-display text-xl font-semibold">{urgent.length > 0 ? "Urgente: completa esto antes de salir en vivo" : "Para salir en vivo, falta completar"}</h2>
        <p className="text-muted">{done} de {cards.length} {done === 1 ? "listo" : "listos"}</p>
      </div>
      <Cards cards={urgent.length > 0 ? urgent : rest} />
      {(urgent.length > 0 ? rest.length : 0) + ready.length > 0 && (
        <details className="group">
          <summary className="inline-flex min-h-11 cursor-pointer items-center font-semibold text-brand-strong underline">
            {urgent.length > 0 && rest.length > 0 ? `Ver lo que también falta (${rest.length})${ready.length > 0 ? " y lo que ya está" : ""}` : "Ver lo que ya está"}
          </summary>
          <div className="pt-2"><Cards cards={urgent.length > 0 ? [...rest, ...ready] : ready} /></div>
        </details>
      )}
    </section>
  );
}
