"use client";

// M-SCT SCR-SCT-03: por trabajador activo (propio o de contratista), si tiene SCTR salud y pensión vigentes o cuál le falta.

import { useEffect, useState } from "react";
import { api } from "@/lib/api";
import { Card } from "./Summary";
import { ReportButton } from "./CtrExtras";

type Row = { company: string; contractor: boolean; name: string; document: string; health_until: string | null; pension_until: string | null; complete: boolean };
const fmt = (d: string | null) => (d ? d.slice(0, 10).split("-").reverse().join("/") : null);

export function SctCoverage() {
  const [d, setD] = useState<{ rows: Row[]; missing: number } | null>(null);
  const [onlyMissing, setOnlyMissing] = useState(true);
  const [q, setQ] = useState("");
  useEffect(() => { api<{ data: { rows: Row[]; missing: number } }>("/sct/coverage", { withCompany: true }).then((r) => setD(r.data)).catch(() => setD(null)); }, []);
  if (!d) return null;
  const rows = d.rows.filter((r) => (!onlyMissing || !r.complete) && (!q || `${r.name} ${r.company}`.toLowerCase().includes(q.toLowerCase())));
  return (
    <Card title="Cobertura SCTR por trabajador" action={<ReportButton path="/sct/coverage.xlsx" file="cobertura-sctr.xlsx" label="Descargar en Excel" />}>
      <div className="mb-3 flex flex-wrap items-center gap-3 text-sm">
        <span className={d.missing ? "font-semibold text-bad" : "text-ok"}>{d.missing ? `${d.missing} de ${d.rows.length} trabajador(es) sin cobertura completa` : `Los ${d.rows.length} trabajadores activos tienen salud y pensión vigentes`}</span>
        <label className="flex items-center gap-1"><input type="checkbox" checked={onlyMissing} onChange={(e) => setOnlyMissing(e.target.checked)} /> Solo los que les falta</label>
        <input className="input w-56" placeholder="Buscar trabajador o empresa" aria-label="Buscar trabajador o empresa" value={q} onChange={(e) => setQ(e.target.value)} />
      </div>
      <div className="max-h-96 overflow-y-auto" tabIndex={0} role="region" aria-label="Cobertura SCTR por trabajador">
        <table className="w-full text-left text-sm">
          <thead className="sticky top-0 border-b border-line bg-surface text-xs text-muted"><tr><th className="py-1">Trabajador</th><th>Empresa</th><th>Salud hasta</th><th>Pensión hasta</th></tr></thead>
          <tbody>
            {rows.length === 0 && <tr><td colSpan={4} className="py-2 text-muted">No hay trabajadores para mostrar.</td></tr>}
            {rows.map((r, k) => (
              <tr key={k} className="border-b border-line last:border-0">
                <td className="py-1.5">{r.name} <span className="text-xs text-muted">{r.document}</span></td>
                <td>{r.company}{r.contractor ? <span className="text-xs text-muted"> (contratista)</span> : ""}</td>
                <td className={r.health_until ? "" : "font-semibold text-bad"}>{fmt(r.health_until) ?? "Falta"}</td>
                <td className={r.pension_until ? "" : "font-semibold text-bad"}>{fmt(r.pension_until) ?? "Falta"}</td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>
    </Card>
  );
}
