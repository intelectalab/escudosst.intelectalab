// Texto con formato del editor tipo Word (components/ui/RichTextEditor.tsx). Es el gemelo de
// backend/app/Core/Support/RichText.php: el servidor limpia al guardar y al mostrar; aquí se limpia otra vez antes de
// pintar en el navegador (por si llega HTML viejo o por otra vía) y se convierten los textos simples de antes.

/** Columnas de texto largo que se escriben con el editor (gemelo de RichText::isRichField en el servidor). */
export const isRichField = (name: string): boolean => name.endsWith("_html") || ["refund_policy", "body_template"].includes(name);

/** ¿Es HTML (del editor o de los módulos que ya lo guardaban)? Si no, es texto simple de antes. */
export const isHtml = (v: string | null | undefined): boolean =>
  !!v && /<\s*\/?\s*(p|h[1-6]|ul|ol|li|br|strong|em|b|i|u|s|a|div|span|blockquote|img|pre|table)\b[^>]*>/i.test(v);

const esc = (s: string) => s.replace(/&/g, "&amp;").replace(/</g, "&lt;").replace(/>/g, "&gt;").replace(/"/g, "&quot;");
const heading = (hashes: string, text: string) => {
  const h = Math.max(2, hashes.length);
  return `<h${h}>${esc(text)}</h${h}>`;
};

/** Texto simple de antes → HTML (párrafos, «##» títulos, «- » viñetas, «> » nota). Todo escapado. */
export function plainToHtml(text: string): string {
  const out: string[] = [];
  for (const block of text.replace(/\r\n?/g, "\n").trim().split(/\n\s*\n/)) {
    let lines = block.split("\n").map((l) => l.trimEnd()).filter((l) => l.trim());
    if (!lines.length) continue;
    const h = lines[0].trim().match(/^(#{1,3})\s+(.+)$/);
    if (lines.length === 1 && h) out.push(heading(h[1], h[2]));
    else if (lines.every((l) => /^\s*[-•*]\s+/.test(l))) out.push(`<ul>${lines.map((l) => `<li>${esc(l.replace(/^\s*[-•*]\s+/, ""))}</li>`).join("")}</ul>`);
    else if (lines.every((l) => l.trimStart().startsWith(">"))) out.push(`<blockquote>${lines.map((l) => esc(l.trimStart().slice(1).trimStart())).join("<br>")}</blockquote>`);
    else {
      if (h) {
        out.push(heading(h[1], h[2]));
        lines = lines.slice(1);
      }
      out.push(`<p>${lines.map(esc).join("<br>")}</p>`);
    }
  }
  return out.join("");
}

const ALLOWED: Record<string, string[]> = {
  p: ["class"], h1: ["class"], h2: ["class"], h3: ["class"], h4: ["class"], blockquote: ["class"], li: ["class"], pre: ["class"], span: ["class", "style"],
  br: [], strong: [], b: [], em: [], i: [], u: [], s: [], sub: [], sup: [], code: [], ul: [], ol: [],
  table: [], thead: [], tbody: [], tfoot: [], tr: [], hr: [], th: ["colspan", "rowspan"], td: ["colspan", "rowspan"],
  a: ["href", "target", "class"], img: ["src", "alt", "width", "height"],
};
const DROP = "script,style,iframe,object,embed,template,noscript,svg,math,link,meta,form,input,button,textarea,select";
const okClass = (c: string) => /^ql-(align-(center|right|justify)|indent-[1-8]|size-(small|large|huge))$/.test(c);
// Colores del editor (letra y fondo): solo #hex o rgb()/rgba(); ningún otro estilo pasa.
const COLOR = /^(#[0-9a-f]{3}|#[0-9a-f]{6}|rgba?\(\s*\d{1,3}\s*,\s*\d{1,3}\s*,\s*\d{1,3}\s*(,\s*(0|1|0?\.\d+)\s*)?\))$/i;
/** Deja del atributo style solo color y background-color con un color válido ("" si no queda nada). */
export function safeStyle(style: string): string {
  return style
    .split(";")
    .map((d) => d.split(":"))
    .filter((p) => p.length === 2 && ["color", "background-color"].includes(p[0].trim().toLowerCase()) && COLOR.test(p[1].trim()))
    .map((p) => `${p[0].trim().toLowerCase()}: ${p[1].trim()}`)
    .join("; ");
}
const okHref = (v: string) => /^(https?:|mailto:|tel:|\/(?!\/)|#)/i.test(v.trim());
const okSrc = (v: string) => /^(https:|\/(?!\/))/i.test(v.trim());

/**
 * Deja solo etiquetas y atributos seguros (misma lista que el servidor). Sin navegador (render en el servidor de Next)
 * devuelve el texto escapado: el HTML ya viene limpio desde la API y se pinta del lado del cliente.
 */
/**
 * Para el HTML que se arma en el servidor (sin DOMParser): el texto ya viene limpio de la API, y aquí se quita además
 * cualquier elemento activo, atributo on* o enlace javascript: que hubiera quedado (defensa en profundidad).
 */
export function stripActiveHtml(html: string): string {
  return html
    .replace(/<(script|style|iframe|object|embed|svg|math|template|noscript|frame|frameset|base|link|meta|form)\b[\s\S]*?(<\/\1\s*>|$)/gi, "")
    .replace(/<\/?(script|style|iframe|object|embed|svg|math|template|noscript|frame|frameset|base|link|meta|form|input|button|textarea|select|details)\b[^>]*>/gi, "")
    .replace(/\s(on[a-z]+|formaction|srcdoc|xlink:href)\s*=\s*("[^"]*"|'[^']*'|[^\s>]+)/gi, "")
    .replace(/\s(href|src)\s*=\s*("|')?\s*(javascript|vbscript|data):[^"'\s>]*("|')?/gi, "");
}

export function sanitizeHtml(html: string): string {
  if (typeof window === "undefined") return esc(html.replace(/<[^>]*>/g, " "));
  const doc = new DOMParser().parseFromString(html, "text/html");
  doc.body.querySelectorAll(DROP).forEach((n) => n.remove());
  const walk = (el: Element) => {
    for (const child of Array.from(el.children)) {
      const tag = child.tagName.toLowerCase();
      const allowed = ALLOWED[tag];
      if (!allowed) {
        // Etiqueta no permitida: se queda su contenido, sin la etiqueta.
        walk(child);
        child.replaceWith(...Array.from(child.childNodes));
        continue;
      }
      for (const a of Array.from(child.attributes)) {
        const name = a.name.toLowerCase();
        if (!allowed.includes(name)) child.removeAttribute(a.name);
        else if (name === "href" && !okHref(a.value)) child.removeAttribute(a.name);
        else if (name === "src" && !okSrc(a.value)) child.removeAttribute(a.name);
        else if (name === "target" && a.value !== "_blank") child.removeAttribute(a.name);
        else if (name === "style") {
          const keep = safeStyle(a.value);
          if (keep) child.setAttribute("style", keep);
          else child.removeAttribute("style");
        } else if (name === "class") {
          const keep = a.value.split(/\s+/).filter(okClass);
          if (keep.length) child.setAttribute("class", keep.join(" "));
          else child.removeAttribute("class");
        }
      }
      if (tag === "a") child.setAttribute("rel", "noopener noreferrer nofollow");
      walk(child);
    }
  };
  walk(doc.body);
  return doc.body.innerHTML;
}

/** HTML listo para pintar: limpio si ya era HTML; convertido y escapado si era texto simple. */
export const toSafeHtml = (v: string | null | undefined): string => (!v ? "" : sanitizeHtml(isHtml(v) ? v : plainToHtml(v)));

/** Texto visible (para contar caracteres o hacer extractos). */
export function htmlToText(v: string | null | undefined): string {
  if (!v) return "";
  if (!isHtml(v)) return v.trim();
  return v
    .replace(/<br\s*\/?>/gi, "\n")
    .replace(/<\/(p|h[1-6]|li|blockquote|pre)>/gi, "\n")
    .replace(/<li[^>]*>/gi, "- ")
    .replace(/<[^>]+>/g, "")
    .replace(/&nbsp;/g, " ")
    .replace(/&lt;/g, "<")
    .replace(/&gt;/g, ">")
    .replace(/&quot;/g, '"')
    .replace(/&#39;/g, "'")
    .replace(/&amp;/g, "&")
    .replace(/\n{3,}/g, "\n\n")
    .trim();
}
