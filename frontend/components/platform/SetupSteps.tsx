"use client";

// Primeros pasos de la plataforma: qué falta llenar, con «Ir ahora» a su casilla. Cada paso se marca solo; también a mano
// con «Ya lo hice». Se puede ocultar y volver a abrir (se recuerda en este navegador). Solo la recibe el Dueño.

import Link from "next/link";
import { useEffect, useState } from "react";
import { Icon } from "@/components/ui/Icon";
import { api, ApiError } from "@/lib/api";
import { missingText, setupView, type SetupStep, type SetupView } from "@/lib/setupSteps";

const HIDE_KEY = "escudo.setup";
const TEXT_BUTTON = "inline-flex min-h-11 items-center font-semibold text-brand-strong underline underline-offset-4 disabled:opacity-60";

export function SetupSteps({ initial }: { initial: SetupStep[] }) {
  const [steps, setSteps] = useState(initial);
  const [hidden, setHidden] = useState(false);
  const [busy, setBusy] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);
  const v = setupView(steps);
  const complete = v.done === v.total;

  useEffect(() => {
    const saved = window.localStorage.getItem(HIDE_KEY);
    setHidden(saved ? saved === "hidden" : complete);   // con todo listo empieza cerrada
    // eslint-disable-next-line react-hooks/exhaustive-deps -- solo al abrir la página
  }, []);

  function toggle(hide: boolean) {
    window.localStorage.setItem(HIDE_KEY, hide ? "hidden" : "open");
    setHidden(hide);
  }

  async function mark(step: SetupView, done: boolean) {
    setBusy(step.key);
    setError(null);
    try {
      setSteps((await api<{ data: SetupStep[] }>(`/internal/setup/${step.key}`, { method: done ? "PUT" : "DELETE" })).data);
    } catch (e) {
      setError(e instanceof ApiError ? (e.detail ?? e.message) : "No se pudo guardar. Inténtalo otra vez.");
    } finally {
      setBusy(null);
    }
  }

  const progress = `${v.done} de ${v.total}`;

  if (hidden) {
    return (
      <button type="button" onClick={() => toggle(false)} aria-expanded={false} className="flex min-h-11 w-full items-center gap-3 rounded-lg border border-line bg-surface px-4 py-2 text-left hover:border-brand">
        <Icon name="checklist" size={18} className="shrink-0 text-brand" />
        <span className="flex-1 font-semibold">Primeros pasos</span>
        <span className="text-muted">{progress}</span>
        <span className="font-semibold text-brand-strong underline underline-offset-4">Ver</span>
      </button>
    );
  }

  const list = (items: SetupView[]) => (
    <ul className="divide-y divide-line border-y border-line">
      {items.map((s) => (
        <li key={s.key} className="flex flex-col gap-3 py-4 sm:flex-row sm:items-center sm:gap-4">
          <span className="flex min-w-0 flex-1 gap-3">
            <span className={`mt-0.5 grid h-6 w-6 shrink-0 place-items-center rounded-full ${s.done ? "bg-ok text-white" : "border-2 border-line"}`} aria-hidden="true">
              {s.done && <Icon name="check" size={14} />}
            </span>
            <span className="min-w-0">
              <b className="block font-semibold">
                {s.title}
                <span className="sr-only">{s.done ? " (hecho)" : " (falta)"}</span>
              </b>
              <span className="block text-sm text-muted">{s.why}</span>
              {!s.done && s.missing.length > 0 && <span className="mt-0.5 block text-sm font-medium text-amber-ink">{missingText(s.missing)}</span>}
              {s.done && !s.auto && <span className="mt-0.5 block text-sm text-muted">Marcado a mano{s.marked_by ? ` por ${s.marked_by}` : ""}. El sistema aún no lo detecta.</span>}
            </span>
          </span>
          <span className="flex flex-wrap items-center gap-x-5 gap-y-1 pl-9 sm:shrink-0 sm:pl-0">
            {!s.done && (
              <button type="button" className={TEXT_BUTTON} disabled={busy !== null} onClick={() => mark(s, true)} aria-label={`Ya lo hice: ${s.title}`}>
                Ya lo hice
              </button>
            )}
            {s.done && !s.auto && (
              <button type="button" className={TEXT_BUTTON} disabled={busy !== null} onClick={() => mark(s, false)} aria-label={`Desmarcar: ${s.title}`}>
                Desmarcar
              </button>
            )}
            <Link href={s.href} aria-label={`${s.done ? "Abrir" : "Ir ahora"}: ${s.title}`} className={s.done ? TEXT_BUTTON : "inline-flex min-h-11 items-center rounded-lg bg-brand px-4 font-semibold text-white hover:bg-brand-strong"}>
              {s.done ? "Abrir" : "Ir ahora"}
            </Link>
          </span>
        </li>
      ))}
    </ul>
  );

  const more = (label: string, items: SetupView[]) =>
    items.length > 0 && (
      <details>
        <summary className="inline-flex min-h-11 cursor-pointer items-center font-semibold text-brand-strong underline underline-offset-4">{label} ({items.length})</summary>
        {list(items)}
      </details>
    );

  return (
    <section aria-labelledby="primeros-pasos" className="space-y-4 rounded-2xl border border-line bg-surface p-4 shadow-sm sm:p-6">
      <div className="flex flex-wrap items-start justify-between gap-x-6 gap-y-1">
        <div>
          <h2 id="primeros-pasos" className="font-display text-xl font-semibold">Primeros pasos</h2>
          <p className="text-muted">{complete ? "La plataforma está lista." : "Lo que falta para que la plataforma quede lista."}</p>
        </div>
        <button type="button" onClick={() => toggle(true)} aria-expanded={true} className={TEXT_BUTTON}>Ocultar</button>
      </div>
      <div className="flex items-center gap-4">
        <div className="h-2 flex-1 overflow-hidden rounded-full bg-bg" role="progressbar" aria-label="Avance de los primeros pasos" aria-valuemin={0} aria-valuemax={v.total} aria-valuenow={v.done}>
          <div className="h-full rounded-full bg-ok transition-all" style={{ width: `${(v.done / Math.max(1, v.total)) * 100}%` }} />
        </div>
        <b className="shrink-0">{progress}</b>
      </div>
      {error && <p role="alert" className="rounded-lg bg-bad-soft px-4 py-3 text-bad">{error}</p>}
      {v.pending.length > 0 && list(v.pending)}
      <div className="space-y-1">
        {more("Ver lo que ya está", v.ready)}
        {more("Opcionales, no cuentan en el avance", v.optional)}
      </div>
    </section>
  );
}
