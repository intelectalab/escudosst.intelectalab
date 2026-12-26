"use client";

// Casillas electrónicas oficiales (ESC-NOT-03): lo que llega se da por notificado ese mismo día. Aquí el responsable registra que
// las revisó y, si llegó un documento con plazo, se crea el pendiente. EscudoSST no entra a las casillas.

import { useCallback, useEffect, useState } from "react";
import Link from "next/link";
import { api } from "@/lib/api";
import { recordsHref } from "@/lib/records";
import { Button } from "@/components/ui/Button";
import { Modal } from "@/components/ui/Modal";
import { Chip } from "./Summary";
import { errorText } from "./Wizard";

type Review = { at: string; user: string | null; received?: boolean; mailbox?: string; document?: string; due_on?: string | null; note?: string | null; action_id?: string | null };
type Data = { mailboxes: string[]; responsibles: string[]; business_day: boolean; today: { at: string; user: string | null } | null; missed: string | null; can_review: boolean; can_create_action: boolean; history: Review[] };

const when = (v: string) => new Date(v).toLocaleString("es-PE", { timeZone: "America/Lima", dateStyle: "short", timeStyle: "short" });
const day = (v: string) => v.split("-").reverse().join("/");
const EMPTY = { received: false, mailbox: "", document: "", due_on: "", note: "" };

export function MailboxPanel({ readOnly }: { readOnly: boolean }) {
  const [data, setData] = useState<Data | null>(null);
  const [open, setOpen] = useState(false);
  const [form, setForm] = useState(EMPTY);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [done, setDone] = useState<string | null>(null);

  // Quien no revisa ni supervisa las casillas no ve el bloque.
  const load = useCallback(() => { api<{ data: Data }>("/not/mailbox", { withCompany: true }).then((r) => setData(r.data)).catch(() => setData(null)); }, []);
  useEffect(() => { load(); }, [load]);
  if (!data) return null;

  const start = () => { setForm({ ...EMPTY, mailbox: data.mailboxes.length === 1 ? data.mailboxes[0] : "" }); setError(null); setDone(null); setOpen(true); };
  const save = async () => {
    setBusy(true);
    setError(null);
    try {
      const body = form.received ? { ...form, due_on: form.due_on || null } : { received: false, note: form.note };
      const r = await api<{ data: { action_id: string | null } }>("/not/mailbox/reviews", { method: "POST", withCompany: true, body });
      setDone(r.data.action_id ? "Revisión registrada. También se creó el pendiente con su plazo, a tu nombre." : "Revisión registrada.");
      setOpen(false);
      load();
    } catch (e) {
      setError(errorText(e));
    } finally {
      setBusy(false);
    }
  };

  return (
    <section className="space-y-3 rounded-xl border border-line bg-surface p-4 text-sm">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div>
          <h2 className="font-semibold">Casillas electrónicas</h2>
          <p className="text-muted">
            {data.mailboxes.length === 0
              ? "Escribe en Ajustes qué casillas tiene la empresa (SUNAFIL, MTPE) y quién las revisa, y te lo recordaremos cada día hábil."
              : `${data.mailboxes.join(", ")}. Las revisa: ${data.responsibles.join(", ") || "nadie designado"}.`}
          </p>
        </div>
        {data.mailboxes.length > 0 && data.can_review && !readOnly && <Button variant={data.today ? undefined : "primary"} icon="check" onClick={start}>Registrar revisión</Button>}
      </div>
      {data.mailboxes.length > 0 && (
        <p className="flex flex-wrap items-center gap-2">
          {data.today ? <><Chip tone="ok">Revisadas hoy</Chip> {when(data.today.at)}{data.today.user ? ` · ${data.today.user}` : ""}</>
            : data.business_day ? <Chip tone="warn">Hoy faltan revisar</Chip> : <Chip tone="na">Hoy no es día hábil</Chip>}
          {data.missed && <Chip tone="bad">El {day(data.missed)} cerró sin revisión</Chip>}
        </p>
      )}
      {done && <p role="status" className="text-ok">{done}</p>}
      {data.history.length > 0 && (
        <details>
          <summary className="cursor-pointer font-semibold text-brand">Ver las últimas revisiones</summary>
          <ul className="mt-2 divide-y divide-line rounded-lg border border-line">
            {data.history.map((h) => (
              <li key={h.at} className="px-3 py-2">
                <b>{when(h.at)}</b>{h.user ? ` · ${h.user}` : ""}
                <span className="block text-muted">
                  {h.received ? `Llegó «${h.document}» en ${h.mailbox}${h.due_on ? `, con plazo hasta el ${day(h.due_on)}` : ""}.` : "No llegó ningún documento."}{h.note ? ` ${h.note}` : ""}
                  {h.action_id && <> <Link className="font-semibold text-brand underline" href={recordsHref("ACR", "corrective_actions", { open: h.action_id })}>Ver el pendiente</Link></>}
                </span>
              </li>
            ))}
          </ul>
        </details>
      )}
      {open && (
        <Modal title="Registrar revisión de las casillas" onClose={() => setOpen(false)}>
          <div className="space-y-4 text-sm">
            <p className="text-muted">Quedará guardado con tu nombre, la fecha y la hora. Después no se puede cambiar.</p>
            <fieldset className="space-y-1">
              <legend className="font-semibold">¿Llegó algún documento?</legend>
              {[false, true].map((v) => (
                <label key={String(v)} className="flex min-h-11 items-center gap-3"><input type="radio" name="received" className="h-5 w-5" checked={form.received === v} onChange={() => setForm({ ...form, received: v })} /> {v ? "Sí, llegó un documento" : "No llegó nada"}</label>
              ))}
            </fieldset>
            {form.received && (
              <>
                <label className="block font-semibold">¿En qué casilla?
                  <select className="input mt-1 w-full font-normal" value={form.mailbox} onChange={(e) => setForm({ ...form, mailbox: e.target.value })}>
                    <option value="">Elige una</option>
                    {data.mailboxes.map((m) => <option key={m}>{m}</option>)}
                  </select>
                </label>
                <label className="block font-semibold">¿Qué documento es?
                  <input className="input mt-1 w-full font-normal" maxLength={200} value={form.document} onChange={(e) => setForm({ ...form, document: e.target.value })} />
                </label>
                <label className="block font-semibold">Plazo para responder, si tiene
                  <input type="date" className="input mt-1 w-full font-normal" value={form.due_on} onChange={(e) => setForm({ ...form, due_on: e.target.value })} />
                  {data.can_create_action && <span className="mt-1 block font-normal text-muted">Con la fecha se crea un pendiente a tu nombre y te avisamos antes de que venza.</span>}
                </label>
              </>
            )}
            <label className="block font-semibold">Nota (opcional)
              <textarea className="input mt-1 min-h-20 w-full font-normal" maxLength={500} value={form.note} onChange={(e) => setForm({ ...form, note: e.target.value })} />
            </label>
            {error && <p role="alert" className="text-bad">{error}</p>}
            <div className="flex justify-end gap-2">
              <Button onClick={() => setOpen(false)}>Cancelar</Button>
              <Button variant="primary" loading={busy} onClick={() => void save()}>Guardar revisión</Button>
            </div>
          </div>
        </Modal>
      )}
    </section>
  );
}
