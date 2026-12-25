"use client";

import { useEffect } from "react";

/** Lleva a la sección del enlace (#id) cuando la página terminó de cargar sus datos y la deja enfocada para el teclado. */
export function useHashScroll(ready: boolean) {
  useEffect(() => {
    if (!ready || !window.location.hash) return;
    const el = document.getElementById(decodeURIComponent(window.location.hash.slice(1)));
    if (!el) return;
    el.tabIndex = -1;
    el.scrollIntoView({ block: "start" });
    el.focus({ preventScroll: true });
  }, [ready]);
}
