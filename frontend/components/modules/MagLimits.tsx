"use client";

// Monitoreo de agentes (M-MAG SCR-MAG-04): límites permisibles vigentes hoy por agente, con su valor, fuente legal y la marca
// «a confirmar» (RN-MAG-01: el límite es un dato con fuente legal y vigencia; los que ya vencieron o aún no rigen no se listan).

import { useEffect, useMemo, useState } from "react";
import { api } from "@/lib/api";
import { Card } from "./Summary";

type Limit = {
  id: string; agent: string; family: string; substance: string | null; cas_number: string | null; limit_type: string; value: number; unit: string;
  exposure_hours: number | null; legal_source: string | null; valid_from: string | null; valid_to: string | null; to_confirm: boolean; global: boolean;
};

const TYPE: Record<string, string> = { TWA: "TWA (promedio ponderado)", STEL: "STEL (corta exposición)", CEILING: "Valor techo", DOSE: "Dosis", ACTION_LEVEL: "Nivel de acción", OTHER: "Otro" };
const dmy = (s: string | null) => (s ? s.slice(0, 10).split("-").reverse().join("/") : "—");

export function MagLimits() {
  const [rows, setRows] = useState<Limit[] | null>(null);
  const [q, setQ] = useState("");
  useEffect(() => { api<{ data: Limit[] }>("/mag/limits", { withCompany: true }).then((r) => setRows(r.data)).catch(() => setRows([])); }, []);
  const shown = useMemo(() => {
    const t = q.trim().toLowerCase();
    return (rows ?? []).filter((l) => !t || [l.agent, l.substance, l.cas_number, l.legal_source].some((x) => (x ?? "").toLowerCase().includes(t)));
  }, [rows, q]);

  return (
    <Card title="Límites permisibles vigentes">
      <p className="mb-2 text-xs text-muted">Solo los límites vigentes hoy. Cada medición se compara con el límite vigente en su fecha. Los marcados «a confirmar» aún deben ser validados por el especialista SST.</p>
      {rows && rows.length > 0 && (
        <input className="input mb-3 max-w-sm" placeholder="Buscar agente, sustancia, CAS o norma" aria-label="Buscar límite" value={q} onChange={(e) => setQ(e.target.value)} />
      )}
      {!rows ? <div className="h-20 animate-pulse rounded-lg bg-bg" /> : rows.length === 0 ? <p className="text-sm text-muted">No hay límites vigentes registrados.</p> : (
        <div className="overflow-x-auto">
          <table className="w-full text-left text-sm">
            <thead className="border-b border-line text-xs text-muted">
              <tr><th className="py-1 pr-2">Agente</th><th className="pr-2">Sustancia</th><th className="pr-2">Tipo</th><th className="pr-2 text-right">Valor</th><th className="pr-2">Fuente legal</th><th className="pr-2">Vigencia</th><th /></tr>
            </thead>
            <tbody>{shown.map((l) => (
              <tr key={l.id} className="border-b border-line last:border-0">
                <td className="py-1.5 pr-2">{l.agent}</td>
                <td className="pr-2">{l.substance ?? "—"}{l.cas_number ? <span className="block text-xs text-muted">CAS {l.cas_number}</span> : null}</td>
                <td className="pr-2 text-xs">{TYPE[l.limit_type] ?? l.limit_type}{l.exposure_hours ? ` · ${l.exposure_hours} h` : ""}</td>
                <td className="whitespace-nowrap pr-2 text-right font-semibold">{l.value} {l.unit}</td>
                <td className="pr-2 text-xs">{l.legal_source ?? <span className="text-muted">Sin fuente registrada</span>}{l.global && <span className="text-muted"> (general)</span>}</td>
                <td className="whitespace-nowrap pr-2 text-xs">{l.valid_from ? `Desde ${dmy(l.valid_from)}` : "Sin fecha de inicio"}{l.valid_to ? ` hasta ${dmy(l.valid_to)}` : ""}</td>
                <td className="text-right">{l.to_confirm && <span className="whitespace-nowrap rounded bg-amber-soft px-1.5 py-0.5 text-xs font-semibold text-amber-ink">A confirmar</span>}</td>
              </tr>
            ))}</tbody>
          </table>
          {shown.length === 0 && <p className="mt-2 text-sm text-muted">Ningún límite coincide con la búsqueda.</p>}
        </div>
      )}
    </Card>
  );
}
