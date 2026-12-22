// Enlaces armados con datos (formularios públicos, registros, analítica): solo se aceptan esquemas seguros.
// Un «javascript:», «data:» u otro esquema no se convierte en enlace; la pantalla muestra el texto sin vínculo.

/** URL absoluta http o https; cualquier otro esquema (javascript:, data:, vbscript:, //otro-sitio) devuelve undefined. */
export function safeHttpUrl(value: string | null | undefined): string | undefined {
  if (!value) return undefined;
  const v = value.trim();
  if (!/^https?:\/\//i.test(v)) return undefined;
  try {
    const u = new URL(v);
    return u.protocol === "http:" || u.protocol === "https:" ? u.href : undefined;
  } catch {
    return undefined;
  }
}

/** Ruta del mismo sitio («/algo»); no acepta «//otro-sitio», «/\otro-sitio» ni esquemas. */
export function safeSitePath(value: string | null | undefined): string | undefined {
  if (!value) return undefined;
  const v = value.trim();
  return /^\/(?![\/\\])/.test(v) && !/[\u0000-\u001f]/.test(v) ? v : undefined;
}

/** Tipos que el navegador puede mostrar en una pestaña o un visor sin ejecutar código (sin HTML, SVG ni XML). */
const VIEWABLE = new Set(["application/pdf", "image/png", "image/jpeg", "image/gif", "image/webp", "image/bmp", "text/plain"]);

/**
 * Archivo descargado con la sesión que se va a abrir como página (window.open, iframe, location): una URL blob: tiene el
 * mismo origen que la aplicación, así que un HTML o SVG ejecutaría scripts con la sesión. Si el tipo no es de la lista
 * segura se entrega como descarga (application/octet-stream). Con `expected` (el tipo guardado del archivo, p. ej. PDF)
 * se fuerza ese tipo cuando es de la lista segura, aunque el servidor responda otro.
 */
export function inertBlob(blob: Blob, expected?: string | null): Blob {
  const want = (expected ?? "").split(";")[0].trim().toLowerCase();
  if (want && VIEWABLE.has(want)) return blob.type === want ? blob : new Blob([blob], { type: want });
  const type = blob.type.split(";")[0].trim().toLowerCase();
  return VIEWABLE.has(type) ? blob : new Blob([blob], { type: "application/octet-stream" });
}
