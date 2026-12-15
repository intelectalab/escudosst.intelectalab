"use client";

// M-ACR SCR-ACR-01: acciones en bloque de la bandeja: reasignar responsable, ampliar plazo (con motivo) y cambiar estado.
// Cada acción se aplica registro por registro con las mismas reglas que al editar uno (permisos, ampliaciones, estados).

import { useState } from "react";
import { Button } from "@/components/ui/Button";
import { RefSelect } from "@/components/modules/RefSelect";
import { records, type RecordResource } from "@/lib/records";
import type { ApiError } from "@/lib/api";

type Mode = null | "assign" | "extend" | "status";

export function AcrBulk({ code, res, ids, onDone }: { code: string; res: RecordResource; ids: string[]; onDone: (msg: string) => void }) {
  const [mode, setMode] = useState<Mode>(null);
  const [user, setUser] = useState("");
  const [due, setDue] = useState("");
  const [reason, setReason] = useState("");
  const [status, setStatus] = useState("");
  const [busy, setBusy] = useState(false);
  const statusOptions = res.fields.find((f) => f.name === "status")?.options ?? [];

  const apply = async (body: Record<string, unknown>, verb: string) => {
    setBusy(true);
    let ok = 0;
    const fails: string[] = [];
    for (const id of ids) {
      try {
        await records.update(code, res.table, id, body);
        ok++;
      } catch (e) {
        const err = e as ApiError;
        fails.push(Object.values(err.errors ?? {})[0]?.[0] ?? err.detail ?? err.title);
      }
    }
    setBusy(false);
    setMode(null);
    onDone(fails.length ? `${ok} ${verb}. ${fails.length} no se pudieron: ${fails[0]}` : `${ok} acción(es) ${verb}.`);
  };

  if (!res.can.update) return null;
  return (
    <div className="flex w-full flex-wrap items-end gap-2">
      <Button size="sm" variant={mode === "assign" ? "primary" : "secondary"} onClick={() => setMode(mode === "assign" ? null : "assign")}>Reasignar</Button>
      <Button size="sm" variant={mode === "extend" ? "primary" : "secondary"} onClick={() => setMode(mode === "extend" ? null : "extend")}>Ampliar plazo</Button>
      <Button size="sm" variant={mode === "status" ? "primary" : "secondary"} onClick={() => setMode(mode === "status" ? null : "status")}>Cambiar estado</Button>
      {mode === "assign" && (
        <div className="flex min-w-[18rem] flex-1 items-end gap-2">
          <div className="flex-1"><RefSelect module={code} table={res.table} field="responsible_user_id" label="Nuevo responsable" value={user} onChange={(id) => setUser(id)} /></div>
          <Button size="sm" variant="primary" loading={busy} disabled={!user} onClick={() => apply({ responsible_user_id: user }, "reasignada(s)")}>Aplicar</Button>
        </div>
      )}
      {mode === "extend" && (
        <div className="flex flex-1 flex-wrap items-end gap-2">
          <label className="text-xs font-semibold">Nueva fecha meta<input type="date" className="input mt-1" value={due} onChange={(e) => setDue(e.target.value)} /></label>
          <label className="min-w-[14rem] flex-1 text-xs font-semibold">Motivo<input className="input mt-1" value={reason} onChange={(e) => setReason(e.target.value)} /></label>
          <Button size="sm" variant="primary" loading={busy} disabled={!due || !reason.trim()} onClick={() => apply({ due_on: due, extension_reason: reason.trim() }, "ampliada(s)")}>Aplicar</Button>
        </div>
      )}
      {mode === "status" && (
        <div className="flex flex-1 items-end gap-2">
          <label className="text-xs font-semibold">Nuevo estado
            <select className="input mt-1" value={status} onChange={(e) => setStatus(e.target.value)}>
              <option value="">Elige…</option>
              {statusOptions.map((o) => <option key={o.value} value={o.value}>{o.label}</option>)}
            </select>
          </label>
          <Button size="sm" variant="primary" loading={busy} disabled={!status} onClick={() => apply({ status }, "actualizada(s)")}>Aplicar</Button>
        </div>
      )}
    </div>
  );
}
