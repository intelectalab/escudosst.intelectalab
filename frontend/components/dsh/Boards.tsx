"use client";

// Tableros de indicadores (M-DSH): editor en ventana emergente con vista previa en vivo.
// Cada empresa elige qué indicadores ver en cada tablero, para qué rol y cómo se muestra cada uno (tarjeta, línea, barras o semáforo).

import { confirmDialog } from "@/components/ui/Dialogs";
import { useCallback, useEffect, useState } from "react";
import { api, type ApiError } from "@/lib/api";
import { Modal } from "@/components/ui/Modal";
import { Icon } from "@/components/ui/Icon";
import { ScrollSelect } from "@/components/ui/ScrollSelect";
import type { Widget } from "./BoardCharts";

export type Board = { id: string; name: string; audience_role: string | null; is_default: boolean; kpis: string[]; widgets?: Widget[]; mine: boolean };
const TYPES: [Widget["type"], string][] = [
  ["card", "Tarjeta"],
  ["line", "Línea"],
  ["bar", "Barras"],
  ["traffic_light", "Semáforo"],
];
export type BoardsData = { boards: Board[]; can_edit: boolean; role: string; kpis: { code: string; name: string }[] };
const ROLES: Record<string, string> = {
  sst_manager: "Jefe SST",
  sst_supervisor: "Supervisor SST",
  management: "Gerencia",
  committee_member: "Comité SST",
  area_lead: "Jefe de área",
  hr: "Recursos Humanos",
};

export type LiveKpiSample = {
  code: string;
  name: string;
  label?: string;
  value?: number | null;
  unit?: string;
  color?: "green" | "amber" | "red" | null;
};

export function useBoards() {
  const [data, setData] = useState<BoardsData | null>(null);
  const reload = useCallback(() => api<{ data: BoardsData }>("/dsh/boards", { withCompany: true }).then((r) => setData(r.data)).catch(() => setData(null)), []);
  useEffect(() => { void reload(); }, [reload]);
  return { data, reload };
}

type Draft = { id: string; name: string; role: string; kpis: string[]; types: Record<string, Widget["type"]>; isDefault?: boolean };

function fromBoard(b: Board): Draft {
  return {
    id: b.id,
    name: b.name,
    role: b.audience_role ?? "",
    kpis: [...b.kpis],
    types: Object.fromEntries((b.widgets ?? []).map((w) => [w.code, w.type])),
    isDefault: b.is_default,
  };
}

export function BoardEditorModal({
  data,
  liveKpis,
  onClose,
  onSaved,
}: {
  data: BoardsData;
  liveKpis: LiveKpiSample[];
  onClose: () => void;
  onSaved: () => void;
}) {
  const [f, setF] = useState<Draft>(() => (data.boards[0] ? fromBoard(data.boards[0]) : { id: "", name: "", role: "", kpis: [], types: {} }));
  const [saving, setSaving] = useState(false);
  const [msg, setMsg] = useState<string | null>(null);

  const err = (e: unknown) => {
    const x = e as ApiError;
    setMsg(x.errors ? Object.values(x.errors).flat()[0] : (x.detail ?? x.title ?? "No se pudo guardar."));
  };

  const save = async () => {
    setMsg(null);
    setSaving(true);
    try {
      await api("/dsh/boards", {
        method: "POST",
        withCompany: true,
        body: {
          id: f.id || null,
          name: f.name.trim(),
          audience_role: f.role || null,
          kpi_codes: f.kpis,
          widget_types: Object.fromEntries(f.kpis.map((k) => [k, f.types[k] ?? "card"])),
        },
      });
      onSaved();
      onClose();
    } catch (e) {
      err(e);
    } finally {
      setSaving(false);
    }
  };

  const remove = async (id: string) => {
    if (!await confirmDialog("¿Quitar este tablero personalizado?")) return;
    setMsg(null);
    setSaving(true);
    try {
      await api(`/dsh/boards/${id}`, { method: "DELETE", withCompany: true });
      onSaved();
      const next = data.boards.find((b) => b.id !== id);
      setF(next ? fromBoard(next) : { id: "", name: "", role: "", kpis: [], types: {} });
    } catch (e) {
      err(e);
    } finally {
      setSaving(false);
    }
  };

  const move = (i: number, d: number) =>
    setF((prev) => ({
      ...prev,
      kpis: prev.kpis.map((k, j) => (j === i ? prev.kpis[i + d] : j === i + d ? prev.kpis[i] : k)),
    }));

  const toggleKpi = (code: string) =>
    setF((prev) => ({
      ...prev,
      kpis: prev.kpis.includes(code) ? prev.kpis.filter((x) => x !== code) : [...prev.kpis, code],
    }));

  const roleOptions = [
    { value: "", label: "Todos los roles" },
    ...Object.entries(ROLES).map(([value, label]) => ({ value, label })),
  ];

  const kpiMeta = (code: string) => {
    const live = liveKpis.find((x) => x.code === code);
    const base = data.kpis.find((x) => x.code === code);
    return {
      code,
      name: live?.name ?? base?.name ?? code,
      label: live?.label ?? "78 %",
      value: live?.value ?? 78,
      unit: live?.unit ?? "%",
      color: live?.color ?? "amber",
    };
  };

  const chartWidgets = f.kpis.filter((c) => (f.types[c] ?? "card") !== "card");
  const cardWidgets = f.kpis.filter((c) => (f.types[c] ?? "card") === "card");

  return (
    <Modal
      title="Personalizar tableros"
      subtitle="Elige qué indicadores ve cada rol y cómo se muestran, con vista previa en tiempo real."
      icon="chart"
      size="xl"
      onClose={onClose}
      footer={
        <div className="flex w-full flex-wrap items-center justify-between gap-2">
          <div>
            {f.id && !f.isDefault && (
              <button type="button" disabled={saving} onClick={() => void remove(f.id)} className="rounded-lg border border-bad/40 px-3 py-2 text-sm font-semibold text-bad hover:bg-bad-soft disabled:opacity-50">
                Quitar tablero
              </button>
            )}
          </div>
          <div className="flex items-center gap-2">
            <button type="button" onClick={onClose} className="rounded-lg border border-line px-4 py-2 text-sm font-semibold hover:bg-bg">
              Cancelar
            </button>
            <button
              type="button"
              disabled={saving || !f.name.trim() || f.kpis.length === 0}
              onClick={() => void save()}
              className="rounded-lg bg-brand px-4 py-2 text-sm font-semibold text-white hover:bg-brand-strong disabled:opacity-50"
            >
              {saving ? "Guardando…" : "Guardar tablero"}
            </button>
          </div>
        </div>
      }
    >
      <div className="space-y-4">
        {/* Selector de tableros existentes o nuevo */}
        <div className="flex flex-wrap items-center gap-2 border-b border-line pb-3">
          {data.boards.map((b) => {
            const active = f.id === b.id;
            return (
              <button
                key={b.id}
                type="button"
                onClick={() => { setMsg(null); setF(fromBoard(b)); }}
                className={`inline-flex items-center gap-1.5 rounded-full border px-3 py-1.5 text-xs font-semibold transition ${
                  active ? "border-brand bg-brand text-white" : "border-line bg-surface text-fg hover:border-brand/60"
                }`}
              >
                <span>{b.name}</span>
                <span className={`rounded-full px-1.5 py-0.5 text-[10px] ${active ? "bg-white/20 text-white" : "bg-bg text-muted"}`}>{b.kpis.length}</span>
              </button>
            );
          })}
          <button
            type="button"
            onClick={() => { setMsg(null); setF({ id: "", name: "", role: "", kpis: [], types: {} }); }}
            className={`inline-flex items-center gap-1 rounded-full border border-dashed px-3 py-1.5 text-xs font-semibold transition ${
              !f.id ? "border-brand bg-brand-soft text-brand-strong" : "border-line text-brand hover:border-brand"
            }`}
          >
            <Icon name="plus" size={13} /> Nuevo tablero
          </button>
        </div>

        {msg && <p role="alert" className="rounded-lg bg-bad-soft px-3 py-2 text-sm text-bad">{msg}</p>}

        {/* Dos columnas: izquierda configuración, derecha vista previa en vivo */}
        <div className="grid gap-5 lg:grid-cols-[minmax(0,1.05fr)_minmax(0,1fr)]">
          <div className="space-y-4">
            <div className="grid gap-3 sm:grid-cols-2">
              <label className="block text-xs font-semibold text-muted">
                Nombre del tablero
                <input
                  className="input mt-1"
                  placeholder="Ej.: Tablero semanal SST"
                  value={f.name}
                  onChange={(e) => setF({ ...f, name: e.target.value })}
                />
              </label>
              <div className="text-xs font-semibold text-muted">
                <span className="mb-1 block">Rol destinatario</span>
                <ScrollSelect
                  value={f.role}
                  options={roleOptions}
                  onChange={(v) => setF({ ...f, role: v })}
                  ariaLabel="Rol del tablero"
                  className="w-full"
                  searchable={false}
                />
              </div>
            </div>

            <div>
              <p className="mb-1.5 text-xs font-semibold text-muted">1. Marca los indicadores que incluirá este tablero</p>
              <ul className="grid max-h-44 gap-1.5 overflow-y-auto rounded-xl border border-line bg-bg/50 p-2.5 text-xs sm:grid-cols-2">
                {data.kpis.map((k) => {
                  const on = f.kpis.includes(k.code);
                  return (
                    <li key={k.code}>
                      <label className={`flex cursor-pointer items-center gap-2 rounded-lg px-2 py-1.5 transition ${on ? "bg-brand-soft/60 font-semibold text-fg" : "hover:bg-surface"}`}>
                        <input type="checkbox" className="accent-[var(--brand)]" checked={on} onChange={() => toggleKpi(k.code)} />
                        <span className="truncate">{k.name}</span>
                      </label>
                    </li>
                  );
                })}
              </ul>
            </div>

            <div>
              <p className="mb-1.5 text-xs font-semibold text-muted">2. Orden y tipo visual de cada indicador ({f.kpis.length})</p>
              {f.kpis.length === 0 ? (
                <p className="rounded-xl border border-dashed border-line p-4 text-center text-xs text-muted">Marca al menos un indicador arriba para ver la vista previa.</p>
              ) : (
                <ol className="max-h-56 space-y-1.5 overflow-y-auto pr-1 text-xs">
                  {f.kpis.map((c, i) => {
                    const name = data.kpis.find((k) => k.code === c)?.name ?? c;
                    const t = f.types[c] ?? "card";
                    return (
                      <li key={c} className="flex flex-wrap items-center gap-2 rounded-lg border border-line bg-surface px-2.5 py-1.5">
                        <span className="w-5 text-muted">{i + 1}.</span>
                        <span className="min-w-0 flex-1 truncate font-medium">{name}</span>
                        <div className="inline-flex overflow-hidden rounded-md border border-line text-[11px]">
                          {TYPES.map(([tv, tl]) => (
                            <button
                              key={tv}
                              type="button"
                              onClick={() => setF({ ...f, types: { ...f.types, [c]: tv } })}
                              className={`px-2 py-1 font-semibold transition ${t === tv ? "bg-brand text-white" : "bg-surface text-muted hover:bg-bg"}`}
                            >
                              {tl}
                            </button>
                          ))}
                        </div>
                        <div className="flex gap-1">
                          <button type="button" disabled={i === 0} title="Subir" onClick={() => move(i, -1)} className="rounded border border-line px-1.5 py-0.5 hover:bg-bg disabled:opacity-30">↑</button>
                          <button type="button" disabled={i === f.kpis.length - 1} title="Bajar" onClick={() => move(i, 1)} className="rounded border border-line px-1.5 py-0.5 hover:bg-bg disabled:opacity-30">↓</button>
                        </div>
                      </li>
                    );
                  })}
                </ol>
              )}
            </div>
          </div>

          {/* Vista previa en vivo */}
          <div className="flex flex-col rounded-2xl border border-line bg-bg/60 p-4">
            <div className="mb-3 flex items-center justify-between gap-2">
              <div>
                <p className="text-[11px] font-bold uppercase tracking-wide text-brand">Vista previa en vivo</p>
                <p className="font-display text-sm font-semibold">{f.name.trim() || "Nombre del tablero"}</p>
              </div>
              <span className="rounded-full bg-surface px-2.5 py-0.5 text-[11px] font-semibold text-muted border border-line">
                {f.role ? ROLES[f.role] ?? f.role : "Todos los roles"}
              </span>
            </div>

            {f.kpis.length === 0 ? (
              <div className="flex flex-1 flex-col items-center justify-center rounded-xl border border-dashed border-line bg-surface/60 p-8 text-center text-xs text-muted">
                <Icon name="chart" size={24} className="mb-2 opacity-50" />
                Activa indicadores a la izquierda y cambia entre <b>Tarjeta, Línea, Barras o Semáforo</b> para ver aquí cómo quedará tu tablero.
              </div>
            ) : (
              <div className="max-h-[26rem] space-y-3 overflow-y-auto pr-1">
                {chartWidgets.length > 0 && (
                  <div className="grid gap-2.5 sm:grid-cols-2">
                    {chartWidgets.map((code) => {
                      const m = kpiMeta(code);
                      const t = f.types[code] ?? "line";
                      return <PreviewChart key={code} name={m.name} label={m.label} color={m.color} type={t} />;
                    })}
                  </div>
                )}
                {cardWidgets.length > 0 && (
                  <div className="grid grid-cols-2 gap-2">
                    {cardWidgets.map((code) => {
                      const m = kpiMeta(code);
                      const edge = m.color === "green" ? "border-l-ok" : m.color === "red" ? "border-l-bad" : "border-l-amber-ink";
                      const txt = m.color === "green" ? "text-ok" : m.color === "red" ? "text-bad" : "text-amber-ink";
                      const bar = m.color === "green" ? "bg-ok" : m.color === "red" ? "bg-bad" : "bg-[#F4B90F]";
                      const pct = m.unit === "%" && typeof m.value === "number" ? Math.max(8, Math.min(100, m.value)) : null;
                      return (
                        <div key={code} className={`rounded-xl border border-line border-l-4 bg-surface p-2.5 ${edge}`}>
                          <p className="line-clamp-2 text-[11px] font-semibold leading-tight">{m.name}</p>
                          <p className={`mt-1 font-display text-xl font-bold ${txt}`}>{m.label}</p>
                          {pct !== null && (
                            <div className="mt-1.5 h-1.5 overflow-hidden rounded-full bg-bg">
                              <div className={`h-full rounded-full ${bar}`} style={{ width: `${pct}%` }} />
                            </div>
                          )}
                        </div>
                      );
                    })}
                  </div>
                )}
              </div>
            )}
          </div>
        </div>
      </div>
    </Modal>
  );
}

function PreviewChart({ name, label, color, type }: { name: string; label: string; color: string | null | undefined; type: Widget["type"] }) {
  const fill = color === "green" ? "var(--ok)" : color === "red" ? "var(--bad)" : "var(--brand)";
  const dot = color === "green" ? "bg-ok" : color === "red" ? "bg-bad" : "bg-[#F4B90F]";
  const sample = [38, 52, 48, 66, 72, 84];
  return (
    <div className="rounded-xl border border-line bg-surface p-3">
      <div className="mb-2 flex items-start justify-between gap-2">
        <p className="line-clamp-1 text-xs font-semibold">{name}</p>
        <span className="shrink-0 rounded bg-bg px-1.5 py-0.5 text-[10px] font-semibold text-muted">
          {type === "line" ? "Línea" : type === "bar" ? "Barras" : "Semáforo"}
        </span>
      </div>
      {type === "traffic_light" ? (
        <div className="space-y-2">
          <div className="flex items-center gap-2.5">
            <span className={`h-7 w-7 rounded-full ${dot}`} />
            <div>
              <p className="font-display text-lg font-bold leading-none">{label}</p>
              <p className="text-[10px] text-muted">Estado actual por mes</p>
            </div>
          </div>
          <div className="flex justify-between gap-1">
            {["Jul", "Ago", "Set", "Oct", "Nov", "Dic"].map((m, i) => (
              <span key={m} className="flex flex-col items-center gap-0.5 text-[9px] text-muted">
                <span className={`h-2.5 w-2.5 rounded-full ${i === 5 ? dot : i >= 3 ? "bg-[#F4B90F]" : "bg-ok"}`} />
                {m}
              </span>
            ))}
          </div>
        </div>
      ) : type === "bar" ? (
        <div className="flex h-20 items-end gap-1.5 pt-2">
          {sample.map((v, i) => (
            <div key={i} className="flex h-full flex-1 flex-col items-center justify-end gap-0.5">
              <div className="w-full rounded-t" style={{ height: `${v}%`, backgroundColor: fill, opacity: i === 5 ? 0.65 : 1 }} />
              <span className="text-[9px] text-muted">{["Jul", "Ago", "Set", "Oct", "Nov", "Dic"][i]}</span>
            </div>
          ))}
        </div>
      ) : (
        <svg viewBox="0 0 180 70" className="h-20 w-full">
          <line x1="8" x2="172" y1="56" y2="56" stroke="var(--line)" />
          <polyline fill="none" stroke={fill} strokeWidth="2.2" points={sample.map((v, i) => `${14 + i * 30},${58 - v * 0.55}`).join(" ")} />
          {sample.map((v, i) => (
            <circle key={i} cx={14 + i * 30} cy={58 - v * 0.55} r="3" fill={fill} />
          ))}
        </svg>
      )}
    </div>
  );
}
