"use client";

// Pantalla común de los módulos SST: una pestaña por cada registro del módulo, con lista, búsqueda,
// filtros y un formulario que se arma con la descripción que envía el backend (/records/{módulo}).

import { confirmDialog } from "@/components/ui/Dialogs";
import { AcrBulk } from "@/components/records/AcrBulk";
import { Fragment, useCallback, useEffect, useMemo, useRef, useState } from "react";
import { useRouter, useSearchParams } from "next/navigation";
import { NO_CREATE, OneTimeSecret, PanelActions, RecordActions, TraceStrip, describeFilter, lockedReason } from "./Process";
import { JSON_EDITORS } from "./JsonEditors";
import { EvidencePicker } from "./EvidencePicker";
import { LinkedRecordsPicker } from "./LinkedRecordsPicker";
import { PlanReferencePicker } from "./PlanReferencePicker";
import { ModuleKpis } from "./ModuleKpis";
import { SignaturePanel } from "./SignaturePanel";
import { CertificateTemplateEditor } from "./CertificateTemplateEditor";
import { EMPTY_CONSENT, PhotoCropInput, saveWorkerConsent, WorkerConsentField, type ConsentValue } from "./WorkerExtras";
import { api, ApiError } from "@/lib/api";
import { displayValue, downloadFile, isReserved, records, statusTone, toLocalInput, validityTone, type ModuleSchema, type RecordField, type RecordPage, type RecordResource, type RecordRow } from "@/lib/records";
import { isQueuedFile, uploadOrQueue } from "@/lib/offline";
import { Button } from "@/components/ui/Button";
import { CreateMenu, type CreateOption } from "@/components/ui/CreateMenu";
import { CREATE_FLOWS, startCreate } from "@/lib/createFlows";
import { TAG_OPTIONS } from "@/lib/tagOptions";
import { MODULE_NAMES } from "@/lib/moduleNames";
import { ImportDialog, recordsSource } from "./ImportDialog";
import { Chip, EmptyState } from "@/components/ui/Display";
import { FilterBar, FilterSelect, SearchInput } from "@/components/ui/FilterBar";
import { FormField } from "@/components/ui/Form";
import { RichTextEditor } from "@/components/ui/RichTextEditor";
import { isRichField } from "@/lib/richText";
import { CERTIFICATE_TEMPLATE_HTML } from "@/lib/certificateTemplate";
import { POLICY_TEMPLATE_HTML } from "@/lib/policyTemplate";
import { CERT_VARIABLES } from "./CertificateView";
import { Modal } from "@/components/ui/Modal";
import { Switch } from "@/components/ui/Switch";
import { Toast } from "@/components/ui/Toast";
import { session } from "@/lib/session";
import { KitMovements } from "@/components/modules/KitMovements";
import { CHILDREN, HIDDEN, NEW_LABEL, NO_SIGN, TAB_LABEL, TAB_ORDER } from "@/lib/moduleScreens";

export function ModuleRecords({ code, readOnly, createExtra }: {
  code: string;
  readOnly: boolean;
  /** Otras formas de crear en una lista (p. ej. la carga de trabajadores), que se suman al botón de crear. */
  createExtra?: { table: string; options: CreateOption[] };
}) {
  const [schema, setSchema] = useState<ModuleSchema | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [tab, setTab] = useState<string | null>(null);
  // Sube cada vez que se guarda o cambia un registro: las tarjetas de indicadores se vuelven a contar.
  const [kpiTick, setKpiTick] = useState(0);
  const params = useSearchParams();
  const urlTab = params.get("t");
  const urlFilters = useMemo(() => filtersFromUrl(params), [params]);
  const urlOpen = params.get("open");

  useEffect(() => {
    setSchema(null);
    setError(null);
    records
      .schema(code)
      .then(setSchema)
      .catch((e: ApiError) =>
        setError(e.status === 404 ? "Este módulo se gestiona desde su propia pantalla, que se habilitará en las próximas etapas." : (e.detail ?? e.title)),
      );
  }, [code]);

  // Pestañas: solo los registros principales (los hijos se ven dentro de su padre), en el orden del prototipo.
  const tabs = useMemo(() => {
    if (!schema) return [];
    const order = TAB_ORDER[code.toUpperCase()] ?? [];
    const pos = (t: string) => (order.includes(t) ? order.indexOf(t) : order.length + schema.resources.findIndex((r) => r.table === t));
    return schema.resources
      .filter((r) => !HIDDEN.has(r.table) && !(r.table in CHILDREN && schema.resources.some((p) => p.table === refTarget(r, CHILDREN[r.table]))))
      .sort((a, b) => pos(a.table) - pos(b.table))
      .map((r) => ({ ...r, tab: TAB_LABEL[r.table] ?? r.tab }));
  }, [schema, code]);
  const childrenOf = useCallback(
    (table: string) => (schema?.resources ?? []).filter((r) => r.table in CHILDREN && refTarget(r, CHILDREN[r.table]) === table && !HIDDEN.has(r.table)).map((r) => ({ res: r, fk: CHILDREN[r.table] })),
    [schema],
  );

  // La pestaña sigue a la URL (un enlace de otra pantalla puede cambiarla sin recargar).
  useEffect(() => {
    if (schema) setTab(tabs.find((r) => r.table === urlTab)?.table ?? tabs[0]?.table ?? null);
  }, [schema, tabs, urlTab]);

  // «#registros»: baja hasta la lista cuando el módulo tiene otros bloques arriba, que terminan de cargar un poco después.
  const ready = !!schema;
  useEffect(() => {
    if (!ready || window.location.hash !== "#registros") return;
    const down = () => document.getElementById("registros")?.scrollIntoView({ block: "start" });
    down();
    const again = window.setTimeout(down, 900);
    const stop = () => window.clearTimeout(again);   // si la persona ya se está moviendo, no se le mueve la página
    window.addEventListener("wheel", stop, { once: true });
    window.addEventListener("touchstart", stop, { once: true });
    return () => { stop(); window.removeEventListener("wheel", stop); window.removeEventListener("touchstart", stop); };
  }, [ready, urlTab]);

  const choose = (t: string) => {
    setTab(t);
    const url = new URL(window.location.href);
    url.search = "";
    url.searchParams.set("t", t);
    window.history.replaceState(null, "", url);
  };

  if (error) return <p className="rounded-xl border border-line bg-surface p-6 text-muted">{error}</p>;
  if (!schema) return <p className="text-muted">Cargando…</p>;
  if (tabs.length === 0)
    return <p className="rounded-xl border border-line bg-surface p-6 text-muted">Tu rol no tiene acceso a los registros de este módulo.</p>;

  // Si un enlace pide un registro hijo, se abre en la pestaña de su padre.
  const current = tabs.find((r) => r.table === tab) ?? tabs[0];

  return (
    <div id="registros" className="scroll-mt-20 space-y-4">
      <ModuleKpis code={code} refresh={kpiTick} />
      {tabs.length > 1 && (
        <div role="tablist" aria-label="Registros del módulo" className="flex gap-1 overflow-x-auto rounded-xl border border-line bg-surface p-1">
          {tabs.map((r) => (
            <button
              key={r.table}
              role="tab"
              aria-selected={r.table === current.table}
              onClick={() => choose(r.table)}
              className={`whitespace-nowrap rounded-lg px-3 py-2 text-sm font-semibold transition-colors ${
                r.table === current.table ? "bg-brand text-white shadow-sm" : "text-muted hover:bg-bg hover:text-fg"
              }`}
            >
              {r.tab}
            </button>
          ))}
        </div>
      )}
      <ResourcePanel
        key={`${current.table}|${params.toString()}`}
        code={code}
        res={current}
        readOnly={readOnly}
        initialFilters={current.table === urlTab ? urlFilters : {}}
        openId={current.table === urlTab ? urlOpen : null}
        childrenOf={childrenOf}
        createExtra={createExtra?.table === current.table ? createExtra.options : undefined}
        onDataChanged={() => setKpiTick((t) => t + 1)}
      />
    </div>
  );
}

/** Filtros en la URL: f[campo]=valor, f[campo__lt]=today… (los usan el tablero y la trazabilidad). */
export function filtersFromUrl(params: URLSearchParams): Record<string, string> {
  const out: Record<string, string> = {};
  params.forEach((v, k) => {
    const m = k.match(/^f\[([a-z0-9_]+)\]$/);
    if (m && v) out[m[1]] = v;
  });
  return out;
}

export function ResourcePanel({
  code,
  res,
  readOnly,
  initialFilters = {},
  openId = null,
  fixed,
  nested = false,
  childrenOf,
  createExtra,
  onDataChanged,
  title,
}: {
  code: string;
  /** Título propio de la lista (si no, el nombre de su pestaña). */
  title?: string;
  res: RecordResource;
  readOnly: boolean;
  initialFilters?: Record<string, string>;
  openId?: string | null;
  /** Valores fijos (registro hijo dentro de su padre): filtran la lista y se ponen solos al crear. */
  fixed?: Record<string, string>;
  /** Lista dentro de la ficha del padre: cabecera compacta. */
  nested?: boolean;
  childrenOf?: (table: string) => { res: RecordResource; fk: string }[];
  createExtra?: CreateOption[];
  /** Se avisa al cerrar o guardar la ficha (p. ej. para volver a contar los indicadores). */
  onDataChanged?: () => void;
}) {
  const [q, setQ] = useState("");
  const [query, setQuery] = useState("");
  const [page, setPage] = useState(1);
  const memoKey = `escudo.filters.${session.getCompanyId() ?? ""}.${res.table}`;
  const [filters, setFilters] = useState<Record<string, string>>(() => {
    if (fixed || Object.keys(initialFilters).length) return { ...initialFilters, ...(fixed ?? {}) };
    try {
      return JSON.parse(localStorage.getItem(memoKey) ?? "{}");
    } catch {
      return {};
    }
  });
  useEffect(() => {
    if (fixed) return;
    try {
      localStorage.setItem(memoKey, JSON.stringify(filters));
    } catch {
      /* sin almacenamiento: no se recuerda */
    }
  }, [filters, fixed, memoKey]);
  // Un trabajador se abre en su ficha 360° (SCR-TRB-02); los demás registros, en su ficha de la lista.
  const router = useRouter();
  const openRow = (row: RecordRow) => (code.toUpperCase() === "TRB" && res.table === "workers" ? router.push(`/m/trb/${row.id}`) : setEditing(row));
  // Selección para acciones sobre varios registros.
  const [selected, setSelected] = useState<Set<string>>(new Set());
  const [bulkBusy, setBulkBusy] = useState(false);
  const [data, setData] = useState<RecordPage | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [editing, setEditing] = useState<RecordRow | "new" | null>(null);
  const [importing, setImporting] = useState(false);
  const [toast, setToast] = useState<string | null>(null);
  const [secret, setSecret] = useState<{ table: string; value: string; row: RecordRow } | null>(null);

  // Un enlace puede pedir abrir un registro concreto (?open=id).
  useEffect(() => {
    if (openId) setEditing({ id: openId, own: true } as RecordRow);
  }, [openId]);

  const columns = (res.columns?.length ? res.columns.map((n) => res.fields.find((f) => f.name === n)!).filter(Boolean) : res.fields.filter((f) => f.list))
    .filter((f) => !(fixed && f.name in fixed));
  // Filtros: el estado y hasta dos opciones más (tipo, nivel…).
  const filterFields = useMemo(() => {
    const enums = res.fields.filter((f) => f.type === "enum");
    const status = enums.find((f) => f.name === "status");
    return [...(status ? [status] : []), ...enums.filter((f) => f !== status)].slice(0, 3);
  }, [res]);

  useEffect(() => {
    const t = setTimeout(() => {
      setQuery(q);
      setPage(1);
    }, 300);
    return () => clearTimeout(t);
  }, [q]);

  // Solo vale la última petición: una respuesta anterior que llega tarde no pisa el resultado de la búsqueda actual.
  const lastLoad = useRef(0);
  const load = useCallback(() => {
    const n = ++lastLoad.current;
    setError(null);
    records
      .list(code, res.table, { q: query, page, filters })
      .then((r) => { if (n === lastLoad.current) setData(r); })
      .catch((e: ApiError) => { if (n === lastLoad.current) setError(e.detail ?? e.title); });
  }, [code, res.table, query, page, filters]);

  useEffect(load, [load]);

  const canCreate = res.can.create && !readOnly && !NO_CREATE.has(res.table);
  // Un solo botón de crear por lista: asistente, formulario y Excel van dentro del mismo.
  const createLabel = nested ? "Agregar" : (NEW_LABEL[res.table] ?? "Nuevo");
  const flow = nested ? undefined : CREATE_FLOWS[res.table];
  const createOptions: CreateOption[] = !canCreate ? [] : [
    // Si el asistente no está en esta página, se usa el formulario.
    ...(flow?.flows ?? []).map((w) => ({ key: w.id, title: w.title, detail: w.detail, icon: w.icon, onSelect: () => { if (!startCreate(w.id)) setEditing("new"); } })),
    ...(flow && !flow.form ? [] : [{ key: "form", title: flow?.form?.title ?? "Llenar el formulario", detail: flow?.form?.detail ?? "Para registrar uno.", icon: "pen", onSelect: () => setEditing("new") }]),
    ...(createExtra ?? []),
    ...(res.importable ? [{ key: "excel", title: "Importar desde Excel", detail: "Para registrar varios de una vez, con una plantilla.", icon: "download", onSelect: () => setImporting(true) }] : []),
  ];
  // Filtros que no se ven en los selectores (vienen de un enlace): se muestran como chips que se pueden quitar.
  const extraFilters = Object.entries(filters).filter(
    ([k, v]) => v && !(fixed && k in fixed) && !filterFields.some((f) => f.name === k && (f.options ?? []).some((o) => o.value === v)),
  );
  const active = query !== "" || Object.entries(filters).some(([k, v]) => v && !(fixed && k in fixed));
  const clearAll = () => { setQ(""); setFilters({ ...(fixed ?? {}) }); };

  return (
    <section className="space-y-4" aria-label={res.tab} data-records={res.table} data-nested={nested ? "1" : undefined}>
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div>
          <h2 className={nested ? "text-base font-semibold" : "text-lg font-semibold"}>{title ?? TAB_LABEL[res.table] ?? res.tab}</h2>
          {!nested && res.hybrid && <p className="text-sm text-muted">Incluye el catálogo general de EscudoSST (solo lectura) y los registros propios de tu empresa.</p>}
          {res.intro && <p className="max-w-3xl text-sm text-muted">{res.intro}</p>}
          {res.immutable && <p className="text-sm text-muted">Registro inalterable: una vez guardado no se edita ni se borra.</p>}
        </div>
        <div className="flex flex-wrap items-center gap-2">
          {!readOnly && !nested && <PanelActions table={res.table} onDone={load} />}
          {!nested && data && data.meta.total > 0 && (
            <Button icon="download" onClick={() => exportCsv(code, res, query, filters).catch((e: ApiError) => setError(e.detail ?? e.title))}>
              Exportar a Excel
            </Button>
          )}
          <CreateMenu label={createLabel} options={createOptions} compact={nested} />
        </div>
      </div>

      {!nested && <FilterBar
        count={data ? `${data.meta.total} registro(s)` : undefined}
        onClear={active ? clearAll : undefined}
      >
        <SearchInput value={q} onChange={setQ} placeholder="Buscar por código, nombre o texto…" label={`Buscar en ${res.tab}`} />
        {filterFields.map((f) => (
          <FilterSelect
            key={f.name}
            label={f.label}
            value={filters[f.name] ?? ""}
            onChange={(v) => {
              setFilters((x) => ({ ...x, [f.name]: v }));
              setPage(1);
            }}
            options={[["", "Todos"], ...(f.options ?? []).map((o) => [o.value, o.label] as [string, string])]}
          />
        ))}
      </FilterBar>}

      {extraFilters.length > 0 && (
        <div className="flex flex-wrap items-center gap-2 rounded-xl bg-brand-soft px-4 py-2 text-sm text-brand-strong" role="status">
          <span className="font-semibold">Mostrando solo:</span>
          {extraFilters.map(([k, v]) => (
            <button
              key={k}
              onClick={() => setFilters((x) => ({ ...x, [k]: "" }))}
              className="inline-flex items-center gap-1 rounded-full bg-surface px-3 py-1 text-xs font-semibold shadow-sm hover:bg-bg"
              title="Quitar este filtro"
            >
              {describeFilter(res, k, v)} <span aria-hidden="true">×</span>
            </button>
          ))}
        </div>
      )}

      {error && <p className="rounded-lg bg-bad-soft px-4 py-3 text-bad">{error}</p>}

      {data && data.data.length === 0 && !error && (
        <EmptyState
          icon={active ? "search" : "clipboard"}
          text={active ? "No hay registros con esos filtros." : createOptions.length ? `Aún no hay registros. Usa «${createLabel}» para crear el primero.` : "Aún no hay registros."}
          onClear={active ? clearAll : undefined}
        />
      )}

      {/* Celular: tarjetas (docs/07 §3.1). */}
      {data && data.data.length > 0 && (
        <ul className="space-y-2 sm:hidden">
          {data.data.map((row) => {
            const status = columns.find((f) => f.name === "status");
            const rest = columns.filter((f, i) => i > 0 && f !== status).slice(0, 3);
            return (
              <li key={row.id}>
                <button type="button" onClick={() => openRow(row)} className="w-full rounded-xl border border-line bg-surface p-3 text-left active:bg-brand-soft/40">
                  <span className="flex items-start justify-between gap-2">
                    <b className="min-w-0 text-sm">{columns[0] ? displayValue(columns[0], row) : row.id}</b>
                    {status && row.status ? <Cell f={status} row={row} table={res.table} /> : null}
                  </span>
                  {rest.map((f) => (
                    <span key={f.name} className="mt-0.5 block text-xs text-muted">
                      {f.label}: <span className="text-fg">{displayValue(f, row) || "—"}</span>
                    </span>
                  ))}
                </button>
              </li>
            );
          })}
        </ul>
      )}

      {data && data.data.length > 0 && (
        <div className="hidden space-y-2 sm:block">
          {selected.size > 0 && (
            <div className="flex flex-wrap items-center gap-2 rounded-xl bg-brand-soft px-4 py-2 text-sm text-brand-strong" role="status">
              <b>{selected.size} seleccionado(s)</b>
              <Button size="sm" icon="download" onClick={() => exportCsv(code, res, query, filters, data.data.filter((r) => selected.has(r.id))).catch((e: ApiError) => setError(e.detail ?? e.title))}>Exportar seleccionados</Button>
              {res.can.delete && !readOnly && !nested && (
                <Button size="sm" variant="danger-ghost" icon="trash" loading={bulkBusy} onClick={async () => {
                  if (!await confirmDialog(selected.size === 1 ? "¿Archivar 1 registro? Sale de las listas, pero no se borra del historial." : `¿Archivar ${selected.size} registros? Salen de las listas, pero no se borran del historial.`)) return;
                  setBulkBusy(true);
                  let ok = 0;
                  const fails: string[] = [];
                  for (const id of selected) {
                    try {
                      await records.remove(code, res.table, id);
                      ok++;
                    } catch (e) {
                      fails.push((e as ApiError).detail ?? (e as ApiError).title);
                    }
                  }
                  setBulkBusy(false);
                  setSelected(new Set());
                  setToast(fails.length ? `${ok} archivado(s). ${fails.length} no se pudieron: ${fails[0]}` : `${ok} registro(s) archivado(s).`);
                  load();
                }}>Archivar seleccionados</Button>
              )}
              <button type="button" className="ml-auto text-xs font-semibold hover:underline" onClick={() => setSelected(new Set())}>Quitar selección</button>
              {res.table === "corrective_actions" && !readOnly && (
                <AcrBulk code={code} res={res} ids={[...selected]} onDone={(m) => { setSelected(new Set()); setToast(m); load(); }} />
              )}
            </div>
          )}
        <div className="overflow-x-auto rounded-2xl border border-line bg-surface shadow-sm">
          <table className="w-full text-left text-sm">
            <thead className="border-b border-line bg-bg text-xs uppercase tracking-wide text-muted">
              <tr>
                {!nested && (
                  <th scope="col" className="w-10 px-3 py-3">
                    <input type="checkbox" aria-label="Seleccionar todos" checked={data.data.length > 0 && data.data.every((r) => selected.has(r.id))}
                      onChange={(e) => setSelected(e.target.checked ? new Set(data.data.map((r) => r.id)) : new Set())} />
                  </th>
                )}
                {columns.map((f) => (
                  <th key={f.name} scope="col" className="px-4 py-3 font-semibold">
                    {f.label}
                  </th>
                ))}
              </tr>
            </thead>
            <tbody>
              {data.data.map((row) => (
                <tr
                  key={row.id}
                  tabIndex={0}
                  onClick={() => openRow(row)}
                  onKeyDown={(e) => e.key === "Enter" && openRow(row)}
                  className="cursor-pointer border-b border-line last:border-0 hover:bg-brand-soft/40 focus-visible:bg-brand-soft/40 focus-visible:outline-none"
                >
                  {!nested && (
                    <td className="w-10 px-3 py-3" onClick={(e) => e.stopPropagation()}>
                      <input type="checkbox" aria-label="Seleccionar" checked={selected.has(row.id)}
                        onChange={(e) => setSelected((x) => { const n = new Set(x); if (e.target.checked) n.add(row.id); else n.delete(row.id); return n; })} />
                    </td>
                  )}
                  {columns.map((f, i) => (
                    <td key={f.name} className={`px-4 py-3 ${i === 0 ? "font-medium" : ""}`}>
                      <Cell f={f} row={row} table={res.table} />
                      {i === 0 && res.hybrid && !row.own && <span className="ml-2 text-xs text-muted">(catálogo general)</span>}
                    </td>
                  ))}
                </tr>
              ))}
            </tbody>
          </table>
        </div>
        </div>
      )}

      {data && data.meta.pages > 1 && (
        <div className="flex items-center justify-end gap-2 text-sm">
          <Button size="sm" disabled={page <= 1} onClick={() => setPage((p) => p - 1)}>
            Anterior
          </Button>
          <span className="text-muted">
            Página {data.meta.page} de {data.meta.pages}
          </span>
          <Button size="sm" disabled={page >= data.meta.pages} onClick={() => setPage((p) => p + 1)}>
            Siguiente
          </Button>
        </div>
      )}

      {editing && (
        <RecordForm
          code={code}
          res={res}
          row={editing === "new" ? null : editing}
          readOnly={readOnly}
          fixed={fixed}
          childrenOf={childrenOf}
          onClose={() => {
            setEditing(null);
            load();
            onDataChanged?.();
          }}
          onSaved={(msg, saved) => {
            setEditing(null);
            setToast(msg);
            if (typeof saved?.secret === "string") setSecret({ table: res.table, value: saved.secret, row: saved });
            load();
            onDataChanged?.();
          }}
        />
      )}
      {importing && (
        <ImportDialog title={TAB_LABEL[res.table] ?? res.tab} source={recordsSource(code, res.table, TAB_LABEL[res.table] ?? res.tab, fixed)} onClose={() => setImporting(false)}
          onDone={() => { load(); onDataChanged?.(); }} />
      )}
      {secret && <OneTimeSecret table={secret.table} secret={secret.value} row={secret.row} onClose={() => setSecret(null)} />}
      {toast && <Toast message={toast} onClose={() => setToast(null)} />}
    </section>
  );
}

function Cell({ f, row, table }: { f: RecordField; row: RecordRow; table?: string }) {
  const v = row[f.name];
  // M-FOT RN-FOT-13: fotocheck habilitado con requisitos dentro de su periodo de gracia.
  if (table === "credentials" && f.name === "status" && v === "enabled" && Array.isArray(row.observations) && row.observations.length > 0)
    return <Chip tone="amber">Habilitado con observación</Chip>;
  // M-MRL SCR-MRL-02: semáforo del último resultado de la evaluación del requisito.
  if (table === "legal_requirements" && f.name === "last_result" && v)
    return <Chip tone={({ compliant: "ok", partial: "amber", non_compliant: "bad" } as const)[String(v) as "compliant"] ?? "na"}>{displayValue(f, row)}</Chip>;
  if (f.type === "enum" && v) return <Chip tone={f.name === "status" ? statusTone(String(v)) : "na"}>{displayValue(f, row)}</Chip>;
  // M-ACT SCR-ACT-04: antigüedad del reporte en la bandeja.
  if (table === "substandard_reports" && f.name === "reported_at" && v) {
    const days = Math.max(0, Math.floor((Date.now() - new Date(String(v)).getTime()) / 86400000));
    return <span title={displayValue(f, row)}>{days === 0 ? "Hoy" : days === 1 ? "Hace 1 día" : `Hace ${days} días`}</span>;
  }
  // M-ACR SCR-ACR-01: semáforo de la fecha meta mientras la acción está abierta (en plazo, por vencer, vencida).
  if (table === "corrective_actions" && f.name === "due_on" && v && ["open", "in_progress", "overdue"].includes(String(row.status))) {
    const days = Math.floor((new Date(String(v) + "T23:59:59").getTime() - Date.now()) / 86400000);
    const [tone, label] = days < 0 ? (["bad", "Vencida"] as const) : days <= 3 ? (["amber", "Por vencer"] as const) : (["ok", "En plazo"] as const);
    return <Chip tone={tone}><span title={label}>{displayValue(f, row)}</span><span className="ml-1 font-semibold">· {label}</span></Chip>;
  }
  // M-ACC SCR-ACC-02: semáforo de la notificación obligatoria (en plazo, por vencer en 24 h, vencida) mientras no se notifica.
  if (table === "sst_events" && f.name === "notification_deadline_at" && v && ["reported", "registered"].includes(String(row.status))) {
    const left = new Date(String(v)).getTime() - Date.now();
    const [tone, label] = left < 0 ? (["bad", "Vencida"] as const) : left < 24 * 3600 * 1000 ? (["amber", "Por vencer"] as const) : (["ok", "En plazo"] as const);
    return <Chip tone={tone}><span title={label}>{displayValue(f, row)}</span><span className="ml-1 font-semibold">· {label}</span></Chip>;
  }
  // M-EQE SCR-EQE-01: semáforo de vigencia en las fechas de recarga, prueba, inspección y mantenimiento.
  const validity = table && f.type === "date" ? validityTone(table, f.name, v) : null;
  if (validity) return <Chip tone={validity.tone}><span title={validity.label}>{displayValue(f, row)}</span><span className="sr-only"> ({validity.label})</span></Chip>;
  return <>{displayValue(f, row)}</>;
}

type Values = Record<string, unknown>;

const isBlank = (v: unknown) => v === undefined || v === null || (typeof v === "string" && v.trim() === "") || (Array.isArray(v) && v.length === 0);

export function RecordForm({
  code,
  res,
  row,
  readOnly,
  onClose,
  onSaved,
  hide: hideProp = [],
  fixed,
  childrenOf,
  confirmSave,
}: {
  code: string;
  res: RecordResource;
  row: RecordRow | null;
  readOnly: boolean;
  onClose: () => void;
  onSaved: (msg: string, saved?: RecordRow) => void;
  /** Campos que no se muestran en este formulario (los maneja otra pantalla). */
  hide?: string[];
  /** Valores fijos del registro hijo (el padre): se ponen solos y no se muestran. */
  fixed?: Record<string, string>;
  childrenOf?: (table: string) => { res: RecordResource; fk: string }[];
  /** Pregunta antes de guardar (p. ej. si el cambio borra datos); si responde false no se guarda. */
  confirmSave?: (body: Values) => boolean | Promise<boolean>;
}) {
  const hide = fixed ? [...hideProp, ...Object.keys(fixed)] : hideProp;
  const [full, setFull] = useState<RecordRow | null>(row);
  const [values, setValues] = useState<Values>(() => {
    const base = initial(res, row);
    if (row === null && res.table === "sst_policies" && !base.content_html) {
      base.content_html = POLICY_TEMPLATE_HTML;
    }
    if (row === null && res.table === "certificate_templates" && !base.body_template) base.body_template = CERTIFICATE_TEMPLATE_HTML;
    return base;
  });
  // Hasta que llega el detalle completo no se guarda: el formulario aún no tiene todos los campos y se enviarían vacíos.
  const [loaded, setLoaded] = useState(row === null);
  // Campos que la persona ya cambió: si el detalle se vuelve a leer, no se pisan.
  const touched = useRef(new Set<string>());
  const [errors, setErrors] = useState<Record<string, string[]>>({});
  const [detail, setDetail] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);

  const [version, setVersion] = useState(0);
  const [ftab, setFtab] = useState("resumen");
  // SCR-TRB-03: consentimiento de datos en el alta del trabajador.
  const [consent, setConsent] = useState<ConsentValue>(EMPTY_CONSENT);
  const workerConsent = row === null && code.toUpperCase() === "TRB" && res.table === "workers";

  // El detalle trae todos los campos (la lista solo los visibles). Se vuelve a leer tras una acción del proceso.
  useEffect(() => {
    if (!row) return;
    records
      .get(code, res.table, row.id)
      .then((r) => {
        setFull(r.data);
        const base = initial(res, r.data);
        setValues((prev) => {
          for (const k of touched.current) base[k] = prev[k];
          return base;
        });
        setLoaded(true);
      })
      .catch((e: ApiError) => setDetail(e.detail ?? e.title));
  }, [code, res, row, version]);

  const isNew = row === null;
  const foreign = !!full && res.hybrid && !full.own;
  const locked = !isNew && full ? lockedReason(res.table, full) : null;
  const canEdit = !readOnly && !foreign && !locked && (isNew ? res.can.create : res.can.update);
  const editable = res.fields.filter((f) => !f.readonly && (f.type !== "json" || isList(res.table, f)) && f.type !== "source" && !hide.includes(f.name) && !isReserved(full, f.name) && !hiddenByValues(res.table, f.name, values) && !INTERNAL.has(f.name) && !INTERNAL.has(`${res.table}.${f.name}`) && (row || f.start?.length !== 1)).map((f) => (!row && f.start ? { ...f, options: f.options?.filter((o) => f.start!.includes(o.value)) } : narrowOptions(res.table, f, row)));
  const computed = res.fields.filter((f) => (f.readonly || (f.type === "json" && !isList(res.table, f)) || isReserved(full, f.name)) && !isNew && !hide.includes(f.name));

  const errorBox = useRef<HTMLParagraphElement>(null);
  /** Muestra el aviso arriba del formulario y lleva la vista hasta él. */
  const showProblem = (text: string, fields: Record<string, string[]>) => {
    setErrors(fields);
    setDetail(text);
    setFtab("detalle");
    setTimeout(() => errorBox.current?.scrollIntoView({ block: "center" }), 0);
  };

  const save = async () => {
    if (!loaded) return;
    // Lo obligatorio se revisa antes de enviar: se dice qué falta y se marca en rojo.
    const missing = editable.filter((f) => f.required && f.type !== "bool" && isBlank(values[f.name]) && (isNew || !isBlank(full?.[f.name])));
    if (missing.length > 0) {
      showProblem(`No se puede guardar: ${missing.length === 1 ? "falta" : "faltan"} ${missing.map((f) => `«${f.label}»`).join(", ")}.`,
        Object.fromEntries(missing.map((f) => [f.name, ["Este dato es obligatorio."]])));
      return;
    }
    setBusy(true);
    setErrors({});
    setDetail(null);
    try {
      const body: Values = isNew && fixed ? { ...fixed } : {};
      for (const f of editable) {
        const v = values[f.name];
        if (isNew && (v === "" || v === null || v === undefined)) continue;
        if (!isNew && full && same(f, v, full[f.name], res.table)) continue;
        body[f.name] =
          f.type === "tags" ? String(v ?? "").split(",").map((s) => s.trim()).filter(Boolean)
          : f.type === "json" ? (JSON_EDITORS[`${res.table}.${f.name}`] ? v : String(v ?? "").split("\n").map((s) => s.trim()).filter(Boolean))
          : v === "" ? null : v;
      }
      if (workerConsent && consent.choice === "paper" && !consent.file_id) {
        setErrors({ consent: ["Adjunta el consentimiento firmado en papel."] });
        setDetail("Adjunta el consentimiento firmado en papel.");
        return;
      }
      if (confirmSave && !(await confirmSave(body))) return;
      // docs/08 §6: con la versión que se abrió; si otra persona cambió el registro entretanto, el servidor responde 409 y no se pisa.
      const saved = isNew ? await records.create(code, res.table, body)
        : await records.update(code, res.table, full!.id, typeof full?.row_version === "string" ? { ...body, row_version: full.row_version } : body);
      let note = "";
      if (workerConsent && consent.choice) {
        try {
          await saveWorkerConsent(String(saved.data.id), consent);
        } catch (ce) {
          note = ` No se registró el consentimiento: ${(ce as ApiError).detail ?? (ce as ApiError).title}. Regístralo desde la ficha.`;
        }
      }
      // M-CAP RN-CAP-17: la sesión fuera del horario de trabajo de la sede se registra igual, con advertencia.
      if (res.table === "training_sessions" && saved.data.out_of_hours) {
        note += " Advertencia: la sesión queda fuera del horario de trabajo de la sede (sus turnos); las capacitaciones se dictan en horario de trabajo.";
      }
      onSaved(isNew ? `Registro creado.${note}` : `Cambios guardados.${note}`, saved.data);
    } catch (e) {
      const err = e as ApiError;
      const byField = err.errors ?? {};
      const texts = [...new Set(Object.values(byField).flat())];
      // «Hay campos por corregir» no dice cuáles: se muestran los mensajes de cada campo.
      const text = texts.length > 0 ? `No se puede guardar: ${texts.join(" ")}` : (err.detail ?? err.title);
      if (texts.length > 0) showProblem(text, byField);
      else {
        setErrors({});
        setDetail(text);
        setTimeout(() => errorBox.current?.scrollIntoView({ block: "center" }), 0);
      }
    } finally {
      setBusy(false);
    }
  };

  const remove = async () => {
    if (!(await confirmDialog("¿Archivar este registro? Sale de las listas, pero no se borra del historial."))) return;
    setBusy(true);
    try {
      await records.remove(code, res.table, full!.id);
      onSaved("Registro archivado.");
    } catch (e) {
      const err = e as ApiError;
      setDetail(err.detail ?? err.title);
    } finally {
      setBusy(false);
    }
  };

  // El título se muestra como en la lista: una opción («periodic») sale con su nombre («Periódico»).
  const labelField = res.fields.find((f) => f.name === res.label);
  const labelText = full && labelField ? displayValue(labelField, full) : full ? (full[res.label] as string) : "";
  const title = isNew ? `Nuevo · ${res.tab}` : (labelText && labelText !== "—" ? labelText : "") || res.title;
  const children = childrenOf?.(res.table) ?? [];
  const signable = !["signature_requests", "signatures"].includes(res.table) && !NO_SIGN.has(res.table);
  const fichaTabs: [string, string][] = [
    ["resumen", "Resumen"],
    ["detalle", "Detalle"],
    ...children.map(({ res: c }) => [c.table, TAB_LABEL[c.table] ?? c.tab] as [string, string]),
    // EQE-03: consumos y reposición del botiquín.
    ...(res.table === "first_aid_kits" ? [["movimientos", "Consumos y reposición"] as [string, string]] : []),
    ...(signable ? [["firmas", "Firmas"] as [string, string]] : []),
    ["historial", "Historial"],
  ];
  const summaryFields = (res.columns?.length ? res.columns.map((n) => res.fields.find((f) => f.name === n)).filter((f): f is RecordField => !!f) : res.fields.filter((f) => f.list))
    .filter((f) => !hide.includes(f.name));

  return (
    <Modal
      title={String(title)}
      subtitle={isNew ? "Los campos con * son obligatorios." : canEdit ? "Edita y guarda los cambios." : "Solo lectura."}
      icon={isNew ? "plus" : "pen"}
      onClose={onClose}
      size="lg"
      footer={
        <div className="flex w-full flex-wrap items-center justify-between gap-2">
          <div>
            {!isNew && canEdit && res.can.delete && full && (
              <Button variant="danger-ghost" icon="trash" title="Lo quita de las listas. Queda guardado en el historial." onClick={remove}>
                Archivar
              </Button>
            )}
          </div>
          <div className="flex gap-2">
            <Button onClick={onClose}>{canEdit ? "Cancelar" : "Cerrar"}</Button>
            {canEdit && (
              <Button variant="primary" loading={busy} onClick={save} disabled={!loaded}>
                {isNew ? "Crear" : "Guardar"}
              </Button>
            )}
          </div>
        </div>
      }
    >
      <div className="space-y-4">
        {isNew && res.intro && <p className="rounded-lg bg-brand-soft/50 px-4 py-3 text-sm">{res.intro}</p>}
        {locked && <p className="rounded-lg bg-bg px-4 py-3 text-sm text-muted">{locked}</p>}
        {foreign && <p className="rounded-lg bg-bg px-4 py-3 text-sm text-muted">Es parte del catálogo general de EscudoSST: puedes consultarlo, pero no editarlo. Crea uno propio si necesitas cambiarlo.</p>}
        {detail && (
          <p ref={errorBox} role="alert" className="rounded-lg bg-bad-soft px-4 py-3 text-sm font-medium text-bad">
            {detail}
          </p>
        )}
        {/* Ficha (docs/07 §3.2): Resumen · Detalle · registros que le pertenecen · Firmas · Historial. */}
        {!isNew && full && (
          <div role="tablist" aria-label="Partes de la ficha" className="-mx-1 flex gap-1 overflow-x-auto border-b border-line px-1">
            {fichaTabs.map(([k, label]) => (
              <button key={k} type="button" role="tab" aria-selected={ftab === k} onClick={() => setFtab(k)}
                className={`whitespace-nowrap border-b-2 px-3 py-2 text-sm font-semibold transition ${ftab === k ? "border-brand text-brand-strong" : "border-transparent text-muted hover:text-fg"}`}>
                {label}
              </button>
            ))}
          </div>
        )}
        {!isNew && !full && <p className="text-muted">Cargando…</p>}

        {full && !isNew && ftab === "resumen" && (
          <div className="space-y-4">
            <TraceStrip table={res.table} module={code} id={full.id} version={version} />
            <RecordActions code={code} res={res} row={full} readOnly={readOnly} onChanged={() => setVersion((v) => v + 1)} />
            <dl className="grid gap-3 rounded-xl border border-line p-4 text-sm sm:grid-cols-2">
              {[...summaryFields, ...computed.filter((f) => !summaryFields.includes(f))].map((f) => (
                <div key={f.name}>
                  <dt className="text-xs font-semibold text-muted">{f.label}</dt>
                  <dd>{displayValue(f, full) || "—"}</dd>
                </div>
              ))}
            </dl>
            {canEdit && <p className="text-xs text-muted">Para cambiar datos, abre la pestaña «Detalle».</p>}
          </div>
        )}

        {!isNew && ftab === "detalle" && !loaded && !detail && <p className="py-6 text-center text-sm text-muted">Cargando…</p>}
        {(isNew || ftab === "detalle") && (isNew || loaded) && (
          <>
            <div className="grid gap-4 sm:grid-cols-2">
              {[false, true].map((extra) => {
                const group = editable.filter((f) => isAdvanced(res.table, f.name) === extra);
                const fields = group.map((f) => res.table === "annual_plan_items" && (f.name === "reference_id" || (f.name === "reference_type" && values.item_type !== "program")) ? null
              : res.table === "annual_plan_items" && f.name === "objective_id" && values.item_type && values.item_type !== "objective" ? null
              : res.table === "annual_plan_items" && f.name === "reference_type" ? (
                <div key={f.name} className="sm:col-span-2">
                  <PlanReferencePicker planId={String(values.annual_plan_id ?? fixed?.annual_plan_id ?? "")} type={String(values.reference_type ?? "")} id={String(values.reference_id ?? "")}
                    disabled={!canEdit} error={errors.reference_id?.[0] ?? errors.reference_type?.[0]}
                    onChange={(t, i) => {
                      touched.current.add("reference_type").add("reference_id");
                      setValues((x) => ({ ...x, reference_type: t || null, reference_id: i || null }));
                    }} />
                </div>
              ) : res.table === "audit_checklist_items" && f.name === "linked_records" ? (
                <div key={f.name} className="sm:col-span-2">
                  <LinkedRecordsPicker value={values.linked_records} disabled={!canEdit} error={errors.linked_records?.[0]}
                    onChange={(v) => {
                      touched.current.add("linked_records");
                      setValues((x) => ({ ...x, linked_records: v }));
                    }} />
                </div>
              ) : res.table === "requirement_evaluations" && f.name === "evidence_record_id" ? null : res.table === "requirement_evaluations" && f.name === "evidence_record_type" ? (
                <div key={f.name} className="sm:col-span-2">
                  <EvidencePicker type={String(values.evidence_record_type ?? "")} id={String(values.evidence_record_id ?? "")} disabled={!canEdit}
                    error={errors.evidence_record_id?.[0] ?? errors.evidence_record_type?.[0]}
                    onChange={(t, i) => {
                      touched.current.add("evidence_record_type").add("evidence_record_id");
                      setValues((x) => ({ ...x, evidence_record_type: t || null, evidence_record_id: i || null }));
                    }} />
                </div>
              ) : (
                <div key={f.name} className={f.type === "longtext" || f.type === "tags" || f.type === "json" || isRichField(f.name) ? "sm:col-span-2" : ""}>
                  {res.table === "sst_policies" && f.name === "content_html" && canEdit && (
                    <div className="mb-2 flex flex-wrap items-center justify-between gap-2 rounded-lg border border-brand/30 bg-brand-soft/40 px-3 py-2 text-xs">
                      <span className="text-ink">
                        <b>Plantilla editable (Ley N.° 29783, Art. 23):</b> puedes modificar el texto, los colores, el formato y los compromisos según tu empresa.
                      </span>
                      <button
                        type="button"
                        className="rounded-md border border-brand bg-surface px-2.5 py-1 font-semibold text-brand-strong hover:bg-brand-soft"
                        onClick={() => {
                          touched.current.add("content_html");
                          setValues((x) => ({ ...x, content_html: POLICY_TEMPLATE_HTML }));
                        }}
                      >
                        Cargar plantilla editable
                      </button>
                    </div>
                  )}
                  <Input
                    code={code}
                    table={res.table}
                    f={f}
                    value={values[f.name]}
                    initialLabel={full ? (full[`${f.name}__label`] as string | undefined) : undefined}
                    initialLabels={full ? (full[`${f.name}__labels`] as { id: string; label: string }[] | undefined) : undefined}
                    disabled={!canEdit}
                    error={errors[f.name]?.[0]}
                    onChange={(v) => {
                      touched.current.add(f.name);
                      setValues((x) => ({ ...x, [f.name]: v }));
                    }}
                  />
                </div>
              ));
                if (!extra) return <Fragment key="main">{fields}</Fragment>;
                return group.length > 0 && (
                  <details key="extra" className="rounded-xl border border-line sm:col-span-2" open={group.some((f) => errors[f.name]) || undefined}>
                    <summary className="cursor-pointer px-4 py-3 text-sm font-semibold">Más opciones <span className="font-normal text-muted">(opcional: puedes dejarlas como están)</span></summary>
                    <div className="grid gap-4 border-t border-line p-4 sm:grid-cols-2">{fields}</div>
                  </details>
                );
              })}
              {workerConsent && <WorkerConsentField value={consent} onChange={setConsent} disabled={!canEdit} />}
              {res.table === "certificate_templates" && (
                <CertificateTemplateEditor values={values} />
              )}
            </div>
            {full && computed.length > 0 && (
              <div className="grid gap-3 rounded-xl bg-bg p-4 text-sm sm:grid-cols-2">
                {computed.map((f) => (
                  <div key={f.name}>
                    <p className="text-xs font-semibold text-muted">{f.label}</p>
                    <p>{displayValue(f, full)}</p>
                  </div>
                ))}
              </div>
            )}
          </>
        )}

        {/* Registros que pertenecen a este (ítems, brechas, pasos, asistencias…): cada uno en su pestaña. */}
        {full && !isNew && children.map(({ res: child, fk }) =>
          ftab === child.table ? (
            <ResourcePanel key={child.table} code={code} res={child} readOnly={readOnly} fixed={{ [fk]: full.id }} nested childrenOf={childrenOf} />
          ) : null,
        )}

        {full && !isNew && ftab === "movimientos" && res.table === "first_aid_kits" && <KitMovements kitId={full.id} readOnly={readOnly} />}
        {full && !isNew && ftab === "firmas" && <SignaturePanel table={res.table} id={full.id} version={version} />}
        {full && !isNew && ftab === "historial" && <RecordHistory code={code} table={res.table} id={full.id} version={version} />}
      </div>
    </Modal>
  );
}

/**
 * Campos que solo aparecen según lo que se escribió en otros. Decisión 22/12 (ACC): el motivo de la notificación tardía
 * se pide cuando la fecha notificada no es «ahora» (más de 10 minutos antes), como lo exige el servidor.
 */
/** Claves que usa el sistema por dentro: no se piden en ningún formulario. */
/** Campos que casi nadie necesita: van plegados en «Más opciones», con un valor seguro por defecto. */
const ADVANCED: Record<string, string[]> = {
  api_clients: ["allowed_ips", "rate_limit_per_minute", "expires_at"],
  webhooks: ["api_client_id"],
  certificate_templates: ["code", "description", "paper_size", "layout", "background_file_id", "second_signatory_name", "second_signatory_title", "second_signature_file_id", "code_prefix", "is_default", "status", "requires_validation"],
};
const isAdvanced = (table: string, name: string) => !!ADVANCED[table]?.includes(name);

const INTERNAL = new Set(["api_clients.status", "certificate_templates.variable_fields", "quorum_param_key", "dedupe_key", "min_trainings_param", "emo_periodicity_param", "push_token", "worker_documents.source_module"]);
/** Campos de texto que guardan el código de un módulo: se eligen por su nombre. */
const MODULE_FIELDS = new Set(["module_code", "target_module", "linked_module", "source_module", "subject_module"]);

function hiddenByValues(table: string, name: string, values: Values): boolean {
  if (table === "event_notifications" && name === "late_reason") {
    const at = values.notified_at ? new Date(String(values.notified_at)).getTime() : NaN;
    return !(at < Date.now() - 10 * 60_000) && !values.late_reason;
  }
  // Decisión 22/12: la firma de un participante del ATS (de la empresa o de un contratista) no se pone a mano: firma desde su app
  // o con la firma asistida de «Firmas del equipo».
  if (table === "ats_participants" && name === "signed_at") return true;
  // Decisión 22/12: el cargo registrado por otra persona va con la hoja firmada escaneada; el archivo se pide con «Papel escaneado».
  if (table === "document_acknowledgements" && name === "evidence_file_id") return values.method !== "scanned_paper";
  return false;
}

/**
 * Opciones que el servidor ya no acepta desde este formulario. Decisión 22/12: el cargo de un documento registrado aquí
 * (por otra persona) solo vale como «Papel escaneado» con la hoja firmada; la firma en app la hace el trabajador desde su
 * app. Si la fila ya tenía otro método, se sigue mostrando para no perderlo al editar.
 */
function narrowOptions<F extends { name: string; options?: { value: string; label: string; disabled?: boolean }[] }>(table: string, f: F, row: RecordRow | null): F {
  if (table === "document_acknowledgements" && f.name === "method" && f.options) {
    const current = row ? String(row.method ?? "") : "";
    return { ...f, options: f.options.filter((o) => o.value === "scanned_paper" || o.value === current) };
  }
  return f;
}

function initial(res: RecordResource, row: RecordRow | null): Values {
  const out: Values = {};
  for (const f of res.fields) {
    const v = row ? row[f.name] : f.default;
    if (f.type === "datetime") out[f.name] = toLocalInput(v);
    else if (f.type === "tags") out[f.name] = Array.isArray(v) ? v.join(", ") : "";
    else if (f.type === "refs") out[f.name] = Array.isArray(v) ? v : [];
    else if (f.type === "json") out[f.name] = JSON_EDITORS[`${res.table}.${f.name}`] ? (v ?? []) : listText(v);
    else if (f.type === "bool") out[f.name] = v === undefined || v === null ? false : !!v;
    else out[f.name] = v ?? "";
  }
  return out;
}

/** Campos JSON que se editan como lista (uno por línea); los demás JSON los calcula el sistema. */
// M-ATS SCR-ATS-02 y M-PET SCR-PET-02: el EPP requerido se escribe uno por línea (no solo al copiar de un PETS o de otro ATS).
/** Ejemplo (en gris) de cada campo de lista, uno por línea. */
const LIST_PLACEHOLDER: Record<string, string> = {
  participants: "Gerente general\nJefe SST\nRepresentante de los trabajadores",
  required_ppe: "Casco de seguridad\nArnés de cuerpo entero\nGuantes de cuero",
};
const LIST_JSON = new Set(["management_reviews.participants", "ats_forms.required_ppe", "procedure_versions.required_ppe"]);
const isList = (table: string, f: RecordField) => f.type === "json" && (LIST_JSON.has(`${table}.${f.name}`) || `${table}.${f.name}` in JSON_EDITORS);
function listText(v: unknown): string {
  if (!Array.isArray(v)) return "";
  return v.map((x) => (typeof x === "string" ? x : x && typeof x === "object" ? String((x as Record<string, unknown>).name ?? JSON.stringify(x)) : String(x))).join("\n");
}

/** ¿El valor del formulario es igual al guardado? (para enviar solo lo que cambió) */
function same(f: RecordField, v: unknown, old: unknown, table = ""): boolean {
  if (f.type === "json" && JSON_EDITORS[`${table}.${f.name}`]) return JSON.stringify(v ?? []) === JSON.stringify(old ?? []);
  if (f.type === "datetime") return v === toLocalInput(old);
  if (f.type === "tags") return v === (Array.isArray(old) ? old.join(", ") : "");
  if (f.type === "refs") return JSON.stringify([...((v as string[]) ?? [])].sort()) === JSON.stringify([...((old as string[]) ?? [])].sort());
  if (f.type === "json") return String(v ?? "").trim() === listText(old);
  if (f.type === "date") return String(v ?? "") === String(old ?? "").slice(0, 10);
  if (f.type === "bool") return !!v === !!old;
  return String(v ?? "") === String(old ?? "");
}

function Input({
  code,
  table,
  f,
  value,
  initialLabel,
  initialLabels,
  disabled,
  error,
  onChange,
}: {
  code: string;
  table: string;
  f: RecordField;
  value: unknown;
  initialLabel?: string;
  initialLabels?: { id: string; label: string }[];
  disabled: boolean;
  error?: string;
  onChange: (v: unknown) => void;
}) {
  const label = `${f.label}${f.required ? " *" : ""}`;
  const common = { disabled, "aria-invalid": error ? true : undefined, className: "input" } as const;
  const str = value === null || value === undefined ? "" : String(value);

  if (f.type === "bool") {
    return (
      <div className="flex h-full items-center justify-between gap-3 rounded-lg border border-line px-4 py-3">
        <span className="min-w-0">
          <span className="block text-sm font-semibold">{f.label}</span>
          {f.help && <span className="mt-0.5 block text-xs text-muted">{f.help}</span>}
          {error && <span className="mt-0.5 block text-xs font-medium text-bad">{error}</span>}
        </span>
        <Switch checked={!!value} onChange={onChange} disabled={disabled} label={f.label} />
      </div>
    );
  }

  // Códigos internos (permisos de API, eventos de webhook): se marcan con su explicación.
  const tagOptions = TAG_OPTIONS[`${table}.${f.name}`];
  if (tagOptions) {
    const picked = str.split(",").map((x) => x.trim()).filter(Boolean);
    const tagOption = (o: (typeof tagOptions)[number]) => (
            <label key={o.value} className={`flex items-start gap-2.5 rounded-lg border p-3 text-sm ${picked.includes(o.value) ? "border-brand bg-brand-soft/50" : "border-line"}`}>
              <input type="checkbox" className="mt-0.5" disabled={disabled} checked={picked.includes(o.value)}
                onChange={(e) => onChange((e.target.checked ? [...picked, o.value] : picked.filter((x) => x !== o.value)).join(", "))} />
              <span><span className="block font-medium">{o.title}</span>{o.detail && <span className="block text-xs text-muted">{o.detail}</span>}</span>
            </label>
    );
    return (
      <fieldset className="space-y-2 sm:col-span-2" aria-invalid={error ? true : undefined}>
        <legend className="text-sm font-semibold">{label}</legend>
        {f.help && <p className="text-xs text-muted">{f.help}</p>}
        <div className="grid gap-2 sm:grid-cols-2">
          {tagOptions.filter((o) => !o.wide).map((o) => tagOption(o))}
        </div>
        {tagOptions.some((o) => o.wide) && (
          <details open={tagOptions.some((o) => o.wide && picked.includes(o.value)) || undefined}>
            <summary className="cursor-pointer text-xs font-semibold text-muted">Permisos amplios (evítalos si puedes)</summary>
            <div className="mt-2 grid gap-2 sm:grid-cols-2">{tagOptions.filter((o) => o.wide).map((o) => tagOption(o))}</div>
          </details>
        )}
        {error && <p className="text-xs font-medium text-bad">{error}</p>}
      </fieldset>
    );
  }

  let control: React.ReactNode;
  switch (f.type) {
    case "enum":
      control = (
        <select {...common} value={str} onChange={(e) => onChange(e.target.value)}>
          <option value="">{f.required ? "Elige una opción" : "—"}</option>
          {f.options?.map((o) => (
            <option key={o.value} value={o.value} disabled={o.disabled && o.value !== str}>
              {o.label}
            </option>
          ))}
        </select>
      );
      break;
    case "ref":
      control = <RefSelect code={code} table={table} f={f} value={str} initialLabel={initialLabel} disabled={disabled} invalid={!!error} onChange={onChange} />;
      break;
    case "refs":
      control = <RefMulti code={code} table={table} f={f} value={Array.isArray(value) ? (value as string[]) : []} initialLabels={initialLabels} disabled={!!disabled} onChange={onChange} />;
      break;
    case "file":
      // SCR-TRB-03: foto del trabajador con recorte cuadrado.
      control = table === "workers" && f.name === "photo_file_id"
        ? <PhotoCropInput value={str} initialLabel={initialLabel} disabled={!!disabled} onChange={onChange} />
        : <FileInput code={code} table={table} value={str} initialLabel={initialLabel} disabled={disabled} onChange={onChange} />;
      break;
    case "json":
      if (JSON_EDITORS[`${table}.${f.name}`]) {
        const Editor = JSON_EDITORS[`${table}.${f.name}`];
        control = <Editor value={value} onChange={onChange} disabled={!!disabled} />;
        break;
      }
      control = <textarea {...common} rows={4} value={str} onChange={(e) => onChange(e.target.value)} className="input min-h-[6rem] py-2" placeholder={LIST_PLACEHOLDER[f.name] ?? "Uno por línea"} />;
      break;
    case "longtext":
      // Columnas *_html (política, RISST, documentos, procedimientos, actas, lecciones) y política de reembolso de la
      // venta de cursos: editor tipo Word compartido.
      control = isRichField(f.name)
        ? <RichTextEditor value={str} onChange={onChange} disabled={!!disabled} ariaLabel={f.label} />
        : <textarea {...common} rows={3} value={str} onChange={(e) => onChange(e.target.value)} className="input min-h-[5rem] py-2" />;
      break;
    case "int":
    case "number":
      control = <input {...common} type="number" step={f.type === "int" ? 1 : "any"} inputMode="decimal" value={str} onChange={(e) => onChange(e.target.value)} />;
      break;
    case "date":
      control = <input {...common} type="date" value={str.slice(0, 10)} onChange={(e) => onChange(e.target.value)} />;
      break;
    case "datetime":
      control = <input {...common} type="datetime-local" value={str} onChange={(e) => onChange(e.target.value)} />;
      break;
    case "time":
      control = <input {...common} type="time" value={str.slice(0, 5)} onChange={(e) => onChange(e.target.value)} />;
      break;
    default:
      if (MODULE_FIELDS.has(f.name)) {
        control = (
          <select {...common} value={str} onChange={(e) => onChange(e.target.value)}>
            <option value="">—</option>
            {str && !MODULE_NAMES[str] && <option value={str}>{str}</option>}
            {Object.entries(MODULE_NAMES).sort((a, b) => a[1].localeCompare(b[1], "es")).map(([k, n]) => <option key={k} value={k}>{n}</option>)}
          </select>
        );
        break;
      }
      control = isRichField(f.name)
        ? (
          <RichTextEditor
            value={str}
            onChange={onChange}
            disabled={!!disabled}
            ariaLabel={f.label}
            variables={table === "certificate_templates" && f.name === "body_template"
              ? CERT_VARIABLES.map(([key, lbl]) => ({ key, label: lbl }))
              : undefined}
          />
        )
        : <input {...common} type="text" maxLength={f.max ?? (f.type === "tags" ? 2000 : 500)} value={str} onChange={(e) => onChange(e.target.value)} />;
  }

  return (
    <FormField
      label={label}
      error={error}
      hint={[
        f.auto ? "Si lo dejas vacío, el sistema lo genera." : null,
        f.auto && f.help === "Un código corto para reconocerlo." ? null : f.help,
        f.type === "json" && !JSON_EDITORS[`${table}.${f.name}`] ? "Escribe uno por línea." : f.type === "tags" ? "Separa los valores con comas." : f.encrypted ? "Se guarda cifrado." : f.type === "file" ? "PDF, imagen, Word o Excel; hasta 15 MB." : null,
      ].filter(Boolean).join(" ") || undefined}
    >
      {control}
    </FormField>
  );
}

/** Selector con búsqueda para una referencia (sede, área, trabajador…). */
/** Varias referencias (tipo «refs», p. ej. puestos objetivo de un tema): chips con su nombre y un buscador para agregar. */
function RefMulti({ code, table, f, value, initialLabels, disabled, onChange }: {
  code: string; table: string; f: RecordField; value: string[]; initialLabels?: { id: string; label: string }[]; disabled: boolean; onChange: (v: unknown) => void;
}) {
  const [names, setNames] = useState<Record<string, string>>(() => Object.fromEntries((initialLabels ?? []).map((x) => [x.id, x.label])));
  const [text, setText] = useState("");
  const [open, setOpen] = useState(false);
  const [opts, setOpts] = useState<{ id: string; label: string }[]>([]);
  const box = useRef<HTMLDivElement>(null);
  useEffect(() => {
    if (initialLabels) setNames((n) => ({ ...n, ...Object.fromEntries(initialLabels.map((x) => [x.id, x.label])) }));
  }, [initialLabels]);
  useEffect(() => {
    if (!open) return;
    const t = setTimeout(() => { records.options(code, table, f.name, { q: text }, f.ref).then((r) => setOpts(r.data)).catch(() => setOpts([])); }, 250);
    return () => clearTimeout(t);
  }, [open, text, code, table, f.name, f.ref]);
  useEffect(() => {
    const onDoc = (e: MouseEvent) => { if (box.current && !box.current.contains(e.target as Node)) setOpen(false); };
    document.addEventListener("mousedown", onDoc);
    return () => document.removeEventListener("mousedown", onDoc);
  }, []);
  const add = (o: { id: string; label: string }) => {
    setNames((n) => ({ ...n, [o.id]: o.label }));
    if (!value.includes(o.id)) onChange([...value, o.id]);
    setText("");
  };
  return (
    <div ref={box} className="relative">
      <div className="flex min-h-11 flex-wrap items-center gap-1.5 rounded-lg border border-line bg-surface px-2 py-1.5">
        {value.map((id) => (
          <span key={id} className="inline-flex items-center gap-1 rounded-full bg-brand-soft px-2.5 py-1 text-xs font-semibold text-brand-strong">
            {names[id] ?? "…"}
            {!disabled && <button type="button" aria-label={`Quitar ${names[id] ?? ""}`} className="text-brand-strong hover:text-bad" onClick={() => onChange(value.filter((x) => x !== id))}>×</button>}
          </span>
        ))}
        {!disabled && (
          <input className="min-w-[10rem] flex-1 bg-transparent px-1 py-1 text-sm outline-none" aria-label={`Agregar a «${f.label}»`} placeholder={value.length ? "Agregar otro…" : "Escribe para buscar…"}
            value={text} onFocus={() => setOpen(true)} onChange={(e) => { setText(e.target.value); setOpen(true); }} />
        )}
      </div>
      {open && !disabled && (
        <ul role="listbox" aria-label={f.label} className="absolute z-30 mt-1 max-h-60 w-full overflow-y-auto rounded-lg border border-line bg-surface shadow-lg">
          {opts.filter((o) => !value.includes(o.id)).length === 0 ? <li className="px-3 py-2 text-sm text-muted">Sin opciones</li>
            : opts.filter((o) => !value.includes(o.id)).map((o) => (
              <li key={o.id} role="option" aria-selected={false} tabIndex={0} className="cursor-pointer px-3 py-2 text-sm hover:bg-bg" onMouseDown={(e) => e.preventDefault()} onClick={() => add(o)} onKeyDown={(e) => { if (e.key === "Enter") add(o); }}>{o.label}</li>
            ))}
        </ul>
      )}
    </div>
  );
}

export function RefSelect({
  code,
  table,
  f,
  value,
  initialLabel,
  disabled,
  invalid,
  onChange,
}: {
  code: string;
  table: string;
  f: RecordField;
  value: string;
  initialLabel?: string;
  disabled: boolean;
  invalid: boolean;
  onChange: (v: unknown) => void;
}) {
  const [label, setLabel] = useState(initialLabel ?? "");
  const [text, setText] = useState(initialLabel ?? "");
  const [open, setOpen] = useState(false);
  const [opts, setOpts] = useState<{ id: string; label: string }[]>([]);
  const [loading, setLoading] = useState(true);
  const box = useRef<HTMLDivElement>(null);

  useEffect(() => {
    if (initialLabel != null) {
      setLabel(initialLabel);
      setText(initialLabel);
    } else if (value && !label) {
      records.options(code, table, f.name, { id: value }, f.ref).then((r) => {
        const l = r.data[0]?.label ?? "";
        setLabel(l);
        setText(l);
      });
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [initialLabel]);

  useEffect(() => {
    if (!open) {
      setLoading(true);
      return;
    }
    const t = setTimeout(() => {
      records
        .options(code, table, f.name, { q: text === label ? "" : text }, f.ref)
        .then((r) => setOpts(r.data))
        .finally(() => setLoading(false));
    }, 250);
    return () => clearTimeout(t);
  }, [open, text, label, code, table, f.name, f.ref]);

  useEffect(() => {
    const onDoc = (e: MouseEvent) => {
      if (box.current && !box.current.contains(e.target as Node)) {
        setOpen(false);
        setText(label);
      }
    };
    document.addEventListener("mousedown", onDoc);
    return () => document.removeEventListener("mousedown", onDoc);
  }, [label]);

  const pick = (o: { id: string; label: string } | null) => {
    onChange(o ? o.id : null);
    setLabel(o?.label ?? "");
    setText(o?.label ?? "");
    setOpen(false);
  };

  return (
    <div ref={box} className="relative">
      <input
        type="text"
        role="combobox"
        aria-expanded={open}
        aria-controls={`${f.name}-options`}
        aria-label={f.label}
        aria-invalid={invalid || undefined}
        disabled={disabled}
        placeholder="Escribe para buscar…"
        value={text}
        onFocus={() => setOpen(true)}
        onChange={(e) => {
          setText(e.target.value);
          setOpen(true);
        }}
        onKeyDown={(e) => {
          if (e.key === "Escape") {
            setOpen(false);
            setText(label);
          }
        }}
        className="input pr-8"
      />
      {value && !disabled && (
        <button type="button" aria-label={`Quitar ${f.label}`} onClick={() => pick(null)} className="absolute right-2 top-1/2 grid h-6 w-6 -translate-y-1/2 place-items-center rounded-md text-muted hover:bg-bg">
          ×
        </button>
      )}
      {open && !disabled && (
        <ul id={`${f.name}-options`} role="listbox" className="absolute z-10 mt-1 max-h-60 w-full overflow-auto rounded-lg border border-line bg-surface py-1 shadow-lg">
          {loading && <li className="px-3 py-2 text-sm text-muted">Buscando…</li>}
          {!loading && opts.length === 0 && <li className="px-3 py-2 text-sm text-muted">Sin resultados. Si falta, créalo primero en su módulo.</li>}
          {!loading &&
            opts.map((o) => (
              <li key={o.id}>
                <button
                  type="button"
                  role="option"
                  aria-selected={o.id === value}
                  onClick={() => pick(o)}
                  className={`block w-full px-3 py-2 text-left text-sm hover:bg-brand-soft ${o.id === value ? "font-semibold text-brand-strong" : ""}`}
                >
                  {o.label}
                </button>
              </li>
            ))}
        </ul>
      )}
    </div>
  );
}


/** Campo de archivo: sube a la empresa y guarda el id; muestra el nombre y permite abrirlo. */
function FileInput({ code, table, value, initialLabel, disabled, onChange }: { code: string; table?: string; value: string; initialLabel?: string; disabled: boolean; onChange: (v: unknown) => void }) {
  const [name, setName] = useState(initialLabel ?? "");
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  useEffect(() => {
    if (initialLabel) setName(initialLabel);
  }, [initialLabel]);
  return (
    <div className="space-y-1">
      {value && isQueuedFile(value) && (
        <div className="flex items-center gap-2 text-sm">
          <span className="font-semibold">📎 {name || "Archivo"}</span>
          <span className="text-xs text-muted">Guardado en el equipo: se sube al sincronizar.</span>
          {!disabled && <button type="button" className="text-xs text-muted hover:text-bad" onClick={() => { onChange(null); setName(""); }}>Quitar</button>}
        </div>
      )}
      {value && !isQueuedFile(value) && (
        <div className="flex items-center gap-2 text-sm">
          <button type="button" className="font-semibold text-brand hover:underline" onClick={() => downloadFile(`/files/${value}`, name || "archivo").catch((e: ApiError) => setError(e.detail ?? e.title))}>
            📎 {name || "Ver archivo"}
          </button>
          {/* RN-DOC-07: enlace firmado que deja de funcionar a los pocos minutos (signed_url_ttl). */}
          <button type="button" className="text-xs text-muted hover:text-brand" title="Enlace para abrir el archivo sin iniciar sesión; deja de funcionar a los pocos minutos"
            onClick={() => api<{ data: { url: string; minutes: number } }>(`/files/${value}/link`, { method: "POST", withCompany: true })
              .then((r) => navigator.clipboard.writeText(r.data.url).then(() => setError(`Enlace copiado: funciona durante ${r.data.minutes} minutos.`)))
              .catch((e: ApiError) => setError(e.detail ?? e.title))}>
            Copiar enlace temporal
          </button>
          {!disabled && (
            <button type="button" className="text-xs text-muted hover:text-bad" onClick={() => { onChange(null); setName(""); }}>
              Quitar
            </button>
          )}
        </div>
      )}
      {!disabled && (
        <input
          type="file"
          className="input file:mr-3 file:rounded-lg file:border-0 file:bg-bg file:px-3 file:py-1.5 file:font-semibold"
          accept=".pdf,.jpg,.jpeg,.png,.webp,.docx,.xlsx"
          disabled={busy}
          onChange={async (e) => {
            const file = e.target.files?.[0];
            if (!file) return;
            setBusy(true);
            setError(null);
            try {
              const r = await uploadOrQueue(file, code, table);
              onChange(r.id);
              setName(r.original_name);
            } catch (err) {
              setError((err as ApiError).detail ?? (err as ApiError).title);
            } finally {
              setBusy(false);
              e.target.value = "";
            }
          }}
        />
      )}
      {busy && <p className="text-xs text-muted">Subiendo…</p>}
      {error && <p className="text-xs text-bad">{error}</p>}
    </div>
  );
}

/** Tabla a la que apunta un campo de referencia del registro. */
export function refTarget(res: RecordResource, field: string): string | undefined {
  return res.fields.find((f) => f.name === field)?.ref;
}

/** «Exportar»: descarga la lista filtrada (hasta 2 000 filas) en Excel, con los nombres de columna en español. */
async function exportCsv(code: string, res: RecordResource, q: string, filters: Record<string, string>, only?: RecordRow[]) {
  const cols = res.fields.filter((f) => (f.list || f.required || f.auto) && !f.encrypted && f.type !== "json" && f.type !== "file" && !f.name.endsWith("_html"));
  const rows: RecordRow[] = only ? [...only] : [];
  for (let page = 1; !only && page <= 40; page++) {
    const r = await records.list(code, res.table, { q, page, filters, exporting: page === 1 });
    rows.push(...r.data);
    if (page >= r.meta.pages) break;
  }
  // Excel de verdad (.xlsx, cada dato en su columna, títulos en negrita y filtros): lo arma el servidor con lo filtrado aquí.
  const title = TAB_LABEL[res.table] ?? res.tab;
  await downloadFile("/export/xlsx", `${title.replace(/[^\p{L}\p{N}]+/gu, "-")}.xlsx`, {}, {
    title,
    columns: cols.map((f) => f.label),
    rows: rows.map((row) => cols.map((f) => displayValue(f, row) ?? "")),
  });
}

type HistoryItem = { occurred_at: string; action: string; actor: string; actor_role: string | null; support: boolean; changes: { field: string; from: unknown; to: unknown }[] };
const ACTION_LABEL: Record<string, string> = { create: "Creó el registro", update: "Cambió", delete: "Archivó el registro", restore: "Restauró el registro", sign: "Firmó", approve: "Aprobó", print: "Imprimió", export: "Exportó", read: "Consultó", download: "Descargó" };

/** Pestaña «Historial»: línea de tiempo de la bitácora del registro (quién cambió qué y cuándo). */
function RecordHistory({ code, table, id, version }: { code: string; table: string; id: string; version: number }) {
  const [rows, setRows] = useState<HistoryItem[] | null>(null);
  useEffect(() => {
    api<{ data: HistoryItem[] }>(`/records/${code.toUpperCase()}/${table}/${id}/history`, { withCompany: true })
      .then((r) => setRows(r.data))
      .catch(() => setRows([]));
  }, [code, table, id, version]);
  if (rows === null) return <div className="h-24 animate-pulse rounded-lg bg-line/40" />;
  if (rows.length === 0) return <p className="rounded-lg bg-bg px-4 py-3 text-sm text-muted">Aún no hay cambios registrados para este registro.</p>;
  const fmt = (d: string) => new Intl.DateTimeFormat("es-PE", { dateStyle: "medium", timeStyle: "short", timeZone: "America/Lima" }).format(new Date(d));
  const val = (v: unknown) => (v === null || v === undefined || v === "" ? "—" : String(v));
  return (
    <ol className="relative space-y-4 border-l border-line pl-5">
      {rows.map((h, i) => (
        <li key={i} className="relative">
          <span className="absolute -left-[1.6rem] top-1 h-3 w-3 rounded-full border-2 border-surface bg-brand" aria-hidden="true" />
          <p className="text-sm">
            <b>{h.actor}</b> · {ACTION_LABEL[h.action] ?? h.action}
            {h.support && <span className="ml-2 rounded bg-amber-soft px-1.5 py-0.5 text-[11px] font-semibold text-amber-ink">Sesión de soporte</span>}
          </p>
          <p className="text-xs text-muted">{fmt(h.occurred_at)}</p>
          {h.changes.length > 0 && (
            <ul className="mt-1 space-y-0.5 text-xs text-muted">
              {h.changes.map((c, k) => (
                <li key={k}>
                  <span className="font-semibold text-fg">{c.field}:</span>{" "}
                  {c.from === null && c.to === null ? "cambió" : h.action === "create" ? val(c.to) : `${val(c.from)} → ${val(c.to)}`}
                </li>
              ))}
            </ul>
          )}
        </li>
      ))}
    </ol>
  );
}
