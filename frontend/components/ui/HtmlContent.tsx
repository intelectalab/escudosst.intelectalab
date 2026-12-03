// Muestra HTML del editor tipo Word. Sirve en páginas del servidor y del navegador:
// - en el navegador se vuelve a limpiar con la lista blanca (lib/richText);
// - en el servidor de Next se pinta tal cual llega, porque la API ya lo entrega limpio (RichText::clean en Laravel).
// Úsalo solo con HTML que venga de la API de EscudoSST.

import { sanitizeHtml } from "@/lib/richText";

export function HtmlContent({ html, className = "" }: { html: string; className?: string }) {
  const out = typeof window === "undefined" ? html : sanitizeHtml(html);
  return <div className={`rich-text ${className}`} dangerouslySetInnerHTML={{ __html: out }} />;
}
