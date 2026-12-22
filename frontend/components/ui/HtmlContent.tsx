// Muestra HTML del editor tipo Word. Sirve en páginas del servidor y del navegador:
// - en el navegador se vuelve a limpiar con la lista blanca (lib/richText);
// - en el servidor de Next la API ya lo entrega limpio (RichText::clean en Laravel) y además se quitan elementos activos,
//   atributos on* y enlaces javascript: (stripActiveHtml), porque al hidratar React no reemplaza ese HTML.
// Úsalo solo con HTML que venga de la API de EscudoSST.

import { sanitizeHtml, stripActiveHtml } from "@/lib/richText";

export function HtmlContent({ html, className = "" }: { html: string; className?: string }) {
  const out = typeof window === "undefined" ? stripActiveHtml(html) : sanitizeHtml(html);
  return <div className={`rich-text ${className}`} dangerouslySetInnerHTML={{ __html: out }} />;
}
