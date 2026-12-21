"use client";

// Hojas para imprimir o guardar en PDF (con el diálogo del navegador): certificado A4 horizontal y fotocheck tamaño
// tarjeta, ambos con su QR de verificación. Usan la sesión de la pestaña (misma app).

import { useEffect, useState, type ReactNode } from "react";
import { api, ApiError } from "@/lib/api";
import { QrCode } from "@/components/mfa/QrCode";
import { CertificateView, type CertData } from "./CertificateView";
import { useBrand } from "@/components/modules/FieldReports";

const d = (v: unknown) => (v ? String(v).slice(0, 10).split("-").reverse().join("/") : "—");

function useSheet<T>(path: string) {
  const [data, setData] = useState<T | null>(null);
  const [error, setError] = useState<string | null>(null);
  useEffect(() => {
    api<{ data: T }>(path, { withCompany: true }).then((r) => setData(r.data)).catch((e: ApiError) => setError(e.detail ?? e.title));
  }, [path]);
  return { data, error };
}

function Toolbar({ hint }: { hint: string }) {
  return (
    <div className="no-print mx-auto mb-4 flex max-w-4xl flex-wrap items-center justify-between gap-3 rounded-xl bg-white p-3 shadow">
      <span className="text-sm text-gray-600">{hint}</span>
      <button onClick={() => window.print()} className="rounded-lg bg-[#0d3b6e] px-4 py-2 text-sm font-semibold text-white">
        Imprimir / Guardar PDF
      </button>
    </div>
  );
}

type Cert = CertData & { public_verification_enabled: boolean };

export function CertificateSheet({ id }: { id: string }) {
  const { data: c, error } = useSheet<Cert>(`/cap/certificates/${id}/print`);
  const brand = useBrand();
  if (error) return <p className="p-8">{error}</p>;
  if (!c) return <p className="p-8">Preparando el certificado…</p>;
  return (
    <div className="min-h-screen bg-gray-100 p-4 print:bg-white print:p-0">
      <Toolbar hint={c.public_verification_enabled ? "El QR permite verificarlo en línea." : "La verificación pública de este certificado está desactivada: actívala en el certificado para que el QR funcione."} />
      <CertificateView c={c} brand={brand} />
    </div>
  );
}

type Cred = {
  credential_number: string; type: string | null; status: string; valid_from: string | null; expires_on: string | null; holder_name: string | null;
  document_masked: string | null; position: string | null; site: string | null; photo_file_id: string | null; company: { name: string; legal_name: string; ruc: string }; verify_url: string;
  observations?: string[]; printed_at?: string | null; token_rotation?: number;
};

export function CredentialSheet({ id }: { id: string }) {
  return (
    <div className="min-h-screen bg-gray-100 p-4 print:bg-white print:p-0">
      <style>{`@page { size: 54mm 86mm; margin: 0 } @media print { .no-print { display: none } }`}</style>
      <CredentialCard id={id} toolbar />
    </div>
  );
}

/** Datos del fotocheck para imprimir (o para la vista previa, que no cuenta como impresión) y su foto. */
function useCredential(id: string, preview: boolean) {
  const { data: c, error } = useSheet<Cred>(`/fot/credentials/${id}/print${preview ? "?preview=1" : ""}`);
  const [photo, setPhoto] = useState<string | null>(null);
  useEffect(() => {
    if (!c?.photo_file_id) return;
    // La foto se pide con la sesión y se muestra como imagen local.
    import("@/lib/session").then(async ({ session }) => {
      const { API_URL } = await import("@/lib/api");
      const res = await fetch(`${API_URL}/api/v1/files/${c.photo_file_id}`, { headers: { Authorization: `Bearer ${session.getToken()}`, "X-Company-Id": session.getCompanyId() ?? "" } });
      if (res.ok) setPhoto(URL.createObjectURL(await res.blob()));
    });
  }, [c?.photo_file_id]);
  return { c, error, photo };
}

const CARD = { width: "54mm", height: "86mm" } as const;

/** Anverso CR80 (54 × 86 mm): empresa, foto, nombre, puesto y QR de verificación. */
function CardFront({ c, photo }: { c: Cred; photo: string | null }) {
  return (
    <div className="flex flex-col items-center overflow-hidden bg-white text-center text-gray-900" style={CARD}>
      <div className="w-full bg-[#0d3b6e] py-1.5 text-[9px] font-bold uppercase tracking-wider text-white">{c.company.name}</div>
      {/* eslint-disable-next-line @next/next/no-img-element */}
      {photo ? <img src={photo} alt="" className="mt-2 h-[24mm] w-[20mm] rounded object-cover" /> : <div className="mt-2 h-[24mm] w-[20mm] rounded bg-gray-200" />}
      <p className="mt-1.5 px-2 text-[11px] font-bold leading-tight">{c.holder_name}</p>
      <p className="text-[8px] text-gray-600">{c.position ?? ""}{c.site ? ` · ${c.site}` : ""}</p>
      <div className="mt-1"><QrCode value={c.verify_url} size={78} /></div>
      <p className="text-[7px] text-gray-600">{c.credential_number} · vence {d(c.expires_on)}</p>
      <p className="text-[7px] text-gray-500">{c.document_masked ?? ""}</p>
    </div>
  );
}

/** Reverso: tipo de fotocheck, número, vigencia, empresa con RUC y cómo verificarlo. */
function CardBack({ c, brand = null }: { c: Cred; brand?: ReturnType<typeof useBrand> }) {
  return (
    <div className="flex flex-col items-center justify-between overflow-hidden bg-white px-3 py-3 text-center text-gray-900" style={CARD}>
      <div>
        {/* eslint-disable-next-line @next/next/no-img-element */}
        {brand?.logo && <img src={brand.logo} alt="Logo" className="mx-auto mb-1 max-h-6 max-w-[36mm] object-contain" />}
        <p className="text-[8px] font-bold uppercase tracking-wider text-[#0d3b6e]">Fotocheck SST</p>
        <p className="mt-1 text-[10px] font-bold leading-tight">{c.type ?? ""}</p>
      </div>
      <div className="space-y-1 text-[8px] leading-snug">
        <p><b>N.°</b> {c.credential_number}</p>
        <p><b>Válido desde</b> {d(c.valid_from)}</p>
        <p><b>Vence</b> {d(c.expires_on)}</p>
      </div>
      <p className="text-[7.5px] leading-snug text-gray-700">Escanea el QR del anverso para ver en línea si está habilitado. El estado vale solo en la consulta.</p>
      <div className="text-[7px] text-gray-600">
        <p className="font-semibold">{c.company.legal_name}</p>
        <p>RUC {c.company.ruc}</p>
        {brand?.brand_name && <p className="mt-0.5">{brand.pdf_footer_text || brand.brand_name}</p>}
      </div>
    </div>
  );
}

/** Marcas de corte alrededor de la tarjeta (fuera de ella), para cortar el CR80 de la hoja (M-FOT SCR-FOT-04). */
function CropMarks({ children }: { children: ReactNode }) {
  const m = "absolute bg-black";
  const len = "4mm";
  const off = "-5mm";
  const thin = "0.2mm";
  return (
    <div className="relative" style={CARD}>
      {children}
      {/* esquinas: una línea horizontal y una vertical por esquina, separadas 1 mm del borde */}
      <span className={m} style={{ top: 0, left: off, width: len, height: thin }} />
      <span className={m} style={{ top: off, left: 0, width: thin, height: len }} />
      <span className={m} style={{ top: 0, right: off, width: len, height: thin }} />
      <span className={m} style={{ top: off, right: 0, width: thin, height: len }} />
      <span className={m} style={{ bottom: 0, left: off, width: len, height: thin }} />
      <span className={m} style={{ bottom: off, left: 0, width: thin, height: len }} />
      <span className={m} style={{ bottom: 0, right: off, width: len, height: thin }} />
      <span className={m} style={{ bottom: off, right: 0, width: thin, height: len }} />
    </div>
  );
}

/**
 * Fotocheck CR80 (54 × 86 mm), anverso y reverso.
 *  - Hoja individual: cada cara en su propia hoja del tamaño de la tarjeta.
 *  - «crop»: anverso y reverso lado a lado con marcas de corte, para el lote en hoja A4 (SCR-FOT-04).
 *  - «preview»: vista previa en la ficha (SCR-FOT-03), sin marcar el fotocheck como impreso.
 */
export function CredentialCard({ id, toolbar = false, mode = "sheet" }: { id: string; toolbar?: boolean; mode?: "sheet" | "crop" | "preview" }) {
  const { c, error, photo } = useCredential(id, mode === "preview");
  const brand = useBrand();
  if (error) return <p className="p-8">{error}</p>;
  if (!c) return <p className="p-8">Preparando el fotocheck…</p>;
  if (mode === "crop")
    return (
      <div className="flex gap-[12mm]" style={{ breakInside: "avoid" }}>
        <CropMarks><CardFront c={c} photo={photo} /></CropMarks>
        <CropMarks><CardBack c={c} brand={brand} /></CropMarks>
      </div>
    );
  if (mode === "preview")
    return (
      <div className="flex flex-wrap gap-4">
        <figure className="space-y-1"><div className="rounded-lg border border-line shadow-sm"><CardFront c={c} photo={photo} /></div><figcaption className="text-center text-xs text-muted">Anverso</figcaption></figure>
        <figure className="space-y-1"><div className="rounded-lg border border-line shadow-sm"><CardBack c={c} brand={brand} /></div><figcaption className="text-center text-xs text-muted">Reverso</figcaption></figure>
      </div>
    );
  return (
    <>
      {toolbar && <Toolbar hint={c.status === "enabled" || c.status === "expiring" ? "Imprime en tarjeta (54 × 86 mm): anverso y reverso." : "Atención: el fotocheck no está habilitado; el QR dirá que no está habilitado."} />}
      <div className="mx-auto mb-4 w-fit overflow-hidden rounded-xl shadow print:mb-0 print:rounded-none print:shadow-none" style={{ breakAfter: "page" }}><CardFront c={c} photo={photo} /></div>
      <div className="mx-auto mb-4 w-fit overflow-hidden rounded-xl shadow print:mb-0 print:rounded-none print:shadow-none" style={{ breakAfter: "page" }}><CardBack c={c} brand={brand} /></div>
    </>
  );
}
