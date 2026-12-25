// Tarjetas pequeñas de lo que falta completar antes de salir en vivo; cada una lleva a su lugar en el panel.

import Link from "next/link";
import { Icon } from "@/components/ui/Icon";
import { setupCards, type SetupItem } from "@/lib/platformHome";

export function SetupCards({ items }: { items: SetupItem[] }) {
  const cards = setupCards(items);
  const done = cards.filter((c) => c.done).length;
  if (cards.length === 0 || done === cards.length) return null;
  return (
    <section aria-labelledby="completar">
      <div className="flex flex-wrap items-baseline justify-between gap-x-6 pb-3">
        <h2 id="completar" className="font-display text-xl font-semibold">Para salir en vivo, falta completar</h2>
        <p className="text-muted">{done} de {cards.length} {done === 1 ? "listo" : "listos"}</p>
      </div>
      <ul className="grid grid-cols-2 gap-2 sm:grid-cols-3 lg:gap-3 xl:grid-cols-5">
        {cards.map((c) => (
          <li key={c.key}>
            <Link href={c.href} className="flex h-full min-h-11 flex-col items-start gap-2 rounded-md border border-line bg-surface p-3 lg:flex-row lg:gap-3 hover:border-brand">
              <span className={`grid h-8 w-8 shrink-0 place-items-center rounded ${c.done ? "bg-ok-soft text-ok" : "bg-amber-soft text-amber-ink"}`}>
                <Icon name={c.done ? "check" : c.icon} size={16} />
              </span>
              <span className="min-w-0">
                <b className="block font-semibold leading-snug">{c.title}</b>
                <span className={`block break-words text-sm ${c.done ? "text-muted" : "text-amber-ink"}`}>{c.text}</span>
              </span>
            </Link>
          </li>
        ))}
      </ul>
    </section>
  );
}
