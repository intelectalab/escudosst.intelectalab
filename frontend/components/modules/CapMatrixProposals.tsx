"use client";

// Propuesta de la matriz de capacitación por cargo desde el IPERC y el PCA (M-CAP SCR-CAP-07): los controles del IPERC vigente que piden una
// capacitación y los temas del programa anual aprobado con sus puestos objetivo. Nada se aplica solo: se revisa y se aceptan las elegidas.

import { useState } from "react";
import { useCreateFlow } from "@/lib/createFlows";
import { Chip } from "@/components/ui/Display";
import { Modal } from "@/components/ui/Modal";
import { api, type ApiError } from "@/lib/api";
import { Button } from "@/components/ui/Button";

type Row = { position_id: string; position: string; training_id: string; training: string; source: "iperc" | "pca"; origin: string; level: "mandatory" | "suggested"; action: "create" | "exists" };
const key = (r: Row) => `${r.position_id}|${r.training_id}|${r.source}`;

export function CapMatrixProposals({ onSaved }: { onSaved: () => void }) {
  const [rows, setRows] = useState<Row[] | null>(null);
  const [sel, setSel] = useState<Record<string, boolean>>({});
  const [level, setLevel] = useState<Record<string, Row["level"]>>({});
  const [msg, setMsg] = useState<{ ok: boolean; text: string } | null>(null);
  const [busy, setBusy] = useState(false);

  const load = async () => {
    setBusy(true);
    setMsg(null);
    try {
      const r = await api<{ data: Row[] }>("/cap/matrix/proposals", { withCompany: true });
      setRows(r.data);
      setSel({});
      setLevel({});
    } catch (e) {
      setMsg({ ok: false, text: (e as ApiError).detail ?? (e as ApiError).title });
    } finally {
      setBusy(false);
    }
  };
  const [open, setOpen] = useState(false);
  useCreateFlow("cap-prop", () => { setOpen(true); void load(); });
  const chosen = (rows ?? []).filter((r) => r.action === "create" && sel[key(r)]);
  const accept = async () => {
    setBusy(true);
    setMsg(null);
    try {
      const r = await api<{ data: { saved: number; errors: string[] } }>("/cap/matrix/proposals", { method: "POST", withCompany: true,
        body: { items: chosen.map((x) => ({ position_id: x.position_id, training_id: x.training_id, source: x.source, requirement_level: level[key(x)] ?? x.level })) } });
      setMsg({ ok: r.data.errors.length === 0, text: `Se agregaron ${r.data.saved} fila(s) a la matriz.${r.data.errors.length ? " " + r.data.errors.join(" ") : ""}` });
      onSaved();
      await load();
    } catch (e) {
      const x = e as ApiError;
      setMsg({ ok: false, text: x.errors ? Object.values(x.errors).flat()[0] : (x.detail ?? x.title) });
    } finally {
      setBusy(false);
    }
  };
  const pending = (rows ?? []).filter((r) => r.action === "create");

  const known = (rows ?? []).filter((r) => r.action === "exists");
  const close = () => { setOpen(false); setMsg(null); };
  if (!open) return null;
  const table = (list: Row[], pick: boolean) => (
    <div className="overflow-x-auto rounded-xl border border-line" tabIndex={0} role="region" aria-label={pick ? "Propuestas nuevas" : "Ya están en la matriz"}>
      <table className="w-full text-left text-sm">
        <thead className="border-b border-line bg-bg text-xs text-muted"><tr>
          {pick && <th className="w-10 px-3 py-2"><input type="checkbox" aria-label="Elegir todas" checked={list.every((r) => sel[key(r)])} onChange={(e) => setSel(Object.fromEntries(list.map((r) => [key(r), e.target.checked])))} /></th>}
          <th className="px-3 py-2">Cargo</th><th className="px-3 py-2">Capacitación</th><th className="px-3 py-2">Quién lo pide</th><th className="px-3 py-2">Nivel</th></tr></thead>
        <tbody>
          {list.map((r) => (
            <tr key={key(r)} className="border-b border-line align-top last:border-0">
              {pick && <td className="px-3 py-2"><input type="checkbox" aria-label={`Elegir ${r.position} · ${r.training}`} checked={!!sel[key(r)]} onChange={(e) => setSel({ ...sel, [key(r)]: e.target.checked })} /></td>}
              <td className="px-3 py-2 font-medium">{r.position}</td><td className="px-3 py-2">{r.training}</td><td className="px-3 py-2 text-xs text-muted">{r.origin}</td>
              <td className="px-3 py-2">{pick ? (
                <select className="input !h-9 !w-36 !py-0 text-sm" aria-label="Nivel" value={level[key(r)] ?? r.level} onChange={(e) => setLevel({ ...level, [key(r)]: e.target.value as Row["level"] })}>
                  <option value="mandatory">Obligatorio</option><option value="suggested">Sugerido</option>
                </select>) : <Chip tone="na">{r.level === "mandatory" ? "Obligatorio" : "Sugerido"}</Chip>}</td>
            </tr>
          ))}
        </tbody>
      </table>
    </div>
  );

  return (
    <Modal title="Traer del IPERC y del programa" subtitle="Lo que tus otros módulos ya piden, listo para agregar a la matriz." icon="sparkle" size="lg" onClose={close}
      footer={<><Button onClick={close}>Cerrar</Button>{pending.length > 0 && <Button variant="primary" disabled={chosen.length === 0} loading={busy} onClick={() => void accept()}>{chosen.length ? `Agregar ${chosen.length} a la matriz` : "Elige al menos una"}</Button>}</>}>
      <div className="space-y-4 text-sm">
        <ul className="list-disc space-y-1 pl-5 text-muted">
          <li><b className="text-fg">IPERC:</b> cuando el control de un riesgo es una capacitación, se propone para el cargo de esa fila.</li>
          <li><b className="text-fg">PCA:</b> los temas del programa anual de capacitación aprobado, para los cargos a los que va dirigido.</li>
          <li>Nada se agrega solo: tú eliges.</li>
        </ul>
        {!rows ? <p className="text-muted">{busy ? "Buscando…" : ""}</p> : (
          <>
            {pending.length > 0 ? table(pending, true)
              : <p className="rounded-xl bg-ok-soft px-4 py-3 text-ok">{known.length ? "No falta agregar nada: todo lo que piden el IPERC y el programa ya está en la matriz." : "No hay propuestas: ningún control del IPERC ni tema del programa aprobado tiene capacitación y cargo."}</p>}
            {known.length > 0 && <details><summary className="cursor-pointer font-semibold text-muted">Ya están en la matriz ({known.length})</summary><div className="mt-2">{table(known, false)}</div></details>}
          </>
        )}
        {msg && <p role="status" className={`rounded-lg px-3 py-2 ${msg.ok ? "bg-ok-soft text-ok" : "bg-bad-soft text-bad"}`}>{msg.text}</p>}
      </div>
    </Modal>
  );
}
