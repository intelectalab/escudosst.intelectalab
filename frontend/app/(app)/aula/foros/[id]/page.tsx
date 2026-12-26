"use client";

import { Suspense } from "react";
import { useParams } from "next/navigation";
import { ForumView } from "@/components/addons/Forum";

export default function LearnerForumPage() {
  const { id } = useParams<{ id: string }>();
  return <Suspense><ForumView id={id} base="/aula/foros" /></Suspense>;
}
