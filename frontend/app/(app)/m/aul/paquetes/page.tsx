"use client";

// Biblioteca de paquetes SCORM (M-AUL SCR-AUL-23).

import { useApp } from "@/components/AppContext";
import { NoAccess, useAulAccess } from "@/components/modules/AulAdmin";
import { AulScorm } from "@/components/modules/AulScorm";

export default function AulScormPage() {
  const { company } = useApp();
  const { ok, readOnly } = useAulAccess();
  if (!ok || ["worker", "external_learner"].includes(company.role.code)) return <NoAccess text="Tu rol no administra los paquetes de cursos." />;
  return <AulScorm readOnly={readOnly} />;
}
