"use client";

// Venta de cursos (VTA): pasarela de pagos (SCR-VTA-10), comprobantes de la empresa vendedora (SCR-VTA-11) y reportes de
// conciliación y de reembolsos (SCR-VTA-20). Sin pasarela integrada el pago en línea no está disponible y se cobra con
// «Registrar pago»; los comprobantes se emiten fuera del sistema y se cargan aquí (implementación manual).

import { useEffect, useState } from "react";
import { Button } from "@/components/ui/Button";
import { api, ApiError, API_URL } from "@/lib/api";
import { session } from "@/lib/session";
import { downloadFile } from "@/lib/records";

const errText = (e: unknown) => Object.values((e as ApiError).errors ?? {})[0]?.[0] ?? (e as ApiError).detail ?? (e as ApiError).title;
const limaToday = () => new Intl.DateTimeFormat("en-CA", { timeZone: "America/Lima" }).format(new Date());
const soles = (n: number) => `S/ ${Number(n).toLocaleString("es-PE", { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;

type Provider = { code: string; label: string; integrated: boolean; test_only: boolean; prepared?: boolean };
type Gw = {
  id: string; provider: string; name: string; mode: "test" | "production"; public_key: string | null; merchant_id: string | null; allowed_methods: string[]; is_active: boolean;
  integrated: boolean; secret_key_set: string | null; webhook_secret_set: string | null; webhook_url: string; last_tested_at: string | null; last_test_status: string | null;
  last_webhook_at: string | null; last_error: string | null; invalid_signatures: number;
};
type GwData = { online_available: boolean; notice: string | null; providers: Provider[]; methods: Record<string, string>; gateways: Gw[] };

/** SCR-VTA-10: elegir pasarela, entorno, llaves (guardadas como referencia cifrada), URL del webhook, prueba y medios habilitados. */
export function VtaGatewayPanel() {
  const [d, setD] = useState<GwData | null>(null);
  const [f, setF] = useState({ provider: "fake", mode: "test", public_key: "", merchant_id: "", secret_key: "", webhook_secret: "", allowed_methods: ["card"] as string[], is_active: false });
  const [msg, setMsg] = useState<{ text: string; ok: boolean } | null>(null);
  const load = () => api<{ data: GwData }>("/vta/gateway", { withCompany: true }).then((r) => setD(r.data)).catch(() => setD(null));
  useEffect(() => { void load(); }, []);
  if (!d) return null;
  const prov = d.providers.find((p) => p.code === f.provider);
  const save = () =>
    api<{ data: GwData }>("/vta/gateway", { method: "PUT", withCompany: true, body: f })
      .then((r) => { setD(r.data); setF({ ...f, secret_key: "", webhook_secret: "" }); setMsg({ text: "Pasarela guardada.", ok: true }); })
      .catch((e) => setMsg({ text: errText(e), ok: false }));
  const test = (id: string) =>
    api<{ data: { ok: boolean | null; message: string } }>("/vta/gateway/test", { method: "POST", withCompany: true, body: { id } })
      .then((r) => { setMsg({ text: r.data.message, ok: r.data.ok !== false }); void load(); })
      .catch((e) => setMsg({ text: errText(e), ok: false }));
  const edit = (g: Gw) => setF({ provider: g.provider, mode: g.mode, public_key: g.public_key ?? "", merchant_id: g.merchant_id ?? "", secret_key: "", webhook_secret: "", allowed_methods: g.allowed_methods, is_active: g.is_active });
  return (
    <details className="rounded-xl border border-line bg-surface">
      <summary className="cursor-pointer px-4 py-3 font-semibold">Pasarela de pagos {d.online_available ? <span className="text-ok">· pago en línea activo</span> : <span className="text-muted">· sin conectar</span>}</summary>
      <div className="space-y-3 border-t border-line px-4 py-3 text-sm">
        {d.notice && <p className="rounded-lg bg-bg px-3 py-2 text-muted">{d.notice}</p>}
        {d.gateways.length > 0 && (
          <ul className="divide-y divide-line">
            {d.gateways.map((g) => (
              <li key={g.id} className="space-y-1 py-2">
                <p className="font-semibold">{g.name} · {g.mode === "test" ? "Pruebas" : "Producción"} · {g.is_active ? <span className="text-ok">Activa</span> : "Inactiva"}{!g.integrated && <span className="text-muted"> · aún no integrada en EscudoSST</span>}</p>
                <p className="text-xs text-muted">Llave secreta: {g.secret_key_set ?? "sin guardar"} · Secreto del webhook: {g.webhook_secret_set ?? "sin guardar"}
                  {g.last_webhook_at && ` · último aviso ${new Date(g.last_webhook_at).toLocaleString("es-PE")}`}{g.invalid_signatures > 0 && ` · ${g.invalid_signatures} firma(s) inválida(s) seguidas`}</p>
                <p className="text-xs">URL del webhook (pégala en la pasarela): <code className="select-all break-all">{g.webhook_url}</code></p>
                {g.last_error && <p className="text-xs text-bad">{g.last_error}</p>}
                <div className="flex gap-2">
                  <Button size="sm" onClick={() => edit(g)}>Editar</Button>
                  {g.mode === "test" && <Button size="sm" onClick={() => void test(g.id)}>Probar en entorno de pruebas</Button>}
                </div>
              </li>
            ))}
          </ul>
        )}
        <div className="flex flex-wrap items-end gap-2">
          <label className="text-xs">Pasarela
            <select className="input mt-1 !w-72" value={f.provider} onChange={(e) => setF({ ...f, provider: e.target.value, mode: e.target.value === "fake" ? "test" : f.mode })}>
              {d.providers.map((p) => <option key={p.code} value={p.code}>{p.label}{p.integrated ? "" : p.prepared ? " (lista: se activa más adelante; mientras, pago manual)" : " (aún no integrada)"}</option>)}
            </select>
          </label>
          <label className="text-xs">Entorno
            <select className="input mt-1 !w-36" value={f.mode} disabled={prov?.test_only} onChange={(e) => setF({ ...f, mode: e.target.value })}>
              <option value="test">Pruebas</option><option value="production">Producción</option>
            </select>
          </label>
          {!prov?.test_only && (
            <>
              <label className="text-xs">Llave pública<input className="input mt-1 !w-48" value={f.public_key} onChange={(e) => setF({ ...f, public_key: e.target.value })} /></label>
              <label className="text-xs">Código de comercio<input className="input mt-1 !w-36" value={f.merchant_id} onChange={(e) => setF({ ...f, merchant_id: e.target.value })} /></label>
              <label className="text-xs">Llave secreta<input type="password" autoComplete="off" className="input mt-1 !w-48" placeholder="vacío = se conserva" value={f.secret_key} onChange={(e) => setF({ ...f, secret_key: e.target.value })} /></label>
              <label className="text-xs">Secreto del webhook<input type="password" autoComplete="off" className="input mt-1 !w-48" placeholder="vacío = se conserva" value={f.webhook_secret} onChange={(e) => setF({ ...f, webhook_secret: e.target.value })} /></label>
            </>
          )}
        </div>
        {prov?.test_only && <p className="rounded-lg bg-bg px-3 py-2 text-xs"><b>Simulador de pruebas: no cobra dinero real.</b> Sirve para probar el pago en línea completo (aprobado, pendiente, rechazado, aviso firmado y reembolso). Solo funciona en modo de pruebas; el cobro real sigue con «Registrar pago».</p>}
        <div className="flex flex-wrap items-center gap-3 text-xs">
          <span>Medios habilitados:</span>
          {Object.entries(d.methods).map(([k, label]) => (
            <label key={k} className="flex items-center gap-1">
              <input type="checkbox" checked={f.allowed_methods.includes(k)} onChange={(e) => setF({ ...f, allowed_methods: e.target.checked ? [...f.allowed_methods, k] : f.allowed_methods.filter((x) => x !== k) })} />{label}
            </label>
          ))}
          <label className="flex items-center gap-1 font-semibold"><input type="checkbox" checked={f.is_active} disabled={!prov?.integrated} onChange={(e) => setF({ ...f, is_active: e.target.checked })} />Activar el pago en línea</label>
          <Button size="sm" variant="primary" onClick={save}>Guardar</Button>
        </div>
        <p className="text-xs text-muted">Las llaves secretas se guardan cifradas y nunca se vuelven a mostrar. EscudoSST no recibe ni guarda datos de tarjeta: los captura el formulario de la pasarela.</p>
        {msg && <p className={msg.ok ? "text-ok" : "text-bad"}>{msg.text}</p>}
      </div>
    </details>
  );
}

type Series = { id: string; document_type: string; for_document_type: string | null; series: string; next_number: number; provider: string; is_active: boolean };
type Doc = {
  id: string; order_id: string; order_number: string; document_type: string; type_label: string; series: string; number: number; issue_date: string; customer_name: string; total: number;
  provider: string; status: string; status_label: string; sunat_description: string | null; retry_count: number; next_retry_at: string | null; last_error: string | null;
  related_document_id: string | null; has_pdf: boolean; has_xml: boolean; has_cdr: boolean; manual: boolean;
};
type InvData = {
  issuer: { ruc: string; legal_name: string; trade_name: string | null }; notice: string; providers: Record<string, string>; series: Series[]; documents: Doc[];
  orders_without_document: { id: string; order_number: string; total: number; buyer: string; billing_document_type: string }[];
  account: { provider: string; api_url: string | null; token_set: boolean; enabled: boolean };
};
const SERIES_TYPE: Record<string, string> = { receipt: "Boletas", invoice: "Facturas", "credit_note:receipt": "Notas de crédito de boletas", "credit_note:invoice": "Notas de crédito de facturas" };

/** SCR-VTA-11: series de la empresa vendedora, proveedor, estado de envío y aceptación, reintentos, carga manual y descarga de PDF/XML/CDR. */
export function VtaInvoicesPanel() {
  const [d, setD] = useState<InvData | null>(null);
  const [s, setS] = useState({ kind: "receipt", series: "", next_number: "1", provider: "manual" });
  const [msg, setMsg] = useState<{ text: string; ok: boolean } | null>(null);
  const load = () => api<{ data: InvData }>("/vta/einvoice", { withCompany: true }).then((r) => setD(r.data)).catch(() => setD(null));
  useEffect(() => { void load(); }, []);
  if (!d) return null;
  const done = (text: string) => { setMsg({ text, ok: true }); void load(); };
  const fail = (e: unknown) => setMsg({ text: errText(e), ok: false });
  const addSeries = () => {
    const [document_type, for_document_type] = s.kind.split(":");
    api("/vta/einvoice/series", { method: "POST", withCompany: true, body: { document_type, for_document_type: for_document_type ?? null, series: s.series, next_number: Number(s.next_number), provider: s.provider } })
      .then(() => { setS({ ...s, series: "" }); done("Serie guardada."); }).catch(fail);
  };
  const issue = (orderId: string) => api(`/vta/orders/${orderId}/sales-document`, { method: "POST", withCompany: true }).then(() => done("Comprobante pedido.")).catch(fail);
  return (
    <details className="rounded-xl border border-line bg-surface">
      <summary className="cursor-pointer px-4 py-3 font-semibold">Comprobantes electrónicos de la empresa</summary>
      <div className="space-y-4 border-t border-line px-4 py-3 text-sm">
        <p className="rounded-lg bg-amber-soft px-3 py-2 text-xs"><b>Validar con contador.</b> {d.notice}</p>
        <p className="text-xs text-muted">Se emiten con el RUC {d.issuer.ruc} ({d.issuer.trade_name ?? d.issuer.legal_name}) y sus series, nunca con los de EscudoSST. Con el proveedor «manual» el comprobante queda pendiente: emítelo fuera del sistema y regístralo aquí con su número y archivos.</p>

        <EinvoiceAccount account={d.account} onSaved={() => done("Cuenta de Nubefact guardada.")} onFail={fail} />

        <div className="space-y-2">
          <p className="font-semibold">Series</p>
          {d.series.length === 0 ? <p className="text-xs text-muted">Aún no hay series: sin ellas el pedido pagado queda sin comprobante.</p> : (
            <ul className="text-xs">{d.series.map((x) => (
              <li key={x.id}>{SERIES_TYPE[x.for_document_type ? `credit_note:${x.for_document_type}` : x.document_type]}: <b>{x.series}</b> · siguiente n.° {x.next_number} · {d.providers[x.provider] ?? x.provider}{x.is_active ? "" : " · inactiva"}</li>
            ))}</ul>
          )}
          <div className="flex flex-wrap items-end gap-2">
            <label className="text-xs">Tipo
              <select className="input mt-1 !w-56" value={s.kind} onChange={(e) => setS({ ...s, kind: e.target.value })}>
                {Object.entries(SERIES_TYPE).map(([k, v]) => <option key={k} value={k}>{v}</option>)}
              </select>
            </label>
            <label className="text-xs">Serie<input className="input mt-1 !w-24" maxLength={4} placeholder="B001" value={s.series} onChange={(e) => setS({ ...s, series: e.target.value.toUpperCase() })} /></label>
            <label className="text-xs">Siguiente número<input type="number" min={1} className="input mt-1 !w-28" value={s.next_number} onChange={(e) => setS({ ...s, next_number: e.target.value })} /></label>
            <label className="text-xs">Proveedor
              <select className="input mt-1 !w-72" value={s.provider} onChange={(e) => setS({ ...s, provider: e.target.value })}>
                {Object.entries(d.providers).map(([k, v]) => <option key={k} value={k}>{v}</option>)}
              </select>
            </label>
            <Button size="sm" variant="primary" disabled={s.series.length !== 4} onClick={addSeries}>Agregar serie</Button>
          </div>
        </div>

        {d.orders_without_document.length > 0 && (
          <div className="space-y-1">
            <p className="font-semibold">Pedidos pagados sin comprobante</p>
            <ul className="text-xs">{d.orders_without_document.map((o) => (
              <li key={o.id} className="flex flex-wrap items-center gap-2 py-0.5">{o.order_number} · {o.buyer} · {soles(o.total)} · {o.billing_document_type === "invoice" ? "factura" : "boleta"}
                <Button size="sm" onClick={() => void issue(o.id)}>Pedir comprobante</Button></li>
            ))}</ul>
          </div>
        )}

        <div className="space-y-1">
          <p className="font-semibold">Comprobantes</p>
          {d.documents.length === 0 ? <p className="text-xs text-muted">Aún no hay comprobantes.</p> : (
            <ul className="divide-y divide-line">{d.documents.map((x) => <DocRow key={x.id} doc={x} onDone={done} onFail={fail} />)}</ul>
          )}
        </div>
        {msg && <p className={msg.ok ? "text-ok" : "text-bad"}>{msg.text}</p>}
      </div>
    </details>
  );
}

/** Cuenta de Nubefact de la empresa (ruta y token). Se puede llenar ya; mientras no se active se sigue emitiendo a mano. */
function EinvoiceAccount({ account, onSaved, onFail }: { account: InvData["account"]; onSaved: () => void; onFail: (e: unknown) => void }) {
  const [url, setUrl] = useState(account.api_url ?? "");
  const [token, setToken] = useState("");
  const save = () => api("/vta/einvoice/account", { method: "PUT", withCompany: true, body: { api_url: url.trim() || null, token: token.trim() || null } })
    .then(() => { setToken(""); onSaved(); }).catch(onFail);
  return (
    <div className="space-y-2 rounded-lg border border-line p-3">
      <p className="font-semibold">Cuenta de facturación electrónica (Nubefact)</p>
      <p className="text-xs text-muted">
        {account.enabled
          ? "Nubefact está activo: elige «Nubefact» como proveedor en tus series para que los comprobantes se envíen solos a SUNAT."
          : "Por ahora los comprobantes se emiten a mano. Ya puedes guardar tu cuenta: cuando se active Nubefact, se usará sin volver a escribirla."}
        {" "}Los datos están en tu cuenta de Nubefact › API (Ruta y Token).
      </p>
      <div className="flex flex-wrap items-end gap-2">
        <label className="text-xs">Ruta<input className="input mt-1 !w-96 max-w-full" placeholder="https://api.nubefact.com/api/v1/…" value={url} onChange={(e) => setUrl(e.target.value)} /></label>
        <label className="text-xs">Token<input className="input mt-1 !w-72" type="password" autoComplete="off" placeholder={account.token_set ? "Guardado: déjalo vacío para conservarlo" : ""} value={token} onChange={(e) => setToken(e.target.value)} /></label>
        <Button size="sm" onClick={save}>Guardar cuenta</Button>
      </div>
    </div>
  );
}

function DocRow({ doc, onDone, onFail }: { doc: Doc; onDone: (t: string) => void; onFail: (e: unknown) => void }) {
  const [open, setOpen] = useState(false);
  const [f, setF] = useState({ series: doc.series, number: String(doc.number), issue_date: limaToday(), status: "accepted", sunat_description: "" });
  const pending = doc.status === "pending";
  const color = doc.status === "rejected" ? "text-bad" : doc.status === "accepted" ? "text-ok" : "text-muted";
  const post = (path: string, body: unknown, text: string) => api(path, { method: "POST", withCompany: true, body }).then(() => onDone(text)).catch(onFail);
  const upload = async (kind: string, file: File) => {
    const body = new FormData();
    body.append("kind", kind);
    body.append("file", file);
    const res = await fetch(`${API_URL}/api/v1/vta/sales-documents/${doc.id}/files`, {
      method: "POST", body, headers: { Accept: "application/json", Authorization: `Bearer ${session.getToken() ?? ""}`, "X-Company-Id": session.getCompanyId() ?? "" },
    });
    const data = await res.json().catch(() => ({}));
    if (!res.ok) { onFail(new ApiError(res.status, data.type ?? "error", data.title ?? "Error", data.detail, data.errors)); return; }
    onDone(`${kind.toUpperCase()} cargado.`);
  };
  const download = (kind: string) =>
    api<{ data: { file_id: string } }>(`/vta/sales-documents/${doc.id}/download/${kind}`, { withCompany: true })
      .then((r) => downloadFile(`/files/${r.data.file_id}`, `${doc.series}-${doc.number}.${kind === "pdf" ? "pdf" : kind === "cdr" ? "zip" : "xml"}`)).catch(onFail);
  return (
    <li className="space-y-1 py-2 text-xs">
      <p><b>{doc.type_label} {doc.series}-{doc.number}</b> · pedido {doc.order_number} · {doc.customer_name} · {soles(doc.total)} · <span className={color}>{doc.status_label}</span>
        {doc.sunat_description && ` · ${doc.sunat_description}`}{doc.retry_count > 0 && ` · ${doc.retry_count} reintento(s)`}</p>
      {doc.last_error && <p className="text-bad">{doc.last_error}{doc.next_retry_at && ` Próximo reintento: ${new Date(doc.next_retry_at).toLocaleString("es-PE")}.`}</p>}
      {doc.manual && pending && <p className="text-muted">Emítelo fuera del sistema y regístralo con su número y archivos.</p>}
      <div className="flex flex-wrap items-center gap-2">
        {(["pdf", "xml", "cdr"] as const).map((k) => (doc[`has_${k}`] || !doc.manual) && <Button key={k} size="sm" onClick={() => void download(k)}>{k === "cdr" ? "CDR" : k.toUpperCase()}</Button>)}
        {!doc.manual && pending && <Button size="sm" onClick={() => void post(`/vta/sales-documents/${doc.id}/retry`, {}, "Reenviado al proveedor.")}>Reintentar envío</Button>}
        {!doc.manual && !pending && <Button size="sm" onClick={() => void post(`/vta/sales-documents/${doc.id}/status`, {}, "Estado consultado.")}>Consultar estado</Button>}
        {doc.manual && <Button size="sm" onClick={() => setOpen(!open)}>{open ? "Cerrar" : "Registrar emitido fuera"}</Button>}
      </div>
      {open && (
        <div className="flex flex-wrap items-end gap-2 rounded-lg bg-bg p-2">
          <label>Serie<input className="input mt-1 !w-20" maxLength={4} value={f.series} onChange={(e) => setF({ ...f, series: e.target.value.toUpperCase() })} /></label>
          <label>Número<input type="number" min={1} className="input mt-1 !w-24" value={f.number} onChange={(e) => setF({ ...f, number: e.target.value })} /></label>
          <label>Fecha de emisión<input type="date" max={limaToday()} className="input mt-1 !w-36" value={f.issue_date} onChange={(e) => setF({ ...f, issue_date: e.target.value })} /></label>
          <label>Estado en SUNAT
            <select className="input mt-1 !w-44" value={f.status} onChange={(e) => setF({ ...f, status: e.target.value })}>
              <option value="sent">Enviado</option><option value="accepted">Aceptado (con o sin observaciones)</option><option value="rejected">Rechazado</option><option value="voided">Anulado</option>

            </select>
          </label>
          <label>Observación<input className="input mt-1 !w-48" value={f.sunat_description} onChange={(e) => setF({ ...f, sunat_description: e.target.value })} /></label>
          <Button size="sm" variant="primary" onClick={() => void post("/vta/sales-documents/manual", { document_id: doc.id, ...f, number: Number(f.number), sunat_description: f.sunat_description || null }, "Comprobante registrado.")}>Guardar</Button>
          {(["pdf", "xml", "cdr"] as const).map((k) => (
            <label key={k}>{k === "cdr" ? "CDR (XML o ZIP)" : k.toUpperCase()}
              <input type="file" accept={k === "pdf" ? "application/pdf" : k === "xml" ? ".xml" : ".xml,.zip"} className="mt-1 block" onChange={(e) => { const file = e.target.files?.[0]; if (file) void upload(k, file); }} />
            </label>
          ))}
        </div>
      )}
    </li>
  );
}

/** SCR-VTA-20: conciliación con la pasarela y con los comprobantes, y reembolsos con notas de crédito, en Excel. */
export function VtaBillingReports() {
  const today = limaToday();
  const [p, setP] = useState({ from: `${today.slice(0, 8)}01`, to: today });
  const [err, setErr] = useState<string | null>(null);
  const get = (path: string, name: string) => downloadFile(`/vta/${path}?from=${p.from}&to=${p.to}`, `${name}-${p.from}-${p.to}.xlsx`).catch((e) => setErr(errText(e)));
  return (
    <div className="flex flex-wrap items-end gap-2 text-xs">
      <label>Desde<input type="date" className="input mt-1 !w-36" value={p.from} onChange={(e) => setP({ ...p, from: e.target.value })} /></label>
      <label>Hasta<input type="date" className="input mt-1 !w-36" value={p.to} onChange={(e) => setP({ ...p, to: e.target.value })} /></label>
      <Button size="sm" onClick={() => void get("reconciliation.xlsx", "conciliacion-ventas")}>Conciliación (Excel)</Button>
      <Button size="sm" onClick={() => void get("refunds.xlsx", "reembolsos-notas-credito")}>Reembolsos y notas de crédito (Excel)</Button>
      {err && <span className="text-bad">{err}</span>}
    </div>
  );
}
