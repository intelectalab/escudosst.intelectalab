"use client";

// «Mis foros» en la app del trabajador (M-AUL SCR-AUL-28).

import { MyForums } from "@/components/addons/Forum";
import { Title } from "@/components/worker/WorkerUi";

export default function WorkerForumsPage() {
  return (
    <>
      <Title sub="Pregunta a tu capacitador y conversa con tus compañeros de curso.">Mis foros</Title>
      <MyForums base="/mi/foros" />
    </>
  );
}
