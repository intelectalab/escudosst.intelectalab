"use client";

// «Mis foros» de quien aprende desde el sistema (participante externo o usuario matriculado).

import { MyForums } from "@/components/addons/Forum";

export default function LearnerForumsPage() {
  return (
    <div className="space-y-4">
      <h1 className="font-display text-2xl font-bold">Mis foros</h1>
      <MyForums base="/aula/foros" />
    </div>
  );
}
