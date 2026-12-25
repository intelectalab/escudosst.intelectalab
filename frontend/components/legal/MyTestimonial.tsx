"use client";

// M-WEB §4 · Testimonio de mi empresa: el administrador de cuenta envía un testimonio con el consentimiento de la persona y de la
// empresa. Queda «por aprobar» hasta que lo revisa EscudoSST (RN-WEB-12); aquí se ve el estado de los que envió.

import { useCallback, useEffect, useState } from "react";
import { api, type ApiError } from "@/lib/api";
import { htmlToText } from "@/lib/richText";
import { RichTextEditor } from "@/components/ui/RichTextEditor";
import { Button } from "@/components/ui/Button";

type Row = { id: string; author_name: string; author_role: string | null; quote: string; rating: number | null; status: string; created_at: string };
const STATUS: Record<string, string> = { draft: "En preparación", pending_approval: "Por aprobar", approved: "Aprobado", published: "Publicado", withdrawn: "Retirado", rejected: "No aprobado" };

export function MyTestimonial() {
  const [rows, setRows] = useState<Row[] | null>(null);
  const [form, setForm] = useState({ author_name: "", author_role: "", quote: "", rating: "", consent: false });
  const [round, setRound] = useState(0);   // al enviar, el editor vuelve a empezar vacío
  const [busy, setBusy] = useState(false);
  const [msg, setMsg] = useState<{ ok: boolean; text: string } | null>(null);
  const load = useCallback(() => api<{ data: Row[] }>("/me/testimonials", { withCompany: true }).then((r) => setRows(r.data)).catch(() => setRows(null)), []);
  useEffect(() => { void load(); }, [load]);
  if (!rows) return null;

  async function send() {
    setBusy(true);
    setMsg(null);
    try {
      await api("/me/testimonials", { method: "POST", withCompany: true,
        body: { author_name: form.author_name, author_role: form.author_role || null, quote: form.quote, rating: form.rating ? Number(form.rating) : null, consent: form.consent } });
      setForm({ author_name: "", author_role: "", quote: "", rating: "", consent: false });
      setRound((n) => n + 1);
      setMsg({ ok: true, text: "Gracias. Revisaremos el testimonio antes de publicarlo en el sitio." });
      void load();
    } catch (e) {
      const err = e as ApiError;
      setMsg({ ok: false, text: Object.values(err.errors ?? {})[0]?.[0] ?? err.detail ?? err.title });
    } finally {
      setBusy(false);
    }
  }

  const set = (k: keyof typeof form, v: string | boolean) => setForm((x) => ({ ...x, [k]: v }));
  return (
    <section className="space-y-3 rounded-xl border border-line bg-surface p-4 text-sm">
      <div>
        <p className="font-semibold">Testimonio de mi empresa</p>
        <p className="text-xs text-muted">Cuéntanos cómo les ayuda EscudoSST. Lo revisamos antes de publicarlo en el sitio web, con el nombre de la persona y de tu empresa.</p>
      </div>
      <div className="grid gap-3 sm:grid-cols-2">
        <label className="block"><span className="mb-1 block text-xs font-semibold text-muted">Nombre de quien da el testimonio</span>
          <input className="input" value={form.author_name} maxLength={80} onChange={(e) => set("author_name", e.target.value)} /></label>
        <label className="block"><span className="mb-1 block text-xs font-semibold text-muted">Cargo (opcional)</span>
          <input className="input" value={form.author_role} maxLength={80} onChange={(e) => set("author_role", e.target.value)} /></label>
      </div>
      <div><span className="mb-1 block text-xs font-semibold text-muted">Testimonio</span>
        <RichTextEditor key={round} value={form.quote} onChange={(v) => set("quote", v)} maxLength={600} minHeight={100} ariaLabel="Testimonio" noImages /></div>
      <label className="block w-40"><span className="mb-1 block text-xs font-semibold text-muted">Calificación (opcional)</span>
        <select className="input" value={form.rating} onChange={(e) => set("rating", e.target.value)}>
          <option value="">Sin calificación</option>
          {[5, 4, 3, 2, 1].map((n) => <option key={n} value={n}>{n} de 5</option>)}
        </select></label>
      <label className="flex items-start gap-2">
        <input type="checkbox" className="mt-1" checked={form.consent} onChange={(e) => set("consent", e.target.checked)} />
        <span>Tengo el consentimiento de la persona y de la empresa para publicar este testimonio con su nombre, su cargo y el nombre de la empresa.</span>
      </label>
      <Button variant="primary" loading={busy} disabled={busy || !form.consent || form.author_name.trim().length < 2 || htmlToText(form.quote).trim().length < 10} onClick={send}>Enviar testimonio</Button>
      {msg && <p role={msg.ok ? "status" : "alert"} className={msg.ok ? "text-ok" : "text-bad"}>{msg.text}</p>}
      {rows.length > 0 && (
        <ul className="space-y-1 border-t border-line pt-2">
          {rows.map((r) => (
            <li key={r.id} className="flex justify-between gap-3">
              <span className="truncate">«{htmlToText(r.quote)}» · {r.author_name}</span>
              <span className="shrink-0 text-xs font-semibold text-muted">{STATUS[r.status] ?? r.status}</span>
            </li>
          ))}
        </ul>
      )}
    </section>
  );
}
