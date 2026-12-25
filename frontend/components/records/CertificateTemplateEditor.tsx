"use client";

// Vista previa de la plantilla de certificado (M-CAP SCR-CAP-11) con datos de ejemplo, resaltados para distinguir lo que se llena
// solo de lo que se escribe. Los botones para insertar datos están en el editor del texto. Se dibuja con el mismo componente que el certificado impreso (lo que se ve aquí es lo que sale al imprimir).

import { CertificateView, type CertData } from "./CertificateView";
import { limaDay } from "@/lib/limaDay";

type Values = Record<string, unknown>;

const SAMPLE: Omit<CertData, "template"> = {
  certificate_code: "CERT-2026-000123", holder_name: "María Pérez Quispe", holder_document_masked: "****5678", course_title: "Trabajos en altura",
  hours: 8, score: 17, issued_on: limaDay(), expires_on: `${new Date().getFullYear() + 1}-12-31`, status: "validated", instructor: "Capacitador interno",
  company: { name: "Tu empresa", legal_name: "Tu empresa S.A.C.", ruc: "20000000000" }, verify_url: "https://escudosst.com/verificar/certificado/EJEMPLO", signature: null, signer_name: null,
};

const str = (v: unknown) => (v === null || v === undefined || v === "" ? null : String(v));

export function CertificateTemplateEditor({ values }: { values: Values }) {
  const tpl = {
    orientation: String(values.orientation || "landscape"), paper_size: String(values.paper_size || "A4"), body_template: String(values.body_template ?? ""),
    logo_file_id: str(values.logo_file_id), background_file_id: str(values.background_file_id),
    signatory_name: str(values.signatory_name), signatory_title: str(values.signatory_title), signature_file_id: str(values.signature_file_id),
    second_signatory_name: str(values.second_signatory_name), second_signatory_title: str(values.second_signatory_title), second_signature_file_id: str(values.second_signature_file_id),
    shows_qr: !!values.shows_qr, shows_hours: !!values.shows_hours, shows_score: !!values.shows_score,
    layout: null,
  };
  return (
    <div className="space-y-3 sm:col-span-2">
      <div className="rounded-xl border border-line bg-bg p-3">
        <p className="text-sm font-semibold">Así se verá el certificado</p>
        <p className="mb-2 text-xs text-muted">Lo <mark className="rounded bg-[#fff1a8] px-1 text-gray-900">resaltado</mark> es un ejemplo: en cada certificado sale el dato real de la persona y del curso. El resto es el texto que escribiste arriba. El color no se imprime.</p>
        <div className="overflow-x-auto">
          <div style={{ zoom: 0.72, width: tpl.orientation === "portrait" ? "42rem" : "56rem" }}>
            <CertificateView c={{ ...SAMPLE, template: tpl }} mark />
          </div>
        </div>
      </div>
    </div>
  );
}
