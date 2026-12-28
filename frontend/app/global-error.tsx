"use client";

import "./globals.css";
import { PageError } from "@/components/PageError";

export default function GlobalError({ error }: { error: Error }) {
  return (
    <html lang="es">
      <body className="font-sans antialiased">
        <PageError error={error} />
      </body>
    </html>
  );
}
