"use client";

// TRB-04 · Mi legajo: los documentos de su legajo SST (contrato, DNI, certificados…) con su vigencia. Solo ve los suyos.

import { useEffect, useState } from "react";
import { Alert, Empty, Loading, Panel, Pill, Title, type Tone } from "@/components/worker/WorkerUi";
import { errorText, fmtDate, openProtectedFile, workerApi } from "@/lib/workerApp";

type Doc = { id: string; document_kind: string; title: string | null; issued_on: string | null; expires_on: string | null; has_file: boolean; validity: "valid" | "expiring" | "expired" };

const KIND: Record<string, string> = { id_document: "Documento de identidad", contract: "Contrato", data_consent: "Consentimiento de datos", delivery_receipt: "Cargo de entrega", induction_record: "Registro de inducción", license: "Licencia", certificate: "Certificado", sctr_certificate: "Certificado SCTR", other: "Otro" };
const VALIDITY: Record<Doc["validity"], [string, Tone]> = { valid: ["Vigente", "ok"], expiring: ["Por vencer", "amber"], expired: ["Vencido", "bad"] };

export default function MyFilesPage() {
  const [docs, setDocs] = useState<Doc[] | null>(null);
  const [err, setErr] = useState<string | null>(null);
  useEffect(() => {
    workerApi<Doc[]>("/documents").then(setDocs).catch((e) => { setErr(errorText(e)); setDocs([]); });
  }, []);
  const open = (d: Doc) => openProtectedFile(`/me/worker/documents/${d.id}/file`).catch((e) => setErr(errorText(e)));

  return (
    <>
      <Title sub="Los documentos de tu legajo y hasta cuándo valen. Si falta o venció alguno, avísale a Recursos Humanos.">Mi legajo</Title>
      {err && <Alert>{err}</Alert>}
      <Panel>
        {!docs ? <Loading /> : docs.length === 0 ? <Empty text="Aún no hay documentos en tu legajo." /> : (
          <ul className="divide-y divide-line">
            {docs.map((d) => (
              <li key={d.id} className="flex flex-wrap items-center justify-between gap-2 py-3">
                <span className="min-w-0">
                  <b className="block text-sm">{d.title || KIND[d.document_kind] || d.document_kind}</b>
                  <span className="text-xs text-muted">
                    {KIND[d.document_kind] ?? d.document_kind}{d.issued_on ? ` · desde ${fmtDate(d.issued_on)}` : ""}{d.expires_on ? ` · vence ${fmtDate(d.expires_on)}` : " · sin vencimiento"}
                  </span>
                </span>
                <span className="flex items-center gap-2">
                  <Pill tone={VALIDITY[d.validity][1]}>{VALIDITY[d.validity][0]}</Pill>
                  {d.has_file && <button type="button" onClick={() => void open(d)} className="min-h-10 rounded-lg border border-line px-3 text-sm font-semibold hover:border-brand">Ver</button>}
                </span>
              </li>
            ))}
          </ul>
        )}
      </Panel>
    </>
  );
}
