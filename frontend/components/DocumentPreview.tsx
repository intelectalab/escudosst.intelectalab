"use client";

// Vista previa de los documentos imprimibles (/imprimir/...): en vez de abrir una pestaña nueva, el documento se muestra
// en una ventana dentro del sistema con «Descargar PDF» (diálogo de impresión del navegador → «Guardar como PDF») y
// «Cerrar». La sesión vive en la pestaña (sessionStorage), por eso una pestaña nueva pedía iniciar sesión; el marco
// interno es del mismo sitio y comparte la sesión.
// Se activa sola para cualquier enlace a /imprimir/...; para abrir uno desde código: openDocumentPreview(href).

import { useEffect, useRef, useState } from "react";
import { Icon } from "@/components/ui/Icon";

const EVENT = "escudo:document-preview";

export function openDocumentPreview(href: string, title?: string) {
  window.dispatchEvent(new CustomEvent(EVENT, { detail: { href, title } }));
}

/**
 * PDF que arma el servidor (reportes): se ve primero aquí y «Descargar PDF» guarda el mismo archivo, sin pasar por el
 * diálogo de impresión.
 */
export function openPdfPreview(pdf: Blob, fileName: string, title: string) {
  const href = URL.createObjectURL(pdf.type === "application/pdf" ? pdf : new Blob([pdf], { type: "application/pdf" }));
  window.dispatchEvent(new CustomEvent(EVENT, { detail: { href, title, file: fileName } }));
}

export function DocumentPreviewHost() {
  const [doc, setDoc] = useState<{ href: string; title: string; file?: string } | null>(null);
  const [ready, setReady] = useState(false);
  const frame = useRef<HTMLIFrameElement>(null);
  const closeBtn = useRef<HTMLButtonElement>(null);
  const opener = useRef<HTMLElement | null>(null);

  useEffect(() => {
    // Dentro de un documento o de la propia vista previa no se intercepta nada.
    if (window.location.pathname.startsWith("/imprimir") || window.self !== window.top) return;
    const show = (href: string, title?: string, file?: string) => {
      opener.current = document.activeElement as HTMLElement | null;
      setReady(false);
      setDoc((old) => {
        if (old?.file) URL.revokeObjectURL(old.href);
        return { href, title: title?.trim() || "Documento", file };
      });
    };
    const onClick = (e: MouseEvent) => {
      if (e.defaultPrevented || e.button !== 0 || e.ctrlKey || e.metaKey || e.shiftKey || e.altKey) return;
      const a = (e.target as HTMLElement | null)?.closest?.("a[href]") as HTMLAnchorElement | null;
      if (!a) return;
      const url = new URL(a.href, window.location.href);
      if (url.origin !== window.location.origin || !url.pathname.startsWith("/imprimir/")) return;
      e.preventDefault();
      e.stopPropagation();
      show(url.pathname + url.search, a.getAttribute("aria-label") || a.title || a.textContent || undefined);
    };
    const onOpen = (e: Event) => {
      const d = (e as CustomEvent<{ href: string; title?: string; file?: string }>).detail;
      if (d?.href) show(d.href, d.title, d.file);
    };
    document.addEventListener("click", onClick, true);
    window.addEventListener(EVENT, onOpen);
    return () => {
      document.removeEventListener("click", onClick, true);
      window.removeEventListener(EVENT, onOpen);
    };
  }, []);

  useEffect(() => {
    if (!doc) return;
    closeBtn.current?.focus();
    const onKey = (e: KeyboardEvent) => e.key === "Escape" && close();
    window.addEventListener("keydown", onKey);
    const prev = document.body.style.overflow;
    document.body.style.overflow = "hidden";
    return () => {
      window.removeEventListener("keydown", onKey);
      document.body.style.overflow = prev;
    };
  }, [doc]);

  function close() {
    if (doc?.file) URL.revokeObjectURL(doc.href);
    setDoc(null);
    opener.current?.focus?.();
  }

  // El documento trae su propia barra «Imprimir / Guardar PDF»: aquí sobra, la reemplaza la de la vista previa.
  function onLoad() {
    let d: Document | null | undefined = null;
    try {
      d = doc?.file ? null : frame.current?.contentDocument;   // un PDF lo muestra el visor del navegador
    } catch {
      d = null;
    }
    if (d && !d.getElementById("escudo-preview-style")) {
      const s = d.createElement("style");
      s.id = "escudo-preview-style";
      s.textContent = ".no-print{display:none!important}";
      d.head.appendChild(s);
      const t = d.querySelector("h1")?.textContent?.trim();
      if (t && doc && doc.title === "Documento") setDoc({ ...doc, title: t });
    }
    setReady(true);
  }

  function download() {
    if (doc?.file) {
      const a = document.createElement("a");
      a.href = doc.href;
      a.download = doc.file;
      a.click();
      return;
    }
    const w = frame.current?.contentWindow;
    if (!w) return;
    w.focus();
    w.print();
  }

  if (!doc) return null;
  return (
    <div className="fixed inset-0 z-[70] flex items-stretch justify-center bg-black/50 sm:p-4" role="dialog" aria-modal="true" aria-label={`Vista previa: ${doc.title}`}>
      <button className="absolute inset-0 cursor-default" aria-label="Cerrar la vista previa" tabIndex={-1} onClick={close} />
      <div className="relative flex w-full max-w-5xl flex-col overflow-hidden bg-surface shadow-2xl sm:rounded-2xl">
        <header className="flex flex-wrap items-center gap-3 border-b border-line px-4 py-3">
          <span className="grid h-9 w-9 shrink-0 place-items-center rounded-lg bg-brand-soft text-brand"><Icon name="file" size={18} /></span>
          <div className="min-w-0 flex-1">
            <p className="text-xs font-semibold uppercase tracking-wide text-muted">Vista previa</p>
            <h2 className="truncate font-display font-semibold">{doc.title}</h2>
          </div>
          <div className="flex shrink-0 items-center gap-2">
            <button onClick={download} disabled={!ready}
              className="inline-flex h-10 items-center gap-2 rounded-lg bg-brand px-4 text-sm font-semibold text-white hover:bg-brand-strong disabled:opacity-50">
              <Icon name="download" size={17} /> Descargar PDF
            </button>
            <button ref={closeBtn} onClick={close} className="grid h-10 w-10 place-items-center rounded-lg border border-line hover:bg-bg" aria-label="Cerrar" title="Cerrar (Esc)">
              <Icon name="close" size={18} />
            </button>
          </div>
          {!doc.file && <p className="basis-full text-xs text-muted">Al descargar se abre el diálogo de impresión: en «Destino» elige «Guardar como PDF».</p>}
        </header>
        <div className="relative flex-1 bg-bg">
          {!ready && <p className="absolute inset-0 grid place-items-center text-sm text-muted">Preparando el documento…</p>}
          <iframe ref={frame} src={doc.href} title={doc.title} onLoad={onLoad} className={`h-full w-full border-0 transition-opacity ${ready ? "opacity-100" : "opacity-0"}`} />
        </div>
      </div>
    </div>
  );
}
