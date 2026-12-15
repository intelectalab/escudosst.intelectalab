"use client";

// Simulacros y mi brigada (M-SIM §4, worker): los simulacros en los que participo, con «Confirmar mi participación» (firma con PIN o
// trazo, la misma de «Mis pendientes»), y las brigadas de emergencia que integro, con su líder y mis compañeros.

import { useCallback, useEffect, useState } from "react";
import { Alert, Empty, Loading, Panel, Pill, SignSheet, Title } from "@/components/worker/WorkerUi";
import { errorText, workerApi } from "@/lib/workerApp";

type Drill = { id: string; role: string; attended: boolean | null; confirmed: boolean; title: string; drill_type: string; scheduled_at: string | null; status: string; site: string | null };
type Brigade = { id: string; name: string; brigade_type: string; role: string; site: string | null; leader: string | null; members: { name: string; role: string }[] };

const ROLE: Record<string, string> = { participant: "Participante", brigadist: "Brigadista", observer: "Observador", evaluator: "Evaluador" };
const MEMBER: Record<string, string> = { leader: "Líder", deputy: "Sublíder", member: "Integrante" };
const TYPE: Record<string, string> = { evacuation: "Evacuación", first_aid: "Primeros auxilios", firefighting: "Contra incendio", rescue: "Rescate", communications: "Comunicaciones", general: "General" };
const STATUS: Record<string, string> = { planned: "Programado", executed: "Realizado", evaluated: "Evaluado", closed: "Cerrado" };
const when = (d: string | null) => (d ? new Date(d).toLocaleString("es-PE", { dateStyle: "medium", timeStyle: "short" }) : "Sin fecha");

export default function MyDrillsPage() {
  const [data, setData] = useState<{ drills: Drill[]; brigades: Brigade[] } | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [open, setOpen] = useState<string | null>(null);
  const load = useCallback(() => workerApi<{ drills: Drill[]; brigades: Brigade[] }>("/emergency").then(setData).catch((e) => setError(errorText(e))), []);
  useEffect(() => { void load(); }, [load]);

  return (
    <>
      <Title sub="Confirma tu participación en los simulacros y mira tu brigada de emergencia.">Simulacros y mi brigada</Title>
      {error && <Alert>{error}</Alert>}
      {!data && !error && <Loading />}
      {data && (
        <div className="space-y-4">
          <Panel title="Mi brigada">
            {data.brigades.length === 0 ? <Empty text="No integras ninguna brigada de emergencia." /> : (
              <ul className="space-y-3">
                {data.brigades.map((b) => (
                  <li key={b.id} className="rounded-2xl border border-line bg-surface p-3 text-sm">
                    <b className="block">{b.name}</b>
                    <span className="text-muted">{TYPE[b.brigade_type] ?? b.brigade_type}{b.site ? ` · ${b.site}` : ""} · Tú: {MEMBER[b.role] ?? b.role}</span>
                    {b.leader && <span className="block">Líder: {b.leader}</span>}
                    {b.members.length > 0 && (
                      <ul className="mt-2 space-y-0.5 text-muted">
                        {b.members.map((m, i) => <li key={i}>{m.name} · {MEMBER[m.role] ?? m.role}</li>)}
                      </ul>
                    )}
                  </li>
                ))}
              </ul>
            )}
          </Panel>
          <Panel title="Mis simulacros">
            {data.drills.length === 0 ? <Empty text="No tienes simulacros asignados." /> : (
              <ul className="space-y-2">
                {data.drills.map((d) => {
                  const canConfirm = !d.confirmed && (d.status === "planned" || d.status === "executed");
                  return (
                    <li key={d.id} className="rounded-2xl border border-line bg-surface p-3 text-sm">
                      <b className="block">{d.title}</b>
                      <span className="text-muted">{when(d.scheduled_at)}{d.site ? ` · ${d.site}` : ""} · {ROLE[d.role] ?? d.role} · {STATUS[d.status] ?? d.status}</span>
                      <div className="mt-2">
                        {d.confirmed ? <Pill tone="ok">Participación confirmada</Pill>
                          : canConfirm ? <button type="button" className="rounded-xl bg-brand px-4 py-2 text-sm font-semibold text-white" onClick={() => setOpen(d.id)}>Confirmar mi participación</button>
                          : <Pill tone="amber">Sin confirmar</Pill>}
                      </div>
                    </li>
                  );
                })}
              </ul>
            )}
          </Panel>
        </div>
      )}
      {open && <SignSheet kind="drill" id={open} onClose={() => setOpen(null)} onSigned={() => { setOpen(null); void load(); }} />}
    </>
  );
}
