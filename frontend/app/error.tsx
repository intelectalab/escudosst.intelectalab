"use client";

import { PageError } from "@/components/PageError";

export default function ErrorPage({ error }: { error: Error }) {
  return <PageError error={error} />;
}
