"use client";

// Subir un video directo al proveedor de la empresa. Se abre y se cierra con una carga completa: solo esta dirección puede conectarse con
// el servidor de subida del proveedor (ver la política de contenido en next.config.ts).

import { useApp } from "@/components/AppContext";
import { NoAccess, useAulAccess } from "@/components/modules/AulAdmin";
import { AulVideoUpload } from "@/components/modules/AulVideoUpload";

export default function AulVideoUploadPage() {
  const { company } = useApp();
  const { ok, readOnly } = useAulAccess();
  if (!ok || readOnly || ["worker", "external_learner", "contractor_admin"].includes(company.role.code)) return <NoAccess text="Tu rol no sube videos de los cursos." />;
  return <AulVideoUpload />;
}
