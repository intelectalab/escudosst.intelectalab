"use client";

// M-ATS SCR-ATS-01 «ATS del día»: los ATS de la fecha agrupados por área, con cada participante y la hora en que firmó.

import { useEffect, useState } from "react";
import { api } from "@/lib/api";
import { Card } from "./Summary";

type Person = { name: string; role: string | null; signed_at: string | null; late: boolean };
type Form = { id: string; code: string; task: string; location: string | null; status: string; high_risk: boolean; supervisor: string | null; participants: Person[] };
type Day = { date: string; areas: { area: string; forms: Form[] }[] };
const STATUS: Record<string, string> = { draft: "Borrador", signed_by_team: "Firmado por el equipo", active: "Activo", closed: "Cerrado", cancelled: "Cancelado", not_closed: "No cerrado" };
const ROLE: Record<string, string> = { leader: "Líder", executor: "Ejecutor", supervisor: "Supervisor", watcher: "Observador" };
const hour = (s: string) => new Date(s).toLocaleTimeString("es-PE", { hour: "2-digit", minute: "2-digit", timeZone: "America/Lima" });

export function AtsDay() {
  const today = new Date(Date.now() - 5 * 3600000).toISOString().slice(0, 10);
  const [date, setDate] = useState(today);
  const [d, setD] = useState<Day | null>(null);
  useEffect(() => { api<{ data: Day }>(`/ats/day?date=${date}`, { withCompany: true }).then((r) => setD(r.data)).catch(() => setD(null)); }, [date]);
  if (!d) return null;
  const total = d.areas.reduce((n, a) => n + a.forms.length, 0);
  return (
    <Card title="ATS del día">
      <div className="mb-3 flex flex-wrap items-center gap-3 text-sm">
        <input type="date" className="input w-44" aria-label="Fecha" value={date} onChange={(e) => e.target.value && setDate(e.target.value)} />
        <span className="text-muted">{total} ATS en {d.areas.length} área(s)</span>
      </div>
      {total === 0 ? <p className="text-sm text-muted">No hay ATS en esta fecha.</p> : (
        <div className="space-y-4">
          {d.areas.map((a) => (
            <div key={a.area}>
              <p className="mb-1 text-sm font-semibold">{a.area}</p>
              <div className="grid gap-2 md:grid-cols-2">
                {a.forms.map((f) => (
                  <a key={f.id} href={`/m/ats?t=ats_forms&open=${f.id}`} className="block rounded-lg border border-line p-3 text-sm hover:border-brand">
                    <p className="font-semibold">{f.code} · {f.task}{f.high_risk && <span className="ml-2 rounded bg-bad-soft px-1.5 text-xs text-bad">Alto riesgo</span>}</p>
                    <p className="text-xs text-muted">{STATUS[f.status] ?? f.status}{f.location ? ` · ${f.location}` : ""}{f.supervisor ? ` · Supervisor: ${f.supervisor}` : ""}</p>
                    <ul className="mt-1 space-y-0.5 text-xs">
                      {f.participants.length === 0 && <li className="text-muted">Sin participantes.</li>}
                      {f.participants.map((p, k) => (
                        <li key={k} className="flex justify-between gap-2">
                          <span>{p.name}{p.role ? ` (${ROLE[p.role] ?? p.role})` : ""}</span>
                          <span className={p.signed_at ? (p.late ? "text-amber-ink" : "text-ok") : "text-bad"}>{p.signed_at ? `Firmó ${hour(p.signed_at)}${p.late ? " (tarde)" : ""}` : "Sin firmar"}</span>
                        </li>
                      ))}
                    </ul>
                  </a>
                ))}
              </div>
            </div>
          ))}
        </div>
      )}
    </Card>
  );
}
