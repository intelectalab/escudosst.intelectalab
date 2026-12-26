"use client";

// Personal propio y contratistas (M-DSH, SCR-DSH-05): el mismo indicador para cada población, con su numerador y su denominador.
// Al tocar un indicador se abre el detalle por contratista.

import { useEffect, useState } from "react";
import { api, type ApiError } from "@/lib/api";
import { Modal } from "@/components/ui/Modal";

type Cell = { value: number | null; label: string; numerator: number | null; denominator: number | null; basis: string; color?: string | null };
type Row = { code: string; name: string; module_name: string; own: Cell; contractor: Cell; all: Cell };
type Contractor = Cell & { id: string; name: string };

// Mismo formato que las etiquetas que manda el servidor: punto en los miles y coma en los decimales.
const fmt = (n: number) => new Intl.NumberFormat("de-DE", { maximumFractionDigits: 2 }).format(n);
const TONE: Record<string, string> = { green: "text-ok", amber: "text-amber-ink", red: "text-bad" };

export function PopulationModal({ year, site, siteName, onClose }: { year: number; site: string; siteName: string; onClose: () => void }) {
  const [data, setData] = useState<{ includes_contractors: boolean; items: Row[] } | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [open, setOpen] = useState<string | null>(null);
  const [detail, setDetail] = useState<Contractor[] | null>(null);
  const qs = `year=${year}${site ? `&site_id=${site}` : ""}`;

  useEffect(() => {
    api<{ data: { includes_contractors: boolean; items: Row[] } }>(`/dsh/population?${qs}`, { withCompany: true }).then((r) => setData(r.data)).catch((e: ApiError) => setError(e.detail ?? e.title));
  }, [qs]);
  useEffect(() => {
    if (!open) return;
    let live = true;
    setDetail(null);
    api<{ data: { items: Contractor[] } }>(`/dsh/population/contractors?${qs}&code=${open}`, { withCompany: true })
      .then((r) => live && setDetail(r.data.items))
      .catch((e: ApiError) => { if (live) { setOpen(null); setError(e.detail ?? e.title); } });
    return () => { live = false; };
  }, [open, qs]);

  return (
    <Modal title="Personal propio y contratistas" subtitle={`Año ${year} · ${siteName}`} icon="people" size="xl" onClose={onClose}>
      {error && <p role="alert" className="mb-3 rounded-lg bg-bad-soft px-3 py-2 text-sm text-bad">{error}</p>}
      {!data && !error && <p className="py-8 text-center text-sm text-muted">Calculando…</p>}
      {data && (
        <div className="space-y-3">
          <p className="text-sm">
            En el tablero, los índices de accidentes de tu empresa {data.includes_contractors ? "incluyen a los contratistas" : "cuentan solo al personal propio"}. Eso se cambia en los parámetros legales. Aquí ves las tres poblaciones siempre.
          </p>
          <div className="overflow-x-auto rounded-xl border border-line" tabIndex={0} role="region" aria-label="Comparación por población">
            <table className="block w-full text-sm sm:table sm:min-w-[44rem]">
              <thead className="hidden bg-bg text-left text-xs text-muted sm:table-header-group">
                <tr><th scope="col" className="px-3 py-2">Indicador</th><th scope="col" className="px-3 py-2 text-right">Personal propio</th><th scope="col" className="px-3 py-2 text-right">Contratistas</th><th scope="col" className="px-3 py-2 text-right">Toda la fuerza laboral</th></tr>
              </thead>
              <tbody className="block divide-y divide-line sm:table-row-group">
                {data.items.map((r) => (
                  <tr key={r.code} className="block py-2 align-top sm:table-row">
                    <th scope="row" className="block px-3 py-1 text-left sm:table-cell sm:py-2.5 font-semibold">
                      {r.name}
                      <button type="button" aria-expanded={open === r.code} onClick={() => setOpen(open === r.code ? null : r.code)} className="mt-0.5 block text-xs font-semibold text-brand hover:underline">
                        {open === r.code ? "Ocultar contratistas" : "Ver por contratista"}
                      </button>
                      {open === r.code && (
                        <div className="mt-2 font-normal">
                          {!detail && <p className="text-xs text-muted">Calculando…</p>}
                          {detail?.length === 0 && <p className="text-xs text-muted">No hay contratistas registrados.</p>}
                          {detail && detail.length > 0 && (
                            <>
                              <ul className="max-h-60 space-y-1 overflow-y-auto pr-2 text-xs">
                                {detail.map((c) => (
                                  <li key={c.id} className="flex justify-between gap-3"><span>{c.name}</span><span className="shrink-0 font-semibold">{c.label}{c.value !== null && c.numerator !== null && c.denominator ? ` (${fmt(c.numerator)} / ${fmt(c.denominator)})` : ""}</span></li>
                                ))}
                              </ul>
                              {detail.every((c) => c.value === null) && <p className="mt-1 text-xs text-muted">{detail[0].basis}</p>}
                            </>
                          )}
                        </div>
                      )}
                    </th>
                    {[r.own, r.contractor, r.all].map((c, i) => (
                      <td key={i} className="flex items-baseline justify-between gap-4 px-3 py-1 text-right sm:table-cell sm:py-2.5">
                        <span className="shrink-0 text-xs text-muted sm:hidden">{["Personal propio", "Contratistas", "Toda la fuerza laboral"][i]}</span>
                        <span className="block">
                        <span className={`font-display text-lg font-semibold ${c.value === null ? "text-muted" : c.color ? TONE[c.color] ?? "" : ""}`}>{c.label}</span>
                        {c.value !== null && c.numerator !== null && c.denominator !== null && <span className="block text-xs text-muted">{fmt(c.numerator)} / {fmt(c.denominator)}</span>}
                        {c.value === null && <span className="block text-xs text-muted">{c.basis}</span>}
                        </span>
                      </td>
                    ))}
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        </div>
      )}
    </Modal>
  );
}
