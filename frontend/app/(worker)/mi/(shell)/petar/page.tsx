"use client";

// PTR-04 · Mis permisos de trabajo: los PETAR aprobados, en curso o suspendidos en los que está autorizado (líder o cuadrilla).

import { useEffect, useState } from "react";
import { Alert, Empty, Loading, Panel, Pill, Title, type Tone } from "@/components/worker/WorkerUi";
import { errorText, fmtDate, workerApi } from "@/lib/workerApp";

type Permit = { id: string; code: string | null; status: string; work_description: string | null; location_text: string | null; valid_from: string | null; valid_until: string | null;
  suspended_reason: string | null; site: string | null; permit_type: string | null; my_role: string };

const STATUS: Record<string, [string, Tone]> = { approved: ["Aprobado, por iniciar", "brand"], active: ["En curso", "ok"], suspended: ["Suspendido", "bad"] };

export default function MyPermitsPage() {
  const [rows, setRows] = useState<Permit[] | null>(null);
  const [err, setErr] = useState<string | null>(null);
  useEffect(() => {
    workerApi<Permit[]>("/permits").then(setRows).catch((e) => { setErr(errorText(e)); setRows([]); });
  }, []);

  return (
    <>
      <Title sub="Los permisos de trabajo de alto riesgo vigentes en los que estás autorizado.">Mis permisos de trabajo (PETAR)</Title>
      {err && <Alert>{err}</Alert>}
      <Panel>
        {!rows ? <Loading /> : rows.length === 0 ? <Empty text="No estás autorizado en ningún PETAR vigente." /> : (
          <ul className="divide-y divide-line">
            {rows.map((p) => (
              <li key={p.id} className="space-y-1 py-3">
                <div className="flex flex-wrap items-center justify-between gap-2">
                  <b className="text-sm">{p.code ?? "PETAR"}{p.permit_type ? ` · ${p.permit_type}` : ""}</b>
                  <Pill tone={STATUS[p.status]?.[1] ?? "na"}>{STATUS[p.status]?.[0] ?? p.status}</Pill>
                </div>
                {p.work_description && <p className="text-sm">{p.work_description}</p>}
                <p className="text-xs text-muted">
                  {[p.site, p.location_text].filter(Boolean).join(" · ")}{p.valid_from ? ` · ${fmtDate(p.valid_from, true)}` : ""}{p.valid_until ? ` a ${fmtDate(p.valid_until, true)}` : ""}
                </p>
                <p className="text-xs text-muted">Tu papel: {p.my_role === "leader" ? "líder ejecutor" : p.my_role === "crew" ? "parte de la cuadrilla" : p.my_role}</p>
                {p.status === "suspended" && p.suspended_reason && <p className="text-xs text-bad">Suspendido: {p.suspended_reason}</p>}
              </li>
            ))}
          </ul>
        )}
      </Panel>
    </>
  );
}
