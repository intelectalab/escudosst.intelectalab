// Piezas comunes de los inicios por rol: bloque, panel lateral, fila con estado, fila con botón y pares «cuándo · qué».

import Link from "next/link";

export const LINK = "inline-flex min-h-11 items-center font-semibold text-brand underline underline-offset-4";
export const button = (main: boolean) =>
  `inline-flex min-h-11 shrink-0 items-center justify-center rounded border border-brand px-5 font-semibold ${main ? "bg-brand text-white hover:bg-brand-strong" : "bg-surface text-brand hover:bg-brand-soft/50"}`;

export function Block({ id, title, children }: { id: string; title: string; children: React.ReactNode }) {
  return (
    <section aria-labelledby={id}>
      <h2 id={id} className="pb-3 font-display text-xl font-semibold">{title}</h2>
      {children}
    </section>
  );
}

export function Panel({ id, title, children, strong = false }: { id: string; title: string; children: React.ReactNode; strong?: boolean }) {
  return (
    <section aria-labelledby={id} className={strong ? "rounded-md bg-brand-soft/60 p-6" : ""}>
      <h2 id={id} className="font-display text-xl font-semibold">{title}</h2>
      <div className="mt-2">{children}</div>
    </section>
  );
}

/** Fila «nombre · estado · acción». */
export function Row({ name, sub, note, tone = "text-muted", action }: { name: string; sub?: string | null; note: React.ReactNode; tone?: string; action?: { label: string; href: string } }) {
  return (
    <li className="flex flex-col gap-x-6 gap-y-1 border-t border-line py-4 sm:flex-row">
      <div className="min-w-0 sm:w-52 sm:shrink-0">
        <p className="font-semibold">{name}</p>
        {sub && <p className="text-sm text-muted">{sub}</p>}
      </div>
      <p className={`min-w-0 flex-1 ${tone}`}>{note}</p>
      {action && <Link href={action.href} className="inline-flex min-h-11 shrink-0 items-center self-start font-semibold text-brand underline underline-offset-4 sm:min-h-0">{action.label}<span className="sr-only">: {name}</span></Link>}
    </li>
  );
}

/** Fila con botón: cuándo, qué, por qué. */
export function Task({ when, title, text, action, href, main }: { when?: string | null; title: string; text?: string | null; action: string; href: string; main: boolean }) {
  return (
    <li className="flex flex-col gap-4 border-t border-line py-5 sm:flex-row sm:items-center sm:justify-between sm:gap-8">
      <div className="min-w-0">
        {when && <p className="text-sm font-semibold text-amber-ink">{when}</p>}
        <h3 className="text-[17px] font-semibold leading-snug">{title}</h3>
        {text && <p className="mt-0.5 text-muted">{text}</p>}
      </div>
      <Link href={href} className={button(main)}>{action}<span className="sr-only">: {title}</span></Link>
    </li>
  );
}

export function Pairs({ items }: { items: { key: string; left: string; right: React.ReactNode; href?: string }[] }) {
  return (
    <ul>
      {items.map((x) => (
        <li key={x.key} className="flex gap-4 border-t border-line py-3">
          <span className="w-28 shrink-0 font-semibold first-letter:uppercase">{x.left}</span>
          <span className="min-w-0 text-muted">{x.href ? <Link href={x.href} className="hover:text-brand hover:underline">{x.right}</Link> : x.right}</span>
        </li>
      ))}
    </ul>
  );
}

export const none = (text: string) => <p className="border-t border-line py-5 text-muted">{text}</p>;
