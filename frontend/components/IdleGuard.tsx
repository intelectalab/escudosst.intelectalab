"use client";

// Aviso y cierre por inactividad (docs/10 §5): un minuto antes sale «¿Sigues ahí?» con la cuenta regresiva. Los minutos los
// dice el servidor (ajuste de la empresa, general de la plataforma o del servidor). Sin conexión no se cierra: se espera a
// que vuelva, para no dejar a la persona fuera del sistema sin señal.

import { useCallback, useEffect, useRef, useState } from "react";
import { useI18n } from "@/components/I18nProvider";
import { Button } from "@/components/ui/Button";
import { Icon } from "@/components/ui/Icon";
import { api, ApiError } from "@/lib/api";
import { CLOSED_KEY, idleLeft, isOffline, lastActivity, markPing, pingDue, setActivity, setIdleMinutes, WARN_MS } from "@/lib/idle";
import { session } from "@/lib/session";

type Activity = { data: { idle_minutes: number; remaining_seconds: number | null } };
const RETRY_MS = 10_000;

export function IdleGuard({ onLogout }: { onLogout: () => void | Promise<void> }) {
  const { t } = useI18n();
  const [left, setLeft] = useState<number | null>(null);
  const busy = useRef(false);
  const known = useRef(false);     // ya se sabe cuántos minutos rigen
  const checked = useRef(false);   // ya se preguntó al servidor antes de avisar
  const retryAt = useRef(0);
  const box = useRef<HTMLDivElement>(null);

  /** Avisa que la persona sigue aquí (active) o solo pregunta cuánto falta. false = el servidor no respondió. */
  const tell = useCallback(async (active: boolean): Promise<boolean> => {
    try {
      if (active) markPing();
      const r = await api<Activity>("/auth/activity", { method: "POST", body: { active }, headers: { "X-Background": active ? "0" : "1" } });
      const { idle_minutes: minutes, remaining_seconds: rest } = r.data;
      setIdleMinutes(minutes);
      known.current = true;
      if (!active && rest !== null) {
        // El servidor sabe de un uso que esta pestaña no vio (por ejemplo, sin almacenamiento común): manda el suyo.
        const seen = Date.now() - (minutes * 60 - rest) * 1000;
        if (seen > lastActivity() + 45_000) setActivity(seen);
      }
      return true;
    } catch (e) {
      if (active) markPing(0);
      retryAt.current = Date.now() + RETRY_MS;
      return e instanceof ApiError && e.status !== 0 && e.status < 500;
    }
  }, []);

  const tick = useCallback(async () => {
    if (busy.current || !session.getToken()) return;
    if (isOffline()) { setLeft(null); checked.current = false; return; }
    const now = Date.now();
    if (now < retryAt.current) return;
    busy.current = true;
    try {
      if (!known.current) { await tell(true); return; }
      const rest = idleLeft(now);
      if (rest === null) { setLeft(null); if (pingDue(now)) await tell(true); return; }
      if (rest > WARN_MS + 5_000) {
        setLeft(null);
        checked.current = false;
        if (pingDue(now)) await tell(true);
        return;
      }
      if (!checked.current) {
        checked.current = await tell(false);
        if (!checked.current) setLeft(null);
        return;
      }
      if (rest > WARN_MS) { setLeft(null); return; }
      if (rest > 0) { setLeft(Math.ceil(rest / 1000)); return; }
      setLeft(0);
      try {
        await api("/auth/logout", { method: "POST", headers: { "X-Background": "1" } });
      } catch (e) {
        // Se cortó la conexión justo ahora: no se cierra hasta que vuelva.
        if (e instanceof ApiError && (e.status === 0 || e.status >= 500)) { setLeft(null); checked.current = false; retryAt.current = Date.now() + RETRY_MS; return; }
      }
      try { localStorage.setItem(CLOSED_KEY, String(Date.now())); } catch { /* las demás se cierran por su cuenta */ }
      session.expire();
    } finally {
      busy.current = false;
    }
  }, [tell]);

  useEffect(() => {
    void tick();
    const run = () => void tick();
    const onStorage = (e: StorageEvent) => {
      if (e.key === CLOSED_KEY && e.newValue && session.getToken()) session.expire();
      else run();
    };
    const timer = window.setInterval(run, 1000);
    window.addEventListener("storage", onStorage);
    window.addEventListener("online", run);
    document.addEventListener("visibilitychange", run);
    return () => {
      window.clearInterval(timer);
      window.removeEventListener("storage", onStorage);
      window.removeEventListener("online", run);
      document.removeEventListener("visibilitychange", run);
    };
  }, [tick]);

  const open = left !== null;
  useEffect(() => {
    if (!open) return;
    // En pantalla completa (una lección del aula) el aviso quedaría detrás.
    if (document.fullscreenElement) void document.exitFullscreen().catch(() => undefined);
    const before = document.activeElement as HTMLElement | null;
    box.current?.querySelector<HTMLElement>("[data-stay]")?.focus();
    return () => before?.focus?.();
  }, [open]);

  if (!open) return null;
  const stay = () => {
    setActivity();
    setLeft(null);
    checked.current = false;
    void tell(true);
  };
  return (
    <div className="fixed inset-0 z-[190] flex items-center justify-center p-4" role="alertdialog" aria-modal="true" aria-labelledby="idle-title" aria-describedby="idle-body"
      onKeyDown={(e) => {
        if (e.key !== "Tab") return;
        const items = [...(box.current?.querySelectorAll<HTMLElement>("button") ?? [])];
        e.preventDefault();
        items[(items.indexOf(document.activeElement as HTMLElement) + (e.shiftKey ? -1 : 1) + items.length) % items.length]?.focus();
      }}>
      <div className="absolute inset-0 bg-[#06101f]/50" aria-hidden="true" />
      <div ref={box} className="relative w-full max-w-md overflow-hidden rounded-2xl bg-surface text-fg shadow-2xl">
        <div className="flex gap-4 p-5 sm:p-6">
          <span className="grid h-11 w-11 shrink-0 place-items-center rounded-full bg-brand-soft text-brand-strong" aria-hidden="true"><Icon name="clock" size={20} /></span>
          <div className="min-w-0 flex-1 space-y-2">
            <h2 id="idle-title" className="text-lg font-semibold leading-snug">{t("idle.title")}</h2>
            <p id="idle-body" className="text-sm leading-relaxed text-muted">{t("idle.body")}</p>
            <p className="font-display text-3xl font-bold tabular-nums" role="timer" aria-live="off">{left} <span className="text-base font-normal text-muted">{t("idle.seconds")}</span></p>
          </div>
        </div>
        <div className="flex flex-col-reverse gap-2 border-t border-line bg-bg/60 px-5 py-3.5 sm:flex-row sm:justify-end sm:px-6">
          <Button disabled={left === 0} onClick={() => void onLogout()}>{t("common.exit")}</Button>
          <Button variant="primary" data-stay disabled={left === 0} onClick={stay}>{t("idle.stay")}</Button>
        </div>
      </div>
    </div>
  );
}
