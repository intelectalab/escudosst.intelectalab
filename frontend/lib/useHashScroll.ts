"use client";

import { useEffect } from "react";

/** Lleva a la sección o casilla del enlace (#id) cuando la página terminó de cargar sus datos y la deja enfocada para el teclado. */
export function useHashScroll(ready: boolean) {
  useEffect(() => {
    if (!ready || !window.location.hash) return;
    const el = document.getElementById(decodeURIComponent(window.location.hash.slice(1)));
    if (!el) return;
    const field = el.matches("input, select, textarea, button");
    if (!field) el.tabIndex = -1;
    el.scrollIntoView({ block: field ? "center" : "start" });
    el.focus({ preventScroll: true });
  }, [ready]);
}
