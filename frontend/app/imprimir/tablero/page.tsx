"use client";

// Tablero de indicadores en PDF (M-DSH §11): encabezado con empresa/sede/área, gráfico visual del indicador elegido (barras o línea),
// mapa de calor de riesgos vigente, tabla de indicadores con semáforo y tabla de historia mensual.

import { useSearchParams } from "next/navigation";
import { Suspense, useEffect, useState } from "react";
import { api, type ApiError } from "@/lib/api";
import { BrandFooter, BrandLogo, useBrand } from "@/components/modules/FieldReports";

type Kpi = { code: string; name: string; unit: string | null; locked?: boolean; label?: string; basis?: string; color?: string | null; module_name?: string | null };
type Point = { month: number; value: number | null; color?: string | null; status?: string };
type Series = { code: string; name: string; unit?: string | null; points: Point[] };
type Heatmap = { rows: number[][] };

const COLOR: Record<string, [string, string]> = { green: ["En meta", "#17703e"], amber: ["Atención", "#7a5300"], red: ["Crítico", "#a3261f"] };
const FILL: Record<string, string> = { green: "#17703e", amber: "#d97706", red: "#b91c1c" };
const MONTHS = ["Ene", "Feb", "Mar", "Abr", "May", "Jun", "Jul", "Ago", "Set", "Oct", "Nov", "Dic"];
const cell = "border border-gray-300 px-2 py-1 align-top";

function PrintChart({ s, kind }: { s: Series; kind: "bar" | "line" }) {
  const W = 680, H = 180, L = 38, B = 24, T = 18;
  const pts = s.points.filter((p) => p.value !== null).sort((a, b) => a.month - b.month);
  const max = Math.max(1, ...pts.map((p) => p.value ?? 0)) * 1.15;
  const x = (m: number) => L + ((m - 0.5) / 12) * (W - L - 10);
  const y = (v: number) => T + (1 - v / max) * (H - T - B);

  return (
    <div className="rounded-lg border border-gray-300 p-3">
      <div className="mb-1 flex items-center justify-between">
        <p className="font-bold text-gray-900">
          Gráfico de tendencia ({kind === "line" ? "Línea" : "Barras"}): {s.name}
          {s.unit ? ` (${s.unit})` : ""}
        </p>
        <span className="text-[10px] text-gray-500">Acumulado mensual</span>
      </div>
      {pts.length === 0 ? (
        <p className="py-6 text-center text-gray-500">Sin datos históricos registrados para este indicador en el periodo elegido.</p>
      ) : (
        <svg viewBox={`0 0 ${W} ${H}`} className="h-44 w-full" role="img" aria-label={`Gráfico de ${s.name}`}>
          {[0, 0.5, 1].map((f) => {
            const val = (max * f) / 1.15;
            return (
              <g key={f}>
                <line x1={L} x2={W - 6} y1={y(val)} y2={y(val)} stroke="#e5e7eb" strokeWidth="1" />
                <text x={L - 5} y={y(val) + 3} textAnchor="end" fontSize="9.5" fill="#6b7280">
                  {+val.toFixed(1)}
                </text>
              </g>
            );
          })}
          {MONTHS.map((m, i) => (
            <text key={m} x={x(i + 1)} y={H - 6} textAnchor="middle" fontSize="9.5" fill="#4b5563">
              {m}
            </text>
          ))}
          {kind === "bar" ? (
            pts.map((p) => {
              const barH = Math.max(2, H - B - y(p.value!));
              const fill = p.color ? FILL[p.color] ?? "#0d3b6e" : "#0d3b6e";
              return (
                <g key={p.month}>
                  <rect x={x(p.month) - 16} y={y(p.value!)} width={32} height={barH} rx={3} fill={fill} opacity={p.status === "provisional" ? 0.55 : 0.92} />
                  <text x={x(p.month)} y={y(p.value!) - 4} textAnchor="middle" fontSize="9.5" fontWeight="700" fill="#111827">
                    {+p.value!.toFixed(1)}
                  </text>
                </g>
              );
            })
          ) : (
            <>
              <polyline fill="none" stroke="#0d3b6e" strokeWidth="2.5" points={pts.map((p) => `${x(p.month)},${y(p.value!)}`).join(" ")} />
              {pts.map((p) => (
                <g key={p.month}>
                  <circle cx={x(p.month)} cy={y(p.value!)} r={4.5} fill={p.color ? FILL[p.color] ?? "#0d3b6e" : "#0d3b6e"} stroke="#ffffff" strokeWidth="1.5" />
                  <text x={x(p.month)} y={y(p.value!) - 8} textAnchor="middle" fontSize="9.5" fontWeight="700" fill="#111827">
                    {+p.value!.toFixed(1)}
                  </text>
                </g>
              ))}
            </>
          )}
        </svg>
      )}
    </div>
  );
}

function PrintHeatmap({ data }: { data: Heatmap }) {
  const rowLabels = ["Probable", "Posible", "Improbable"];
  const colLabels = ["Leve", "Moderado", "Grave"];
  const bg = [
    ["#fef3c7", "#ffedd5", "#fee2e2"],
    ["#ecfccb", "#fef3c7", "#ffedd5"],
    ["#dcfce7", "#ecfccb", "#fef3c7"],
  ];
  return (
    <div className="rounded-lg border border-gray-300 p-3">
      <p className="mb-2 font-bold text-gray-900">Mapa de calor de riesgos (IPERC vigente)</p>
      <table className="w-full border-collapse text-center text-[11px]">
        <thead>
          <tr>
            <th className="p-1" />
            {colLabels.map((c) => <th key={c} className="p-1 font-semibold text-gray-700">{c}</th>)}
          </tr>
        </thead>
        <tbody>
          {rowLabels.map((rl, r) => (
            <tr key={rl}>
              <th className="pr-2 text-right font-semibold text-gray-700">{rl}</th>
              {colLabels.map((cl, c) => (
                <td key={cl} className="border border-white p-2 font-bold text-gray-900" style={{ backgroundColor: bg[r][c] }}>
                  {data.rows?.[r]?.[c] ?? 0}
                </td>
              ))}
            </tr>
          ))}
        </tbody>
      </table>
      <p className="mt-1.5 text-[10px] text-gray-500">Riesgos residuales (probabilidad × severidad) de las matrices IPERC vigentes.</p>
    </div>
  );
}

function Sheet() {
  const q = useSearchParams();
  const year = q.get("year") ?? String(new Date().getFullYear());
  const site = q.get("site_id") ?? "";
  const area = q.get("area_id") ?? "";
  const kpiCode = q.get("kpi") ?? "";
  const chartKind: "bar" | "line" = q.get("chart") === "line" ? "line" : "bar";

  const [kpis, setKpis] = useState<Kpi[] | null>(null);
  const [series, setSeries] = useState<Series[]>([]);
  const [heatmap, setHeatmap] = useState<Heatmap | null>(null);
  const [companyName, setCompanyName] = useState<string | null>(null);
  const [siteName, setSiteName] = useState<string | null>(null);
  const [areaName, setAreaName] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);
  const brand = useBrand();

  useEffect(() => {
    const qs = `year=${year}${site ? `&site_id=${site}` : ""}${area ? `&area_id=${area}` : ""}`;
    const qh = `year=${year}${area ? `&area_id=${area}` : site ? `&site_id=${site}` : ""}`;
    api<{ data: { company_name?: string; kpis: Kpi[]; sites: { id: string; name: string }[]; area_options?: { id: string; name: string }[] } }>(`/dsh/overview?${qs}`, { withCompany: true })
      .then((r) => {
        setKpis(r.data.kpis.filter((k) => !k.locked));
        setCompanyName(r.data.company_name ?? null);
        setSiteName(r.data.sites.find((s) => s.id === site)?.name ?? null);
        setAreaName(r.data.area_options?.find((a) => a.id === area)?.name ?? null);
      })
      .catch((e: ApiError) => setError(e.detail ?? e.title));
    api<{ data: { series: Series[]; areas?: { id: string; name: string }[] } }>(`/dsh/history?${qh}`, { withCompany: true })
      .then((r) => {
        setSeries(r.data.series);
        if (area && !areaName) setAreaName(r.data.areas?.find((a) => a.id === area)?.name ?? null);
      })
      .catch(() => setSeries([]));
    api<{ data: { heatmap?: Heatmap | null } }>(`/dsh/home?year=${year}${site ? `&site_id=${site}` : ""}`, { withCompany: true })
      .then((r) => setHeatmap(r.data.heatmap ?? null))
      .catch(() => setHeatmap(null));
  }, [year, site, area]);

  if (!kpis) return <p className="p-8">{error ?? "Preparando el tablero…"}</p>;

  const chosenSeries = series.find((x) => x.code === kpiCode) ?? series[0] ?? null;
  const scopeLabel = [siteName ? `Sede: ${siteName}` : "Toda la empresa", areaName ? `Área: ${areaName}` : null].filter(Boolean).join(" · ");

  return (
    <div className="min-h-screen bg-gray-100 p-4 text-gray-900 print:bg-white print:p-0">
      <style>{"@page { size: A4 landscape; margin: 10mm } @media print { .no-print { display: none } } tr, .avoid-break { break-inside: avoid }"}</style>
      <div className="no-print mx-auto mb-4 flex max-w-6xl justify-end rounded-xl bg-white p-3 shadow">
        <button onClick={() => window.print()} className="rounded-lg bg-[#0d3b6e] px-4 py-2 text-sm font-semibold text-white">Imprimir / Guardar PDF</button>
      </div>
      <div className="mx-auto max-w-6xl space-y-4 bg-white p-6 text-xs shadow print:max-w-none print:p-0 print:shadow-none">
        <header className="text-center">
          <BrandLogo brand={brand} className="mx-auto h-10 w-auto object-contain" />
          <h1 className="text-base font-bold uppercase">Tablero de indicadores SST {year}</h1>
          <p>{companyName ?? brand?.brand_name ? `${companyName ?? brand?.brand_name} · ` : ""}{scopeLabel} · Generado el {new Date().toLocaleString("es-PE")}</p>
        </header>

        {(chosenSeries || heatmap) && (
          <div className={`avoid-break grid gap-4 ${chosenSeries && heatmap ? "grid-cols-[minmax(0,2fr)_minmax(0,1fr)]" : "grid-cols-1"}`}>
            {chosenSeries && <PrintChart s={chosenSeries} kind={chartKind} />}
            {heatmap && <PrintHeatmap data={heatmap} />}
          </div>
        )}

        <table className="w-full border-collapse">
          <thead><tr>{["Indicador", "Valor", "Semáforo", "Cálculo"].map((h) => <th key={h} className={`${cell} bg-gray-100 text-left`}>{h}</th>)}</tr></thead>
          <tbody>
            {kpis.map((k) => (
              <tr key={k.code}>
                <td className={cell}><b>{k.name}</b>{k.module_name ? <span className="block text-gray-500">{k.module_name}</span> : null}</td>
                <td className={cell}>{k.label ?? "—"}</td>
                <td className={cell} style={{ color: k.color ? COLOR[k.color]?.[1] : undefined }}>{k.color ? COLOR[k.color]?.[0] ?? k.color : "Sin semáforo"}</td>
                <td className={cell}>{k.basis ?? ""}</td>
              </tr>
            ))}
          </tbody>
        </table>
        {series.length > 0 && (
          <>
            <h2 className="text-sm font-bold uppercase">Historia mensual (acumulado del año al cierre de cada mes)</h2>
            <table className="w-full border-collapse">
              <thead><tr><th className={`${cell} bg-gray-100 text-left`}>Indicador</th>{MONTHS.map((m) => <th key={m} className={`${cell} bg-gray-100`}>{m}</th>)}</tr></thead>
              <tbody>
                {series.map((s) => (
                  <tr key={s.code}><td className={cell}>{s.name}</td>
                    {MONTHS.map((_, i) => { const p = s.points.find((x) => x.month === i + 1); return <td key={i} className={`${cell} text-right`}>{p?.value != null ? +p.value.toFixed(1) : ""}</td>; })}</tr>
                ))}
              </tbody>
            </table>
          </>
        )}
        <BrandFooter brand={brand} />
      </div>
    </div>
  );
}

export default function Tablero() {
  return <Suspense fallback={<p className="p-8">Preparando el tablero…</p>}><Sheet /></Suspense>;
}
