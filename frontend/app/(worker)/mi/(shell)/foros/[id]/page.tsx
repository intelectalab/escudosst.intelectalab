"use client";

import { Suspense } from "react";
import { useParams } from "next/navigation";
import { ForumView } from "@/components/addons/Forum";

export default function WorkerForumPage() {
  const { id } = useParams<{ id: string }>();
  return <Suspense><ForumView id={id} base="/mi/foros" /></Suspense>;
}
