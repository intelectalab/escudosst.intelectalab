"use client";

// Catálogos de referencia que las fichas no traen (GET /internal/catalogs/reference): ubigeo del INEI (SCR-TEN-03), lista
// oficial de trabajos prohibidos para menores (RN-VUL-03) y columnas obligatorias de cada registro (RN-REG-02).
// Los ve el equipo de la plataforma; los cambia solo el Dueño y cada cambio queda en la bitácora.

import { useCallback, useEffect, useState } from "react";
import { api, ApiError, API_URL } from "@/lib/api";
import { session } from "@/lib/session";

type Job = { id: string; description: string; legal_reference: string | null; to_confirm: boolean; is_active: boolean };
type Summary = {
  ubigeo: { count: number; loaded_at: string | null; source: string | null };
  minor_jobs: Job[];
  reg: { types: Record<string, string>; columns: Record<string, string[]>; required: Record<string, string[]> };
};

const errText = (e: unknown, fallback: string) =>
  e instanceof ApiError ? Object.values(e.errors ?? {})[0]?.[0] ?? e.detail ?? e.title : fallback;
const box = "space-y-3 rounded-xl border border-line bg-surface p-4 text-sm shadow-sm";
const primary = "rounded-lg bg-brand px-3 py-1.5 text-sm font-semibold text-white disabled:opacity-50";
const secondary = "rounded-lg border border-line bg-surface px-3 py-1.5 text-sm font-semibold hover:border-brand disabled:opacity-50";

async function uploadUbigeo(file: File): Promise<{ loaded: number; skipped: number }> {
  const body = new FormData();
  body.append("file", file);
  const headers: Record<string, string> = { Accept: "application/json" };
  const token = session.getToken();
  if (token) headers.Authorization = `Bearer ${token}`;
  const res = await fetch(`${API_URL}/api/v1/internal/catalogs/reference/ubigeo`, { method: "POST", headers, body });
  const data = await res.json().catch(() => ({}));
  if (!res.ok) throw new ApiError(res.status, data.type ?? "error", data.title ?? "Error", data.detail, data.errors);
  return data.data;
}

export function ReferenceTab({ canEdit, onChanged }: { canEdit: boolean; onChanged: (msg: string) => void }) {
  const [data, setData] = useState<Summary | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [file, setFile] = useState<File | null>(null);
  const [busy, setBusy] = useState(false);
  const [q, setQ] = useState("");
  const [found, setFound] = useState<{ code: string; department: string; province: string; district: string }[]>([]);
  const [job, setJob] = useState({ description: "", legal_reference: "" });
  const [regType, setRegType] = useState("");
  const [regCols, setRegCols] = useState<Record<string, string[]>>({});
  const [reason, setReason] = useState("");

  const load = useCallback(() => {
    api<{ data: Summary }>("/internal/catalogs/reference")
      .then((r) => { setData(r.data); setRegCols(r.data.reg.required); setError(null); })
      .catch((e) => setError(errText(e, "No pudimos cargar los catálogos de referencia.")));
  }, []);
  useEffect(load, [load]);

  const done = (msg: string) => { onChanged(msg); load(); };
  const run = async (fn: () => Promise<string>) => {
    setBusy(true);
    try { done(await fn()); } catch (e) { setError(errText(e, "No se pudo guardar.")); } finally { setBusy(false); }
  };

  if (error && !data) return <p className="rounded-xl border border-bad/30 bg-bad-soft p-4 text-bad">{error}</p>;
  if (!data) return null;

  const search = async () => {
    const isCode = /^\d{2,6}$/.test(q.trim());
    const r = await api<{ data: typeof found }>(`/internal/catalogs/reference/ubigeo?${isCode ? "code" : "q"}=${encodeURIComponent(q.trim())}`).catch(() => ({ data: [] }));
    setFound(r.data);
  };
  const toggleCol = (type: string, col: string) => {
    const cur = regCols[type] ?? [];
    setRegCols({ ...regCols, [type]: cur.includes(col) ? cur.filter((c) => c !== col) : [...cur, col] });
  };

  return (
    <div className="space-y-4">
      {error && <p className="text-bad">{error}</p>}

      <section className={box}>
        <p className="font-semibold">Ubigeo del INEI</p>
        <p className="text-muted">
          {data.ubigeo.count > 0
            ? `${data.ubigeo.count} distritos cargados${data.ubigeo.source ? ` desde «${data.ubigeo.source}»` : ""}${data.ubigeo.loaded_at ? ` el ${new Date(data.ubigeo.loaded_at).toLocaleDateString("es-PE")}` : ""}.`
            : "Sin cargar: las sedes aceptan cualquier código de 6 dígitos hasta que se cargue el archivo del INEI."}
        </p>
        {canEdit && (
          <div className="flex flex-wrap items-center gap-2">
            <input type="file" accept=".xlsx,.csv,.txt" onChange={(e) => setFile(e.target.files?.[0] ?? null)} />
            <button type="button" className={primary} disabled={!file || busy}
              onClick={() => file && void run(async () => { const r = await uploadUbigeo(file); return `Ubigeo cargado: ${r.loaded} distritos${r.skipped ? `, ${r.skipped} filas omitidas` : ""}.`; })}>
              Cargar y reemplazar
            </button>
          </div>
        )}
        <p className="text-xs text-muted">El archivo debe tener las columnas Ubigeo (o Código), Departamento, Provincia y Distrito. La carga reemplaza todo el catálogo.</p>
        {data.ubigeo.count > 0 && (
          <div className="space-y-1">
            <div className="flex gap-2">
              <input className="input" placeholder="Distrito o código" value={q} onChange={(e) => setQ(e.target.value)} onKeyDown={(e) => e.key === "Enter" && void search()} />
              <button type="button" className={secondary} onClick={() => void search()}>Buscar</button>
            </div>
            {found.length > 0 && (
              <ul className="max-h-48 overflow-y-auto text-xs">
                {found.map((u) => <li key={u.code}>{u.code} · {u.department} / {u.province} / {u.district}</li>)}
              </ul>
            )}
          </div>
        )}
      </section>

      <section className={box}>
        <p className="font-semibold">Trabajos prohibidos para menores</p>
        <p className="text-xs text-muted">Lista oficial vigente. Cada empresa marca qué puestos tienen estos trabajos; un menor no se asigna a ellos.</p>
        {data.minor_jobs.length === 0 && <p className="text-muted">La lista está vacía.</p>}
        <ul className="space-y-1">
          {data.minor_jobs.map((j) => (
            <li key={j.id} className="flex flex-wrap items-center justify-between gap-2">
              <span className={j.is_active ? "" : "text-muted line-through"}>
                {j.description}{j.legal_reference ? ` · ${j.legal_reference}` : ""}{j.to_confirm ? " (por confirmar)" : ""}
              </span>
              {canEdit && (
                <span className="flex gap-2">
                  {j.to_confirm && (
                    <button type="button" className={secondary} disabled={busy}
                      onClick={() => void run(async () => { await api(`/internal/catalogs/reference/minor-jobs/${j.id}`, { method: "PATCH", body: { to_confirm: false } }); return "Trabajo confirmado."; })}>
                      Confirmar
                    </button>
                  )}
                  <button type="button" className={secondary} disabled={busy}
                    onClick={() => void run(async () => { await api(`/internal/catalogs/reference/minor-jobs/${j.id}`, { method: "PATCH", body: { is_active: !j.is_active } }); return j.is_active ? "Trabajo desactivado." : "Trabajo activado."; })}>
                    {j.is_active ? "Desactivar" : "Activar"}
                  </button>
                </span>
              )}
            </li>
          ))}
        </ul>
        {canEdit && (
          <div className="flex flex-wrap gap-2">
            <input className="input min-w-64 flex-1" placeholder="Trabajo prohibido" value={job.description} onChange={(e) => setJob({ ...job, description: e.target.value })} />
            <input className="input min-w-48" placeholder="Norma de referencia" value={job.legal_reference} onChange={(e) => setJob({ ...job, legal_reference: e.target.value })} />
            <button type="button" className={primary} disabled={busy || job.description.trim().length < 5}
              onClick={() => void run(async () => {
                await api("/internal/catalogs/reference/minor-jobs", { method: "POST", body: { description: job.description, legal_reference: job.legal_reference || null } });
                setJob({ description: "", legal_reference: "" });
                return "Trabajo agregado a la lista.";
              })}>
              Agregar
            </button>
          </div>
        )}
      </section>

      <section className={box}>
        <p className="font-semibold">Columnas obligatorias de los registros</p>
        <p className="text-xs text-muted">Una fila con una columna obligatoria vacía bloquea la generación del registro. Queda por confirmar hasta que el especialista SST lo valide.</p>
        <select className="input" value={regType} onChange={(e) => setRegType(e.target.value)}>
          <option value="">Elige el registro…</option>
          {Object.entries(data.reg.types).map(([k, v]) => <option key={k} value={k}>{v}{(data.reg.required[k] ?? []).length ? ` (${data.reg.required[k].length})` : ""}</option>)}
        </select>
        {regType && (
          <div className="grid gap-1 sm:grid-cols-2 lg:grid-cols-3">
            {(data.reg.columns[regType] ?? []).map((c) => (
              <label key={c} className="flex items-center gap-2">
                <input type="checkbox" disabled={!canEdit} checked={(regCols[regType] ?? []).includes(c)} onChange={() => toggleCol(regType, c)} />
                {c}
              </label>
            ))}
          </div>
        )}
        {canEdit && (
          <div className="flex flex-wrap gap-2">
            <input className="input min-w-64 flex-1" placeholder="Motivo (quién validó las columnas)" value={reason} onChange={(e) => setReason(e.target.value)} />
            <button type="button" className={primary} disabled={busy || reason.trim().length < 5}
              onClick={() => void run(async () => {
                await api("/internal/catalogs/reference/reg-columns", { method: "PUT", body: { columns: regCols, reason } });
                setReason("");
                return "Columnas obligatorias guardadas.";
              })}>
              Guardar columnas
            </button>
          </div>
        )}
      </section>
    </div>
  );
}
