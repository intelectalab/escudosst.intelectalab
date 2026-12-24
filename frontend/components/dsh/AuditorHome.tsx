"use client";

// Inicio del auditor externo: por dónde sigue, lo que pidió a la empresa y sus notas (solo las lee quien las escribe).

import { useEffect, useState } from "react";
import { Block, button, LINK, none, Panel, Row, Task } from "@/components/dsh/RoleHomeParts";
import { Modal } from "@/components/ui/Modal";
import { api, ApiError } from "@/lib/api";
import { downloadFile, recordsHref } from "@/lib/records";
import { onDay, type AuditRequest, type RoleHomeData } from "@/lib/roleHome";

type D = Extract<RoleHomeData, { code: "external_auditor" }>;
type Note = { id: string; body: string; updated_at: string };
const msg = (e: unknown) => (e instanceof ApiError ? (Object.values(e.errors ?? {})[0]?.[0] ?? e.detail ?? e.title) : "No pudimos guardarlo. Inténtelo otra vez.");
const FIELD = "w-full rounded border border-line bg-surface px-3 py-2.5";
const CHANGED = "escudo:audit-requests";

export function AuditorMain({ d }: { d: D }) {
  const [requests, setRequests] = useState(d.requests);
  const [error, setError] = useState<string | null>(null);
  useEffect(() => {
    const on = (e: Event) => setRequests((e as CustomEvent<AuditRequest[]>).detail);
    window.addEventListener(CHANGED, on);
    return () => window.removeEventListener(CHANGED, on);
  }, []);
  return (
    <>
      <Block id="sigue" title={d.progress.some((p) => p.seen > 0 && p.seen < p.total) ? "Continúe donde se quedó" : "Por dónde empezar"}>
        {d.progress.length === 0 ? none("No hay registros en el periodo de su auditoría.") : (
          <ul className="border-b border-line">
            {d.progress.map((p, i) => (
              <Task key={p.table} main={i === 0 && p.seen < p.total} title={p.name} href={recordsHref(p.module, p.table)}
                text={p.seen === 0 ? `Aún no empieza. Hay ${p.total === 1 ? "un registro" : `${p.total} registros`}.` : p.seen >= p.total ? `Ya abrió ${p.total === 1 ? "el único registro" : `los ${p.total} registros`}.` : `Abrió ${p.seen} de ${p.total} registros.`}
                action={p.seen === 0 ? "Abrir" : p.seen >= p.total ? "Volver a ver" : "Continuar"} />
            ))}
          </ul>
        )}
      </Block>
      {requests.length > 0 && (
        <Block id="pedidos" title="Lo que pidió a la empresa">
          {error && <p role="alert" className="pb-2 text-bad">{error}</p>}
          <ul className="border-b border-line">
            {requests.map((r) => r.status === "pending"
              ? <Row key={r.id} name={r.text} note={`Lo espera desde ${onDay(r.on, d.today)}`} tone="text-amber-ink" />
              : (
                <li key={r.id} className="border-t border-line py-4">
                  <p className="font-semibold">{r.text}</p>
                  <p className="text-ok">Respondido{r.answered_by ? ` por ${r.answered_by}` : ""}</p>
                  {r.reply && <p className="text-muted">{r.reply}</p>}
                  {r.file && <button type="button" className={LINK} onClick={() => { setError(null); downloadFile(`/aui/requests/${r.id}/file`, r.file!).catch((e) => setError(msg(e))); }}>Ver {r.file}</button>}
                </li>
              ))}
          </ul>
        </Block>
      )}
    </>
  );
}

export function AuditorSide({ d }: { d: D }) {
  const [open, setOpen] = useState<"ask" | "notes" | null>(null);
  const [count, setCount] = useState(d.notes);
  const [sent, setSent] = useState(false);
  return (
    <>
      <Panel id="pedir" title="Pedir un documento" strong>
        <p className="text-muted">Le llega a {d.contact ? `${d.contact}, responsable de SST` : "quien administra la cuenta"}. Usted recibe un aviso cuando responda.</p>
        <button type="button" onClick={() => { setSent(false); setOpen("ask"); }} className={`${button(false)} mt-3`}>Pedir documento</button>
        <p role="status" className="text-ok">{sent ? "Pedido enviado." : ""}</p>
      </Panel>
      <Panel id="notas" title="Sus notas">
        <p className="text-muted">{count === 0 ? "Aún no tiene notas." : count === 1 ? "Tiene una nota guardada." : `Tiene ${count} notas guardadas.`} Solo usted las ve.</p>
        <button type="button" onClick={() => setOpen("notes")} className={LINK}>{count === 0 ? "Escribir una nota" : "Ver mis notas"}</button>
      </Panel>
      {open === "ask" && <AskModal onClose={() => setOpen(null)} onSent={() => { setOpen(null); setSent(true); }} />}
      {open === "notes" && <NotesModal onClose={() => setOpen(null)} onCount={setCount} />}
    </>
  );
}

function AskModal({ onClose, onSent }: { onClose: () => void; onSent: () => void }) {
  const [text, setText] = useState("");
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  async function send(e: React.FormEvent) {
    e.preventDefault();
    setBusy(true);
    setError(null);
    try {
      const r = await api<{ data: AuditRequest[] }>("/aui/requests", { method: "POST", body: { text }, withCompany: true });
      window.dispatchEvent(new CustomEvent(CHANGED, { detail: r.data }));
      onSent();
    } catch (x) {
      setError(msg(x));
      setBusy(false);
    }
  }
  return (
    <Modal title="Pedir un documento" onClose={onClose}>
      <form onSubmit={send} className="space-y-4">
        <label htmlFor="doc" className="block font-semibold">¿Qué documento necesita?</label>
        <textarea id="doc" required minLength={3} maxLength={300} rows={3} value={text} onChange={(e) => setText(e.target.value)} className={FIELD} />
        {error && <p role="alert" className="text-bad">{error}</p>}
        <button type="submit" disabled={busy} className={button(true)}>{busy ? "Enviando…" : "Enviar pedido"}</button>
      </form>
    </Modal>
  );
}

function NotesModal({ onClose, onCount }: { onClose: () => void; onCount: (n: number) => void }) {
  const [notes, setNotes] = useState<Note[] | null>(null);
  const [edit, setEdit] = useState<string | null>(null);
  const [text, setText] = useState("");
  const [error, setError] = useState<string | null>(null);
  const take = (r: { data: Note[] }) => { setNotes(r.data); onCount(r.data.length); };
  useEffect(() => {
    api<{ data: Note[] }>("/aui/notes", { withCompany: true }).then((r) => setNotes(r.data)).catch((e) => setError(msg(e)));
  }, []);
  async function run(path: string, method: "POST" | "PUT" | "DELETE", body?: unknown) {
    setError(null);
    try {
      take(await api<{ data: Note[] }>(path, { method, body, withCompany: true }));
      setEdit(null);
      setText("");
    } catch (e) {
      setError(msg(e));
    }
  }
  return (
    <Modal title="Sus notas" onClose={onClose}>
      <form className="space-y-3" onSubmit={(e) => { e.preventDefault(); void run(edit ? `/aui/notes/${edit}` : "/aui/notes", edit ? "PUT" : "POST", { body: text }); }}>
        <label htmlFor="nota" className="block font-semibold">{edit ? "Corregir la nota" : "Nueva nota"}</label>
        <textarea id="nota" required maxLength={4000} rows={3} value={text} onChange={(e) => setText(e.target.value)} className={FIELD} />
        <div className="flex flex-wrap gap-3">
          <button type="submit" className={button(true)}>Guardar nota</button>
          {edit && <button type="button" className={button(false)} onClick={() => { setEdit(null); setText(""); }}>Cancelar</button>}
        </div>
        {error && <p role="alert" className="text-bad">{error}</p>}
      </form>
      <ul className="mt-5">
        {notes?.map((n) => (
          <li key={n.id} className="border-t border-line py-3">
            <p className="whitespace-pre-wrap">{n.body}</p>
            <div className="flex gap-5">
              <button type="button" className={LINK} onClick={() => { setEdit(n.id); setText(n.body); }}>Corregir</button>
              <button type="button" className={LINK} onClick={() => void run(`/aui/notes/${n.id}`, "DELETE")}>Borrar</button>
            </div>
          </li>
        ))}
      </ul>
    </Modal>
  );
}
