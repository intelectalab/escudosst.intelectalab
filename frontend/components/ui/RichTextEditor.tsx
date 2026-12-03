"use client";

// Editor de texto con barra tipo Word (Quill 2): negrita, cursiva, subrayado, tachado, títulos, listas, cita, enlaces,
// imágenes y alineación. Un solo componente para todo el sistema (ayuda, boletín, novedades, políticas, RISST,
// documentos, procedimientos, actas, lecciones y modelos de catálogo).
// Entrega HTML; el servidor lo vuelve a limpiar al guardar (backend/app/Core/Support/RichText.php).
// Si recibe un texto simple de antes, lo convierte a párrafos para poder seguir editándolo.

import "quill/dist/quill.snow.css";
import { useEffect, useRef, useState } from "react";
import { htmlToText, isHtml, plainToHtml, sanitizeHtml } from "@/lib/richText";

type Props = {
  value: string | null | undefined;
  onChange: (html: string) => void;
  /** Texto de ayuda dentro del editor vacío. */
  placeholder?: string;
  /** Alto mínimo del área de escritura, en px. */
  minHeight?: number;
  /** Máximo de caracteres visibles (sin contar etiquetas). Se muestra el conteo. */
  maxLength?: number;
  /** id del área editable (para enlazar con un <label htmlFor>). */
  id?: string;
  ariaLabel?: string;
  disabled?: boolean;
  /** Sin imágenes (p. ej. textos que salen por correo). */
  noImages?: boolean;
};

// Nombres en español para cada botón (Quill no los trae).
const TITLES: Record<string, string> = {
  bold: "Negrita (Ctrl+B)",
  italic: "Cursiva (Ctrl+I)",
  underline: "Subrayado (Ctrl+U)",
  strike: "Tachado",
  blockquote: "Cita o nota",
  link: "Enlace",
  image: "Imagen (desde una dirección https)",
  clean: "Quitar formato",
  "list:ordered": "Lista numerada",
  "list:bullet": "Lista con viñetas",
  "align:": "Alinear a la izquierda",
  "align:center": "Centrar",
  "align:right": "Alinear a la derecha",
  "align:justify": "Justificar",
};

const toEditorHtml = (v: string | null | undefined) => (!v ? "" : isHtml(v) ? v : plainToHtml(v));

/** Lo que entrega Quill, limpio: sin espacios duros de más y vacío si no hay texto ni imagen. */
function output(html: string): string {
  const clean = html.replace(/&nbsp;/g, " ").replace(/ /g, " ");
  return htmlToText(clean) === "" && !/<img\b/i.test(clean) ? "" : clean;
}

export function RichTextEditor({ value, onChange, placeholder, minHeight = 220, maxLength, id, ariaLabel, disabled, noImages }: Props) {
  const host = useRef<HTMLDivElement>(null);
  const quill = useRef<import("quill").default | null>(null);
  const last = useRef<string>("");
  const changeRef = useRef(onChange);
  changeRef.current = onChange;
  const [count, setCount] = useState(() => htmlToText(value).length);
  const [failed, setFailed] = useState(false);

  useEffect(() => {
    let alive = true;
    (async () => {
      try {
        const { default: Quill } = await import("quill");
        if (!alive || !host.current || quill.current) return;
        const box = document.createElement("div");
        host.current.appendChild(box);
        const q = new Quill(box, {
          theme: "snow",
          placeholder: placeholder ?? "Escribe aquí…",
          modules: {
            toolbar: {
              container: [
                [{ header: [2, 3, 4, false] }],
                ["bold", "italic", "underline", "strike"],
                [{ list: "ordered" }, { list: "bullet" }, "blockquote"],
                [{ align: [] }],
                noImages ? ["link"] : ["link", "image"],
                ["clean"],
              ],
              handlers: {
                // Imagen por dirección: no se incrustan archivos dentro del texto (pesarían en la base de datos).
                image() {
                  const url = window.prompt("Dirección de la imagen (debe empezar con https://):", "https://");
                  if (!url) return;
                  if (!/^https:\/\/\S+$/i.test(url.trim())) {
                    window.alert("La imagen debe ser una dirección https://");
                    return;
                  }
                  const range = q.getSelection(true);
                  q.insertEmbed(range.index, "image", url.trim(), "user");
                },
              },
            },
          },
        });
        // Accesibilidad: nombre del área editable y títulos en español en la barra.
        q.root.setAttribute("aria-label", ariaLabel ?? "Texto con formato");
        q.root.setAttribute("aria-multiline", "true");
        q.root.setAttribute("role", "textbox");
        if (id) q.root.id = id;
        q.root.style.minHeight = `${minHeight}px`;
        const toolbar = host.current.querySelector(".ql-toolbar");
        toolbar?.setAttribute("aria-label", "Formato del texto");
        toolbar?.querySelectorAll("button").forEach((b) => {
          const fmt = Array.from(b.classList).find((c) => c.startsWith("ql-"))?.slice(3) ?? "";
          const key = b.value !== undefined && (fmt === "list" || fmt === "align") ? `${fmt}:${b.value}` : fmt;
          const t = TITLES[key];
          if (t) {
            b.title = t;
            b.setAttribute("aria-label", t);
          }
        });
        toolbar?.querySelectorAll(".ql-picker-label").forEach((p) => p.setAttribute("aria-label", p.closest(".ql-header") ? "Tipo de texto" : "Alineación"));

        const initial = toEditorHtml(value);
        if (initial) q.setContents(q.clipboard.convert({ html: sanitizeHtml(initial) }), "silent");
        last.current = output(q.getSemanticHTML());
        setCount(htmlToText(last.current).length);
        q.enable(!disabled);
        q.on("text-change", () => {
          const html = output(q.getSemanticHTML());
          last.current = html;
          setCount(htmlToText(html).length);
          changeRef.current(html);
        });
        quill.current = q;
      } catch {
        if (alive) setFailed(true);
      }
    })();
    return () => {
      alive = false;
    };
    // Se crea una sola vez; los cambios de valor desde afuera se aplican en el efecto de abajo.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  // Valor cambiado desde afuera (p. ej. al elegir otro artículo o al restaurar una versión).
  useEffect(() => {
    const q = quill.current;
    if (!q) return;
    const incoming = toEditorHtml(value);
    if (output(incoming) === last.current) return;
    q.setContents(q.clipboard.convert({ html: sanitizeHtml(incoming) }), "silent");
    last.current = output(q.getSemanticHTML());
    setCount(htmlToText(last.current).length);
  }, [value]);

  useEffect(() => {
    quill.current?.enable(!disabled);
  }, [disabled]);

  if (failed) {
    // Si el editor no carga (p. ej. sin conexión), se puede seguir escribiendo en texto simple.
    return (
      <textarea
        id={id}
        aria-label={ariaLabel}
        className="input min-h-[160px] w-full"
        value={htmlToText(value)}
        maxLength={maxLength}
        disabled={disabled}
        onChange={(e) => onChange(plainToHtml(e.target.value))}
      />
    );
  }

  const over = maxLength !== undefined && count > maxLength;
  return (
    <div className={`rich-editor ${disabled ? "opacity-70" : ""}`}>
      <div ref={host} />
      {maxLength !== undefined && (
        <p className={`mt-1 text-right text-xs ${over ? "font-semibold text-red-700" : "text-muted"}`} aria-live="polite">
          {count.toLocaleString("es-PE")} / {maxLength.toLocaleString("es-PE")} caracteres{over ? " · el texto es muy largo" : ""}
        </p>
      )}
    </div>
  );
}

/**
 * Muestra un texto con formato: limpio (lista blanca) si es HTML; si es texto simple de antes, convertido a párrafos.
 * Se pinta en el navegador para limpiar con el DOM (en el servidor de Next se muestra el texto sin formato).
 */
export function RichTextView({ value, className = "" }: { value: string | null | undefined; className?: string }) {
  const [html, setHtml] = useState<string | null>(null);
  useEffect(() => {
    setHtml(sanitizeHtml(toEditorHtml(value)));
  }, [value]);
  if (html === null) return <div className={`rich-text whitespace-pre-line ${className}`}>{htmlToText(value)}</div>;
  return <div className={`rich-text ${className}`} dangerouslySetInnerHTML={{ __html: html }} />;
}
