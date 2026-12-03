"use client";

// «Mi disponibilidad» del capacitador (M-AUL SCR-AUL-12): calendario semanal con sus franjas por modalidad y sede.

import { useApp } from "@/components/AppContext";
import { NoAccess, useAulAccess } from "@/components/modules/AulAdmin";
import { AulMyAvailability } from "@/components/modules/AulTrainer";

export default function AulAvailabilityPage() {
  const { company } = useApp();
  const { ok, readOnly } = useAulAccess();
  if (!ok || ["worker", "external_learner"].includes(company.role.code)) return <NoAccess text="Tu rol no registra disponibilidad en el aula." />;
  return <AulMyAvailability readOnly={readOnly} />;
}
