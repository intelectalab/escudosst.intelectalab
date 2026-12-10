"use client";

// Marca de agua en los documentos imprimibles (docs/05 §4.5): el auditor externo solo lee y todo lo que imprime o guarda
// como PDF lleva su nombre y la fecha. Va fija en la pantalla, así el navegador la repite en cada hoja impresa.

import { useEffect, useState } from "react";
import { api } from "@/lib/api";
import { session } from "@/lib/session";
import type { CompanyOption, User } from "@/lib/types";

export function PrintWatermark() {
  const [text, setText] = useState<string | null>(null);

  useEffect(() => {
    const companyId = session.getCompanyId();
    if (!session.getToken() || !companyId) return;
    let alive = true;
    Promise.all([api<User>("/me"), api<{ data: CompanyOption[] }>("/me/companies")])
      .then(([me, list]) => {
        const c = list.data.find((x) => x.company_id === companyId);
        if (!alive || c?.role.code !== "external_auditor") return;
        const d = new Date();
        const when = `${d.toLocaleDateString("es-PE")} ${d.toLocaleTimeString("es-PE", { hour: "2-digit", minute: "2-digit" })}`;
        setText(`${me.full_name} · ${when} · Auditoría externa · copia de solo lectura`);
      })
      .catch(() => undefined);
    return () => { alive = false; };
  }, []);

  if (!text) return null;
  return (
    <div aria-hidden="true" data-watermark="" className="pointer-events-none fixed inset-0 z-50 overflow-hidden select-none" style={{ printColorAdjust: "exact", WebkitPrintColorAdjust: "exact" }}>
      <div className="absolute left-1/2 top-1/2 flex w-[250%] -translate-x-1/2 -translate-y-1/2 -rotate-[35deg] flex-col gap-24 text-center text-sm font-bold text-slate-700/25">
        {Array.from({ length: 14 }).map((_, i) => <span key={i} className="whitespace-nowrap">{text} · {text} · {text}</span>)}
      </div>
    </div>
  );
}
