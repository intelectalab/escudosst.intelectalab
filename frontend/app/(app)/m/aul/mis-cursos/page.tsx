"use client";

// «Mis cursos» del capacitador (M-AUL SCR-AUL-13): por calificar, participantes rezagados y mensajes.

import { useApp } from "@/components/AppContext";
import { NoAccess, useAulAccess } from "@/components/modules/AulAdmin";
import { AulMyCourses } from "@/components/modules/AulTrainer";

export default function AulMyCoursesPage() {
  const { company } = useApp();
  const { ok, readOnly } = useAulAccess();
  if (!ok || ["worker", "external_learner"].includes(company.role.code)) return <NoAccess text="Tus cursos están en «Mis cursos» de tu app." />;
  return <AulMyCourses readOnly={readOnly} />;
}
