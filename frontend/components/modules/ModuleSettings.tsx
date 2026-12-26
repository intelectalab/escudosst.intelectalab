"use client";

// Ajustes de la empresa para datos que la ficha deja a su criterio (GET/PUT /company-settings): sin valor, el sistema hace
// lo que dice la ayuda de cada ajuste. Solo los cambia el rol con permiso y cada cambio queda en la bitácora.
// En Grupos vulnerables, además, los puestos con trabajos de la lista oficial de trabajos prohibidos para menores.

import { useEffect, useState } from "react";
import { Icon } from "@/components/ui/Icon";
import { api, ApiError } from "@/lib/api";

type Setting = { key: string; type: "boolean" | "integer" | "list" | "kpi_list" | "kpi_target" | "choice" | "user"; label: string; help: string; unit: string | null; group?: string | null;
  general?: number | boolean | string | null; min: number | null; max: number | null; can_edit: boolean; value: unknown; options?: { code: string; name: string }[]; direction?: string };

const SETTINGS_MODULES = ["PAS", "ISO", "AMB", "RVD", "OBS", "RIS", "FIR", "USR", "VTA", "PCA", "AUL", "CAP", "NOT"];

const errText = (e: unknown, fallback: string) =>
  e instanceof ApiError ? Object.values(e.errors ?? {})[0]?.[0] ?? e.detail ?? e.title : fallback;

function SettingRow({ s, onSaved }: { s: Setting; onSaved: () => void }) {
  const initial = (): string => {
    if (s.value === null || s.value === undefined) return "";
    if (s.type === "list") return (s.value as string[]).join("\n");
    if (s.type === "integer" || s.type === "choice" || s.type === "user") return String(s.value);
    return "";
  };
  const [text, setText] = useState(initial);
  const [bool, setBool] = useState<boolean | null>(s.type === "boolean" ? (s.value as boolean | null) : null);
  const [kpis, setKpis] = useState<string[]>(s.type === "kpi_list" ? ((s.value as string[] | null) ?? []) : []);
  const target = s.type === "kpi_target" ? (s.value as { green: number; amber: number | null } | null) : null;
  const [green, setGreen] = useState(target ? String(target.green) : "");
  const [amber, setAmber] = useState(target?.amber != null ? String(target.amber) : "");
  const [msg, setMsg] = useState<{ ok: boolean; text: string } | null>(null);

  const save = async (clear = false) => {
    let value: unknown = null;
    if (!clear) {
      if (s.type === "boolean") value = bool;
      else if (s.type === "choice" || s.type === "user") value = text === "" ? null : text;
      else if (s.type === "integer") value = text.trim() === "" ? null : Number(text);
      else if (s.type === "list") value = text.split("\n").map((x) => x.trim()).filter(Boolean);
      else if (s.type === "kpi_list") value = kpis;
      else value = green.trim() === "" ? null : { green: Number(green), amber: amber.trim() === "" ? null : Number(amber) };
    }
    try {
      await api(`/company-settings/${encodeURIComponent(s.key)}`, { method: "PUT", withCompany: true, body: { value } });
      setMsg({ ok: true, text: "Guardado." });
      onSaved();
    } catch (e) {
      setMsg({ ok: false, text: errText(e, "No se pudo guardar.") });
    }
  };
  const ro = !s.can_edit;
  const general = typeof s.general === "boolean" ? (s.general ? "Sí" : "No") : s.type === "choice" ? s.options?.find((o) => o.code === s.general)?.name ?? "" : `${s.general} ${s.unit ?? ""}`.trim();

  return (
    <div className={`space-y-2 rounded-xl border border-line p-4 ${s.type === "kpi_list" ? "md:col-span-2" : ""}`}>
      <p className="font-semibold">{s.label}</p>
      <p className="text-xs text-muted">{s.help}</p>
      {s.type === "boolean" && (
        <select className="input w-auto min-w-40" aria-label={s.label} disabled={ro} title={ro ? "Solo lectura" : undefined} value={bool === null ? "" : bool ? "1" : "0"} onChange={(e) => setBool(e.target.value === "" ? null : e.target.value === "1")}>
          <option value="">Sin definir (lo que dice la ayuda)</option>
          <option value="1">Sí</option>
          <option value="0">No</option>
        </select>
      )}
      {(s.type === "choice" || s.type === "user") && (
        <select className="input w-full" aria-label={s.label} disabled={ro} value={text} onChange={(e) => setText(e.target.value)}>
          <option value="">{s.type === "user" ? "Sin elegir" : "Usar el valor general"}</option>
          {(s.options ?? []).map((o) => <option key={o.code} value={o.code}>{o.name}</option>)}
        </select>
      )}
      {s.type === "integer" && (
        <label className="flex items-center gap-2">
          <input className="input w-28" type="number" aria-label={s.label} placeholder={s.general != null ? String(s.general) : undefined} min={s.min ?? undefined} max={s.max ?? undefined} disabled={ro} value={text} onChange={(e) => setText(e.target.value)} />
          {s.unit && <span className="text-muted">{s.unit}</span>}
        </label>
      )}
      {s.general != null && (
        <p className="text-xs text-muted">
          {s.value == null ? `Hoy usas el valor general de EscudoSST: ${general}.` : `Este valor es de tu empresa. El general de EscudoSST es: ${general}; con «Quitar valor» vuelves a él.`}
        </p>
      )}
      {s.type === "list" && (
        <textarea className="input min-h-24 w-full" disabled={ro} placeholder="Una por línea" value={text} onChange={(e) => setText(e.target.value)} />
      )}
      {s.type === "kpi_list" && (
        <div className="grid gap-1 sm:grid-cols-2">
          {(s.options ?? []).map((o) => (
            <label key={o.code} className="flex items-center gap-2">
              <input type="checkbox" disabled={ro} checked={kpis.includes(o.code)}
                onChange={(e) => setKpis(e.target.checked ? [...kpis, o.code] : kpis.filter((k) => k !== o.code))} />
              {o.name}
            </label>
          ))}
        </div>
      )}
      {s.type === "kpi_target" && (
        <div className="flex flex-wrap items-center gap-2">
          <label className="flex items-center gap-1">Verde {s.direction === "lower_better" ? "hasta" : "desde"}
            <input className="input w-24" type="number" disabled={ro} value={green} onChange={(e) => setGreen(e.target.value)} /></label>
          <label className="flex items-center gap-1">Ámbar {s.direction === "lower_better" ? "hasta" : "desde"}
            <input className="input w-24" type="number" disabled={ro} value={amber} onChange={(e) => setAmber(e.target.value)} /></label>
        </div>
      )}
      {!ro && (
        <div className="flex gap-2">
          <button type="button" className="rounded-lg bg-brand px-3 py-1.5 text-sm font-semibold text-white disabled:opacity-50" onClick={() => void save()}>Guardar</button>
          <button type="button" className="rounded-lg border border-line bg-surface px-3 py-1.5 text-sm font-semibold hover:border-brand" onClick={() => void save(true)}>Quitar valor</button>
        </div>
      )}
      {ro && (
        <p className="flex items-center gap-1.5 text-xs text-muted">
          <Icon name="lock" size={13} /> Solo lectura: lo cambia quien tiene permiso para editar este módulo (por ejemplo, el Jefe SST).
        </p>
      )}
      {msg && <p className={msg.ok ? "text-ok" : "text-bad"}>{msg.text}</p>}
    </div>
  );
}

type MinorJobs = { jobs: { id: string; description: string; legal_reference: string | null; to_confirm: boolean }[];
  marks: { id: string; position_id: string; position: string; job_id: string; job: string; notes: string | null }[]; can_edit: boolean };

function VulMinorJobs() {
  const [data, setData] = useState<MinorJobs | null>(null);
  const [positions, setPositions] = useState<{ id: string; label: string }[]>([]);
  const [form, setForm] = useState({ position_id: "", job_id: "" });
  const [msg, setMsg] = useState<{ ok: boolean; text: string } | null>(null);
  const load = () => api<{ data: MinorJobs }>("/vul/minor-jobs", { withCompany: true }).then((r) => setData(r.data)).catch(() => setData(null));
  useEffect(() => {
    void load();
    api<{ data: { id: string; label: string }[] }>("/records/VUL/work_adjustments/options/new_position_id", { withCompany: true })
      .then((r) => setPositions(r.data)).catch(() => setPositions([]));
  }, []);
  if (!data) return <p className="text-sm text-muted">Tu rol no ve estos ajustes.</p>;
  const mark = async () => {
    try {
      await api("/vul/minor-jobs/marks", { method: "POST", withCompany: true, body: form });
      setMsg({ ok: true, text: "Puesto marcado." });
      setForm({ position_id: "", job_id: "" });
      void load();
    } catch (e) { setMsg({ ok: false, text: errText(e, "No se pudo marcar.") }); }
  };
  const unmark = async (id: string) => {
    try { await api(`/vul/minor-jobs/marks/${id}`, { method: "DELETE", withCompany: true }); void load(); }
    catch (e) { setMsg({ ok: false, text: errText(e, "No se pudo quitar.") }); }
  };

  return (
    <section className="space-y-2 rounded-xl border border-line bg-surface p-4 text-sm">
      <p className="font-semibold">Puestos con trabajos prohibidos para menores</p>
      <p className="text-xs text-muted">La lista oficial la mantiene la plataforma. Un menor de edad no se asigna a un puesto marcado.</p>
      {data.jobs.length === 0 && <p className="text-muted">La plataforma aún no cargó la lista oficial.</p>}
      {data.marks.length > 0 && (
        <ul className="space-y-1">
          {data.marks.map((m) => (
            <li key={m.id} className="flex items-center justify-between gap-2">
              <span>{m.position}: {m.job}</span>
              {data.can_edit && <button type="button" className="rounded-lg border border-line bg-surface px-3 py-1.5 text-sm font-semibold hover:border-brand" onClick={() => void unmark(m.id)}>Quitar</button>}
            </li>
          ))}
        </ul>
      )}
      {data.can_edit && data.jobs.length > 0 && (
        <div className="flex flex-wrap gap-2">
          <select className="input" value={form.position_id} onChange={(e) => setForm({ ...form, position_id: e.target.value })}>
            <option value="">Puesto…</option>
            {positions.map((p) => <option key={p.id} value={p.id}>{p.label}</option>)}
          </select>
          <select className="input" value={form.job_id} onChange={(e) => setForm({ ...form, job_id: e.target.value })}>
            <option value="">Trabajo prohibido…</option>
            {data.jobs.map((j) => <option key={j.id} value={j.id}>{j.description}{j.to_confirm ? " (por confirmar)" : ""}</option>)}
          </select>
          <button type="button" className="rounded-lg bg-brand px-3 py-1.5 text-sm font-semibold text-white disabled:opacity-50" disabled={!form.position_id || !form.job_id} onClick={() => void mark()}>Marcar</button>
        </div>
      )}
      {msg && <p className={msg.ok ? "text-ok" : "text-bad"}>{msg.text}</p>}
    </section>
  );
}

/** Ajustes que la empresa y el rol pueden ver en el módulo; el botón solo sale si hay alguno. */
export function useModuleSettings(code: string) {
  const [rows, setRows] = useState<Setting[]>([]);
  const reload = () => {
    if (SETTINGS_MODULES.includes(code)) api<{ data: Setting[] }>(`/company-settings/${code}`, { withCompany: true }).then((r) => setRows(r.data)).catch(() => setRows([]));
  };
  useEffect(reload, [code]);
  return { rows, reload, available: rows.length > 0 || code === "VUL" };
}

export function ModuleSettings({ code, rows, reload }: { code: string; rows: Setting[]; reload: () => void }) {
  return (
    <div className="space-y-4">
      {code === "VUL" && <VulMinorJobs />}
      {rows.length > 0 && (
        <div className="space-y-6">
          {[...new Set(rows.map((s) => s.group ?? ""))].map((g) => (
            <section key={g} className="space-y-3">
              {(g || rows.some((s) => s.group)) && <h3 className="font-semibold">{g || "Otros ajustes"}</h3>}
              <div className="grid items-start gap-4 text-sm md:grid-cols-2">
                {rows.filter((s) => (s.group ?? "") === g).map((s) => <SettingRow key={`${s.key}:${JSON.stringify(s.value)}`} s={s} onSaved={reload} />)}
              </div>
            </section>
          ))}
        </div>
      )}
    </div>
  );
}
