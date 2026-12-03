"use client";

// M-MAP RN-MAP-07: biblioteca controlada de pictogramas (NTP 399.010-1) para el mapa de riesgos. Se carga vacía: el Dueño sube
// cada pictograma con su código NTP, nombre, tipo de marcador e imagen. Mientras un tipo no tenga pictogramas activos con imagen,
// las empresas siguen con los pictogramas del sistema, rotulados como provisionales. Cada cambio queda en la bitácora.

import { useCallback, useEffect, useState } from "react";
import { api, ApiError, API_URL } from "@/lib/api";
import { session } from "@/lib/session";

type Pic = { id: string; ntp_code: string; name: string; marker_type: string; is_active: boolean; has_image: boolean };

const TYPES: Record<string, string> = {
  hazard: "Peligro / riesgo", warning: "Advertencia", prohibition: "Prohibición", mandatory: "Obligación (EPP)", fire: "Equipo contra incendio",
  emergency_equipment: "Equipo de emergencia", first_aid: "Primeros auxilios", evacuation: "Ruta de evacuación", assembly_point: "Punto de reunión",
};
const box = "space-y-3 rounded-xl border border-line bg-surface p-4 text-sm shadow-sm";
const primary = "rounded-lg bg-brand px-3 py-1.5 text-sm font-semibold text-white disabled:opacity-50";
const secondary = "rounded-lg border border-line bg-surface px-3 py-1.5 text-sm font-semibold hover:border-brand disabled:opacity-50";
const errText = (e: unknown, fallback: string) => (e instanceof ApiError ? Object.values(e.errors ?? {})[0]?.[0] ?? e.detail ?? e.title : fallback);
const headers = (): Record<string, string> => {
  const h: Record<string, string> = { Accept: "application/json" };
  const t = session.getToken();
  if (t) h.Authorization = `Bearer ${t}`;
  return h;
};

async function send(id: string | null, fields: Record<string, string>, image: File | null) {
  const body = new FormData();
  Object.entries(fields).forEach(([k, v]) => body.append(k, v));
  if (image) body.append("image", image);
  const res = await fetch(`${API_URL}/api/v1/internal/catalogs/map-pictograms${id ? `/${id}` : ""}`, { method: "POST", headers: headers(), body });
  const data = await res.json().catch(() => ({}));
  if (!res.ok) throw new ApiError(res.status, data.type ?? "error", data.title ?? "Error", data.detail, data.errors);
}

function Preview({ id }: { id: string }) {
  const [src, setSrc] = useState<string | null>(null);
  useEffect(() => {
    let url: string | null = null;
    fetch(`${API_URL}/api/v1/internal/catalogs/map-pictograms/${id}/image`, { headers: headers() })
      .then((r) => (r.ok ? r.blob() : Promise.reject()))
      .then((b) => { url = URL.createObjectURL(b); setSrc(url); })
      .catch(() => setSrc(null));
    return () => { if (url) URL.revokeObjectURL(url); };
  }, [id]);
  // eslint-disable-next-line @next/next/no-img-element
  return src ? <img src={src} alt="" width={32} height={32} className="object-contain" /> : <span className="text-xs text-muted">—</span>;
}

export function PictogramsTab({ canEdit, onChanged }: { canEdit: boolean; onChanged: (msg: string) => void }) {
  const [rows, setRows] = useState<Pic[] | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const [form, setForm] = useState({ ntp_code: "", name: "", marker_type: "hazard" });
  const [image, setImage] = useState<File | null>(null);
  const [tick, setTick] = useState(0);

  const load = useCallback(() => {
    api<{ data: Pic[] }>("/internal/catalogs/map-pictograms").then((r) => { setRows(r.data); setError(null); }).catch((e) => setError(errText(e, "No pudimos cargar la biblioteca.")));
  }, []);
  useEffect(load, [load]);

  const run = async (fn: () => Promise<string>) => {
    setBusy(true);
    try { onChanged(await fn()); load(); setTick((t) => t + 1); } catch (e) { setError(errText(e, "No se pudo guardar.")); } finally { setBusy(false); }
  };
  const covered = new Set((rows ?? []).filter((p) => p.is_active && p.has_image).map((p) => p.marker_type));

  return (
    <div className="space-y-4">
      <section className={box}>
        <h2 className="font-display text-base font-semibold">Pictogramas del mapa de riesgos (NTP 399.010-1)</h2>
        <p className="text-muted">Biblioteca controlada: los marcadores de un tipo eligen solo de aquí cuando ese tipo tiene pictogramas activos con imagen. Los tipos sin pictogramas siguen con los del sistema, marcados como provisionales.</p>
        <p className="text-xs text-muted">Tipos con biblioteca: {covered.size === 0 ? "ninguno todavía" : [...covered].map((t) => TYPES[t] ?? t).join(", ")}.</p>
        {error && <p className="text-bad">{error}</p>}
        {canEdit && (
          <div className="flex flex-wrap items-end gap-2">
            <label className="flex flex-col gap-1 text-xs font-semibold text-muted">Código NTP
              <input className="input h-9 w-32" value={form.ntp_code} onChange={(e) => setForm({ ...form, ntp_code: e.target.value })} /></label>
            <label className="flex min-w-[12rem] flex-1 flex-col gap-1 text-xs font-semibold text-muted">Nombre
              <input className="input h-9" value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} /></label>
            <label className="flex flex-col gap-1 text-xs font-semibold text-muted">Tipo de marcador
              <select className="input h-9" value={form.marker_type} onChange={(e) => setForm({ ...form, marker_type: e.target.value })}>
                {Object.entries(TYPES).map(([k, v]) => <option key={k} value={k}>{v}</option>)}
              </select></label>
            <label className="flex flex-col gap-1 text-xs font-semibold text-muted">Imagen (PNG, JPG o WEBP)
              <input key={tick} type="file" accept="image/png,image/jpeg,image/webp" className="text-xs" onChange={(e) => setImage(e.target.files?.[0] ?? null)} /></label>
            <button type="button" className={primary} disabled={busy || !form.ntp_code.trim() || !form.name.trim()}
              onClick={() => run(async () => { await send(null, form, image); setForm({ ntp_code: "", name: "", marker_type: form.marker_type }); setImage(null); return "Pictograma agregado a la biblioteca."; })}>
              Agregar
            </button>
          </div>
        )}
      </section>

      <section className={box}>
        {!rows ? <p className="text-muted">Cargando…</p> : rows.length === 0 ? <p className="text-muted">La biblioteca está vacía: las empresas usan los pictogramas provisionales del sistema.</p> : (
          <table className="w-full text-left">
            <thead className="text-xs text-muted"><tr><th className="py-1">Imagen</th><th>Código NTP</th><th>Nombre</th><th>Tipo</th><th>Estado</th><th /></tr></thead>
            <tbody className="divide-y divide-line">
              {rows.map((p) => (
                <tr key={p.id}>
                  <td className="py-1.5">{p.has_image ? <Preview key={`${p.id}${tick}`} id={p.id} /> : <span className="text-xs text-amber-ink">Sin imagen</span>}</td>
                  <td className="font-semibold">{p.ntp_code}</td>
                  <td>{p.name}</td>
                  <td>{TYPES[p.marker_type] ?? p.marker_type}</td>
                  <td>{p.is_active ? "Activo" : "Inactivo"}</td>
                  <td className="space-x-2 text-right">
                    {canEdit && (
                      <>
                        <label className={`${secondary} cursor-pointer`}>
                          {p.has_image ? "Cambiar imagen" : "Subir imagen"}
                          <input type="file" accept="image/png,image/jpeg,image/webp" className="hidden"
                            onChange={(e) => { const f = e.target.files?.[0]; if (f) void run(async () => { await send(p.id, {}, f); return "Imagen del pictograma guardada."; }); e.target.value = ""; }} />
                        </label>
                        <button type="button" className={secondary} disabled={busy}
                          onClick={() => run(async () => { await send(p.id, { is_active: p.is_active ? "0" : "1" }, null); return p.is_active ? "Pictograma desactivado." : "Pictograma activado."; })}>
                          {p.is_active ? "Desactivar" : "Activar"}
                        </button>
                      </>
                    )}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        )}
      </section>
    </div>
  );
}
