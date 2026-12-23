"use client";

// Botones de la cabecera de cada módulo: «¿Cómo funciona?» (qué es, qué se pone y un ejemplo), «Reportes» y «Ajustes».
// Se abren en una ventana para que la lista del módulo quede arriba y no haya que bajar.

import { useState } from "react";
import { Button } from "@/components/ui/Button";
import { Icon } from "@/components/ui/Icon";
import { Modal } from "@/components/ui/Modal";
import { alertDialog } from "@/components/ui/Dialogs";
import { ApiError } from "@/lib/api";
import { downloadFile } from "@/lib/records";
import { MODULE_GUIDE } from "@/lib/moduleGuide";
import { MODULE_TERMS } from "@/lib/moduleTerms";
import { hasModuleReports, ModuleReports, singleReport } from "./ModuleReports";
import { ModuleSettings, useModuleSettings } from "./ModuleSettings";

/** Nombre del botón de ajustes cuando el genérico no dice de qué son. */
const SETTINGS_LABEL: Record<string, [string, string]> = {
  USR: ["Seguridad de acceso", "Cuánto dura la sesión y cuándo se vuelve a pedir la clave. Vale para toda la empresa."],
  VUL: ["Trabajos prohibidos para menores", "Puestos que un menor de edad no puede ocupar."],
};

export function ModuleActions({ code, name }: { code: string; name: string }) {
  const [open, setOpen] = useState<null | "guide" | "reports" | "settings">(null);
  const settings = useModuleSettings(code);
  const guide = MODULE_GUIDE[code];
  const terms = MODULE_TERMS[code] ?? [];
  const close = () => setOpen(null);
  const single = singleReport(code);
  const [busy, setBusy] = useState(false);
  const download = async () => {
    if (!single) return;
    setBusy(true);
    try {
      await downloadFile(single.path, single.file);
    } catch (e) {
      void alertDialog((e as ApiError).detail ?? (e as ApiError).title, { title: "No se pudo descargar" });
    } finally {
      setBusy(false);
    }
  };
  const [setLabel, setHint] = SETTINGS_LABEL[code] ?? ["Ajustes", "Lo que tu empresa decide para este módulo. Cada cambio queda en el historial."];

  return (
    <div className="flex flex-wrap items-center gap-2">
      {guide && <Button size="sm" variant="ghost" icon="help" onClick={() => setOpen("guide")}>¿Cómo funciona?</Button>}
      {settings.available && <Button size="sm" icon="cog" onClick={() => setOpen("settings")}>{setLabel}</Button>}
      {single && <Button size="sm" icon="download" title={single.title} loading={busy} onClick={download}>Descargar Excel</Button>}
      {!single && hasModuleReports(code) && <Button size="sm" icon="chart" onClick={() => setOpen("reports")}>Reportes</Button>}

      {open === "guide" && guide && (
        <Modal title={name} subtitle="Explicado en palabras simples" icon="help" size="md" onClose={close} footer={<Button variant="primary" onClick={close}>Entendido</Button>}>
          <div className="space-y-5 text-sm leading-relaxed">
            <p className="text-base">{guide.what}</p>
            <dl className="space-y-4">
              {([["pen", "Qué se pone", guide.fill], ["star", "Ejemplo", guide.example], ["link", "Con qué se conecta", guide.connects]] as const).map(([icon, t, d]) => (
                <div key={t} className="flex gap-3">
                  <span className="mt-0.5 text-brand" aria-hidden="true"><Icon name={icon} size={18} /></span>
                  <div><dt className="font-semibold">{t}</dt><dd className="text-muted">{d}</dd></div>
                </div>
              ))}
            </dl>
            {terms.length > 0 && (
              <section className="rounded-xl bg-bg p-4">
                <h3 className="mb-2 font-semibold">Palabras que verás aquí</h3>
                <dl className="space-y-2">
                  {terms.map(([t, d]) => <div key={t}><dt className="inline font-semibold">{t}: </dt><dd className="inline text-muted">{d}</dd></div>)}
                </dl>
              </section>
            )}
          </div>
        </Modal>
      )}
      {open === "reports" && <Modal title={`Reportes · ${name}`} icon="chart" size="xl" onClose={close}><ModuleReports code={code} /></Modal>}
      {open === "settings" && <Modal title={setLabel} subtitle={setHint} icon="cog" size="xl" onClose={close}><ModuleSettings code={code} rows={settings.rows} reload={settings.reload} /></Modal>}
    </div>
  );
}
