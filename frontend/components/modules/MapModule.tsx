"use client";

// Mapa de riesgos (M-MAP, prototipo m-modulos.js R.MAP): selector de sede y plano, el plano con sus pictogramas
// (RiskMapEditor) y la «Leyenda» al lado. Tocar un pictograma muestra su ubicación, tipo e IPERC vinculado.
// «Imprimir afiche» abre la versión A3/A2 con la leyenda para exhibir. La lista de mapas queda debajo (ModuleRecords).

import Link from "next/link";
import { useCallback, useEffect, useMemo, useState } from "react";
import { ApiError } from "@/lib/api";
import { MAP_STATUS, mapApi, planUrl, type Legend, type LegendMarker, type MapOverview } from "@/lib/map";
import { records, recordsHref, type RecordRow } from "@/lib/records";
import { MARKER_TYPES, Pictogram, RiskMapEditor } from "@/components/records/RiskMapEditor";
import { Chip, EmptyState } from "@/components/ui/Display";

const fmt = (d: string | null) => (d ? `${d.slice(8, 10)}/${d.slice(5, 7)}/${d.slice(0, 4)}` : "—");
const LEVEL_CLS: Record<string, string> = { green: "bg-ok-soft text-ok", amber: "bg-amber-soft text-amber-ink", red: "bg-bad-soft text-bad" };

export function MapModule({ readOnly }: { readOnly: boolean }) {
  const [maps, setMaps] = useState<RecordRow[] | null>(null);
  const [canUpdate, setCanUpdate] = useState(false);
  const [site, setSite] = useState("");
  const [mapId, setMapId] = useState("");
  const [legend, setLegend] = useState<Legend | null>(null);
  const [sel, setSel] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [tick, setTick] = useState(0);
  const [oldPoster, setOldPoster] = useState<string | null>(null);

  useEffect(() => {
    records.schema("MAP").then((s) => setCanUpdate(!!s.resources.find((r) => r.table === "risk_maps")?.can.update)).catch(() => undefined);
    records
      .list("MAP", "risk_maps", { page: 1 })
      .then((r) => {
        const rows = r.data.filter((m) => m.status !== "superseded");
        setMaps(rows);
        const q = new URLSearchParams(window.location.search).get("mapa");
        const first = rows.find((m) => m.id === q) ?? rows.find((m) => m.status === "effective") ?? rows[0];
        if (first) {
          setMapId(first.id);
          setSite(String(first.site_id ?? ""));
        }
        // RN-MAP-06: el QR de un afiche obsoleto abre la versión vigente de esa sede y avisa que el afiche ya no está vigente.
        if (q && !rows.some((m) => m.id === q)) {
          records.get("MAP", "risk_maps", q).then(({ data: old }) => {
            if (old.status !== "superseded") return;
            setOldPoster(String(old.version_number ?? ""));
            const now = rows.find((m) => String(m.site_id) === String(old.site_id) && m.status === "effective");
            if (now) { setMapId(now.id); setSite(String(now.site_id ?? "")); }
          }).catch(() => undefined);
        }
      })
      .catch((e: ApiError) => setError(e.detail ?? e.title));
  }, []);

  const loadLegend = useCallback(() => {
    if (!mapId) return;
    mapApi.legend(mapId).then((r) => setLegend(r.data)).catch((e: ApiError) => setError(e.detail ?? e.title));
  }, [mapId]);
  useEffect(loadLegend, [loadLegend, tick]);

  const sites = useMemo(() => {
    const out = new Map<string, string>();
    maps?.forEach((m) => out.set(String(m.site_id), String(m.site_id__label ?? "Sede")));
    return [...out.entries()];
  }, [maps]);
  const inSite = (maps ?? []).filter((m) => !site || String(m.site_id) === site);
  const row = maps?.find((m) => m.id === mapId) ?? null;
  const marker = legend?.markers.find((m) => m.id === sel) ?? null;

  if (error) return <p className="rounded-xl border border-line bg-surface p-6 text-muted">{error}</p>;
  if (!maps) return <p className="text-muted">Cargando mapas…</p>;
  if (maps.length === 0) return <EmptyState icon="map" text="Aún no hay mapas de riesgos. Crea el primero en la lista de abajo con el plano de la sede." />;

  return (
    <section className="grid items-start gap-4 xl:grid-cols-[minmax(0,1fr)_20rem]">
      {oldPoster && (
        <p role="status" className="rounded-lg bg-amber-soft px-3 py-2 text-sm text-amber-ink xl:col-span-2">
          El afiche que escaneaste es de la versión {oldPoster}, que ya no está vigente. Abajo se muestra la versión vigente del mapa: pide que se cambie el afiche.
        </p>
      )}
      <MapThumbs key={`t${tick}`} site={site} selected={mapId} onPick={(m) => { setSite(m.site_id); setMapId(m.id); setSel(null); }} />
      <div className="min-w-0 space-y-3 rounded-xl border border-line bg-surface p-4">
        <div className="flex flex-wrap items-center justify-between gap-2">
          <div>
            <h2 className="font-display text-base font-semibold">{legend ? `${legend.map.title}` : String(row?.title ?? "")}</h2>
            {legend && (
              <p className="text-xs text-muted">
                {legend.map.place} · v{legend.map.version_number} · {MAP_STATUS[legend.map.status] ?? legend.map.status}
                {legend.map.effective_on && ` desde ${fmt(legend.map.effective_on)}`}
              </p>
            )}
          </div>
          <div className="flex flex-wrap items-center gap-2">
            <label className="sr-only" htmlFor="map-site">Sede</label>
            <select id="map-site" className="filter-control h-9 !w-auto" value={site} onChange={(e) => {
              setSite(e.target.value);
              const first = maps.find((m) => !e.target.value || String(m.site_id) === e.target.value);
              if (first) { setMapId(first.id); setSel(null); }
            }}>
              <option value="">Todas las sedes</option>
              {sites.map(([id, name]) => <option key={id} value={id}>{name}</option>)}
            </select>
            <label className="sr-only" htmlFor="map-plan">Plano</label>
            <select id="map-plan" className="filter-control h-9 !w-auto" value={mapId} onChange={(e) => { setMapId(e.target.value); setSel(null); }}>
              {inSite.map((m) => (
                <option key={m.id} value={m.id}>
                  {String(m.title)}{m.floor_label ? ` · ${String(m.floor_label)}` : ""} · {MAP_STATUS[String(m.status)] ?? String(m.status)}
                </option>
              ))}
            </select>
            <a href={`/imprimir/mapa/${mapId}`} target="_blank" rel="noreferrer" className="inline-flex h-9 items-center rounded-lg bg-brand px-3 text-sm font-semibold text-white hover:bg-brand-strong">Imprimir afiche</a>
            <Link href={recordsHref("MAP", "risk_maps", { open: mapId })} className="inline-flex h-9 items-center rounded-lg border border-line px-3 text-sm font-semibold hover:border-brand">Ficha y aprobación</Link>
          </div>
        </div>
        {row && <RiskMapEditor key={row.id} row={row} canEdit={canUpdate && !readOnly} onSelect={setSel} focusId={sel} onChange={() => setTick((t) => t + 1)} />}
      </div>

      <aside className="space-y-4">
        {marker && <MarkerCard m={marker} onClose={() => setSel(null)} />}
        <section aria-label="Leyenda" className="rounded-xl border border-line bg-surface p-4">
          <div className="mb-2 flex items-center justify-between">
            <h2 className="font-display text-base font-semibold">Leyenda</h2>
            <span className="text-xs text-muted">{legend?.markers.length ?? 0} pictograma(s)</span>
          </div>
          {!legend ? (
            <p className="text-sm text-muted">Cargando…</p>
          ) : legend.markers.length === 0 ? (
            <p className="text-sm text-muted">El plano aún no tiene pictogramas.</p>
          ) : (
            <ul className="divide-y divide-line">
              {legend.markers.map((m) => (
                <li key={m.id}>
                  <button type="button" onClick={() => setSel(m.id)} aria-pressed={sel === m.id}
                    className={`flex w-full items-center gap-3 py-2 text-left text-sm hover:text-brand ${sel === m.id ? "font-semibold text-brand" : ""}`}>
                    <Pictogram type={m.marker_type} size={22} />
                    <span className="min-w-0 flex-1">
                      <b className="block truncate">{m.label || MARKER_TYPES[m.marker_type]}</b>
                      <span className="text-xs text-muted">
                        {MARKER_TYPES[m.marker_type]}{m.iperc ? ` · IPERC ${m.iperc.matrix_code} fila ${m.iperc.row_number}` : m.equipment ? ` · ${m.equipment.code}` : ""}
                      </span>
                    </span>
                    {m.iperc?.stale && <span className="h-2 w-2 rounded-full bg-amber-ink" title="La fila IPERC ya no está vigente" aria-label="Revisar vínculo" />}
                  </button>
                </li>
              ))}
            </ul>
          )}
        </section>
      </aside>
    </section>
  );
}

function MarkerCard({ m, onClose }: { m: LegendMarker; onClose: () => void }) {
  return (
    <section aria-label="Pictograma seleccionado" className="space-y-3 rounded-xl border border-brand/40 bg-surface p-4 text-sm">
      <div className="flex items-start gap-3">
        <Pictogram type={m.marker_type} size={36} />
        <div className="min-w-0 flex-1">
          <p className="font-semibold">{m.label || MARKER_TYPES[m.marker_type]}</p>
          <p className="text-xs text-muted">{MARKER_TYPES[m.marker_type]}</p>
        </div>
        <button onClick={onClose} className="text-muted hover:text-fg" aria-label="Cerrar">×</button>
      </div>
      <dl className="space-y-2">
        <div><dt className="text-xs font-semibold text-muted">Ubicación</dt><dd>{m.location}{m.equipment?.location ? ` · ${m.equipment.location}` : ""}</dd></div>
        <div><dt className="text-xs font-semibold text-muted">Tipo</dt><dd>{MARKER_TYPES[m.marker_type] ?? m.marker_type}{m.pictogram_code ? ` · ${m.pictogram_code}` : ""}</dd></div>
        <div>
          <dt className="text-xs font-semibold text-muted">IPERC vinculado</dt>
          <dd>
            {m.iperc ? (
              <Link href={`/m/ipc?t=matrices&matriz=${m.iperc.matrix_id}`} className="block hover:text-brand">
                <b>{m.iperc.matrix_code} v{m.iperc.version_number} · fila {m.iperc.row_number}</b>
                <span className="block">{m.iperc.hazard} — {m.iperc.risk}</span>
                {m.iperc.level && <span className={`mt-1 inline-block rounded-md px-2 py-0.5 text-xs font-semibold ${LEVEL_CLS[m.iperc.color ?? ""] ?? "bg-bg text-muted"}`}>{m.iperc.level}</span>}
                {m.iperc.stale && <span className="mt-1 block text-xs text-amber-ink">Esta fila ya no está en la versión vigente: revisa el vínculo.</span>}
                {m.iperc.controls.length > 0 && (
                  <span className="mt-1.5 block text-xs">
                    <span className="font-semibold">Controles:</span>
                    {m.iperc.controls.map((c, i) => <span key={i} className="block">{c.label}: {c.description}</span>)}
                  </span>
                )}
              </Link>
            ) : (
              <span className="text-muted">—</span>
            )}
          </dd>
        </div>
        {m.equipment && <div><dt className="text-xs font-semibold text-muted">Equipo de emergencia</dt><dd>{m.equipment.code}</dd></div>}
        {m.notes && <div><dt className="text-xs font-semibold text-muted">Notas</dt><dd>{m.notes}</dd></div>}
      </dl>
      {!m.iperc && m.marker_type === "hazard" && <Chip tone="amber">Sin fila IPERC vinculada</Chip>}
    </section>
  );
}

const LIGHT: Record<MapOverview["coherence"], { dot: string; text: string }> = {
  green: { dot: "bg-ok", text: "Coherente con el IPERC" },
  amber: { dot: "bg-amber-ink", text: "Revisar vínculos con el IPERC" },
  red: { dot: "bg-bad", text: "Riesgos significativos sin pictograma" },
};

/** SCR-MAP-01: miniaturas de los planos por sede y piso con su versión y el semáforo de coherencia con el IPERC (SCR-MAP-03). */
function MapThumbs({ site, selected, onPick }: { site: string; selected: string; onPick: (m: MapOverview) => void }) {
  const [rows, setRows] = useState<MapOverview[] | null>(null);
  useEffect(() => { mapApi.overview().then((r) => setRows(r.data)).catch(() => setRows(null)); }, []);
  const shown = (rows ?? []).filter((m) => !site || m.site_id === site);
  if (!rows || shown.length === 0) return null;
  return (
    <section aria-label="Mapas por sede" className="xl:col-span-2">
      <ul className="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-5">
        {shown.map((m) => {
          const l = LIGHT[m.coherence];
          const why = m.coherence === "red" ? `${m.unmarked} riesgo(s) significativo(s) sin pictograma` : m.stale > 0 ? `${m.stale} pictograma(s) ligados a filas retiradas` : m.status === "review_required" ? "Requiere revisión por cambio de IPERC" : l.text;
          return (
            <li key={m.id}>
              <button type="button" onClick={() => onPick(m)} aria-pressed={selected === m.id}
                className={`block w-full overflow-hidden rounded-xl border bg-surface text-left text-xs hover:border-brand ${selected === m.id ? "border-brand ring-2 ring-brand/30" : "border-line"}`}>
                <Thumb fileId={m.plan_file_id} alt={`Plano ${m.title}`} />
                <span className="block space-y-0.5 p-2">
                  <b className="block truncate text-sm">{m.title}</b>
                  <span className="block truncate text-muted">{[m.site_name, m.area_name, m.floor_label].filter(Boolean).join(" · ")}</span>
                  <span className="block text-muted">v{m.version_number} · {MAP_STATUS[m.status] ?? m.status}</span>
                  <span className="flex items-center gap-1.5" title={why}>
                    <span className={`h-2.5 w-2.5 shrink-0 rounded-full ${l.dot}`} aria-hidden="true" />
                    <span className="truncate">{why}</span>
                  </span>
                </span>
              </button>
            </li>
          );
        })}
      </ul>
    </section>
  );
}

function Thumb({ fileId, alt }: { fileId: string; alt: string }) {
  const [src, setSrc] = useState<string | null>(null);
  useEffect(() => {
    let url: string | null = null;
    planUrl(fileId, 320).then((u) => { url = u; setSrc(u); }).catch(() => setSrc(null));
    return () => { if (url) URL.revokeObjectURL(url); };
  }, [fileId]);
  return (
    <span className="flex h-24 items-center justify-center bg-bg">
      {/* eslint-disable-next-line @next/next/no-img-element */}
      {src ? <img src={src} alt={alt} className="h-full w-full object-contain" /> : <span className="text-muted">Plano</span>}
    </span>
  );
}
