"use client";

// Ventanas propias de confirmación y de motivo (en vez de las del navegador): se piden desde cualquier función con
// «await confirmDialog("¿Archivar 3 registros? Salen de las listas…")» o «await promptDialog("Motivo…")».

import { useEffect, useRef, useState } from "react";
import { Button } from "./Button";
import { Icon } from "./Icon";
import { splitMessage } from "@/lib/dialogText";

type ConfirmOptions = { title?: string; confirmLabel?: string; danger?: boolean };
type PromptOptions = { detail?: string; value?: string; placeholder?: string; confirmLabel?: string; optional?: boolean; minLength?: number; singleLine?: boolean };
type Request =
  | { kind: "confirm" | "alert"; message: string; options: ConfirmOptions; done: (v: boolean) => void }
  | { kind: "prompt"; message: string; options: PromptOptions; done: (v: string | null) => void };

const EVENT = "escudo:dialog";
const ask = (r: Request) => window.dispatchEvent(new CustomEvent<Request>(EVENT, { detail: r }));

/** Pregunta y espera: true si acepta, false si vuelve o cierra. */
export const confirmDialog = (message: string, options: ConfirmOptions = {}) => new Promise<boolean>((done) => ask({ kind: "confirm", message, options, done }));
/** Pide un texto: null si vuelve o cierra; «» solo si es opcional. */
export const promptDialog = (message: string, options: PromptOptions = {}) => new Promise<string | null>((done) => ask({ kind: "prompt", message, options, done }));
/** Aviso con un solo botón. */
export const alertDialog = (message: string, options: ConfirmOptions = {}) => new Promise<boolean>((done) => ask({ kind: "alert", message, options, done }));

/** Va una sola vez en la raíz de la aplicación. */
export function DialogHost() {
  const [queue, setQueue] = useState<Request[]>([]);
  useEffect(() => {
    const on = (e: Event) => setQueue((q) => [...q, (e as CustomEvent<Request>).detail]);
    window.addEventListener(EVENT, on);
    return () => window.removeEventListener(EVENT, on);
  }, []);
  const current = queue[0];
  if (!current) return null;
  return <Dialog key={queue.length + current.message} request={current} onClose={() => setQueue((q) => q.slice(1))} />;
}

function Dialog({ request, onClose }: { request: Request; onClose: () => void }) {
  const prompt = request.kind === "prompt" ? request.options : null;
  const [text, setText] = useState(prompt?.value ?? "");
  const [error, setError] = useState<string | null>(null);
  const box = useRef<HTMLDivElement>(null);
  const before = useRef<Element | null>(null);

  const parts = splitMessage(request.message);
  const confirmOptions = request.kind === "prompt" ? null : request.options;
  const title = confirmOptions?.title ?? parts.title;
  const body = prompt ? [parts.body, prompt.detail].filter(Boolean).join(" ") : confirmOptions?.title ? request.message : parts.body;
  const danger = confirmOptions?.danger ?? (request.kind === "confirm" && parts.danger);
  const label = request.options.confirmLabel ?? (request.kind === "alert" ? "Entendido" : prompt ? "Aceptar" : parts.confirmLabel);

  const cancel = () => {
    if (request.kind === "prompt") request.done(null);
    else request.done(false);
    onClose();
  };
  const accept = () => {
    if (request.kind !== "prompt") {
      request.done(true);
      onClose();
      return;
    }
    const v = text.trim();
    const min = prompt?.optional ? 0 : (prompt?.minLength ?? 1);
    if (v.length < min) return setError(v === "" ? "Este dato es obligatorio." : `Escribe al menos ${min} caracteres.`);
    request.done(v);
    onClose();
  };

  // Esc cierra solo esta ventana, no la que está debajo; el foco vuelve a donde estaba.
  const cancelRef = useRef(cancel);
  cancelRef.current = cancel;
  useEffect(() => {
    before.current = document.activeElement;
    box.current?.querySelector<HTMLElement>("[data-first]")?.focus();
    const onKey = (e: KeyboardEvent) => {
      if (e.key === "Escape") {
        e.preventDefault();
        e.stopImmediatePropagation();
        cancelRef.current();
      }
      if (e.key === "Tab") {
        const items = [...(box.current?.querySelectorAll<HTMLElement>("button, input, textarea") ?? [])];
        const i = items.indexOf(document.activeElement as HTMLElement);
        e.preventDefault();
        items[(i + (e.shiftKey ? -1 : 1) + items.length) % items.length]?.focus();
      }
    };
    window.addEventListener("keydown", onKey, true);
    return () => {
      window.removeEventListener("keydown", onKey, true);
      (before.current as HTMLElement | null)?.focus?.();
    };
  }, []);

  return (
    <div className="fixed inset-0 z-[200] flex items-center justify-center p-4" role="alertdialog" aria-modal="true" aria-labelledby="dialog-title" aria-describedby={body ? "dialog-body" : undefined}>
      <div className="absolute inset-0 bg-[#06101f]/50" onClick={cancel} aria-hidden="true" />
      <div ref={box} className="relative w-full max-w-md overflow-hidden rounded-2xl bg-surface shadow-2xl">
        <div className="flex gap-4 p-5 sm:p-6">
          <span className={`grid h-11 w-11 shrink-0 place-items-center rounded-full ${danger ? "bg-bad-soft text-bad" : "bg-brand-soft text-brand-strong"}`} aria-hidden="true">
            <Icon name={danger ? "alert" : prompt ? "pen" : "help"} size={20} />
          </span>
          <div className="min-w-0 flex-1 space-y-2">
            <h2 id="dialog-title" className="text-lg font-semibold leading-snug">{title}</h2>
            {body && <p id="dialog-body" className="text-sm leading-relaxed text-muted">{body}</p>}
            {prompt && (
              <div className="pt-1">
                {prompt.singleLine
                  ? <input data-first className="input" aria-label={title} placeholder={prompt.placeholder} value={text} onChange={(e) => { setText(e.target.value); setError(null); }} onKeyDown={(e) => e.key === "Enter" && accept()} />
                  : <textarea data-first className="input min-h-24 py-2" aria-label={title} maxLength={1000} placeholder={prompt.placeholder} value={text} onChange={(e) => { setText(e.target.value); setError(null); }} />}
                {error && <p role="alert" className="mt-1 text-xs font-medium text-bad">{error}</p>}
              </div>
            )}
          </div>
        </div>
        <div className="flex flex-col-reverse gap-2 border-t border-line bg-bg/60 px-5 py-3.5 sm:flex-row sm:justify-end sm:px-6">
          {request.kind !== "alert" && <Button data-first={prompt ? undefined : true} onClick={cancel}>Volver</Button>}
          <Button variant={danger ? "danger" : "primary"} data-first={request.kind === "alert" ? true : undefined} onClick={accept}>{label}</Button>
        </div>
      </div>
    </div>
  );
}
