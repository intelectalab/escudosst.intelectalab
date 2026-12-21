"use client";

import { useEffect, useState } from "react";
import { api, type ApiError } from "@/lib/api";
import { Button } from "@/components/ui/Button";
import { Modal } from "@/components/ui/Modal";
import { CertificateView, type CertData } from "./CertificateView";
import { useBrand } from "@/components/modules/FieldReports";

type Cert = CertData & { public_verification_enabled: boolean };

/** Vista previa en pantalla del certificado (sin salir del módulo), con botón directo para imprimir o guardar en PDF. */
export function CertificatePreviewModal({ id, onClose }: { id: string; onClose: () => void }) {
  const [data, setData] = useState<Cert | null>(null);
  const [error, setError] = useState<string | null>(null);
  const brand = useBrand();

  useEffect(() => {
    let gone = false;
    api<{ data: Cert }>(`/cap/certificates/${id}/print`, { withCompany: true })
      .then((r) => { if (!gone) setData(r.data); })
      .catch((e: ApiError) => { if (!gone) setError(e.detail ?? e.title); });
    return () => { gone = true; };
  }, [id]);

  return (
    <Modal
      title={data ? `Certificado ${data.certificate_code}` : "Vista previa del certificado"}
      subtitle={data ? `${data.holder_name} · ${data.course_title}` : undefined}
      icon="file"
      size="lg"
      onClose={onClose}
      footer={
        <>
          <Button onClick={onClose}>Cerrar</Button>
          {data && (
            <a
              href={`/imprimir/certificado/${id}`}
              target="_blank"
              rel="noreferrer"
              className="inline-flex h-10 items-center gap-2 rounded-lg bg-brand px-4 text-sm font-semibold text-white hover:bg-brand-strong"
            >
              Imprimir / Guardar PDF
            </a>
          )}
        </>
      }
    >
      {error ? (
        <p className="rounded-lg bg-bad-soft px-3 py-2 text-sm text-bad">{error}</p>
      ) : !data ? (
        <div className="h-64 animate-pulse rounded-xl bg-surface-soft" />
      ) : (
        <div className="overflow-x-auto rounded-xl bg-gray-100 p-3">
          <div className="min-w-[640px]">
            <CertificateView c={data} brand={brand} />
          </div>
        </div>
      )}
    </Modal>
  );
}
