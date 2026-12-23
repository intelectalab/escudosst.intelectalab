"use client";

// Importar desde Excel, igual en todas las listas: descargar la plantilla → subirla → revisar fila por fila (nada se
// guarda todavía) → decidir qué hacer con lo que ya existe → resultado. Servidor: REC/RecordImport.

import { useRef, useState } from "react";
import { API_URL, ApiError } from "@/lib/api";
import { downloadFile } from "@/lib/records";
import { session } from "@/lib/session";
import { Button } from "@/components/ui/Button";
import { Chip } from "@/components/ui/Display";
import { ChoiceCards } from "@/components/ui/Form";
import { Icon } from "@/components/ui/Icon";
import { Modal } from "@/components/ui/Modal";

export type ImportRow = {
  row: number;
  action: "create" | "update" | "unchanged" | "terminate" | "error";
  result: "created" | "updated" | "unchanged" | "skipped" | "terminated" | "error" | null;
  code: string | null;
  cells: Record<string, string>;
  changes: { field: string; from: string; to: string }[];
  errors: string[];
};
export type ImportPreview = { total: number; new: number; existing: number; unchanged: number; with_errors: number; can_update: boolean; rows: ImportRow[] };
export type ImportResult = { total: number; created: number; updated: number; unchanged: number; skipped: number; failed: number; rows: ImportRow[] };

/** Sube un archivo con sus campos (la API común solo envía JSON). */
export async function postFile<T>(path: string, file: File, fields: Record<string, string>): Promise<T> {
  const body = new FormData();
  body.append("file", file);
  Object.entries(fields).forEach(([k, v]) => body.append(k, v));
  const headers: Record<string, string> = { Accept: "application/json" };
  const token = session.getToken();
  const company = session.getCompanyId();
  if (token) headers.Authorization = `Bearer ${token}`;
  if (company) headers["X-Company-Id"] = company;
  const res = await fetch(`${API_URL}/api/v1${path}`, { method: "POST", headers, body });
  const data = await res.json().catch(() => ({}));
  if (!res.ok) throw new ApiError(res.status, data.type ?? "error", data.title ?? "Error", data.detail, data.errors);
  return data.data as T;
}

const LABEL: Record<string, [string, "ok" | "amber" | "bad" | "na"]> = {
  create: ["Nueva", "ok"], update: ["Ya existe · cambia", "amber"], unchanged: ["Ya existe · igual", "na"], error: ["Con error", "bad"],
  terminate: ["Se cesa", "amber"], terminated: ["Cesado", "ok"],
  created: ["Creada", "ok"], updated: ["Actualizada", "ok"], skipped: ["Se dejó como estaba", "na"],
};

/** Cuadro de zona para elegir o soltar el archivo. */
export function FileDrop({ file, onFile, note }: { file: File | null; onFile: (f: File | null) => void; note: string }) {
  const [over, setOver] = useState(false);
  return (
    <label
      onDragOver={(e) => { e.preventDefault(); setOver(true); }}
      onDragLeave={() => setOver(false)}
      onDrop={(e) => { e.preventDefault(); setOver(false); onFile(e.dataTransfer.files?.[0] ?? null); }}
      className={`flex cursor-pointer flex-col items-center gap-1.5 rounded-xl border-2 border-dashed p-6 text-center transition-colors focus-within:border-brand hover:border-brand/60 ${over || file ? "border-brand bg-brand-soft/40" : "border-line"}`}
    >
      <Icon name={file ? "check" : "file"} size={24} />
      <span className="text-sm font-semibold">{file ? file.name : "Elige el archivo o suéltalo aquí"}</span>
      <span className="text-xs text-muted">{file ? "Haz clic para cambiarlo" : note}</span>
      <input type="file" accept=".xlsx,.csv" className="sr-only" onChange={(e) => { onFile(e.target.files?.[0] ?? null); e.target.value = ""; }} />
    </label>
  );
}

/** Tarjetas con las cantidades; al hacer clic se filtran las filas. */
export function CountCards({ items, value, onChange }: { items: { key: string; label: string; count: number; tone: string }[]; value: string; onChange: (k: string) => void }) {
  return (
    <div className="grid grid-cols-2 gap-2.5 sm:grid-cols-4">
      {items.map((i) => (
        <button key={i.key} type="button" aria-pressed={value === i.key} disabled={i.count === 0} onClick={() => onChange(value === i.key ? "" : i.key)}
          className={`rounded-xl border p-3 text-left transition-colors disabled:cursor-default ${value === i.key ? "border-brand ring-1 ring-brand" : "border-line enabled:hover:border-brand/50"}`}>
          <span className={`block font-display text-2xl font-bold tabular-nums ${i.count ? i.tone : "text-muted"}`}>{i.count}</span>
          <span className="block text-xs text-muted">{i.label}</span>
        </button>
      ))}
    </div>
  );
}

function Rows({ rows, done }: { rows: ImportRow[]; done: boolean }) {
  return (
    <div className="max-h-[38vh] overflow-auto rounded-xl border border-line">
      <table className="w-full text-left text-sm">
        <thead className="sticky top-0 border-b border-line bg-bg text-xs text-muted">
          <tr><th className="w-14 px-3 py-2 font-semibold">Fila</th><th className="px-3 py-2 font-semibold">Datos</th><th className="px-3 py-2 font-semibold">Estado</th></tr>
        </thead>
        <tbody>
          {rows.map((r) => {
            const [label, tone] = LABEL[(done && r.result) || r.action];
            const cells = Object.entries(r.cells);
            return (
              <tr key={r.row} className="border-b border-line align-top last:border-0">
                <td className="px-3 py-2 tabular-nums text-muted">{r.row}</td>
                <td className="px-3 py-2">
                  <span className="font-medium">{done && r.code && !cells.some(([, v]) => v === r.code) ? `${r.code} · ` : ""}{cells.slice(0, 3).map(([, v]) => v).join(" · ") || "—"}</span>
                  {r.errors.map((e) => <span key={e} className="mt-0.5 block text-xs text-bad">{e}</span>)}
                  {(!done || r.result === "updated") && r.changes.map((c) => (
                    <span key={c.field} className="mt-0.5 block text-xs text-muted">{c.field}: {c.from} → <b className="text-fg">{c.to}</b></span>
                  ))}
                </td>
                <td className="px-3 py-2"><Chip tone={tone}>{label}</Chip></td>
              </tr>
            );
          })}
        </tbody>
      </table>
    </div>
  );
}

export type ImportSource = {
  template: () => Promise<void>;
  preview: (file: File) => Promise<ImportPreview>;
  save: (file: File, existing: "update" | "skip") => Promise<ImportResult>;
  /** Límite de filas que se avisa al elegir el archivo. */
  max?: number;
  /** «cese»: el archivo da de baja en vez de crear. */
  kind?: "create" | "terminate";
};

/** Listas del motor de registros (REC/RecordImport). */
export function recordsSource(code: string, table: string, title: string, fixed?: Record<string, string>): ImportSource {
  const base = `/records/${code.toUpperCase()}/${table}/import`;
  const fields = Object.fromEntries(Object.entries(fixed ?? {}).map(([k, v]) => [`fixed[${k}]`, v]));
  const name = title.toLowerCase().normalize("NFD").replace(/[^a-z0-9]+/g, "-");
  return {
    template: () => downloadFile(`${base}/template?${new URLSearchParams(fields)}`, `plantilla-${name}.xlsx`),
    preview: (file) => postFile<ImportPreview>(`${base}/preview`, file, fields),
    save: (file, existing) => postFile<ImportResult>(base, file, { ...fields, existing }),
  };
}

export function ImportDialog({ title, source, hint, extra, onClose, onDone }: {
  title: string;
  source: ImportSource;
  hint?: string;
  /** Contenido propio en el primer paso (p. ej. las cargas anteriores). */
  extra?: React.ReactNode;
  onClose: () => void;
  onDone: () => void;
}) {
  const ending = source.kind === "terminate";
  const [file, setFile] = useState<File | null>(null);
  const [preview, setPreview] = useState<ImportPreview | null>(null);
  const [result, setResult] = useState<ImportResult | null>(null);
  const [existing, setExisting] = useState<"update" | "skip" | null>(null);
  const [filter, setFilter] = useState("");
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const top = useRef<HTMLDivElement>(null);

  const run = async (fn: () => Promise<void>) => {
    setBusy(true);
    setError(null);
    try {
      await fn();
      setFilter("");
    } catch (e) {
      const err = e as ApiError;
      setError(Object.values(err.errors ?? {})[0]?.[0] ?? err.detail ?? err.title ?? "No se pudo completar. Inténtalo otra vez.");
    } finally {
      setBusy(false);
      top.current?.scrollIntoView({ block: "nearest" });
    }
  };
  const template = () => run(source.template);
  const review = () => (file ? run(async () => { setPreview(await source.preview(file)); setExisting(null); }) : setError("Falta elegir el archivo de Excel."));
  const save = () => {
    if (preview!.existing > 0 && !existing) return setError(`Falta decidir qué hacer con ${preview!.existing === 1 ? "la fila que ya existe" : `las ${preview!.existing} filas que ya existen`}.`);
    return run(async () => {
      setResult(await source.save(file!, existing ?? "skip"));
      onDone();
    });
  };
  const errorsFile = (rows: ImportRow[]) => run(() => {
    const bad = rows.filter((r) => r.errors.length);
    const columns = [...new Set(bad.flatMap((r) => Object.keys(r.cells)))];
    return downloadFile("/export/xlsx", "filas-con-error.xlsx", {}, {
      title: `${title} · filas con error`, columns: ["Fila", "Qué corregir", ...columns],
      rows: bad.map((r) => [String(r.row), r.errors.join(" "), ...columns.map((c) => r.cells[c] ?? "")]),
    });
  });

  const step = result ? 3 : preview ? 2 : 1;
  const willSave = preview ? preview.new + (existing === "update" ? preview.existing : 0) : 0;
  const shown = (result?.rows ?? preview?.rows ?? []).filter((r) => !filter || (result ? r.result : r.action) === filter || (filter === "same" && ["unchanged", "skipped"].includes(String(r.result))));
  const parts = result ? [
    result.created > 0 && (ending ? `${result.created === 1 ? "se cesó a 1 trabajador" : `se cesó a ${result.created} trabajadores`}` : `${result.created === 1 ? "se creó 1 registro" : `se crearon ${result.created} registros`}`),
    result.updated > 0 && `${result.updated === 1 ? "se actualizó 1" : `se actualizaron ${result.updated}`}`,
    result.unchanged + result.skipped > 0 && `${result.unchanged + result.skipped} ya existía${result.unchanged + result.skipped === 1 ? "" : "n"} y no se tocó${result.unchanged + result.skipped === 1 ? "" : "n"}`,
    result.failed > 0 && `${result.failed} no se ${result.failed === 1 ? "cargó" : "cargaron"} por error`,
  ].filter(Boolean) as string[] : [];
  const sentence = parts.length ? parts.join(parts.length > 2 ? "; " : " y ") : "no hubo cambios";

  return (
    <Modal title={ending ? title : `Importar desde Excel · ${title}`} subtitle={[hint ?? "Carga varios registros de una sola vez.", "Revisa antes de guardar: todavía no se guardó nada.", "Terminado."][step - 1]} icon="download" size="lg" onClose={busy ? () => undefined : onClose}
      footer={result ? <Button variant="primary" onClick={onClose}>Cerrar</Button> : preview ? (
        <>
          <Button onClick={() => { setPreview(null); setError(null); }} disabled={busy}>Subir otro archivo</Button>
          <Button variant="primary" icon="check" loading={busy} onClick={save} disabled={preview.new + preview.existing === 0}>
            {preview.new + preview.existing === 0 ? "No hay nada que guardar" : willSave > 0 ? `${ending ? "Cesar" : "Guardar"} ${willSave} ${ending ? (willSave === 1 ? "trabajador" : "trabajadores") : `fila${willSave === 1 ? "" : "s"}`}` : "Continuar"}
          </Button>
        </>
      ) : (
        <><Button onClick={onClose} disabled={busy}>Cancelar</Button><Button variant="primary" loading={busy} onClick={review}>Revisar archivo</Button></>
      )}>
      <div ref={top} className="space-y-4">
        <ol className="flex flex-wrap gap-x-5 gap-y-1 text-xs font-semibold" aria-label="Pasos">
          {["Plantilla y archivo", "Revisión", "Resultado"].map((t, i) => (
            <li key={t} aria-current={i + 1 === step ? "step" : undefined} className={`flex items-center gap-1.5 ${i + 1 === step ? "text-brand-strong" : "text-muted"}`}>
              <span className={`grid h-5 w-5 place-items-center rounded-full text-[11px] ${i + 1 === step ? "bg-brand text-white" : i + 1 < step ? "bg-ok-soft text-ok" : "bg-bg"}`}>{i + 1 < step ? "✓" : i + 1}</span>{t}
            </li>
          ))}
        </ol>
        {error && <p role="alert" className="flex items-start gap-2 rounded-lg bg-bad-soft px-4 py-3 text-sm text-bad"><Icon name="alert" size={16} />{error}</p>}

        {step === 1 && (
          <div className="grid gap-4 md:grid-cols-2">
            <section className="space-y-3 rounded-xl border border-line p-4">
              <h3 className="text-sm font-semibold">1. Descarga la plantilla y complétala</h3>
              <p className="text-xs leading-relaxed text-muted">Una fila por registro. Trae listas para elegir y una hoja «Cómo llenar» que explica cada columna. Lo que lleva * es obligatorio.</p>
              <Button icon="download" onClick={template} disabled={busy}>Descargar plantilla</Button>
            </section>
            <section className="space-y-3 rounded-xl border border-line p-4">
              <h3 className="text-sm font-semibold">2. Sube el archivo completado</h3>
              <FileDrop file={file} onFile={(f) => { setFile(f); setError(null); }} note={`Excel (.xlsx) o CSV · hasta ${source.max ?? 500} filas`} />
            </section>
            {extra && <div className="md:col-span-2">{extra}</div>}
          </div>
        )}

        {step === 2 && preview && (
          <>
            <CountCards value={filter} onChange={setFilter} items={ending ? [
              { key: "terminate", label: "Se cesarán", count: preview.new, tone: "text-amber-ink" },
              { key: "error", label: "Con error (no se aplican)", count: preview.with_errors, tone: "text-bad" },
            ] : [
              { key: "create", label: "Nuevas", count: preview.new, tone: "text-ok" },
              { key: "update", label: "Ya existen, con cambios", count: preview.existing, tone: "text-amber-ink" },
              { key: "unchanged", label: "Ya existen, iguales", count: preview.unchanged, tone: "text-fg" },
              { key: "error", label: "Con error (no se cargan)", count: preview.with_errors, tone: "text-bad" },
            ]} />
            {preview.existing > 0 && (
              <section className="space-y-2.5 rounded-xl bg-amber-soft/60 p-4">
                <h3 className="text-sm font-semibold">{preview.existing === 1 ? "Hay 1 registro que ya existe. ¿Actualizas sus datos?" : `Hay ${preview.existing} registros que ya existen. ¿Actualizas sus datos?`}</h3>
                <ChoiceCards<"update" | "skip"> label="Registros que ya existen" value={existing} onChange={(v) => { setExisting(v); setError(null); }} options={[
                  { value: "update", title: "Sí, actualizarlos", detail: preview.can_update ? "Se guardan los datos del Excel. Las celdas vacías no borran nada." : "Tu rol no puede actualizar registros.", disabled: !preview.can_update },
                  { value: "skip", title: "No, dejarlos como están", detail: "Solo se crean los nuevos." },
                ]} />
              </section>
            )}
          </>
        )}

        {result && (
          <>
            <div role="status" className={`flex items-start gap-3 rounded-xl p-4 ${result.failed ? "bg-amber-soft" : "bg-ok-soft"}`}>
              <Icon name={result.failed ? "alert" : "check"} size={20} />
              <p className="text-sm font-semibold">{sentence[0].toUpperCase() + sentence.slice(1)}.</p>
            </div>
            <CountCards value={filter} onChange={setFilter} items={ending ? [
              { key: "terminated", label: "Cesados", count: result.created, tone: "text-ok" },
              { key: "error", label: "No se aplicaron", count: result.failed, tone: "text-bad" },
            ] : [
              { key: "created", label: "Creadas", count: result.created, tone: "text-ok" },
              { key: "updated", label: "Actualizadas", count: result.updated, tone: "text-ok" },
              { key: "same", label: "Ya existían, sin tocar", count: result.unchanged + result.skipped, tone: "text-fg" },
              { key: "error", label: "No se cargaron", count: result.failed, tone: "text-bad" },
            ]} />
          </>
        )}

        {step > 1 && (
          <>
            {(result?.failed ?? preview?.with_errors ?? 0) > 0 && (
              <div className="flex flex-wrap items-center justify-between gap-2 text-sm">
                <span className="text-muted">Corrige las filas con error y vuelve a subirlas: lo ya guardado no se duplica.</span>
                <Button size="sm" icon="download" disabled={busy} onClick={() => errorsFile((result ?? preview)!.rows)}>Descargar filas con error</Button>
              </div>
            )}
            <Rows rows={shown} done={!!result} />
          </>
        )}
      </div>
    </Modal>
  );
}
