"use client";

import { useEffect, useState } from "react";
import { htmlToText, toSafeHtml } from "@/lib/richText";

/**
 * Muestra un texto con formato: limpio (lista blanca) si es HTML; si es texto simple de antes, convertido a párrafos.
 * Se pinta en el navegador para limpiar con el DOM (en el servidor de Next se muestra el texto sin formato).
 */
export function RichTextView({ value, className = "" }: { value: string | null | undefined; className?: string }) {
  const [html, setHtml] = useState<string | null>(null);
  useEffect(() => {
    setHtml(toSafeHtml(value));
  }, [value]);
  if (html === null) return <div className={`rich-text whitespace-pre-line ${className}`}>{htmlToText(value)}</div>;
  return <div className={`rich-text ${className}`} dangerouslySetInnerHTML={{ __html: html }} />;
}
