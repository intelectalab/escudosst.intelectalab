"use client";

import { useParams } from "next/navigation";
import { MinutesBookSheet } from "@/components/modules/ComPrint";

export default function ImprimirLibroActas() {
  const { id } = useParams<{ id: string }>();
  return <MinutesBookSheet committeeId={id} />;
}
