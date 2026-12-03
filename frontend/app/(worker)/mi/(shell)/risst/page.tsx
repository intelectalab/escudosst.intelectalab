"use client";

// RISST en la app del trabajador (M-RIS SCR-RIS-04): el Reglamento Interno de SST vigente con un índice navegable (sus títulos)
// y el botón «Recibí el RISST», que firma la entrega con tu PIN o tu firma (la misma evidencia que en «Mis pendientes»).

import { useCallback, useEffect, useMemo, useState } from "react";
import { Alert, BigButton, Empty, Loading, Pill, SignSheet, Title } from "@/components/worker/WorkerUi";
import { useWorker } from "@/components/worker/WorkerContext";
import { errorText, fmtDate, openProtectedFile, safeHtml, workerApi } from "@/lib/workerApp";

type Risst = {
  version_id: string; title: string; version_number: number; effective_on: string | null; content_html: string | null; file_id: string | null;
  delivery: { id: string; status: string; signed: boolean; delivered_on: string | null } | null;
};

/** Agrega un ancla a cada título (h1 a h3) del contenido y devuelve el índice para navegarlo. */
function withIndex(html: string): { html: string; index: { id: string; text: string; level: number }[] } {
  if (typeof window === "undefined") return { html: "", index: [] };
  const doc = new DOMParser().parseFromString(safeHtml(html), "text/html");
  const index: { id: string; text: string; level: number }[] = [];
  doc.querySelectorAll("h1, h2, h3").forEach((h, i) => {
    const text = (h.textContent ?? "").trim();
    if (!text) return;
    const id = `risst-${i}`;
    h.setAttribute("id", id);
    index.push({ id, text, level: Number(h.tagName.slice(1)) });
  });
  return { html: doc.body.innerHTML, index };
}

export default function MyRisstPage() {
  const { reload } = useWorker();
  const [data, setData] = useState<Risst | null | undefined>(undefined);
  const [error, setError] = useState<string | null>(null);
  const [sign, setSign] = useState(false);
  const [done, setDone] = useState(false);
  const load = useCallback(() => workerApi<Risst | null>("/risst").then(setData).catch((e) => setError(errorText(e))), []);
  useEffect(() => {
    void load();
  }, [load]);
  const content = useMemo(() => (data?.content_html ? withIndex(data.content_html) : null), [data?.content_html]);

  return (
    <>
      <Title sub="El Reglamento Interno de Seguridad y Salud en el Trabajo de tu empresa.">RISST</Title>
      {done && <Alert tone="ok">Firmaste la recepción del RISST. ¡Gracias!</Alert>}
      {error && <Alert>{error}</Alert>}
      {data === undefined && !error && <Loading />}
      {data === null && <Empty text="Tu empresa aún no tiene un RISST vigente." />}
      {data && (
        <section className="space-y-4">
          <div className="flex flex-wrap items-start justify-between gap-2">
            <span className="min-w-0">
              <b className="block leading-tight">{data.title}</b>
              <span className="text-sm text-muted">{[`versión ${data.version_number}`, data.effective_on ? `vigente desde ${fmtDate(data.effective_on)}` : null].filter(Boolean).join(" · ")}</span>
            </span>
            {data.delivery?.signed ? <Pill tone="ok">Recibido{data.delivery.delivered_on ? ` · ${fmtDate(data.delivery.delivered_on)}` : ""}</Pill> : <Pill tone="amber">Falta firmar la recepción</Pill>}
          </div>
          {content && content.index.length > 0 && (
            <nav aria-label="Índice del RISST" className="rounded-2xl border border-line bg-surface p-4">
              <p className="mb-2 font-semibold">Índice</p>
              <ol className="space-y-1.5 text-sm">
                {content.index.map((h) => (
                  <li key={h.id} className={h.level > 2 ? "pl-4" : ""}>
                    <a href={`#${h.id}`} className="text-brand underline">{h.text}</a>
                  </li>
                ))}
              </ol>
            </nav>
          )}
          {content ? (
            <article className="prose max-w-none rounded-2xl border border-line bg-surface p-4 text-sm [&_h1]:scroll-mt-20 [&_h2]:scroll-mt-20 [&_h3]:scroll-mt-20"
              dangerouslySetInnerHTML={{ __html: content.html }} />
          ) : !data.file_id ? <Empty text="El RISST no tiene texto para leer aquí. Pide una copia al área de SST." /> : null}
          {data.file_id && (
            <BigButton variant="secondary" onClick={() => openProtectedFile(`/files/${data.file_id}`).catch((e) => setError(errorText(e)))}>Abrir el documento del RISST</BigButton>
          )}
          {data.delivery && !data.delivery.signed && <BigButton onClick={() => setSign(true)}>Recibí el RISST</BigButton>}
          {!data.delivery && <p className="text-sm text-muted">Aún no tienes una entrega del RISST asignada. Consulta al área de SST.</p>}
        </section>
      )}
      {sign && data?.delivery && (
        <SignSheet kind="risst" id={data.delivery.id} onClose={() => setSign(false)}
          onSigned={() => {
            setSign(false);
            setDone(true);
            void load();
            void reload();
          }} />
      )}
    </>
  );
}
