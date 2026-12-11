"use client";

// WEB-14 · Mis aceptaciones: historial de las versiones de Términos, Privacidad, Encargo de tratamiento y SLA aceptadas. El
// Administrador de cuenta ve también las aceptadas en nombre de su cuenta (M-WEB §3, web.legal_acceptances.view).

import { useEffect, useState } from "react";
import { api } from "@/lib/api";

type Row = { id: string; doc_type: string; title: string | null; version_label: string | null; accepted_at: string; context: string | null; accepted_by: string | null; for_account: boolean };

const fmt = (d: string) => new Intl.DateTimeFormat("es-PE", { dateStyle: "medium", timeStyle: "short", timeZone: "America/Lima" }).format(new Date(d));

export function LegalHistory() {
  const [rows, setRows] = useState<Row[] | null>(null);
  const [admin, setAdmin] = useState(false);
  useEffect(() => {
    api<{ data: Row[]; account_admin: boolean }>("/me/legal-acceptances", { withCompany: true })
      .then((r) => { setRows(r.data); setAdmin(r.account_admin); }).catch(() => setRows([]));
  }, []);
  if (!rows) return null;
  return (
    <section className="space-y-2 rounded-xl border border-line bg-surface p-4 text-sm">
      <p className="font-semibold">Mis aceptaciones de documentos legales</p>
      <p className="text-xs text-muted">{admin ? "Las tuyas y las aceptadas en nombre de tu cuenta (Encargo de tratamiento y SLA)." : "Las versiones que aceptaste y cuándo."}</p>
      {rows.length === 0 ? <p className="text-muted">Aún no hay aceptaciones registradas.</p> : (
        <table className="w-full text-left">
          <thead className="border-b border-line text-xs text-muted"><tr><th className="py-1">Documento</th><th>Versión</th><th>Fecha</th><th>Aceptó</th></tr></thead>
          <tbody>{rows.map((r) => (
            <tr key={r.id} className="border-b border-line last:border-0">
              <td className="py-1.5">{r.title ?? r.doc_type}{r.for_account ? <span className="ml-1 text-xs text-muted">(por la cuenta)</span> : null}</td>
              <td>{r.version_label ?? "—"}</td><td>{fmt(r.accepted_at)}</td><td>{r.accepted_by ?? "—"}</td>
            </tr>
          ))}</tbody>
        </table>
      )}
    </section>
  );
}
