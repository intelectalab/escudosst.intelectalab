"use client";

// Videos de la empresa y su cuenta de video (M-AUL SCR-AUL-31).

import { useApp } from "@/components/AppContext";
import { NoAccess, useAulAccess } from "@/components/modules/AulAdmin";
import { AulVideos } from "@/components/modules/AulVideos";

export default function AulVideosPage() {
  const { company } = useApp();
  const { ok, readOnly } = useAulAccess();
  if (!ok || ["worker", "external_learner", "contractor_admin"].includes(company.role.code)) return <NoAccess text="Tu rol no administra los videos de los cursos." />;
  return <AulVideos readOnly={readOnly} />;
}
