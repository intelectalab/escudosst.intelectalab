"use client";

// Trabajadores desde Excel (M-TRB, SCR-TRB-04/05), con la misma ventana de importación que las demás listas: agregar o
// actualizar trabajadores y, aparte, cesar a varios. Endpoints: GET /trb/imports/template, POST /trb/imports/preview y
// POST /trb/imports (se aplica en cola; se consulta el avance hasta que termina).

import { useEffect, useState } from "react";
import { api } from "@/lib/api";
import { downloadFile } from "@/lib/records";
import { ImportDialog, postFile, type ImportRow, type ImportSource } from "@/components/records/ImportDialog";
import { Chip } from "./Summary";

const IMPORT_STATUS: Record<string, string> = {
  uploaded: "Subida", validating: "Validando", validated: "Validada", validated_with_errors: "Validada con errores", importing: "Importando",
  completed: "Completada", completed_with_errors: "Completada con errores", failed: "Fallida",
};

type Mode = "create" | "upsert" | "terminate";
type Row = { row: number; document: string; name: string; site: string; area: string; position: string; action: ImportRow["action"]; errors: string[]; result?: ImportRow["result"] };
type Counts = { created?: number; updated?: number; terminated?: number; skipped?: number };
type Preview = { total: number; with_errors: number; can_update: boolean; rows: Row[] };
type Applied = Counts & { import_id: string; status: string; total: number; rows: Row[] };
type PastImport = {
  id: string; mode: Mode; status: string; total_rows: number; ok_rows: number; error_rows: number; started_at: string | null; file_name: string | null;
  template_version?: string; started_by_name: string | null; options: { created?: number; updated?: number; terminated?: number };
};
const MODE: Record<Mode, string> = { create: "Solo altas", upsert: "Altas y actualización", terminate: "Cesar trabajadores" };

const toRow = (r: Row): ImportRow => ({
  row: r.row, action: r.action, result: r.result ?? null, code: null, changes: [], errors: r.errors,
  cells: Object.fromEntries(Object.entries({ Trabajador: r.name, Documento: r.document, "Sede y puesto": [r.site, r.area, r.position].filter(Boolean).join(" · ") }).filter(([, v]) => v)),
});

function workersSource(mode: "upsert" | "terminate"): ImportSource {
  const count = (rows: Row[], a: Row["action"]) => rows.filter((r) => r.action === a).length;
  return {
    max: 2000,
    kind: mode === "terminate" ? "terminate" : "create",
    template: () => downloadFile("/trb/imports/template", "plantilla-trabajadores.xlsx"),
    preview: async (file) => {
      const p = await postFile<Preview>("/trb/imports/preview", file, { mode });
      return { total: p.total, new: count(p.rows, mode === "terminate" ? "terminate" : "create"), existing: count(p.rows, "update"), unchanged: 0, with_errors: p.with_errors, can_update: p.can_update, rows: p.rows.map(toRow) };
    },
    save: async (file, existing) => {
      let r = await postFile<Applied>("/trb/imports", file, { mode, existing });
      for (let i = 0; r.status === "importing" && i < 900; i++) {
        await new Promise((ok) => setTimeout(ok, 2000));
        const b = (await api<{ data: { status: string; total_rows: number; options: Counts; rows: Row[] } }>(`/trb/imports/${r.import_id}`, { withCompany: true })).data;
        if (b.status !== "importing") r = { ...r, ...b.options, status: b.status, total: b.total_rows, rows: b.rows };
      }
      if (r.status === "importing") throw { title: "La carga sigue procesándose. Revisa su resultado más tarde en «Cargas anteriores»." };
      if (r.status === "failed" && r.rows.length === 0) throw { title: "No se pudo aplicar la carga. Vuelve a intentarlo; si se repite, avisa a soporte." };
      const n = { created: r.created ?? 0, updated: r.updated ?? 0, terminated: r.terminated ?? 0, skipped: r.skipped ?? 0 };
      return { total: r.total, created: n.created + n.terminated, updated: n.updated, unchanged: 0, skipped: n.skipped,
        failed: r.total - n.created - n.updated - n.terminated - n.skipped, rows: r.rows.map(toRow) };
    },
  };
}

/** Cargas anteriores (bulk_imports): fecha, modo, archivo, quién la hizo y resultado. */
function PastImports() {
  const [rows, setRows] = useState<PastImport[] | null>(null);
  useEffect(() => {
    api<{ data: PastImport[] }>("/trb/imports", { withCompany: true }).then((r) => setRows(r.data)).catch(() => setRows([]));
  }, []);
  if (!rows || rows.length === 0) return null;
  return (
    <div>
      <p className="mb-1 text-xs font-semibold uppercase tracking-wide text-muted">Cargas anteriores</p>
      <ul className="divide-y divide-line rounded-xl border border-line text-sm">
        {rows.slice(0, 6).map((b) => (
          <li key={b.id} className="flex flex-wrap items-center justify-between gap-2 px-3 py-2">
            <span className="min-w-0">
              <b className="block truncate">{b.file_name ?? (b.template_version === "API" ? "Enviado por otro sistema (API)" : "Archivo")}</b>
              <span className="text-xs text-muted">
                {[b.started_at ? new Date(b.started_at).toLocaleString("es-PE", { day: "2-digit", month: "2-digit", year: "numeric", hour: "2-digit", minute: "2-digit" }) : null, MODE[b.mode], b.started_by_name].filter(Boolean).join(" · ")}
              </span>
            </span>
            <span className="flex gap-1.5">
              <Chip tone={b.status === "failed" ? "bad" : b.status === "completed_with_errors" ? "warn" : b.status === "completed" ? "ok" : "na"}>{IMPORT_STATUS[b.status] ?? b.status}</Chip>
              <Chip tone="ok">{b.ok_rows} aplicada(s)</Chip>
              {b.error_rows > 0 && <Chip tone="bad">{b.error_rows} con error</Chip>}
            </span>
          </li>
        ))}
      </ul>
    </div>
  );
}

export function TrbImport({ mode = "upsert", onClose, onDone }: { mode?: "upsert" | "terminate"; onClose: () => void; onDone: () => void }) {
  const ending = mode === "terminate";
  return (
    <ImportDialog
      title={ending ? "Cesar varios trabajadores" : "Trabajadores"}
      source={workersSource(mode)}
      hint={ending ? "En la plantilla completa solo tres columnas: número de documento, fecha de cese y motivo de cese." : "La sede y el puesto deben existir antes en «Empresa y sedes»."}
      onClose={onClose}
      onDone={onDone}
      extra={(
        <div className="space-y-4">
          {ending && <p className="rounded-lg bg-amber-soft/60 px-4 py-3 text-sm">Al cesar se cierra su puesto vigente, se suspenden sus accesos y se anula su fotocheck. Su historial se conserva.</p>}
          <PastImports />
        </div>
      )}
    />
  );
}
