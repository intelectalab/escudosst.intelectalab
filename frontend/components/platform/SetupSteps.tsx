"use client";

// Primeros pasos de la plataforma: qué falta llenar, con «Ir ahora» a su casilla. Cada paso se marca solo; también a mano
// con «Ya lo hice». Se puede ocultar y volver a abrir (se recuerda en este navegador). Solo la recibe el Dueño.

import { useEffect, useState } from "react";
import { Icon } from "@/components/ui/Icon";
import { STEP_GRID, StepCard } from "@/components/ui/StepCard";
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
    <ul className={STEP_GRID}>
      {items.map((s) => (
        <StepCard key={s.key} title={s.title} text={s.why} done={s.done} href={s.href} busy={busy !== null} missing={missingText(s.missing)}
          note={s.done && !s.auto ? `Marcado a mano${s.marked_by ? ` por ${s.marked_by}` : ""}. El sistema aún no lo detecta.` : null}
          onMark={() => mark(s, true)} onUnmark={s.done && !s.auto ? () => mark(s, false) : undefined} />
      ))}
    </ul>
  );

  return (
    <section aria-labelledby="primeros-pasos" className="space-y-4 rounded-2xl border border-line bg-surface p-4 shadow-sm sm:p-6">
      <div className="flex flex-wrap items-start justify-between gap-x-6 gap-y-1">
        <div>
          <h2 id="primeros-pasos" className="font-display text-lg font-semibold">Primeros pasos</h2>
          <p className="text-muted">{progress} listos. {complete ? "La plataforma está lista." : "Se marcan solos cuando el sistema los detecta."}</p>
        </div>
        <button type="button" onClick={() => toggle(true)} aria-expanded={true} className={TEXT_BUTTON}>Ocultar</button>
      </div>
        <div className="h-2 overflow-hidden rounded-full bg-bg" role="progressbar" aria-label="Avance de los primeros pasos" aria-valuemin={0} aria-valuemax={v.total} aria-valuenow={v.done}>
          <div className="h-full rounded-full bg-ok transition-all" style={{ width: `${(v.done / Math.max(1, v.total)) * 100}%` }} />
        </div>
      {error && <p role="alert" className="rounded-lg bg-bad-soft px-4 py-3 text-bad">{error}</p>}
      {list(v.main)}
      {v.optional.length > 0 && (
        <details>
          <summary className="inline-flex min-h-11 cursor-pointer items-center font-semibold text-brand-strong underline underline-offset-4">Opcionales, no cuentan en el avance ({v.optional.length})</summary>
          {list(v.optional)}
        </details>
      )}
    </section>
  );
}
