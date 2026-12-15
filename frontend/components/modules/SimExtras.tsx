"use client";

// M-SIM: calendario de simulacros por sede (SCR-SIM-01) con su estado y tiempo de evacuación, y brigadas por sede con líder,
// integrantes y el estado de capacitación de cada brigadista (SCR-SIM-04, RN-SIM-03).

import { useEffect, useMemo, useState } from "react";
import { api, type ApiError } from "@/lib/api";
import { Card } from "./Summary";

type CalDrill = { id: string; code: string | null; title: string; drill_type: string; status: string; result: string | null; site_id: string; site_name: string;
  on_date: string | null; evacuation_time_seconds: number | null; evacuation_target_seconds: number | null };
type Brigade = { id: string; name: string; brigade_type: string; status: string; site_id: string; site_name: string; leader: string | null;
  members: { worker_id: string; full_name: string; role: string; training: string | null; worker_active: boolean; trained: boolean }[] };

const MONTHS = ["Ene", "Feb", "Mar", "Abr", "May", "Jun", "Jul", "Ago", "Set", "Oct", "Nov", "Dic"];
const STATUS: Record<string, { label: string; cls: string }> = {
  planned: { label: "Planificado", cls: "bg-bg text-muted" },
  executed: { label: "Ejecutado", cls: "bg-amber-soft text-amber-ink" },
  evaluated: { label: "Evaluado", cls: "bg-ok-soft text-ok" },
  cancelled: { label: "Cancelado", cls: "bg-bad-soft text-bad line-through" },
};
const BRIGADE: Record<string, string> = { evacuation: "Evacuación", first_aid: "Primeros auxilios", firefighting: "Contra incendio", rescue: "Rescate", communications: "Comunicaciones", general: "General" };
const ROLE: Record<string, string> = { leader: "Líder", deputy: "Sublíder", member: "Integrante" };
const mmss = (s: number) => `${Math.floor(s / 60)}:${String(s % 60).padStart(2, "0")}`;

export function SimCalendar() {
  const [year, setYear] = useState(new Date().getFullYear());
  const [rows, setRows] = useState<CalDrill[] | null>(null);
  const [error, setError] = useState<string | null>(null);
  useEffect(() => {
    setRows(null);
    api<{ data: { drills: CalDrill[] } }>(`/sim/calendar?year=${year}`, { withCompany: true }).then((r) => setRows(r.data.drills)).catch((e: ApiError) => setError(e.detail ?? e.title));
  }, [year]);
  const sites = useMemo(() => {
    const out = new Map<string, { name: string; months: CalDrill[][] }>();
    (rows ?? []).forEach((d) => {
      const s = out.get(d.site_id) ?? { name: d.site_name, months: Array.from({ length: 12 }, () => [] as CalDrill[]) };
      if (d.on_date) s.months[new Date(d.on_date).getMonth()].push(d);
      out.set(d.site_id, s);
    });
    return [...out.values()];
  }, [rows]);

  return (
    <Card title="Calendario de simulacros por sede" action={
      <span className="flex items-center gap-2 text-sm">
        <button type="button" className="rounded-lg border border-line px-2 py-1 hover:border-brand" aria-label="Año anterior" onClick={() => setYear(year - 1)}>‹</button>
        <b>{year}</b>
        <button type="button" className="rounded-lg border border-line px-2 py-1 hover:border-brand" aria-label="Año siguiente" onClick={() => setYear(year + 1)}>›</button>
      </span>
    }>
      {error ? <p className="text-sm text-bad">{error}</p> : !rows ? <p className="text-sm text-muted">Cargando…</p> : sites.length === 0 ? (
        <p className="text-sm text-muted">No hay simulacros programados ni ejecutados en {year}.</p>
      ) : (
        <div className="overflow-x-auto">
          <table className="w-full min-w-[56rem] border-collapse text-xs">
            <thead>
              <tr className="text-left text-muted">
                <th className="py-1 pr-2 font-semibold">Sede</th>
                {MONTHS.map((m) => <th key={m} className="px-1 py-1 font-semibold">{m}</th>)}
              </tr>
            </thead>
            <tbody>
              {sites.map((s) => (
                <tr key={s.name} className="border-t border-line align-top">
                  <th scope="row" className="py-2 pr-2 text-left text-sm font-semibold">{s.name}</th>
                  {s.months.map((list, i) => (
                    <td key={i} className="px-1 py-2">
                      {list.map((d) => {
                        const st = STATUS[d.status] ?? { label: d.status, cls: "bg-bg text-muted" };
                        const late = d.evacuation_time_seconds != null && d.evacuation_target_seconds != null && d.evacuation_time_seconds > d.evacuation_target_seconds;
                        return (
                          <span key={d.id} className={`mb-1 block rounded-md px-1.5 py-1 ${st.cls}`} title={`${d.title} · ${st.label}`}>
                            <b className="block">{d.on_date ? new Date(d.on_date).getDate() : ""} · {d.code ?? d.title}</b>
                            <span className="block">{st.label}</span>
                            {d.evacuation_time_seconds != null && <span className={`block ${late ? "font-semibold text-bad" : ""}`}>Evacuación {mmss(d.evacuation_time_seconds)}</span>}
                          </span>
                        );
                      })}
                    </td>
                  ))}
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
    </Card>
  );
}

type Coverage = { types: string[]; min_members: number; sites: { site: string; items: { type: string; state: "ok" | "incomplete" | "missing" }[] }[] };

/** M-SIM RN-SIM-04: brigadas obligatorias por sede (activas, con líder y el mínimo de integrantes). */
function SimRequired() {
  const [d, setD] = useState<Coverage | null>(null);
  useEffect(() => { api<{ data: Coverage }>("/sim/brigade-coverage", { withCompany: true }).then((r) => setD(r.data)).catch(() => setD(null)); }, []);
  if (!d) return null;
  if (d.types.length === 0) {
    return <p className="mb-3 rounded-lg bg-amber-soft p-3 text-xs text-amber-ink">Aún no se configuró qué brigadas son obligatorias en cada sede: lo define el Dueño de la plataforma en Catálogos globales › Parámetros legales («sim_required_brigade_types»).</p>;
  }
  const label = { ok: "Completa", incomplete: `Sin líder o con menos de ${d.min_members} integrantes`, missing: "Falta" };
  return (
    <div className="mb-3 overflow-x-auto">
      <table className="w-full text-left text-xs">
        <thead className="border-b border-line text-muted"><tr><th className="py-1">Sede</th>{d.types.map((t) => <th key={t}>{BRIGADE[t] ?? t}</th>)}</tr></thead>
        <tbody>{d.sites.map((s) => (
          <tr key={s.site} className="border-b border-line last:border-0"><td className="py-1 font-semibold">{s.site}</td>
            {s.items.map((i) => <td key={i.type} className={i.state === "ok" ? "text-ok" : "font-semibold text-bad"}>{label[i.state]}</td>)}</tr>
        ))}</tbody>
      </table>
    </div>
  );
}

export function SimBrigades() {
  const [rows, setRows] = useState<Brigade[] | null>(null);
  const [hidden, setHidden] = useState(false);
  useEffect(() => {
    api<{ data: Brigade[] }>("/sim/brigades", { withCompany: true }).then((r) => setRows(r.data)).catch(() => setHidden(true));
  }, []);
  if (hidden) return null;
  return (
    <Card title="Brigadas por sede">
      <SimRequired />
      {!rows ? <p className="text-sm text-muted">Cargando…</p> : rows.length === 0 ? <p className="text-sm text-muted">Aún no hay brigadas registradas.</p> : (
        <div className="grid gap-3 lg:grid-cols-2">
          {rows.map((b) => {
            const pending = b.members.filter((m) => !m.trained).length;
            return (
              <section key={b.id} className="rounded-lg border border-line p-3 text-sm">
                <div className="flex flex-wrap items-baseline justify-between gap-2">
                  <b>{b.name}</b>
                  <span className="text-xs text-muted">{b.site_name} · {BRIGADE[b.brigade_type] ?? b.brigade_type} · {b.status === "active" ? "Activa" : "Inactiva"}</span>
                </div>
                <p className="text-xs text-muted">Líder: {b.leader ?? "sin líder"}{pending > 0 ? ` · ${pending} sin capacitación vigente` : ""}</p>
                {b.members.length === 0 ? <p className="mt-1 text-xs text-muted">Sin integrantes.</p> : (
                  <ul className="mt-2 divide-y divide-line">
                    {b.members.map((m) => (
                      <li key={m.worker_id} className="flex flex-wrap items-center gap-2 py-1">
                        <span className="min-w-0 flex-1">{m.full_name} <span className="text-xs text-muted">· {ROLE[m.role] ?? m.role}{m.training ? ` · ${m.training}` : ""}</span></span>
                        <span className={`rounded-md px-2 py-0.5 text-xs font-semibold ${m.trained ? "bg-ok-soft text-ok" : "bg-bad-soft text-bad"}`}>
                          {m.trained ? "Capacitación vigente" : "Sin capacitación vigente"}
                        </span>
                      </li>
                    ))}
                  </ul>
                )}
              </section>
            );
          })}
        </div>
      )}
    </Card>
  );
}
