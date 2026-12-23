"use client";

// Asistentes de ACC («Registrar evento»), PTR («Solicitar PETAR») y la carga de TRB desde Excel. Los abre el botón de
// crear de la lista (lib/createFlows.ts); al terminar, la lista se vuelve a cargar.

import { useState } from "react";
import { useCreateFlow } from "@/lib/createFlows";
import { ModuleRecords } from "@/components/records/ModuleRecords";
import { AccWizard } from "./AccWizard";
import { PtrWizard } from "./PtrWizard";
import { TrbImport } from "./TrbImport";
import { PtrBoard } from "./PtrBoard";
import { ActRecurrent } from "./ActRecurrent";

const CODES = ["ACC", "PTR", "TRB", "ACT"];
export const hasModuleWizard = (code: string) => CODES.includes(code);

export function ModuleWizards({ code, readOnly }: { code: string; readOnly: boolean }) {
  const [open, setOpen] = useState<null | "acc" | "ptr" | "import" | "terminate">(null);
  const [version, setVersion] = useState(0);
  // Los asistentes se abren con el único botón de crear, el de la lista.
  useCreateFlow("acc", () => setOpen("acc"), code === "ACC" && !readOnly);
  useCreateFlow("ptr", () => setOpen("ptr"), code === "PTR" && !readOnly);

  const close = () => setOpen(null);
  const done = () => setVersion((v) => v + 1);

  return (
    <div className="space-y-4">
      {/* M-PTR SCR-PTR-01: tablero de permisos activos por sede con su mapa. */}
      {code === "PTR" && <PtrBoard key={`b${version}`} />}
      {/* M-ACT §11: ranking de condiciones recurrentes. */}
      {code === "ACT" && <ActRecurrent key={`r${version}`} />}
      {open === "acc" && <AccWizard onClose={close} onDone={done} />}
      {open === "ptr" && <PtrWizard onClose={close} onDone={done} />}
      {(open === "import" || open === "terminate") && <TrbImport mode={open === "import" ? "upsert" : "terminate"} onClose={close} onDone={done} />}
      <ModuleRecords key={version} code={code} readOnly={readOnly} createExtra={code !== "TRB" ? undefined : { table: "workers", options: [
        { key: "excel", title: "Importar desde Excel", detail: "Para registrar o actualizar varios de una vez, con una plantilla.", icon: "download", onSelect: () => setOpen("import") },
        { key: "cese", title: "Cesar varios desde Excel", detail: "Para dar de baja a varios de una vez.", icon: "logout", onSelect: () => setOpen("terminate") },
      ] }} />
    </div>
  );
}
