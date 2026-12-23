"use client";

// Matriz de capacitación por cargo desde Excel (M-CAP SCR-CAP-07): plantilla con la matriz actual, revisión fila por fila (qué se crea,
// qué cambia y qué tiene errores) y guardado de las filas válidas. Un cambio guarda la versión anterior de la fila (RN-CAP-06).

import { useState } from "react";
import { ApiError } from "@/lib/api";
import { useCreateFlow } from "@/lib/createFlows";
import { downloadFile } from "@/lib/records";
import { FileDrop, postFile } from "@/components/records/ImportDialog";
import { Button } from "@/components/ui/Button";
import { Modal } from "@/components/ui/Modal";

type Row = { row: number; position: string; training: string; level: string | null; renewal_months: number | null; due_within_days: number | null; action: "create" | "update" | "same" | "error"; errors: string[] };
type Result = { applied: boolean; saved: number; rows: Row[]; counts: Record<string, number> };
const ACTION: Record<Row["action"], [string, string]> = {
  create: ["Nueva", "bg-ok-soft text-ok"], update: ["Cambia", "bg-brand-soft text-brand-strong"], same: ["Sin cambios", "bg-bg text-muted"], error: ["Con error", "bg-bad-soft text-bad"],
};

export function CapMatrixImport({ onSaved }: { onSaved: () => void }) {
  const [open, setOpen] = useState(false);
  useCreateFlow("cap-xls", () => setOpen(true));
  const [file, setFile] = useState<File | null>(null);
  const [res, setRes] = useState<Result | null>(null);
  const [msg, setMsg] = useState<{ ok: boolean; text: string } | null>(null);
  const [busy, setBusy] = useState(false);

  const send = async (apply: boolean) => {
    if (!file) return;
    setBusy(true);
    setMsg(null);
    try {
      const data = await postFile<Result>("/cap/matrix/import", file, apply ? { apply: "1" } : {});
      setRes(data);
      if (apply) { setMsg({ ok: true, text: `Se guardaron ${data.saved} fila(s). Las ves en la pestaña «Matriz por cargo».` }); onSaved(); }
    } catch (e) {
      setMsg({ ok: false, text: (e as ApiError).detail ?? (e as ApiError).title ?? "No se pudo leer el archivo." });
    } finally {
      setBusy(false);
    }
  };
  const ready = res && !res.applied ? res.rows.filter((r) => r.action === "create" || r.action === "update").length : 0;

  const close = () => { setOpen(false); setFile(null); setRes(null); setMsg(null); };
  if (!open) return null;
  return (
    <Modal title="Cargar la matriz desde Excel" subtitle="Qué capacitación necesita cada cargo, varios a la vez." icon="download" size="lg" onClose={close}
      footer={<>
        <Button onClick={close}>{res?.applied ? "Listo" : "Cerrar"}</Button>
        {!res && <Button variant="primary" disabled={!file} loading={busy} onClick={() => void send(false)}>Revisar archivo</Button>}
        {res && !res.applied && <Button variant="primary" disabled={!ready} loading={busy} onClick={() => void send(true)}>{ready ? `Guardar ${ready} fila(s)` : "No hay nada que guardar"}</Button>}
      </>}>
      <div className="space-y-4 text-sm">
        <div className="space-y-2">
          <p><b>1. Descarga la plantilla.</b> <span className="text-muted">Ya trae lo que tienes registrado. Columnas: cargo, tema, nivel (obligatorio o sugerido), renovación en meses y plazo en días desde el ingreso.</span></p>
          <Button size="sm" icon="download" onClick={() => downloadFile("/cap/matrix/template.xlsx", "matriz-capacitacion.xlsx")}>Descargar plantilla</Button>
        </div>
        <div className="space-y-2">
          <p><b>2. Llénala y súbela.</b> <span className="text-muted">El cargo y el tema se escriben como están en EscudoSST (nombre o código).</span></p>
          <FileDrop file={file} onFile={(f) => { setFile(f); setRes(null); setMsg(null); }} note="Excel (.xlsx) o CSV" />
        </div>
        {!res && <p className="text-muted"><b className="text-fg">3. Revisa antes de guardar.</b> Verás fila por fila qué es nuevo, qué cambia y qué tiene error. Todavía no se guarda nada.</p>}
        {res && (
          <>
            <div className="overflow-x-auto" tabIndex={0} role="region" aria-label="Revisión de la matriz">
              <table className="w-full text-left text-xs">
                <thead className="border-b border-line text-muted"><tr><th className="py-1.5 pr-2">Fila</th><th>Cargo</th><th>Tema</th><th>Nivel</th><th>Renovación</th><th>Plazo</th><th>Resultado</th></tr></thead>
                <tbody>
                  {res.rows.map((r) => (
                    <tr key={r.row} className="border-b border-line last:border-0 align-top">
                      <td className="py-1.5 pr-2">{r.row}</td><td>{r.position}</td><td>{r.training}</td>
                      <td>{r.level === "mandatory" ? "Obligatorio" : r.level === "suggested" ? "Sugerido" : "—"}</td>
                      <td>{r.renewal_months != null ? `${r.renewal_months} meses` : "—"}</td><td>{r.due_within_days != null ? `${r.due_within_days} días` : "—"}</td>
                      <td><span className={`rounded px-1.5 py-0.5 font-semibold ${ACTION[r.action][1]}`}>{ACTION[r.action][0]}</span>{r.errors.length > 0 && <span className="block text-bad">{r.errors.join(" ")}</span>}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          </>
        )}
        {msg && <p role="status" className={`rounded-lg px-3 py-2 ${msg.ok ? "bg-ok-soft text-ok" : "bg-bad-soft text-bad"}`}>{msg.text}</p>}
      </div>
    </Modal>
  );
}
