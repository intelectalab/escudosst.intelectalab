"use client";

// PIN de la app sin señal (docs/16 §8): se crea al preparar el equipo o la primera vez que se guarda algo sin
// señal (no al entrar al sistema), y se pide para leerlo
// cuando se abre la app o tras los minutos sin uso que fija la empresa (Usuarios › Ajustes). El PIN no se guarda: con él y
// la sesión se arma la llave que cifra lo guardado en el equipo.

import { useEffect, useState } from "react";
import { cancelPin, forgetPin, pinProblem, storedCount, submitPin, subscribePin, type PinRequest } from "@/lib/offline";

export function OfflinePinGate() {
  const [req, setReq] = useState<PinRequest | null>(null);
  const [pin, setPin] = useState("");
  const [pin2, setPin2] = useState("");
  const [err, setErr] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const [forgot, setForgot] = useState<number | null>(null);

  useEffect(() => subscribePin((r) => {
    setReq(r);
    setPin("");
    setPin2("");
    setBusy(false);
    setForgot(null);
    setErr(r?.error ?? null);
  }), []);

  if (!req) return null;
  const create = req.mode === "create";
  const waiting = req.lockedUntil && req.lockedUntil > Date.now()
    ? Math.ceil((req.lockedUntil - Date.now()) / 60_000) : 0;

  function send(e: React.FormEvent) {
    e.preventDefault();
    if (create) {
      const p = pinProblem(pin);
      if (p) return setErr(p);
      if (pin !== pin2) return setErr("Los dos PIN no coinciden.");
    } else if (!/^\d{6}$/.test(pin)) {
      return setErr("El PIN tiene 6 números.");
    }
    setBusy(true);
    setErr(null);
    submitPin(pin);
  }

  const field = "w-full rounded-lg border border-line bg-surface px-3 py-2 text-center text-2xl tracking-[0.5em] focus:border-brand focus:outline-none";

  return (
    <div className="fixed inset-0 z-[70] flex items-center justify-center bg-[#06101f]/50 p-4 backdrop-blur-[1px]" role="dialog" aria-modal="true" aria-labelledby="pin-title">
      <form onSubmit={send} className="w-full max-w-sm space-y-4 rounded-2xl bg-surface p-5 shadow-2xl">
        <div>
          <h2 id="pin-title" className="text-lg font-semibold">{create ? "Crea tu PIN para la app sin señal" : "Escribe tu PIN"}</h2>
          <p className="mt-1 text-sm text-muted">
            {create
              ? "Lo que guardes en este equipo sin señal queda cifrado con este PIN. Es solo tuyo y de este equipo: no se envía al servidor."
              : "Para abrir lo guardado en este equipo (registros y firmas por enviar)."}
          </p>
        </div>
        {forgot !== null ? (
          <div className="space-y-3 text-sm">
            <p className="rounded-lg bg-amber-soft p-3 text-amber-ink">
              {forgot > 0
                ? `Se borrará lo guardado en este equipo, incluidos ${forgot} registro(s) o firma(s) que aún no se enviaron. No se puede deshacer.`
                : "Se borrará lo guardado en este equipo (no hay nada pendiente de enviar). Luego creas un PIN nuevo."}
            </p>
            <div className="flex justify-end gap-2">
              <button type="button" className="rounded-lg px-3 py-2 font-medium text-muted hover:bg-line/40" onClick={() => setForgot(null)}>Volver</button>
              <button type="button" className="rounded-lg bg-red-600 px-3 py-2 font-semibold text-white hover:bg-red-700" onClick={() => void forgetPin()}>Borrar y crear PIN nuevo</button>
            </div>
          </div>
        ) : (
          <>
            <label className="block text-sm font-medium">
              {create ? "PIN de 6 números" : "PIN"}
              <input className={`${field} mt-1`} type="password" inputMode="numeric" autoComplete="off" maxLength={6} autoFocus
                value={pin} onChange={(e) => setPin(e.target.value.replace(/\D/g, ""))} disabled={busy || waiting > 0} aria-describedby={err ? "pin-err" : undefined} />
            </label>
            {create && (
              <label className="block text-sm font-medium">
                Repite el PIN
                <input className={`${field} mt-1`} type="password" inputMode="numeric" autoComplete="off" maxLength={6}
                  value={pin2} onChange={(e) => setPin2(e.target.value.replace(/\D/g, ""))} disabled={busy} />
              </label>
            )}
            {waiting > 0 && <p className="text-sm text-amber-ink">Demasiados intentos: vuelve a intentarlo en {waiting} minuto(s).</p>}
            {err && <p id="pin-err" className="text-sm text-red-700" role="alert">{err}</p>}
            {busy && <p className="text-sm text-muted">Abriendo…</p>}
            <div className="flex flex-wrap items-center justify-between gap-2">
              {!create ? (
                <button type="button" className="text-sm font-medium text-brand hover:underline" onClick={() => void storedCount().then(setForgot)}>
                  Olvidé mi PIN
                </button>
              ) : <span />}
              <span className="flex gap-2">
                <button type="button" className="rounded-lg px-3 py-2 text-sm font-medium text-muted hover:bg-line/40" onClick={cancelPin}>Ahora no</button>
                <button type="submit" className="rounded-lg bg-brand px-4 py-2 text-sm font-semibold text-white hover:bg-brand-strong disabled:opacity-50" disabled={busy || waiting > 0}>
                  {create ? "Crear PIN" : "Abrir"}
                </button>
              </span>
            </div>
          </>
        )}
      </form>
    </div>
  );
}
