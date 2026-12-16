"use client";

// Catálogos globales que mantiene el Dueño (M-ISO y M-DSH, platform_owner): normas ISO con sus cláusulas y los módulos que
// las cubren, y las definiciones globales de KPI (umbrales, dirección, activo). El equipo los consulta; cada cambio queda en
// la bitácora. Un KPI nuevo usa una fórmula que el sistema ya sabe calcular.

import { useCallback, useEffect, useState } from "react";
import { api, ApiError } from "@/lib/api";
import { RichTextEditor, RichTextView } from "@/components/ui/RichTextEditor";

type Clause = { id: string; iso_standard_id: string; clause_code: string; title: string; parent_clause_code: string | null; description: string | null; mapped_modules: string[]; sort_order: number };
type Standard = { id: string; code: string; name: string; version_year: number | null; description: string | null; clauses: Clause[] };
type Kpi = {
  id: string; code: string; name: string; description: string | null; module_code: string | null; formula_key: string; unit: string | null;
  direction: "higher_better" | "lower_better" | "target"; green_threshold: string | null; amber_threshold: string | null; granularity: string; is_active: boolean;
};

const DIR: Record<Kpi["direction"], string> = { higher_better: "Mayor es mejor", lower_better: "Menor es mejor", target: "Meta" };
const box = "space-y-3 rounded-xl border border-line bg-surface p-4 text-sm shadow-sm";
const primary = "rounded-lg bg-brand px-3 py-1.5 text-sm font-semibold text-white disabled:opacity-50";
const secondary = "rounded-lg border border-line bg-surface px-3 py-1.5 text-sm font-semibold hover:border-brand disabled:opacity-50";
const errText = (e: unknown) => (e instanceof ApiError ? Object.values(e.errors ?? {})[0]?.[0] ?? e.detail ?? e.title : "No se pudo guardar.");

export function IsoKpiTab({ canEdit, onChanged }: { canEdit: boolean; onChanged: (msg: string) => void }) {
  const [view, setView] = useState<"iso" | "kpi">("iso");
  return (
    <div className="space-y-3">
      <div className="flex gap-2">
        <button type="button" className={view === "iso" ? primary : secondary} onClick={() => setView("iso")}>Normas ISO</button>
        <button type="button" className={view === "kpi" ? primary : secondary} onClick={() => setView("kpi")}>KPI globales</button>
      </div>
      {view === "iso" ? <IsoSection canEdit={canEdit} onChanged={onChanged} /> : <KpiSection canEdit={canEdit} onChanged={onChanged} />}
    </div>
  );
}

function IsoSection({ canEdit, onChanged }: { canEdit: boolean; onChanged: (msg: string) => void }) {
  const [data, setData] = useState<Standard[] | null>(null);
  const [sel, setSel] = useState("");
  const [err, setErr] = useState<string | null>(null);
  const [std, setStd] = useState<{ name: string; version_year: string; description: string } | null>(null);
  const [cl, setCl] = useState<{ id?: string; clause_code: string; title: string; parent_clause_code: string; mapped_modules: string; description: string }>({ clause_code: "", title: "", parent_clause_code: "", mapped_modules: "", description: "" });
  const load = useCallback(() => {
    api<{ data: Standard[] }>("/internal/catalogs/iso").then((r) => { setData(r.data); setSel((s) => s || r.data[0]?.id || ""); }).catch((e) => setErr(errText(e)));
  }, []);
  useEffect(load, [load]);
  const current = data?.find((s) => s.id === sel);
  const saveStd = async () => {
    setErr(null);
    try {
      if (!std || !current) return;
      await api(`/internal/catalogs/iso-standards/${current.id}`, { method: "PATCH", body: { name: std.name, version_year: std.version_year ? Number(std.version_year) : null, description: std.description || null } });
      setStd(null);
      onChanged("Datos de la norma guardados.");
      load();
    } catch (e) { setErr(errText(e)); }
  };
  const saveClause = async () => {
    setErr(null);
    const body = { clause_code: cl.clause_code, title: cl.title, parent_clause_code: cl.parent_clause_code || null, description: cl.description || null,
      mapped_modules: cl.mapped_modules.split(",").map((m) => m.trim().toUpperCase()).filter(Boolean) };
    try {
      if (cl.id) await api(`/internal/catalogs/iso-clauses/${cl.id}`, { method: "PATCH", body });
      else await api("/internal/catalogs/iso-clauses", { method: "POST", body: { ...body, iso_standard_id: sel } });
      setCl({ clause_code: "", title: "", parent_clause_code: "", mapped_modules: "", description: "" });
      onChanged(cl.id ? "Cláusula actualizada." : "Cláusula agregada.");
      load();
    } catch (e) { setErr(errText(e)); }
  };
  if (!data) return <p className="text-sm text-muted">{err ?? "Cargando…"}</p>;
  return (
    <div className="space-y-3">
      {err && <p role="alert" className="text-sm text-bad">{err}</p>}
      <div className={box}>
        <label className="block text-xs text-muted">Norma
          <select className="input mt-1" value={sel} onChange={(e) => { setSel(e.target.value); setStd(null); }}>
            {data.map((s) => <option key={s.id} value={s.id}>{s.code} · {s.name}{s.version_year ? ` (${s.version_year})` : ""}</option>)}
          </select>
        </label>
        {current && (
          <table className="w-full text-left text-sm">
            <thead className="border-b border-line text-xs text-muted"><tr><th className="py-1">Cláusula</th><th>Título</th><th>Módulos que la cubren</th><th /></tr></thead>
            <tbody>
              {current.clauses.map((c) => (
                <tr key={c.id} className="border-b border-line last:border-0">
                  <td className="py-1.5 align-top font-mono text-xs">{c.clause_code}</td><td className="py-1.5">{c.title}{c.description && <RichTextView value={c.description} className="mt-1 text-xs text-muted" />}</td><td className="text-xs">{c.mapped_modules.join(", ") || "—"}</td>
                  <td className="text-right">{canEdit && <button type="button" className="text-xs font-semibold text-brand hover:underline"
                    onClick={() => setCl({ id: c.id, clause_code: c.clause_code, title: c.title, parent_clause_code: c.parent_clause_code ?? "", mapped_modules: c.mapped_modules.join(", "), description: c.description ?? "" })}>Editar</button>}</td>
                </tr>
              ))}
              {current.clauses.length === 0 && <tr><td colSpan={4} className="py-3 text-center text-muted">Sin cláusulas.</td></tr>}
            </tbody>
          </table>
        )}
        {canEdit && current && (
          <div className="grid gap-2 sm:grid-cols-[7rem_1fr_7rem_12rem_auto] sm:items-end">
            <label className="text-xs text-muted">Número<input className="input mt-1" value={cl.clause_code} onChange={(e) => setCl({ ...cl, clause_code: e.target.value })} /></label>
            <label className="text-xs text-muted">Título<input className="input mt-1" value={cl.title} onChange={(e) => setCl({ ...cl, title: e.target.value })} /></label>
            <label className="text-xs text-muted">Depende de<input className="input mt-1" value={cl.parent_clause_code} onChange={(e) => setCl({ ...cl, parent_clause_code: e.target.value })} /></label>
            <label className="text-xs text-muted">Módulos (IPC, CAP…)<input className="input mt-1" value={cl.mapped_modules} onChange={(e) => setCl({ ...cl, mapped_modules: e.target.value })} /></label>
            <div className="text-xs text-muted sm:col-span-5">Descripción (opcional): explicación propia de lo que pide la cláusula, con formato; no copies el texto de la norma.
              <div className="mt-1"><RichTextEditor key={cl.id ?? "nueva"} value={cl.description} onChange={(h) => setCl((c) => ({ ...c, description: h }))} ariaLabel="Descripción de la cláusula" minHeight={110} maxLength={2000} noImages /></div>
            </div>
            <div className="flex gap-2">
              <button type="button" className={primary} disabled={!cl.clause_code || cl.title.length < 3} onClick={saveClause}>{cl.id ? "Guardar" : "Agregar cláusula"}</button>
              {cl.id && <button type="button" className={secondary} onClick={() => setCl({ clause_code: "", title: "", parent_clause_code: "", mapped_modules: "", description: "" })}>Cancelar</button>}
            </div>
          </div>
        )}
      </div>
      {canEdit && current && (
        <div className={box}>
          <div className="flex items-center justify-between gap-2">
            <p className="font-semibold">Datos de la norma</p>
            {!std && <button type="button" className={secondary} onClick={() => setStd({ name: current.name, version_year: current.version_year ? String(current.version_year) : "", description: current.description ?? "" })}>Editar datos de la norma</button>}
          </div>
          {std ? (
            <div className="grid gap-2 sm:grid-cols-[1fr_7rem_auto] sm:items-end">
              <label className="text-xs text-muted">Nombre<input className="input mt-1" value={std.name} onChange={(e) => setStd({ ...std, name: e.target.value })} /></label>
              <label className="text-xs text-muted">Año de la versión<input type="number" className="input mt-1" value={std.version_year} onChange={(e) => setStd({ ...std, version_year: e.target.value })} /></label>
              <div className="text-xs text-muted sm:col-span-3">Descripción (opcional), con formato
                <div className="mt-1"><RichTextEditor value={std.description} onChange={(h) => setStd((x) => (x ? { ...x, description: h } : x))} ariaLabel="Descripción de la norma" minHeight={110} maxLength={2000} noImages /></div>
              </div>
              <div className="flex gap-2 sm:col-span-3">
                <button type="button" className={primary} disabled={std.name.trim().length < 3} onClick={saveStd}>Guardar</button>
                <button type="button" className={secondary} onClick={() => setStd(null)}>Cancelar</button>
              </div>
            </div>
          ) : (
            <div className="space-y-1">
              {current.description && <RichTextView value={current.description} className="text-sm" />}
              <p className="text-sm text-muted">El catálogo trae ISO 45001, ISO 9001 e ISO 14001. De cada cláusula se guarda el número, el título y una descripción propia, no el texto de la norma.</p>
            </div>
          )}
        </div>
      )}
    </div>
  );
}

function KpiSection({ canEdit, onChanged }: { canEdit: boolean; onChanged: (msg: string) => void }) {
  const [rows, setRows] = useState<Kpi[] | null>(null);
  const [err, setErr] = useState<string | null>(null);
  const [edit, setEdit] = useState<Partial<Kpi> & { isNew?: boolean } | null>(null);
  const load = useCallback(() => { api<{ data: Kpi[] }>("/internal/catalogs/kpis").then((r) => setRows(r.data)).catch((e) => setErr(errText(e))); }, []);
  useEffect(load, [load]);
  const formulas = [...new Set((rows ?? []).map((k) => k.formula_key))].sort();
  const save = async () => {
    if (!edit) return;
    setErr(null);
    const num = (v: unknown) => (v === "" || v === null || v === undefined ? null : Number(v));
    const body: Record<string, unknown> = { name: edit.name, description: edit.description || null, unit: edit.unit || null, direction: edit.direction,
      green_threshold: num(edit.green_threshold), amber_threshold: num(edit.amber_threshold), module_code: edit.module_code || null };
    try {
      if (edit.isNew) await api("/internal/catalogs/kpis", { method: "POST", body: { ...body, code: edit.code, formula_key: edit.formula_key, granularity: edit.granularity ?? "monthly" } });
      else await api(`/internal/catalogs/kpis/${edit.id}`, { method: "PATCH", body: { ...body, is_active: edit.is_active } });
      setEdit(null);
      onChanged("KPI guardado.");
      load();
    } catch (e) { setErr(errText(e)); }
  };
  if (!rows) return <p className="text-sm text-muted">{err ?? "Cargando…"}</p>;
  return (
    <div className={box}>
      {err && <p role="alert" className="text-sm text-bad">{err}</p>}
      <div className="flex items-center justify-between">
        <p className="text-muted">Indicadores que ven todas las empresas en su tablero. Cada empresa puede ajustar sus propios umbrales.</p>
        {canEdit && <button type="button" className={secondary} onClick={() => setEdit({ isNew: true, direction: "higher_better", granularity: "monthly" })}>Nuevo KPI</button>}
      </div>
      <table className="w-full text-left text-sm">
        <thead className="border-b border-line text-xs text-muted"><tr><th className="py-1">KPI</th><th>Módulo</th><th>Dirección</th><th>Verde / ámbar</th><th>Estado</th><th /></tr></thead>
        <tbody>
          {rows.map((k) => (
            <tr key={k.id} className="border-b border-line last:border-0">
              <td className="py-1.5"><b>{k.name}</b><span className="block font-mono text-[11px] text-muted">{k.code}</span></td>
              <td className="text-xs">{k.module_code ?? "—"}</td><td className="text-xs">{DIR[k.direction]}</td>
              <td className="text-xs tabular-nums">{k.green_threshold ?? "—"} / {k.amber_threshold ?? "—"}{k.unit ? ` ${k.unit}` : ""}</td>
              <td className="text-xs">{k.is_active ? "Activo" : "Inactivo"}</td>
              <td className="text-right">{canEdit && <button type="button" className="text-xs font-semibold text-brand hover:underline" onClick={() => setEdit(k)}>Editar</button>}</td>
            </tr>
          ))}
        </tbody>
      </table>
      {edit && (
        <div className="grid gap-2 rounded-lg border border-line p-3 sm:grid-cols-3">
          {edit.isNew && <label className="text-xs text-muted">Código<input className="input mt-1" placeholder="ej.: inspections_done_pct" value={edit.code ?? ""} onChange={(e) => setEdit({ ...edit, code: e.target.value })} /></label>}
          {edit.isNew && (
            <label className="text-xs text-muted">Fórmula
              <select className="input mt-1" value={edit.formula_key ?? ""} onChange={(e) => setEdit({ ...edit, formula_key: e.target.value })}>
                <option value="">Elige…</option>{formulas.map((f) => <option key={f} value={f}>{f}</option>)}
              </select>
            </label>
          )}
          <label className="text-xs text-muted">Nombre<input className="input mt-1" value={edit.name ?? ""} onChange={(e) => setEdit({ ...edit, name: e.target.value })} /></label>
          <label className="text-xs text-muted">Módulo<input className="input mt-1" maxLength={3} value={edit.module_code ?? ""} onChange={(e) => setEdit({ ...edit, module_code: e.target.value.toUpperCase() })} /></label>
          <label className="text-xs text-muted">Unidad<input className="input mt-1" value={edit.unit ?? ""} onChange={(e) => setEdit({ ...edit, unit: e.target.value })} /></label>
          <label className="text-xs text-muted">Dirección
            <select className="input mt-1" value={edit.direction} onChange={(e) => setEdit({ ...edit, direction: e.target.value as Kpi["direction"] })}>
              {Object.entries(DIR).map(([v, l]) => <option key={v} value={v}>{l}</option>)}
            </select>
          </label>
          <label className="text-xs text-muted">Umbral verde<input type="number" className="input mt-1" value={edit.green_threshold ?? ""} onChange={(e) => setEdit({ ...edit, green_threshold: e.target.value })} /></label>
          <label className="text-xs text-muted">Umbral ámbar<input type="number" className="input mt-1" value={edit.amber_threshold ?? ""} onChange={(e) => setEdit({ ...edit, amber_threshold: e.target.value })} /></label>
          {!edit.isNew && (
            <label className="flex items-center gap-2 text-xs text-muted"><input type="checkbox" checked={!!edit.is_active} onChange={(e) => setEdit({ ...edit, is_active: e.target.checked })} /> Activo</label>
          )}
          <label className="text-xs text-muted sm:col-span-3">Descripción<input className="input mt-1" value={edit.description ?? ""} onChange={(e) => setEdit({ ...edit, description: e.target.value })} /></label>
          <div className="flex gap-2 sm:col-span-3">
            <button type="button" className={primary} disabled={!edit.name || (edit.isNew && (!edit.code || !edit.formula_key))} onClick={save}>Guardar</button>
            <button type="button" className={secondary} onClick={() => setEdit(null)}>Cancelar</button>
          </div>
        </div>
      )}
    </div>
  );
}
