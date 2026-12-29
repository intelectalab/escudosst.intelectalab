"use client";

// Tarjeta de un primer paso, igual en el panel de la plataforma y en el inicio de la empresa: por hacer, con «Ir ahora» y
// «Ya lo hice»; hecho, en verde y tachado. Toda la tarjeta se puede presionar y lleva a su
// módulo o formulario, también cuando ya está hecho.

import Link from "next/link";
import { Icon } from "./Icon";

export type StepCardProps = {
  title: string;
  text: string;
  done: boolean;
  missing?: string | null;
  /** «Marcado a mano…»: solo en los que el sistema no detecta. */
  note?: string | null;
  /** A dónde lleva «Ir ahora»: otra página o algo que se abre aquí mismo. */
  go: string | (() => void);
  open?: boolean;
  busy?: boolean;
  onMark?: () => void;
  onUnmark?: () => void;
};

const ACTION = "inline-flex min-h-11 items-center text-sm font-semibold hover:underline disabled:opacity-60 md:min-h-7";

// Extiende «Ir ahora» (o el título, si ya está hecho) a toda la tarjeta; los demás botones quedan encima.
const WHOLE = "after:absolute after:inset-0 after:rounded-xl focus-visible:outline-none focus-visible:after:outline focus-visible:after:outline-2 focus-visible:after:outline-brand";

export const STEP_GRID = "grid gap-2.5 md:grid-cols-2";

export function StepCard({ title, text, done, missing, note, go, open, busy, onMark, onUnmark }: StepCardProps) {
  const target = (className: string, label: string, content: React.ReactNode) =>
    typeof go === "string" ? (
      <Link href={go} aria-label={label} className={className}>{content}</Link>
    ) : (
      <button type="button" onClick={go} aria-expanded={!!open} aria-label={label} className={className}>{content}</button>
    );
  return (
    <li className={`relative flex gap-3 rounded-xl border px-3.5 py-3 transition-colors hover:border-brand ${done ? "border-ok/30 bg-ok-soft/40" : open ? "border-brand bg-brand-soft/40" : "border-line"}`}>
      <span className={`mt-0.5 grid h-6 w-6 shrink-0 place-items-center rounded-full ${done ? "bg-ok text-white" : "border-2 border-line bg-surface"}`} aria-hidden="true">
        {done && <Icon name="check" size={13} />}
      </span>
      <div className="min-w-0 flex-1">
        {done ? (
          <>
            {target(`${WHOLE} text-left text-[15px] font-semibold leading-snug text-muted line-through hover:text-brand`, `Abrir: ${title} (hecho)`, title)}
            {note && <p className="text-[13px] leading-snug text-muted">{note}</p>}
            {onUnmark && <button type="button" className={`relative z-10 ${ACTION} text-muted`} disabled={busy} onClick={onUnmark} aria-label={`Desmarcar: ${title}`}>Desmarcar</button>}
          </>
        ) : (
          <>
            <p className="text-[15px] font-semibold leading-snug">{title}<span className="sr-only"> (falta)</span></p>
            <p className="text-[13px] leading-snug text-muted">{text}</p>
            {missing && <p className="text-[13px] font-medium leading-snug text-amber-ink">{missing}</p>}
            <div className="mt-1 flex flex-wrap items-center gap-x-4">
              {target(`${WHOLE} ${ACTION} text-brand`, `Ir ahora: ${title}`, "Ir ahora")}
              {onMark && <button type="button" className={`relative z-10 ${ACTION} font-medium text-muted`} disabled={busy} onClick={onMark} aria-label={`Ya lo hice: ${title}`}>Ya lo hice</button>}
            </div>
          </>
        )}
      </div>
    </li>
  );
}
