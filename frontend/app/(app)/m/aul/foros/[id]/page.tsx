"use client";

// Un foro visto por quien lo atiende (M-AUL SCR-AUL-30).

import { Suspense } from "react";
import { useParams } from "next/navigation";
import { useApp } from "@/components/AppContext";
import { ForumView } from "@/components/addons/Forum";
import { AulCrumbs, NoAccess, useAulAccess } from "@/components/modules/AulAdmin";

export default function AulForumPage() {
  const { id } = useParams<{ id: string }>();
  const { company } = useApp();
  const { ok } = useAulAccess();
  if (!ok || ["worker", "external_learner"].includes(company.role.code)) return <NoAccess text="Tu rol no atiende los foros. Los tuyos están en «Mis foros»." />;
  return (
    <div className="space-y-4">
      <AulCrumbs items={[{ label: "Foros", href: "/m/aul/foros" }, { label: "Conversación" }]} />
      <Suspense><ForumView id={id} base="/m/aul/foros" /></Suspense>
    </div>
  );
}
