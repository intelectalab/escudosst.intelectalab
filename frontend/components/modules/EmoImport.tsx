"use client";

// Importar los resultados que envía una clínica (ESC-EMO-05): el Excel de la clínica se sube con sus propias columnas, el
// sistema reconoce los títulos y la persona corrige los que falten, revisa fila por fila y recién ahí se registra.
// Endpoints: POST /emo/results/import/preview y POST /emo/results/import, con la clave médica (X-Medical-Reauth).

import { useRef, useState } from "react";
import { API_URL, ApiError } from "@/lib/api";
import { useApp } from "@/components/AppContext";
import { session } from "@/lib/session";
import { Button } from "@/components/ui/Button";
import { Modal } from "@/components/ui/Modal";
import { MedReauth, type MedKey } from "./MedicalGate";
import { Chip } from "./Summary";
import { SummaryRow, Wizard, type WizardStep } from "./Wizard";

type Row = { row: number; document: string; name: string | null; exam_type: string | null; exam_on: string | null; fitness: string | null; note: string | null; new_order: boolean; action: "import" | "already" | "error"; errors: string[]; result?: string };
type Preview = { headers: string[]; map: Record<string, number>; fields: { key: string; label: string; required: boolean }[]; can_issue_fitness: boolean; total: number; valid: number; already: number; with_errors: number; rows: Row[] };
type Data = { file_name: string; exam_type: string; clinic_name: string; map: Record<string, number | null>; results: number[]; preview: Preview | null };

const TYPES: Record<string, string> = { pre_employment: "Preocupacional", periodic: "Periódico", exit: "De retiro", return_to_work: "Reintegro", position_change: "Cambio de puesto", other: "Otro" };
const FITNESS: Record<string, string> = { fit: "Apto", fit_with_restrictions: "Apto con restricciones", unfit: "No apto", pending: "Pendiente" };
const day = (v: string | null) => (v ? v.split("-").reverse().join("/") : "—");

async function post<T>(path: string, file: File, d: Data, key: MedKey, withMap: boolean): Promise<T> {
  const body = new FormData();
  body.append("file", file);
  if (d.exam_type) body.append("exam_type", d.exam_type);
  if (d.clinic_name.trim()) body.append("clinic_name", d.clinic_name.trim());
  if (withMap) {
    Object.entries(d.map).forEach(([k, v]) => v != null && body.append(`map[${k}]`, String(v)));
    d.results.forEach((i) => body.append("results[]", String(i)));
  }
  const headers: Record<string, string> = { Accept: "application/json", "X-Medical-Reauth": key.id };
  const token = session.getToken();
  const company = session.getCompanyId();
  if (token) headers.Authorization = `Bearer ${token}`;
  if (company) headers["X-Company-Id"] = company;
  const res = await fetch(`${API_URL}/api/v1${path}`, { method: "POST", headers, body });
  const data = await res.json().catch(() => ({}));
  if (!res.ok) throw new ApiError(res.status, data.type ?? "error", data.title ?? "Error", data.type === "reauth_required" ? "La clave médica venció. Cierra esta ventana y vuelve a confirmar tu identidad." : data.detail, data.errors);
  return data.data as T;
}

function Rows({ rows }: { rows: Row[] }) {
  const state = (r: Row): [string, "ok" | "na" | "bad"] => {
    const a = r.result ?? r.action;
    return a === "imported" ? ["Registrado", "ok"] : a === "import" ? ["Se registra", "ok"] : a === "already" ? ["Ya estaba", "na"] : ["Con error", "bad"];
  };
  return (
    <div className="max-h-[46vh] overflow-auto rounded-xl border border-line">
      <table className="w-full text-left text-sm">
        <thead className="sticky top-0 border-b border-line bg-bg text-xs font-semibold text-muted">
          <tr><th className="px-3 py-2">Fila</th><th className="px-3 py-2">Trabajador</th><th className="hidden px-3 py-2 sm:table-cell">Examen</th><th className="hidden px-3 py-2 sm:table-cell">Aptitud</th><th className="px-3 py-2">Estado</th></tr>
        </thead>
        <tbody>
          {rows.map((r) => {
            const [label, tone] = state(r);
            return (
              <tr key={r.row} className="border-b border-line align-top last:border-0">
                <td className="px-3 py-2 tabular-nums text-muted">{r.row}</td>
                <td className="px-3 py-2">
                  <b className="block">{r.name ?? "—"}</b>
                  <span className="text-xs text-muted">{r.document}</span>
                  {r.errors.length > 0 && <ul className="mt-1 space-y-0.5 text-xs text-bad">{r.errors.map((e) => <li key={e}>{e}</li>)}</ul>}
                  {r.note && <p className="mt-1 text-xs text-muted">{r.note}</p>}
                </td>
                <td className="hidden px-3 py-2 sm:table-cell">{r.exam_type ? TYPES[r.exam_type] : "—"}<span className="block text-xs text-muted">{day(r.exam_on)}</span></td>
                <td className="hidden px-3 py-2 sm:table-cell">{r.fitness ? FITNESS[r.fitness] : "—"}</td>
                <td className="px-3 py-2"><Chip tone={tone}>{label}</Chip></td>
              </tr>
            );
          })}
        </tbody>
      </table>
    </div>
  );
}

function ImportWizard({ medKey, onClose, onDone }: { medKey: MedKey; onClose: () => void; onDone: () => void }) {
  const file = useRef<File | null>(null);
  const steps: WizardStep<Data>[] = [
    {
      title: "Archivo",
      hint: "Sube el Excel tal como lo envió la clínica. No hace falta cambiarle las columnas.",
      validate: () => (!file.current ? "Elige el archivo que envió la clínica." : null),
      onNext: async (d) => {
        const p = await post<Preview>("/emo/results/import/preview", file.current!, d, medKey, false);
        return { preview: p, map: p.map, results: [] };
      },
      render: (d, set) => (
        <div className="space-y-4">
          <label className="flex cursor-pointer flex-col items-center gap-2 rounded-xl border-2 border-dashed border-line p-8 text-center focus-within:border-brand hover:border-brand/60">
            <span className="font-semibold">{file.current ? file.current.name : d.file_name ? `Vuelve a elegir «${d.file_name}»` : "Elige el archivo .xlsx o .csv"}</span>
            <span className="text-sm text-muted">Hasta 5 MB y 500 trabajadores</span>
            <input type="file" accept=".xlsx,.csv" className="sr-only" onChange={(e) => { file.current = e.target.files?.[0] ?? null; set({ file_name: file.current?.name ?? "", preview: null }); }} />
          </label>
          <div className="grid gap-4 sm:grid-cols-2">
            <label className="text-sm font-semibold">Tipo de examen, si el archivo no lo dice
              <select className="input mt-1 w-full font-normal" value={d.exam_type} onChange={(e) => set({ exam_type: e.target.value })}>
                <option value="">Lo dice el archivo</option>
                {Object.entries(TYPES).map(([k, v]) => <option key={k} value={k}>{v}</option>)}
              </select>
            </label>
            <label className="text-sm font-semibold">Clínica, si el archivo no la dice
              <input className="input mt-1 w-full font-normal" maxLength={200} value={d.clinic_name} onChange={(e) => set({ clinic_name: e.target.value })} />
            </label>
          </div>
          <p className="text-sm text-muted">El Excel no se guarda en el sistema: solo se registran los resultados, en la base médica.</p>
        </div>
      ),
    },
    {
      title: "Columnas",
      hint: "Comprueba qué columna corresponde a cada dato.",
      validate: (d) => (d.map.document == null || d.map.exam_on == null ? "Indica la columna del documento y la de la fecha del examen." : null),
      onNext: async (d) => {
        if (!file.current) throw new Error("Vuelve a elegir el archivo en el primer paso.");
        return { preview: await post<Preview>("/emo/results/import/preview", file.current, d, medKey, true) };
      },
      render: (d, set) => {
        if (!d.preview) return <p className="text-sm text-muted">Vuelve al primer paso y elige el archivo.</p>;
        const used = new Set(Object.values(d.map).filter((v) => v != null));
        const extra = d.preview.headers.map((h, i) => [h.trim(), i] as const).filter(([h, i]) => h && !used.has(i));
        return (
          <div className="space-y-5">
            <div className="grid gap-3 sm:grid-cols-2">
              {d.preview.fields.map((f) => (
                <label key={f.key} className="text-sm font-semibold">{f.label}{f.required && <span className="font-normal text-muted"> (obligatorio)</span>}
                  <select className="input mt-1 w-full font-normal" value={d.map[f.key] ?? ""} onChange={(e) => set({ map: { ...d.map, [f.key]: e.target.value === "" ? null : Number(e.target.value) } })}>
                    <option value="">No está en el archivo</option>
                    {d.preview!.headers.map((h, i) => h.trim() && <option key={i} value={i}>{h}</option>)}
                  </select>
                </label>
              ))}
            </div>
            {extra.length > 0 && (
              <fieldset>
                <legend className="text-sm font-semibold">¿Qué otras columnas son resultados del examen?</legend>
                <p className="mb-2 text-sm text-muted">Por ejemplo audiometría o espirometría. Se guardan solo en la base médica. Hasta 30.</p>
                <div className="grid gap-x-4 sm:grid-cols-2">
                  {extra.map(([h, i]) => (
                    <label key={i} className="flex min-h-11 items-center gap-3 text-sm">
                      <input type="checkbox" className="h-5 w-5 shrink-0" checked={d.results.includes(i)} disabled={!d.results.includes(i) && d.results.length >= 30} onChange={(e) => set({ results: e.target.checked ? [...d.results, i] : d.results.filter((x) => x !== i) })} />
                      <span className="min-w-0 break-words">{h}</span>
                    </label>
                  ))}
                </div>
              </fieldset>
            )}
          </div>
        );
      },
    },
    {
      title: "Revisión",
      validate: (d) => (!d.preview ? "Vuelve a subir el archivo para revisarlo." : d.preview.valid === 0 ? "No hay filas nuevas que registrar." : null),
      render: (d) => d.preview && (
        <div className="space-y-3">
          <div className="flex flex-wrap items-center gap-2">
            <Chip tone="ok">{d.preview.valid} por registrar</Chip>
            <Chip tone="na">{d.preview.already} ya estaban</Chip>
            <Chip tone={d.preview.with_errors ? "bad" : "na"}>{d.preview.with_errors} con error</Chip>
          </div>
          <Rows rows={d.preview.rows} />
          {d.preview.with_errors > 0 && <p className="text-sm text-muted">Las filas con error no se registran y no detienen a las demás.</p>}
        </div>
      ),
    },
  ];
  return (
    <Wizard<Data>
      id="emo-import"
      draft={false}
      title="Importar resultados de la clínica"
      icon="file"
      initial={{ file_name: "", exam_type: "", clinic_name: "", map: {}, results: [], preview: null }}
      steps={steps}
      confirmLabel="Registrar resultados"
      onClose={onClose}
      summary={(d, goTo) => (
        <div>
          <SummaryRow label="Archivo" value={d.file_name} onEdit={() => goTo(0)} />
          <SummaryRow label="Se registrarán" value={String(d.preview?.valid ?? 0)} />
          <SummaryRow label="Ya estaban registrados" value={String(d.preview?.already ?? 0)} />
          <SummaryRow label="No se registran (con error)" value={String(d.preview?.with_errors ?? 0)} onEdit={() => goTo(2)} />
        </div>
      )}
      onConfirm={async (d) => {
        if (!file.current) throw new Error("Vuelve a elegir el archivo para registrarlo.");
        const r = await post<{ imported: number; already: number; failed: number; rows: Row[] }>("/emo/results/import", file.current, d, medKey, true);
        onDone();
        return (
          <div className="space-y-3">
            <p>{r.imported === 1 ? "Se registró un resultado." : `Se registraron ${r.imported} resultados.`}{r.already > 0 ? ` ${r.already} ya estaban.` : ""}{r.failed > 0 ? ` ${r.failed} no entraron: revisa el motivo en la lista.` : ""}</p>
            <Rows rows={r.rows} />
          </div>
        );
      }}
    />
  );
}

/** Solo la ven el médico ocupacional y el personal de salud. */
export function EmoImportButton({ onDone }: { onDone: () => void }) {
  const { company } = useApp();
  const [key, setKey] = useState<MedKey | null>(null);
  const [open, setOpen] = useState(false);
  const close = () => setOpen(false);
  const ready = key && key.expires > Date.now();
  if (!["occupational_doctor", "health_staff"].includes(company.role.code)) return null;
  return (
    <div className="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-line bg-surface p-4">
      <div>
        <h2 className="font-semibold">¿La clínica te envió los resultados en Excel?</h2>
        <p className="text-sm text-muted">Súbelos juntos en vez de escribirlos uno por uno.</p>
      </div>
      <Button icon="file" onClick={() => setOpen(true)}>Importar resultados</Button>
      {open && !ready && <Modal title="Importar resultados de la clínica" onClose={close}><MedReauth endpoint="/emo/reauth" onOk={setKey} onCancel={close} submitLabel="Continuar" /></Modal>}
      {open && ready && <ImportWizard medKey={key} onClose={close} onDone={onDone} />}
    </div>
  );
}
