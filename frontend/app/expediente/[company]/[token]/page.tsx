"use client";

// Expediente SUNAFIL compartido con el inspector por un enlace temporal (sin sesión): índice de lo que la empresa
// tiene listo para la inspección, con lo incluido y lo pendiente. El enlace vence solo y cuenta cada visita.
// SCR-SUN-07 / RN-SUN-09: cada punto incluido se abre en el visor (la copia congelada al armar) y queda en el historial
// qué documento vio el inspector.

import { useParams } from "next/navigation";
import { useEffect, useState } from "react";
import { api, API_URL, ApiError } from "@/lib/api";
import { downloadFile } from "@/lib/records";

type Item = { id: string; code: string; title: string; status: string; gap: string | null; per_worker: boolean; viewable?: boolean };
type Doc = { id: string; number: number; code: string; title: string; frozen_at: string | null; snapshot_hash: string | null;
  fields: { label: string; value: string }[]; files: { id: string; name: string; mime_type: string | null }[] };
type Data = {
  company: { name: string; ruc: string };
  dossier: { title: string; inspection_order_number: string | null; period_from: string; period_to: string; built_at: string | null };
  items: Item[];
  expires_at: string;
  views_left: number | null;
  allow_download?: boolean;
  downloads_left?: number | null;
  watermark?: string;
};

const ST: Record<string, [string, string]> = {
  included: ["Incluido", "bg-[#E8F7EE] text-[#17703e]"],
  missing: ["Pendiente", "bg-[#FDECEB] text-[#a3261f]"],
  expired: ["Vencido", "bg-[#FFF6DB] text-[#7a5300]"],
  not_applicable: ["No aplica", "bg-[#EEF1F5] text-[#4a5563]"],
  excluded: ["Excluido", "bg-[#EEF1F5] text-[#4a5563]"],
  pending_approval: ["Pendiente", "bg-[#FDECEB] text-[#a3261f]"],
};
const d = (v: string | null) => (v ? new Date(v.length === 10 ? `${v}T12:00:00-05:00` : v).toLocaleDateString("es-PE", { timeZone: "America/Lima" }) : "—");

export default function ExpedienteCompartido() {
  const { company, token } = useParams<{ company: string; token: string }>();
  const [data, setData] = useState<Data | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [dl, setDl] = useState<{ busy: boolean; msg: string | null }>({ busy: false, msg: null });
  const [doc, setDoc] = useState<Doc | null>(null);
  const [docErr, setDocErr] = useState<string | null>(null);
  const [view, setView] = useState<{ url: string; name: string; pdf: boolean } | null>(null);
  // SUN-03: clave del enlace. Va en la cabecera X-Dossier-Key de cada petición, nunca en la dirección.
  const [key, setKey] = useState("");
  const [askKey, setAskKey] = useState<string | null>(null);
  const [typed, setTyped] = useState("");
  const kh = key ? { "X-Dossier-Key": key } : undefined;
  const openItem = (it: Item) => {
    setDocErr(null);
    setView(null);
    api<{ data: Doc }>(`/public/sun/${company}/${token}/items/${it.id}`, { headers: kh }).then((r) => setDoc(r.data)).catch((e: ApiError) => setDocErr(e.detail ?? e.title));
  };
  const openFile = (f: Doc["files"][number]) => {
    if (!doc) return;
    setView(null);
    fetch(`${API_URL}/api/v1/public/sun/${company}/${token}/items/${doc.id}/files/${f.id}`, { headers: kh })
      .then(async (r) => {
        if (!r.ok) throw new Error(((await r.json().catch(() => ({}))) as { detail?: string }).detail ?? "No se pudo abrir el documento.");
        const blob = await r.blob();
        // Los PDF necesitan el visor del navegador; lo demás se muestra aislado.
        setView({ url: URL.createObjectURL(blob), name: f.name, pdf: blob.type === "application/pdf" });
      })
      .catch((e: Error) => setDocErr(e.message));
  };
  const [hash, setHash] = useState("");
  const [proof, setProof] = useState<{ ok: boolean; text: string } | null>(null);
  const checkHash = () => {
    setProof(null);
    api<{ data: { matches: boolean } }>(`/public/sun/${company}/${token}/verify?hash=${encodeURIComponent(hash.trim())}`, { headers: kh })
      .then((r) => setProof(r.data.matches ? { ok: true, text: "Sí: la huella corresponde a un registro de este expediente." } : { ok: false, text: "No: esa huella no corresponde a ningún registro de este expediente." }))
      .catch((e: ApiError) => setProof({ ok: false, text: e.detail ?? e.title }));
  };
  useEffect(() => () => {
    if (view) URL.revokeObjectURL(view.url);
  }, [view]);
  const download = () => {
    setDl({ busy: true, msg: null });
    downloadFile(`/public/sun/${company}/${token}/download`, "expediente.zip", kh ?? {})
      .then(() => setDl({ busy: false, msg: "Descarga lista." }))
      .catch((e: ApiError) => setDl({ busy: false, msg: e.detail ?? e.title }));
  };
  useEffect(() => {
    api<{ data: Data }>(`/public/sun/${company}/${token}`, { headers: key ? { "X-Dossier-Key": key } : undefined })
      .then((r) => { setData(r.data); setAskKey(null); setError(null); })
      .catch((e: ApiError) => {
        if (e.type === "password_required" || e.type === "password_invalid") setAskKey(e.type === "password_invalid" ? (e.detail ?? "Clave incorrecta.") : "");
        else setError(e.detail ?? "El enlace no es válido.");
      });
  }, [company, token, key]);

  return (
    <main className="relative min-h-screen bg-[#EEF4FB] px-4 py-8 text-[#0b2440]">
      {/* RN-SUN-10: marca de agua con la empresa, el expediente y la fecha de la consulta, en toda la vista. */}
      {data?.watermark && (
        <div aria-hidden="true" className="pointer-events-none fixed inset-0 z-10 select-none overflow-hidden opacity-[0.07] print:opacity-10">
          <div className="flex h-full w-full -rotate-[24deg] flex-col items-center justify-center gap-16 text-2xl font-bold">
            {Array.from({ length: 8 }).map((_, i) => <span key={i} className="whitespace-nowrap">{data.watermark} · {data.watermark}</span>)}
          </div>
        </div>
      )}
      <div className="mx-auto max-w-3xl space-y-4">
        <p className="text-sm font-bold uppercase tracking-wider text-[#1b6fb7]">Expediente para inspección · SUNAFIL</p>
        {error && <div className="rounded-2xl bg-white p-6 shadow">{error}</div>}
        {askKey !== null && !data && (
          <form className="space-y-3 rounded-2xl bg-white p-6 shadow" onSubmit={(e) => { e.preventDefault(); setKey(typed); }}>
            <p className="font-semibold">Este expediente está protegido con una clave.</p>
            <p className="text-sm text-[#5b6b7c]">La empresa te la entregó por otro medio. Cada intento queda registrado.</p>
            <input type="password" autoComplete="off" aria-label="Clave del enlace" className="w-full rounded-lg border border-[#c9d6e3] px-3 py-2" value={typed} onChange={(e) => setTyped(e.target.value)} />
            {askKey && <p role="alert" className="text-sm text-[#a3261f]">{askKey}</p>}
            <button type="submit" disabled={!typed} className="rounded-lg bg-[#1b6fb7] px-4 py-2 font-semibold text-white disabled:opacity-50">Ver expediente</button>
          </form>
        )}
        {!error && !data && askKey === null && <div className="rounded-2xl bg-white p-6 shadow">Cargando…</div>}
        {data && (
          <div className="relative space-y-4 overflow-hidden rounded-2xl bg-white p-6 shadow">
            {/* Marca de agua (RN-SUN-10): empresa, expediente y fecha de consulta. */}
            <div aria-hidden="true" className="pointer-events-none absolute inset-0 flex select-none items-center justify-center">
              <span className="-rotate-[24deg] whitespace-nowrap text-2xl font-bold text-[#0b2440] opacity-[0.06] sm:text-4xl">
                {data.company.name} · {data.dossier.inspection_order_number ?? data.dossier.title} · {new Date().toLocaleDateString("es-PE", { timeZone: "America/Lima" })}
              </span>
            </div>
            <div>
              <h1 className="text-2xl font-bold">{data.company.name}</h1>
              <p className="text-sm text-[#5b6b7c]">RUC {data.company.ruc} · {data.dossier.title}{data.dossier.inspection_order_number ? ` · Orden ${data.dossier.inspection_order_number}` : ""}</p>
              <p className="text-sm text-[#5b6b7c]">Periodo: {d(data.dossier.period_from)} al {d(data.dossier.period_to)} · Revisado: {d(data.dossier.built_at)}</p>
            </div>
            <ul className="divide-y divide-[#e3eaf2]">
              {data.items.map((it) => {
                const [label, cls] = ST[it.status] ?? [it.status, "bg-[#EEF1F5]"];
                return (
                  <li key={it.id ?? it.code} className="flex flex-wrap items-start justify-between gap-2 py-2.5">
                    <span>
                      <b>{it.code}.</b> {it.title}
                      {it.gap && <span className="block text-xs text-[#5b6b7c]">{it.gap}</span>}
                    </span>
                    <span className="flex items-center gap-2">
                      {it.viewable && (
                        <button type="button" onClick={() => openItem(it)} className="rounded-md border border-[#c9d6e4] px-2 py-0.5 text-xs font-semibold text-[#0d3b6e]">
                          Ver documento
                        </button>
                      )}
                      <span className={`rounded-md px-2 py-0.5 text-xs font-semibold ${cls}`}>{label}</span>
                    </span>
                  </li>
                );
              })}
            </ul>
            {docErr && <p className="rounded-lg bg-[#FDECEB] px-3 py-2 text-sm text-[#a3261f]">{docErr}</p>}
            {doc && (
              <section aria-label="Visor del documento" className="space-y-3 rounded-xl border border-[#c9d6e4] p-4">
                <div className="flex flex-wrap items-start justify-between gap-2">
                  <span>
                    <b>{doc.code}. {doc.title}</b>
                    {doc.frozen_at && (
                      <span className="block text-xs text-[#5b6b7c]">
                        Copia congelada el {new Date(doc.frozen_at).toLocaleString("es-PE", { timeZone: "America/Lima" })}
                        {doc.snapshot_hash ? ` · huella ${doc.snapshot_hash.slice(0, 16)}` : ""}
                      </span>
                    )}
                  </span>
                  <button type="button" onClick={() => { setDoc(null); setView(null); }} className="text-xs font-semibold text-[#1b6fb7]">Cerrar</button>
                </div>
                {doc.fields.length > 0 && (
                  <dl className="grid gap-x-4 gap-y-1 text-sm sm:grid-cols-2">
                    {doc.fields.map((f) => (
                      <div key={f.label}>
                        <dt className="text-xs text-[#5b6b7c]">{f.label}</dt>
                        <dd>{f.value}</dd>
                      </div>
                    ))}
                  </dl>
                )}
                {doc.files.length > 0 ? (
                  <ul className="flex flex-wrap gap-2">
                    {doc.files.map((f) => (
                      <li key={f.id}>
                        <button type="button" onClick={() => openFile(f)} className="rounded-md bg-[#EEF4FB] px-2 py-1 text-xs font-semibold text-[#0d3b6e]">{f.name}</button>
                      </li>
                    ))}
                  </ul>
                ) : <p className="text-xs text-[#5b6b7c]">Este punto no tiene archivos adjuntos.</p>}
                {view && (
                  <iframe title={view.name} src={view.url} sandbox={view.pdf ? undefined : ""} className="h-[70vh] w-full rounded-lg border border-[#e3eaf2]" />
                )}
              </section>
            )}
            {data.allow_download && (
              <div className="flex flex-wrap items-center gap-3">
                <button type="button" disabled={dl.busy} onClick={download} className="rounded-lg bg-[#0d3b6e] px-4 py-2 text-sm font-semibold text-white disabled:opacity-50">
                  {dl.busy ? "Descargando…" : "Descargar expediente (ZIP)"}
                </button>
                {data.downloads_left != null && <span className="text-xs text-[#5b6b7c]">Descargas restantes: {data.downloads_left}</span>}
                {dl.msg && <span className="text-xs text-[#5b6b7c]">{dl.msg}</span>}
              </div>
            )}
            <form className="space-y-2 border-t border-[#e3eaf2] pt-4" onSubmit={(e) => { e.preventDefault(); checkHash(); }}>
              <label htmlFor="huella" className="block text-sm font-semibold">Comprobar una huella del certificado de integridad</label>
              <div className="flex flex-wrap gap-2">
                <input id="huella" autoComplete="off" spellCheck={false} maxLength={80} value={hash} onChange={(e) => setHash(e.target.value)} className="min-w-0 flex-1 rounded-lg border border-[#c9d6e3] px-3 py-2 font-mono text-xs" />
                <button type="submit" disabled={!hash.trim()} className="rounded-lg bg-[#1b6fb7] px-4 py-2 text-sm font-semibold text-white disabled:opacity-50">Comprobar</button>
              </div>
              {proof && <p role="status" className={`text-sm ${proof.ok ? "text-[#17703e]" : "text-[#a3261f]"}`}>{proof.text}</p>}
            </form>
            <p className="text-xs text-[#5b6b7c]">
              Enlace disponible hasta el {new Date(data.expires_at).toLocaleString("es-PE", { timeZone: "America/Lima" })}
              {data.views_left !== null ? ` · visitas restantes: ${data.views_left}` : ""}. Los documentos originales se presentan en la diligencia.
            </p>
          </div>
        )}
        <p className="text-center text-xs text-[#5b6b7c]">Generado con EscudoSST</p>
      </div>
    </main>
  );
}
