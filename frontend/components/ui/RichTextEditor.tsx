"use client";

// Editor de texto con barra tipo Word (Quill 2), como el del CRM: deshacer y rehacer, estilo del párrafo, tamaño,
// negrita, cursiva, subrayado, tachado, color de letra y de fondo, alineación, listas, sangría, cita, enlaces, imágenes
// y «Insertar dato» ({{dato}}) para las plantillas. Un solo componente para todo el sistema (ayuda, boletín, novedades, políticas, RISST,
// documentos, procedimientos, actas, lecciones y modelos de catálogo).
// Entrega HTML; el servidor lo vuelve a limpiar al guardar (backend/app/Core/Support/RichText.php).
// Si recibe un texto simple de antes, lo convierte a párrafos para poder seguir editándolo.

import "quill/dist/quill.snow.css";
import { promptDialog, alertDialog } from "@/components/ui/Dialogs";
import { forwardRef, useEffect, useImperativeHandle, useRef, useState } from "react";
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
  /** Datos que se insertan como {{clave}} donde está el cursor (plantillas de correo, contratos). */
  variables?: { key: string; label: string }[];
};

/** Para escribir desde afuera donde está el cursor (p. ej. un botón propio de «Insertar dato»). */
export type RichTextEditorHandle = { insert: (text: string) => void };

const UNDO = '<svg viewBox="0 0 18 18"><path class="ql-stroke" d="M6 4 3 7l3 3"/><path class="ql-stroke" d="M3 7h7.5a4 4 0 0 1 0 8H8"/></svg>';
const REDO = '<svg viewBox="0 0 18 18"><path class="ql-stroke" d="m12 4 3 3-3 3"/><path class="ql-stroke" d="M15 7H7.5a4 4 0 0 0 0 8H10"/></svg>';

// Nombres en español para cada botón (Quill no los trae).
const TITLES: Record<string, string> = {
  undo: "Deshacer (Ctrl+Z)",
  redo: "Rehacer (Ctrl+Y)",
  "indent:-1": "Quitar sangría",
  "indent:+1": "Aumentar sangría",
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
  // getSemanticHTML de quill 2.0.3 tiene un aviso de XSS (GHSA-v3m3-f69x-jf25) sin versión corregida: su salida se limpia aquí.
  const clean = sanitizeHtml(html.replace(/&nbsp;/g, " ").replace(/ /g, " "));
  return htmlToText(clean) === "" && !/<img\b/i.test(clean) ? "" : clean;
}

export const RichTextEditor = forwardRef<RichTextEditorHandle, Props>(function RichTextEditor(
  { value, onChange, placeholder, minHeight = 220, maxLength, id, ariaLabel, disabled, noImages, variables },
  ref,
) {
  const host = useRef<HTMLDivElement>(null);
  const quill = useRef<import("quill").default | null>(null);
  const last = useRef<string>("");
  const changeRef = useRef(onChange);
  changeRef.current = onChange;
  const [count, setCount] = useState(() => htmlToText(value).length);
  const [failed, setFailed] = useState(false);

  useImperativeHandle(ref, () => ({
    insert(text: string) {
      const q = quill.current;
      if (!q) return;
      const at = q.getSelection()?.index ?? Math.max(0, q.getLength() - 1);
      const before = at > 0 ? q.getText(at - 1, 1) : "\n";
      const put = /\s/.test(before) ? text : ` ${text}`; // un espacio antes si va pegado a una palabra
      q.insertText(at, put, "user");
      q.setSelection(at + put.length, 0);
    },
  }), []);

  useEffect(() => {
    let alive = true;
    (async () => {
      try {
        const { default: Quill } = await import("quill");
        if (!alive || !host.current || quill.current) return;
        const icons = Quill.import("ui/icons") as Record<string, string>;
        icons.undo = UNDO;
        icons.redo = REDO;
        const box = document.createElement("div");
        host.current.appendChild(box);
        const q = new Quill(box, {
          theme: "snow",
          placeholder: placeholder ?? "Escribe aquí…",
          modules: {
            toolbar: {
              container: [
                ["undo", "redo"],
                [{ header: [2, 3, 4, false] }, { size: ["small", false, "large", "huge"] }],
                ["bold", "italic", "underline", "strike"],
                [{ color: [] }, { background: [] }],
                [{ align: [] }],
                [{ list: "ordered" }, { list: "bullet" }, { indent: "-1" }, { indent: "+1" }],
                noImages ? ["blockquote", "link"] : ["blockquote", "link", "image"],
                ["clean"],
              ],
              handlers: {
                undo: () => q.history.undo(),
                redo: () => q.history.redo(),
                // Imagen por dirección: no se incrustan archivos dentro del texto (pesarían en la base de datos).
                async image() {
                  const url = await promptDialog("Dirección de la imagen", { detail: "Debe empezar con https://", value: "https://", singleLine: true });
                  if (!url) return;
                  if (!/^https:\/\/\S+$/i.test(url.trim())) {
                    void alertDialog("La imagen debe ser una dirección https://");
                    return;
                  }
                  const range = q.getSelection(true);
                  q.insertEmbed(range.index, "image", url.trim(), "user");
                },
              },
            },
            history: { delay: 800, maxStack: 200, userOnly: true },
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
          const key = b.value !== undefined && (fmt === "list" || fmt === "align" || fmt === "indent") ? `${fmt}:${b.value}` : fmt;
          const t = TITLES[key];
          if (t) {
            b.title = t;
            b.setAttribute("aria-label", t);
          }
        });
        const PICKERS: [string, string][] = [[".ql-header", "Tipo de texto"], [".ql-size", "Tamaño de letra"], [".ql-color", "Color de letra"], [".ql-background", "Color de fondo (resaltar)"], [".ql-align", "Alineación"]];
        toolbar?.querySelectorAll(".ql-picker").forEach((p) => {
          const name = PICKERS.find(([sel]) => p.matches(sel))?.[1];
          if (!name) return;
          p.setAttribute("title", name);
          p.querySelector(".ql-picker-label")?.setAttribute("aria-label", name);
        });

        const initial = toEditorHtml(value);
        if (initial) q.setContents(q.clipboard.convert({ html: sanitizeHtml(initial) }), "silent");
        q.history.clear();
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
      {!!variables?.length && !disabled && (
        <div className="mb-1.5 flex flex-wrap items-center gap-1.5">
          <span className="text-xs text-muted">Insertar dato:</span>
          {variables.map((v) => (
            <button
              key={v.key}
              type="button"
              title={`Se reemplaza por: ${v.label.toLowerCase()}`}
              onClick={() => {
                const q = quill.current;
                if (!q) return;
                const at = q.getSelection()?.index ?? Math.max(0, q.getLength() - 1);
                const before = at > 0 ? q.getText(at - 1, 1) : "\n";
                const put = /\s/.test(before) ? `{{${v.key}}}` : ` {{${v.key}}}`;
                q.insertText(at, put, "user");
                q.setSelection(at + put.length, 0);
              }}
              className="rounded-md border border-line bg-surface px-2.5 py-1 text-xs font-semibold hover:border-brand hover:text-brand-strong"
            >
              {v.label}
            </button>
          ))}
        </div>
      )}
      <div ref={host} />
      {maxLength !== undefined && (
        <p className={`mt-1 text-right text-xs ${over ? "font-semibold text-red-700" : "text-muted"}`} aria-live="polite">
          {count.toLocaleString("es-PE")} / {maxLength.toLocaleString("es-PE")} caracteres{over ? " · el texto es muy largo" : ""}
        </p>
      )}
    </div>
  );
});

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
