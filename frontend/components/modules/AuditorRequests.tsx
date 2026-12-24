"use client";

// M-AUI: los documentos que pidió el auditor externo y la respuesta de la empresa (texto, archivo o ambos).

import { useEffect, useState } from "react";
import { Button } from "@/components/ui/Button";
import { api, ApiError } from "@/lib/api";
import { downloadFile, uploadFile } from "@/lib/records";
import type { AuditRequest } from "@/lib/roleHome";
import { Card } from "./Summary";

const msg = (e: unknown) => (e instanceof ApiError ? (Object.values(e.errors ?? {})[0]?.[0] ?? e.detail ?? e.title) : "No pudimos guardarlo. Inténtalo otra vez.");
const fmt = (d: string) => d.slice(0, 10).split("-").reverse().join("/");

export function AuditorRequests({ readOnly }: { readOnly: boolean }) {
  const [rows, setRows] = useState<AuditRequest[] | null>(null);
  const [open, setOpen] = useState<string | null>(null);
  const [reply, setReply] = useState("");
  const [file, setFile] = useState<File | null>(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  useEffect(() => {
    // Quien no prepara auditorías recibe 403 y no ve la tarjeta.
    api<{ data: AuditRequest[] }>("/aui/requests", { withCompany: true }).then((r) => setRows(r.data)).catch(() => setRows(null));
  }, []);
  const ready = !!rows?.length;
  useEffect(() => {
    if (ready && window.location.hash === "#pedidos") document.getElementById("pedidos")?.scrollIntoView();
  }, [ready]);
  if (!rows || rows.length === 0) return null;

  async function send(id: string) {
    setBusy(true);
    setError(null);
    try {
      const f = file ? await uploadFile(file, "AUI") : null;
      const r = await api<{ data: AuditRequest[] }>(`/aui/requests/${id}/answer`, { method: "POST", body: { reply, file_id: f?.id ?? null }, withCompany: true });
      setRows(r.data);
      setOpen(null);
      setReply("");
      setFile(null);
    } catch (e) {
      setError(msg(e));
    } finally {
      setBusy(false);
    }
  }

  return (
    <div id="pedidos" className="scroll-mt-20">
      <Card title="Documentos que pidió el auditor">
        <ul className="divide-y divide-line">
          {rows.map((r) => (
            <li key={r.id} className="space-y-2 py-3">
              <div className="flex flex-wrap items-start justify-between gap-3">
                <div className="min-w-0">
                  <p className="font-semibold">{r.text}</p>
                  <p className="text-sm text-muted">Lo pidió {r.by} el {fmt(r.on)}{r.status === "answered" ? ` · respondido${r.answered_by ? ` por ${r.answered_by}` : ""}` : ""}</p>
                  {r.reply && <p className="text-sm">{r.reply}</p>}
                  {r.file && <button type="button" className="text-sm font-semibold text-brand underline" onClick={() => downloadFile(`/aui/requests/${r.id}/file`, r.file!).catch((e) => setError(msg(e)))}>Ver {r.file}</button>}
                </div>
                {r.status === "pending" && !readOnly && open !== r.id && <Button size="sm" variant="primary" onClick={() => { setOpen(r.id); setError(null); }}>Responder</Button>}
              </div>
              {open === r.id && (
                <form className="space-y-3 rounded-xl border border-line p-3" onSubmit={(e) => { e.preventDefault(); void send(r.id); }}>
                  <label className="block text-sm font-semibold">Documento (PDF, imagen, Word o Excel)
                    <input type="file" accept=".pdf,.jpg,.jpeg,.png,.webp,.docx,.xlsx" className="mt-1 block w-full text-sm font-normal" onChange={(e) => setFile(e.target.files?.[0] ?? null)} />
                  </label>
                  <label className="block text-sm font-semibold">Respuesta
                    <textarea className="input mt-1 min-h-16 w-full font-normal" maxLength={1000} value={reply} onChange={(e) => setReply(e.target.value)} />
                  </label>
                  <div className="flex gap-2">
                    <Button size="sm" variant="primary" type="submit" loading={busy} disabled={!file && reply.trim().length < 3}>Enviar al auditor</Button>
                    <Button size="sm" onClick={() => setOpen(null)}>Cancelar</Button>
                  </div>
                </form>
              )}
            </li>
          ))}
        </ul>
        {error && <p role="alert" className="mt-2 text-sm text-bad">{error}</p>}
      </Card>
    </div>
  );
}
