"use client";

// Historia de indicadores (M-DSH): valor acumulado del año al cierre de cada mes, por sede o de toda la empresa, guardado cada día
// (kpi_snapshots). Gráfico de barras por mes, Excel con todas las series y el tablero en PDF.

import { useEffect, useState } from "react";
import { api, ApiError } from "@/lib/api";
import { downloadFile } from "@/lib/records";
import { Icon } from "@/components/ui/Icon";
import { ScrollSelect } from "@/components/ui/ScrollSelect";
import { populationLabel, type Population } from "@/lib/kpiCatalog";

type Point = { month: number; value: number | null; numerator: number | null; denominator: number | null; color: string | null; as_of: string;
  status: "provisional" | "closed"; reprocessed_at: string | null; reprocess_reason: string | null };
type Series = { code: string; name: string; unit: string | null; population: string; by_population: boolean; points: Point[] };
const MONTHS = ["Ene", "Feb", "Mar", "Abr", "May", "Jun", "Jul", "Ago", "Set", "Oct", "Nov", "Dic"];
const COLOR: Record<string, string> = { green: "bg-ok", amber: "bg-[#F4B90F]", red: "bg-bad" };

export function KpiHistory({ year, site, areaFromHeader = "", population = "" }: { year: number; site: string; areaFromHeader?: string; population?: Population }) {
  const [series, setSeries] = useState<Series[] | null>(null);
  const [code, setCode] = useState("");
  // M-DSH: historia por área (además de por sede) y su gráfico en barras o en línea.
  const [area, setArea] = useState(areaFromHeader);
  useEffect(() => setArea(areaFromHeader), [areaFromHeader]);
  const [areas, setAreas] = useState<{ id: string; name: string; site: string | null }[]>([]);
  const [kind, setKind] = useState<"bar" | "line">("bar");
  // RN-DSH-06: recalcular un mes cerrado (con motivo, queda en la bitácora).
  const [canReprocess, setCanReprocess] = useState(false);
  const [redo, setRedo] = useState<{ month: string; reason: string; busy: boolean; msg: string | null } | null>(null);
  const [reload, setReload] = useState(0);
  const qs = `year=${year}${area ? `&area_id=${area}` : site ? `&site_id=${site}` : ""}${population ? `&population=${population}` : ""}`;
  useEffect(() => {
    api<{ data: { series: Series[]; areas: { id: string; name: string; site: string | null }[]; can_reprocess?: boolean } }>(`/dsh/history?${qs}`, { withCompany: true })
      .then((r) => { setSeries(r.data.series); setAreas(r.data.areas ?? []); setCanReprocess(!!r.data.can_reprocess); setCode((c) => (c && r.data.series.some((x) => x.code === c) ? c : r.data.series[0]?.code || "")); })
      .catch(() => setSeries([]));
  }, [qs, reload]);
  if (!series) return null;
  const s = series.find((x) => x.code === code);
  const max = Math.max(1, ...(s?.points.map((p) => p.value ?? 0) ?? [1]));
  const closedMonths = Array.from(new Set(series.flatMap((x) => x.points.filter((p) => p.status === "closed").map((p) => p.month)))).sort((a, b) => a - b);
  const redone = s?.points.filter((p) => p.reprocessed_at) ?? [];
  const sendRedo = async () => {
    if (!redo) return;
    setRedo({ ...redo, busy: true, msg: null });
    try {
      await api("/dsh/history/reprocess", { method: "POST", withCompany: true, body: { year, month: Number(redo.month), reason: redo.reason.trim() } });
      setRedo(null);
      setReload((n) => n + 1);
    } catch (e) {
      setRedo({ ...redo, busy: false, msg: e instanceof ApiError ? e.message : "No se pudo recalcular el mes." });
    }
  };

  return (
    <section aria-label="Historia de indicadores" className="rounded-xl border border-line bg-surface p-4">
      <div className="mb-3 flex flex-wrap items-center justify-between gap-2">
        <h2 className="flex items-center gap-2 font-display text-base font-semibold">
          <span className="grid h-7 w-7 place-items-center rounded-lg bg-brand-soft text-brand-strong"><Icon name="history" size={15} /></span>Historia {year}
        </h2>
        <div className="flex flex-wrap gap-2">
          <button type="button" className="inline-flex h-8 items-center gap-1 rounded-lg border border-line px-3 text-xs font-semibold hover:border-brand"
            onClick={() => downloadFile(`/dsh/history.xlsx?${qs}`, `indicadores-${year}.xlsx`)}><Icon name="download" size={14} /> Series en Excel</button>
          <a href={`/imprimir/tablero?year=${year}${site ? `&site_id=${site}` : ""}${area ? `&area_id=${area}` : ""}${code ? `&kpi=${encodeURIComponent(code)}` : ""}&chart=${kind}`} target="_blank" rel="noreferrer"
            className="inline-flex h-8 items-center gap-1 rounded-lg border border-line px-3 text-xs font-semibold hover:border-brand"><Icon name="file" size={14} /> Tablero en PDF</a>
        </div>
      </div>
      <div className="mb-3 flex flex-wrap items-center gap-2">
        {series.length > 0 && (
          <ScrollSelect
            ariaLabel="Indicador"
            value={code}
            onChange={setCode}
            options={series.map((x) => ({ value: x.code, label: x.name }))}
            className="min-w-[15rem] max-w-md flex-1"
          />
        )}
        {areas.length > 0 && (
          <ScrollSelect
            ariaLabel="Área"
            value={area}
            onChange={setArea}
            options={[
              { value: "", label: site ? "Toda la sede" : "Toda la empresa" },
              ...areas.map((a) => ({ value: a.id, label: a.name, sub: a.site ?? undefined })),
            ]}
            className="min-w-[12rem] max-w-xs"
          />
        )}
        <div className="inline-flex h-10 overflow-hidden rounded-lg border border-line text-xs font-semibold" role="group" aria-label="Tipo de gráfico">
          {([["bar", "Barras"], ["line", "Línea"]] as const).map(([v, l]) => (
            <button key={v} type="button" aria-pressed={kind === v} onClick={() => setKind(v)} className={`px-3 ${kind === v ? "bg-brand text-white" : "bg-surface hover:bg-bg"}`}>{l}</button>
          ))}
        </div>
      </div>
      {series.length === 0 ? <p className="text-sm text-muted">{area ? "Esta área aún no tiene historia guardada: se guarda cada noche." : "Aún no hay historia guardada: los indicadores se guardan cada noche."}</p> : (
        <>
          {s && kind === "line" && <LineChart s={s} />}
          {s && kind === "bar" && (
            <div className="flex h-40 items-end gap-1.5" role="img" aria-label={`Historia mensual de ${s.name}`}>
              {MONTHS.map((m, i) => {
                const p = s.points.find((x) => x.month === i + 1);
                const h = p?.value != null ? Math.max(4, (p.value / max) * 100) : 0;
                return (
                  <div key={m} className="flex h-full flex-1 flex-col items-center justify-end gap-1"
                    title={p ? `${m}: ${p.value ?? "No aplica"}${s.unit ? ` ${s.unit}` : ""} · ${p.status === "closed" ? "mes cerrado" : "provisional (se actualiza cada día)"}` : `${m}: sin dato`}>
                    <span className="text-[10px] font-semibold">{p?.value != null ? +p.value.toFixed(1) : ""}</span>
                    <div className={`w-full rounded-t ${p?.color ? COLOR[p.color] ?? "bg-brand" : "bg-brand"} ${p?.status === "provisional" ? "opacity-50" : ""}`} style={{ height: `${h}%` }} />
                    <span className="text-[10px] text-muted">{m}{p?.status === "provisional" ? "*" : ""}</span>
                  </div>
                );
              })}
            </div>
          )}
          <p className="mt-2 text-xs text-muted">Cada {kind === "bar" ? "barra" : "punto"} es el valor acumulado del año al cierre del mes{s?.unit ? ` (${s.unit})` : ""}{area ? `, solo con los registros del área${areas.find((a) => a.id === area) ? ` ${areas.find((a) => a.id === area)!.name}` : ""}` : ""}{s?.by_population && !area ? `. Población: ${populationLabel(s.population).toLowerCase()}` : ""}.
            {s?.points.some((p) => p.status === "provisional") && " El mes marcado con * está en curso: es provisional y se actualiza cada día."} Los meses terminados quedan cerrados y no cambian aunque se edite un registro, salvo que se recalculen.</p>
          {redone.map((p) => (
            <p key={p.month} className="mt-1 text-xs text-muted">{MONTHS[p.month - 1]} se recalculó el {new Date(p.reprocessed_at!).toLocaleDateString("es-PE")}: {p.reprocess_reason}</p>
          ))}
          {canReprocess && closedMonths.length > 0 && !area && (
            <div className="mt-3 border-t border-line pt-3">
              {!redo ? (
                <button type="button" className="inline-flex h-8 items-center gap-1 rounded-lg border border-line px-3 text-xs font-semibold hover:border-brand"
                  onClick={() => setRedo({ month: String(closedMonths[closedMonths.length - 1]), reason: "", busy: false, msg: null })}><Icon name="history" size={14} /> Recalcular un mes cerrado</button>
              ) : (
                <div className="grid gap-2 sm:grid-cols-[9rem_1fr_auto] sm:items-end">
                  <label className="text-xs text-muted">Mes
                    <select className="input mt-1" value={redo.month} onChange={(e) => setRedo({ ...redo, month: e.target.value })}>
                      {closedMonths.map((m) => <option key={m} value={m}>{MONTHS[m - 1]} {year}</option>)}
                    </select>
                  </label>
                  <label className="text-xs text-muted">Motivo (queda en la bitácora)
                    <input className="input mt-1" value={redo.reason} maxLength={500} placeholder="Ej.: se registró tarde una inspección de ese mes" onChange={(e) => setRedo({ ...redo, reason: e.target.value })} />
                  </label>
                  <div className="flex gap-2">
                    <button type="button" className="h-9 rounded-lg bg-brand px-3 text-sm font-semibold text-white disabled:opacity-50" disabled={redo.busy || redo.reason.trim().length < 10} onClick={sendRedo}>{redo.busy ? "Recalculando…" : "Recalcular"}</button>
                    <button type="button" className="h-9 rounded-lg border border-line px-3 text-sm font-semibold" onClick={() => setRedo(null)}>Cancelar</button>
                  </div>
                  {redo.msg && <p role="alert" className="text-xs text-bad sm:col-span-3">{redo.msg}</p>}
                  <p className="text-xs text-muted sm:col-span-3">Vuelve a calcular todos los indicadores de ese mes con los registros de hoy. Úsalo solo si se corrigió un registro de ese mes.</p>
                </div>
              )}
            </div>
          )}
        </>
      )}
    </section>
  );
}

function LineChart({ s }: { s: Series }) {
  const W = 600, H = 160, L = 34, B = 20, T = 12;
  const pts = s.points.filter((p) => p.value !== null).sort((a, b) => a.month - b.month);
  const max = Math.max(1, ...pts.map((p) => p.value ?? 0)) * 1.1;
  const x = (m: number) => L + ((m - 0.5) / 12) * (W - L);
  const y = (v: number) => T + (1 - v / max) * (H - T - B);
  const FILL: Record<string, string> = { green: "var(--ok)", amber: "#F4B90F", red: "var(--bad)" };
  return (
    <svg viewBox={`0 0 ${W} ${H}`} className="h-40 w-full" role="img" aria-label={`Historia mensual de ${s.name}`}>
      {[0, 0.5, 1].map((f) => (
        <g key={f}>
          <line x1={L} x2={W} y1={y((max * f) / 1.1)} y2={y((max * f) / 1.1)} stroke="var(--line)" />
          <text x={L - 4} y={y((max * f) / 1.1) + 3} textAnchor="end" fontSize="10" fill="var(--muted)">{+((max * f) / 1.1).toFixed(1)}</text>
        </g>
      ))}
      {MONTHS.map((m, i) => <text key={m} x={x(i + 1)} y={H - 5} textAnchor="middle" fontSize="10" fill="var(--muted)">{m}</text>)}
      <polyline fill="none" stroke="var(--brand)" strokeWidth={2} points={pts.map((p) => `${x(p.month)},${y(p.value!)}`).join(" ")} />
      {pts.map((p) => (
        <g key={p.month}>
          <circle cx={x(p.month)} cy={y(p.value!)} r={4} fill={p.color ? FILL[p.color] ?? "var(--brand)" : "var(--brand)"} />
          <text x={x(p.month)} y={y(p.value!) - 7} textAnchor="middle" fontSize="10" fontWeight="600" fill="var(--fg)">{+p.value!.toFixed(1)}</text>
        </g>
      ))}
    </svg>
  );
}
