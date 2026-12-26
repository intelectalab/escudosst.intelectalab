"use client";

// Declaraciones xAPI y conexión con el LRS de la empresa (M-AUL SCR-AUL-25 y 26).

import { Suspense } from "react";
import { useApp } from "@/components/AppContext";
import { NoAccess, useAulAccess } from "@/components/modules/AulAdmin";
import { AulStatements } from "@/components/modules/AulStatements";

export default function AulStatementsPage() {
  const { company } = useApp();
  const { ok, readOnly } = useAulAccess();
  if (!ok || ["worker", "external_learner"].includes(company.role.code)) return <NoAccess text="Tu rol no ve las declaraciones de los cursos." />;
  return <Suspense><AulStatements readOnly={readOnly} /></Suspense>;
}
