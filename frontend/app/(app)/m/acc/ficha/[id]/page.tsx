"use client";

import { useParams } from "next/navigation";
import { SatSheet } from "@/components/modules/SatSheet";

export default function FichaMinisterio() {
  const { id } = useParams<{ id: string }>();
  return <SatSheet eventId={id} />;
}
