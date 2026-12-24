"use client";

// Inicio del Comité, Gerencia, Jefe de SST (y administrador de la cuenta) y Consultora.

import Link from "next/link";
import { useState } from "react";
import { useApp } from "@/components/AppContext";
import { Block, button, LINK, none, Panel, Row } from "@/components/dsh/RoleHomeParts";
import { api, ApiError } from "@/lib/api";
import { downloadFile, recordsHref } from "@/lib/records";
import { byUrgency, onDay, topAlert, type Client, type Meeting, type MeetingInputs, type RoleHomeData } from "@/lib/roleHome";
import { session } from "@/lib/session";
import { inWords, phraseOf } from "@/lib/today";

type Of<C extends RoleHomeData["code"]> = Extract<RoleHomeData, { code: C }>;
const cap = (s: string) => s.charAt(0).toUpperCase() + s.slice(1);
const msg = (e: unknown) => (e instanceof ApiError ? (Object.values(e.errors ?? {})[0]?.[0] ?? e.detail ?? e.title) : "No pudimos guardarlo. Inténtalo otra vez.");

// ── Comité ──────────────────────────────────────────────────────────────────

type Scheduled = Extract<Meeting, { id: string }>;

function MeetingBlock({ m, today }: { m: Scheduled; today: string }) {
  const [inputs, setInputs] = useState<MeetingInputs>({ topics: m.proposed, absent: m.absent, mine: m.my_absence });
  const [writing, setWriting] = useState(false);
  const [text, setText] = useState("");
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

  async function send(path: string, method: "POST" | "DELETE", body?: unknown) {
    setBusy(true);
    setError(null);
    try {
      const r = await api<{ data: MeetingInputs }>(`/com/meetings/${m.id}/${path}`, { method, body, withCompany: true });
      setInputs(r.data);
      return true;
    } catch (e) {
      setError(msg(e));
      return false;
    } finally {
      setBusy(false);
    }
  }

  return (
    <Block id="reunion" title="La próxima reunión">
      <div className="border-y border-line py-5">
        <p className="text-[17px] font-semibold leading-snug">{cap(onDay(m.on, today))} a las {m.at}</p>
        <p className="mt-0.5 text-muted">{[m.committee, m.virtual ? "Reunión virtual" : null, m.place].filter(Boolean).join(" · ")}</p>
        <p className="mt-0.5 text-muted">{inputs.absent.length === 0 ? "Nadie avisó que vaya a faltar." : `No podrá ir: ${inputs.absent.join(", ")}.`}</p>

        <h3 className="mt-5 font-semibold">Qué se va a tratar</h3>
        {m.topics.length === 0 && inputs.topics.length === 0 ? <p className="mt-1 text-muted">Todavía no hay temas en la agenda.</p> : (
          <ul className="mt-1 list-disc space-y-1 pl-5">
            {m.topics.map((t, i) => <li key={i}>{t}</li>)}
            {inputs.topics.map((t) => (
              <li key={t.id}>
                {t.text} <span className="text-muted">· {t.mine ? "lo propusiste tú" : `lo propuso ${t.by ?? "un integrante"}`}</span>
                {t.mine && <button type="button" disabled={busy} onClick={() => send(`topics/${t.id}`, "DELETE")} className={`ml-2 ${LINK}`}>Quitar<span className="sr-only">: {t.text}</span></button>}
              </li>
            ))}
          </ul>
        )}

        {m.can_reply && (
          <div className="mt-5">
            {writing ? (
              <form className="space-y-3" onSubmit={async (e) => { e.preventDefault(); if (await send("topics", "POST", { text })) { setText(""); setWriting(false); } }}>
                <label htmlFor="tema" className="block font-semibold">¿Qué tema quieres proponer?</label>
                <input id="tema" autoFocus required minLength={3} maxLength={200} value={text} onChange={(e) => setText(e.target.value)} className="min-h-11 w-full rounded border border-line bg-surface px-3" />
                <div className="flex flex-wrap gap-3">
                  <button type="submit" disabled={busy} className={button(true)}>Enviar a los demás</button>
                  <button type="button" onClick={() => setWriting(false)} className={button(false)}>Cancelar</button>
                </div>
              </form>
            ) : (
              <div className="flex flex-wrap gap-3">
                <button type="button" disabled={busy} onClick={() => setWriting(true)} className={button(true)}>Proponer un tema</button>
                <button type="button" disabled={busy} onClick={() => send("absence", "POST", { absent: !inputs.mine })} className={button(false)}>{inputs.mine ? "Al final sí puedo ir" : "Avisar que no puedo ir"}</button>
              </div>
            )}
            <p role="status" className="mt-3 text-muted">{inputs.mine ? "Avisaste que no podrás ir. Lo saben quien preside y quien lleva la secretaría." : ""}</p>
          </div>
        )}
        {error && <p role="alert" className="mt-2 text-bad">{error}</p>}
      </div>
    </Block>
  );
}

export function CommitteeMain({ d }: { d: Of<"committee_member"> }) {
  if (!d.meeting) return null;
  return d.meeting.id ? <MeetingBlock m={d.meeting} today={d.today} /> : <Block id="reunion" title="La próxima reunión">{none("Todavía no hay una reunión programada.")}</Block>;
}

export function CommitteeSide({ d }: { d: Of<"committee_member"> }) {
  if (!d.agreements) return null;
  return (
    <Panel id="acuerdos" title="Lo que el Comité prometió" strong>
      {d.agreements.length === 0 ? <p className="text-muted">No hay acuerdos registrados por cumplir.</p> : (
        <ul>
          {d.agreements.map((a) => (
            <li key={a.id} className="border-t border-line py-3">
              <Link href={recordsHref("COM", "meeting_agreements", { open: a.id })} className="font-semibold hover:text-brand hover:underline">{a.title}</Link>
              {a.state === "done" ? <p className="text-ok">Cumplido</p>
                : a.state === "late" ? <p className="text-bad">Atrasado {a.late === 1 ? "un día" : `${a.late} días`}</p>
                : <p className="text-muted">En marcha{a.due ? `, vence ${onDay(a.due, d.today)}` : ""}</p>}
            </li>
          ))}
        </ul>
      )}
    </Panel>
  );
}

// ── Gerencia ────────────────────────────────────────────────────────────────

export function ManagementSide({ d, site }: { d: Of<"management">; site: string }) {
  const { injured, year, fit } = d.status;
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const lines: [string, string][] = [];
  if (injured !== null) lines.push(["Personas lastimadas este mes", injured === 0 ? "Ninguna" : String(injured)]);
  if (year) lines.push(["Accidentes en el año", year.total === 0 ? "Ninguno" : String(year.total)]);
  if (fit && fit.total > 0) lines.push(["Personas con aptitud médica vigente", `${fit.fit} de ${fit.total}`]);

  async function download() {
    setBusy(true);
    setError(null);
    try {
      await downloadFile(`/dsh/management-summary.pdf${site ? `?site_id=${site}` : ""}`, `resumen-gerencia-${d.today}.pdf`);
    } catch (e) {
      setError(msg(e));
    } finally {
      setBusy(false);
    }
  }

  return (
    <>
      {lines.length > 0 && (
        <Panel id="estamos" title="Cómo estamos" strong>
          <dl>
            {lines.map(([k, v]) => (
              <div key={k} className="flex justify-between gap-4 border-t border-line py-3"><dt className="text-muted">{k}</dt><dd className="shrink-0 font-semibold">{v}</dd></div>
            ))}
          </dl>
        </Panel>
      )}
      {d.attention && (
        <Panel id="atencion" title="Dónde poner atención">
          <p className="text-muted">{d.attention.area} es el área con más reportes de peligro en los últimos 90 días: {d.attention.count} de {d.attention.total}.</p>
        </Panel>
      )}
      <Panel id="reunion-resumen" title="Para tu reunión">
        <p className="text-muted">Un resumen de una página con los datos de hoy.</p>
        <button type="button" disabled={busy} onClick={download} className={`${button(false)} mt-3`}>{busy ? "Preparando…" : "Ver el resumen"}</button>
        {error && <p role="alert" className="mt-2 text-bad">{error}</p>}
      </Panel>
    </>
  );
}

// ── Jefe de SST ─────────────────────────────────────────────────────────────

export function ManagerSide({ d }: { d: Of<"sst_manager" | "account_admin"> }) {
  if (!d.areas || d.areas.length === 0) return null;
  return (
    <Panel id="ayuda" title="Quién necesita una mano" strong>
      <ul>
        {d.areas.map((a) => (
          <li key={a.id} className="border-t border-line py-3">
            <Link href={recordsHref("ACR", "corrective_actions", { filters: { area_id: a.id } })} className="font-semibold hover:text-brand hover:underline">{a.name}</Link>
            <p className={a.late > 0 ? "text-bad" : "text-muted"}>
              {a.open === 1 ? "Una corrección pendiente" : `${cap(inWords(a.open))} correcciones pendientes`}
              {a.late === 0 ? "" : a.late === a.open ? (a.open === 1 ? ", atrasada" : ", todas atrasadas") : a.late === 1 ? ", una atrasada" : `, ${inWords(a.late)} atrasadas`}
            </p>
            {a.person && <p className="text-muted">A cargo de {a.person}</p>}
          </li>
        ))}
      </ul>
    </Panel>
  );
}

// ── Consultora ──────────────────────────────────────────────────────────────

const CLIENTS = 6;

export function ConsultantMain({ d }: { d: Of<"consultant"> }) {
  const [all, setAll] = useState(false);
  const [going, setGoing] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);
  const list = byUrgency(d.clients);
  const need = list.filter((c) => c.alerts.length > 0);
  const fine = list.filter((c) => c.alerts.length === 0);

  // Cambiar de empresa queda registrado; la recarga completa trae el menú y la marca de ese cliente.
  async function enter(c: Client) {
    setGoing(c.company_id);
    setError(null);
    try {
      await api("/me/switch-company", { method: "POST", body: { company_id: c.company_id } });
      session.setCompanyId(c.company_id);
      window.location.assign("/inicio");
    } catch (e) {
      setError(msg(e));
      setGoing(null);
    }
  }

  return (
    <>
      <Block id="clientes" title="Por dónde empezar">
        {error && <p role="alert" className="pb-3 text-bad">{error}</p>}
        {need.length === 0 ? none(list.length === 0 ? "Todavía no tienes clientes asignados." : "Ningún cliente tiene pendientes atrasados ni por vencer.") : (
          <ul className="border-b border-line">
            {(all ? need : need.slice(0, CLIENTS)).map((c, i) => {
              const a = topAlert(c)!;
              const p = phraseOf(a);
              const more = c.alerts.length - 1;
              return (
                <li key={c.company_id} className="flex flex-col gap-4 border-t border-line py-5 sm:flex-row sm:items-center sm:justify-between sm:gap-8">
                  <div className="min-w-0">
                    {a.tone === "bad" && <p className="text-sm font-semibold text-bad">Urgente</p>}
                    <h3 className="text-[17px] font-semibold leading-snug">{c.name}</h3>
                    <p className="mt-0.5 text-muted">{a.count === 1 ? p.one : p.many(a.count)}.{more > 0 ? ` Y ${more === 1 ? "un asunto más" : `${inWords(more)} asuntos más`}.` : ""}</p>
                  </div>
                  {c.is_active ? <p className="shrink-0 font-semibold text-muted">Estás aquí</p>
                    : <button type="button" disabled={going !== null} onClick={() => enter(c)} className={button(i === 0)}>{going === c.company_id ? "Entrando…" : "Entrar"}<span className="sr-only"> a {c.name}</span></button>}
                </li>
              );
            })}
          </ul>
        )}
        {need.length > CLIENTS && <button type="button" onClick={() => setAll(!all)} aria-expanded={all} className={LINK}>{all ? "Ver solo los primeros" : `Ver ${need.length - CLIENTS} más`}</button>}
      </Block>
      {need.length > 0 && fine.length > 0 && (
        <Block id="bien" title="Los que van bien">
          <ul className="border-b border-line">{fine.map((c) => <Row key={c.company_id} name={c.name} note="Sin pendientes atrasados ni por vencer" tone="text-ok" />)}</ul>
        </Block>
      )}
    </>
  );
}

export function ConsultantSide({ d }: { d: Of<"consultant"> }) {
  const { company } = useApp();
  return (
    <Panel id="consultora" title="Tus clientes" strong>
      <p className="text-muted">Tienes a cargo {d.clients.length === 1 ? "una empresa" : `${inWords(d.clients.length)} empresas`}. Ahora estás en {company.name}.</p>
      <Link href="/consultora" className={LINK}>Abrir el panel de la consultora</Link>
    </Panel>
  );
}
