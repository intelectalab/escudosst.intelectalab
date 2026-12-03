"use client";

// M-MAP §11: el mapa de riesgos vigente de la sede se consulta en inducciones (CAP) y simulacros (SIM).
// Sin el módulo de mapas, sin permiso o sin mapa vigente de la sede, no se muestra nada.

import Link from "next/link";
import { useEffect, useState } from "react";
import { mapApi, type CurrentMap } from "@/lib/map";

export function SiteMapLink({ siteId, purpose }: { siteId: string | null | undefined; purpose: string }) {
  const [map, setMap] = useState<CurrentMap>(null);
  useEffect(() => {
    setMap(null);
    if (!siteId) return;
    mapApi.current(siteId).then((r) => setMap(r.data)).catch(() => setMap(null));
  }, [siteId]);
  if (!map) return null;
  return (
    <div className="flex flex-wrap items-center gap-3 rounded-lg border border-line bg-bg px-3 py-2 text-sm">
      <span className="min-w-0 flex-1">
        <b>Mapa de riesgos de la sede</b>{" "}
        <span className="text-muted">{[map.site_name, map.floor_label].filter(Boolean).join(" · ")} · v{map.version_number}. {purpose}</span>
      </span>
      <Link href={`/m/map?mapa=${map.id}`} className="inline-flex h-8 items-center rounded-lg border border-line px-3 font-semibold hover:border-brand hover:text-brand-strong">Ver mapa</Link>
      <a href={`/imprimir/mapa/${map.id}`} target="_blank" rel="noreferrer" className="inline-flex h-8 items-center rounded-lg border border-line px-3 font-semibold hover:border-brand hover:text-brand-strong">Afiche</a>
    </div>
  );
}
