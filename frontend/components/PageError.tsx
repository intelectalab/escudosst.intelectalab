"use client";

// Pantalla cuando una página falla: si faltaba un archivo por una actualización, se recarga sola; si no, ofrece intentarlo otra vez.

import { useEffect, useState } from "react";
import { loadNewVersion } from "@/lib/newVersion";

export function PageError({ error }: { error: Error }) {
  const [show, setShow] = useState(false);
  useEffect(() => {
    void loadNewVersion(error).then((reloading) => setShow(!reloading));
  }, [error]);
  if (!show) return <p role="status" className="p-6 text-center text-muted">Cargando…</p>;

  return (
    <main role="alert" className="mx-auto grid min-h-[60vh] max-w-md place-content-center gap-4 p-6 text-center">
      <h1 className="font-display text-xl font-semibold">No se pudo abrir esta pantalla</h1>
      <p className="text-muted">Vuelve a cargarla. Si sigue igual, revisa tu conexión y avísanos.</p>
      <button type="button" onClick={() => window.location.reload()} className="mx-auto inline-flex min-h-11 items-center rounded-lg bg-brand px-4 font-semibold text-white hover:bg-brand-strong">
        Volver a cargar
      </button>
    </main>
  );
}
