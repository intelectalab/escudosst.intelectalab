"use client";

// Catálogo de indicadores de la empresa (M-DSH, SCR-DSH-03 y SCR-DSH-04): qué mide cada uno, cómo se calcula, en qué estado está
// y desde qué valor se pinta verde o ámbar. Los cambios valen solo para esta empresa.

import { useEffect, useMemo, useState } from "react";
import { api, type ApiError } from "@/lib/api";
import { Modal } from "@/components/ui/Modal";
import { Icon } from "@/components/ui/Icon";
import { ScrollSelect } from "@/components/ui/ScrollSelect";
import { GRANULARITY, STATES, goalText, stateText, type CatalogItem, type CatalogState } from "@/lib/kpiCatalog";

type Data = { items: CatalogItem[]; can_edit: boolean; can_create: boolean };
type Form = { green: string; amber: string; is_active: boolean };

const num = (v: string) => (v.trim() === "" ? null : Number(v.replace(",", ".")));
const errorOf = (e: unknown) => {
  const x = e as ApiError;
  return x.errors ? Object.values(x.errors).flat()[0] : (x.detail ?? x.title ?? "No se pudo guardar.");
};

export function KpiCatalogModal({ onClose, onChanged }: { onClose: () => void; onChanged: () => void }) {
  const [data, setData] = useState<Data | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [q, setQ] = useState("");
  const [state, setState] = useState<CatalogState | "">("");
  const [open, setOpen] = useState<string | null>(null);
  const [f, setF] = useState<Form>({ green: "", amber: "", is_active: true });
  const [creating, setCreating] = useState<{ name: string; base: string; green: string; amber: string } | null>(null);
  const [busy, setBusy] = useState(false);
  const [msg, setMsg] = useState<string | null>(null);

  useEffect(() => {
    api<{ data: Data }>("/dsh/catalog", { withCompany: true }).then((r) => setData(r.data)).catch((e) => setError(errorOf(e)));
  }, []);

  const groups = useMemo(() => {
    const text = q.trim().toLowerCase();
    const out = new Map<string, CatalogItem[]>();
    for (const k of data?.items ?? []) {
      if ((state && k.state !== state) || (text && !`${k.name} ${k.module_name ?? ""} ${k.formula ?? ""}`.toLowerCase().includes(text))) continue;
      const g = k.module_name ?? "Otros";
      out.set(g, [...(out.get(g) ?? []), k]);
    }
    return [...out];
  }, [data, q, state]);

  const send = async (path: string, method: "PUT" | "POST", body: object, after: () => void) => {
    setBusy(true);
    setMsg(null);
    try {
      setData((await api<{ data: Data }>(path, { method, withCompany: true, body })).data);
      after();
      onChanged();
    } catch (e) {
      setMsg(errorOf(e));
    } finally {
      setBusy(false);
    }
  };

  const edit = (k: CatalogItem) => {
    setMsg(null);
    setCreating(null);
    setOpen(open === k.code ? null : k.code);
    setF({ green: k.green === null ? "" : String(k.green), amber: k.amber === null ? "" : String(k.amber), is_active: k.is_active });
  };

  const count = (s: CatalogState) => data?.items.filter((k) => k.state === s).length ?? 0;

  return (
    <Modal title="Catálogo de indicadores" subtitle="Qué mide cada uno, cómo se calcula y desde qué valor cambia de color en tu empresa." icon="chart" size="xl" onClose={onClose}>
      {error && <p role="alert" className="rounded-lg bg-bad-soft px-3 py-2 text-sm text-bad">{error}</p>}
      {!data && !error && <p className="py-8 text-center text-sm text-muted">Cargando el catálogo…</p>}
      {data && (
        <div className="space-y-4">
          <div className="flex flex-wrap items-center gap-2">
            <input className="input min-w-[14rem] flex-1" type="search" placeholder="Buscar indicador o módulo" aria-label="Buscar indicador" value={q} onChange={(e) => setQ(e.target.value)} />
            <ScrollSelect ariaLabel="Estado" searchable={false} value={state} onChange={(v) => setState(v as CatalogState | "")} className="min-w-[13rem]"
              options={[{ value: "", label: `Todos los estados (${data.items.length})` }, ...(Object.keys(STATES) as CatalogState[]).filter((s) => count(s) > 0).map((s) => ({ value: s, label: `${STATES[s].label} (${count(s)})` }))]} />
            {data.can_create && !creating && (
              <button type="button" className="inline-flex h-10 items-center gap-1.5 rounded-lg border border-line px-3 text-sm font-semibold text-brand hover:border-brand"
                onClick={() => { setOpen(null); setMsg(null); setCreating({ name: "", base: "", green: "", amber: "" }); }}>
                <Icon name="plus" size={14} /> Indicador propio
              </button>
            )}
          </div>

          {creating && (
            <form className="space-y-3 rounded-xl border border-brand/40 bg-brand-soft/30 p-4" onSubmit={(e) => {
              e.preventDefault();
              void send("/dsh/catalog", "POST", { name: creating.name.trim(), base_code: creating.base, green: num(creating.green), amber: num(creating.amber) }, () => setCreating(null));
            }}>
              <p className="text-sm">Un indicador propio usa uno de los cálculos del catálogo, con el nombre y los colores que elijas. El original no cambia.</p>
              <div className="grid gap-3 sm:grid-cols-2">
                <label className="block text-xs font-semibold text-muted">Nombre
                  <input className="input mt-1" maxLength={150} value={creating.name} onChange={(e) => setCreating({ ...creating, name: e.target.value })} />
                </label>
                <div className="text-xs font-semibold text-muted"><span className="mb-1 block">Qué mide</span>
                  <ScrollSelect ariaLabel="Qué mide" value={creating.base} onChange={(v) => setCreating({ ...creating, base: v })} className="w-full"
                    options={[{ value: "", label: "Elige un cálculo" }, ...data.items.filter((k) => !k.custom && k.state !== "pending" && k.state !== "locked").map((k) => ({ value: k.code, label: k.name, sub: k.formula ?? undefined }))]} />
                </div>
              </div>
              <Thresholds green={creating.green} amber={creating.amber} item={data.items.find((k) => k.code === creating.base)} onChange={(v) => setCreating({ ...creating, ...v })} />
              {msg && <p role="alert" className="text-sm text-bad">{msg}</p>}
              <div className="flex justify-end gap-2">
                <button type="button" className="rounded-lg border border-line bg-surface px-4 py-2 text-sm font-semibold" onClick={() => setCreating(null)}>Cancelar</button>
                <button type="submit" disabled={busy || creating.name.trim().length < 3 || !creating.base} className="rounded-lg bg-brand px-4 py-2 text-sm font-semibold text-white disabled:opacity-50">{busy ? "Guardando…" : "Crear indicador"}</button>
              </div>
            </form>
          )}

          {groups.length === 0 && <p className="rounded-xl bg-bg px-4 py-3 text-sm text-muted">Ningún indicador coincide con la búsqueda.</p>}
          {groups.map(([group, items]) => (
            <section key={group} aria-label={group}>
              <h3 className="mb-1.5 text-sm font-semibold">{group}</h3>
              <ul className="divide-y divide-line rounded-xl border border-line">
                {items.map((k) => {
                  const editable = data.can_edit && k.state !== "locked" && k.state !== "pending";
                  return (
                    <li key={k.code} className="px-3 py-2.5 sm:px-4">
                      <div className="flex flex-wrap items-start gap-x-3 gap-y-1">
                        <div className="min-w-0 flex-1 basis-64">
                          <p className="text-sm font-semibold">{k.name}</p>
                          <p className="text-xs text-muted">{k.formula}</p>
                          <p className="mt-0.5 text-xs text-muted">
                            {[k.unit && `En ${k.unit}`, GRANULARITY[k.granularity], k.by_population && "distingue propios y contratistas", k.by_area && "se ve por área"].filter(Boolean).join(" · ")}
                          </p>
                          {k.goal && <p className="mt-0.5 text-xs">{goalText(k.goal)}</p>}
                          {stateText(k) && <p className="mt-1 text-xs text-amber-ink">{stateText(k)}</p>}
                        </div>
                        <div className="flex items-center gap-2">
                          {k.green !== null && <span className="text-xs text-muted">Verde {k.green}{k.amber !== null ? ` · ámbar ${k.amber}` : ""}</span>}
                          <span className={`rounded-full px-2 py-0.5 text-xs font-semibold ${STATES[k.state].chip}`}>{STATES[k.state].label}</span>
                          {editable && <button type="button" aria-expanded={open === k.code} aria-label={`Configurar ${k.name}`} onClick={() => edit(k)} className="rounded-lg border border-line px-2.5 py-1 text-xs font-semibold hover:border-brand">Configurar</button>}
                        </div>
                      </div>
                      {open === k.code && (
                        <form className="mt-3 space-y-3 rounded-lg bg-bg p-3" onSubmit={(e) => {
                          e.preventDefault();
                          void send(`/dsh/catalog/${k.code}`, "PUT", { green: num(f.green), amber: num(f.amber), is_active: f.is_active }, () => setOpen(null));
                        }}>
                          {k.direction === "target" ? <p className="text-sm text-muted">Es informativo: no lleva colores.</p> : <Thresholds green={f.green} amber={f.amber} item={k} onChange={(v) => setF({ ...f, ...v })} />}
                          <label className="flex items-start gap-2 text-sm">
                            <input type="checkbox" className="mt-1 accent-[var(--brand)]" checked={f.is_active} onChange={(e) => setF({ ...f, is_active: e.target.checked })} />
                            <span>Usar este indicador en mi empresa<span className="block text-xs text-muted">Si lo desactivas, sale de los tableros. Su historia se conserva.</span></span>
                          </label>
                          {msg && <p role="alert" className="text-sm text-bad">{msg}</p>}
                          <div className="flex justify-end gap-2">
                            <button type="button" className="rounded-lg border border-line bg-surface px-4 py-2 text-sm font-semibold" onClick={() => setOpen(null)}>Cancelar</button>
                            <button type="submit" disabled={busy} className="rounded-lg bg-brand px-4 py-2 text-sm font-semibold text-white disabled:opacity-50">{busy ? "Guardando…" : "Guardar"}</button>
                          </div>
                        </form>
                      )}
                    </li>
                  );
                })}
              </ul>
            </section>
          ))}
        </div>
      )}
    </Modal>
  );
}

function Thresholds({ green, amber, item, onChange }: { green: string; amber: string; item?: CatalogItem; onChange: (v: { green?: string; amber?: string }) => void }) {
  const unit = item?.unit ? ` (${item.unit})` : "";
  const word = item?.direction === "lower_better" ? "hasta" : "desde";
  return (
    <div className="space-y-1.5">
      <div className="grid gap-3 sm:grid-cols-2">
        <label className="block text-xs font-semibold text-muted">Verde {word}{unit}
          <input className="input mt-1" inputMode="decimal" value={green} onChange={(e) => onChange({ green: e.target.value })} />
        </label>
        <label className="block text-xs font-semibold text-muted">Ámbar {word}{unit}
          <input className="input mt-1" inputMode="decimal" value={amber} onChange={(e) => onChange({ amber: e.target.value })} />
        </label>
      </div>
      <p className="text-xs text-muted">{item?.main ? "Vacío: se usan los colores del catálogo, si los tiene." : "Vacío: se muestra el valor sin color."}</p>
    </div>
  );
}
