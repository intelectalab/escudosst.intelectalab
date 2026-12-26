"use client";

// Foros de los cursos (M-AUL SCR-AUL-29 y 30): sin responder, moderación, todos y actividad.

import { Suspense } from "react";
import { useApp } from "@/components/AppContext";
import { NoAccess, useAulAccess } from "@/components/modules/AulAdmin";
import { AulForumsHome } from "@/components/modules/AulForums";

export default function AulForumsPage() {
  const { company } = useApp();
  const { ok, readOnly } = useAulAccess();
  if (!ok || ["worker", "external_learner"].includes(company.role.code)) return <NoAccess text="Tu rol no atiende los foros. Los tuyos están en «Mis foros»." />;
  return <Suspense><AulForumsHome readOnly={readOnly} /></Suspense>;
}
