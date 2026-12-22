"use client";

// Acciones con efecto (pagar, vender, enviar una campaña, aceptar una sugerencia): mientras esperan la respuesta no se
// pueden volver a lanzar. Un doble clic no duplica pagos, pedidos ni envíos.

import { useCallback, useRef, useState } from "react";

export function useSingleFlight() {
  const running = useRef(false);
  const [busy, setBusy] = useState(false);
  const run = useCallback(async <T,>(fn: () => Promise<T>): Promise<T | undefined> => {
    if (running.current) return undefined;
    running.current = true;
    setBusy(true);
    try {
      return await fn();
    } finally {
      running.current = false;
      setBusy(false);
    }
  }, []);
  return { busy, run };
}
