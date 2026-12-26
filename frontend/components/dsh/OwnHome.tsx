"use client";

// Inicio de quienes no ven el tablero de la empresa: contratista, capacitador, participante externo y auditor con pocos módulos (/dsh/home/mine).

import Link from "next/link";
import { useState } from "react";
import { Block, button, LINK, none, Pairs, Panel, Row, Task } from "@/components/dsh/RoleHomeParts";
import { Modal } from "@/components/ui/Modal";
import { api, ApiError } from "@/lib/api";
import { recordsHref } from "@/lib/records";
import { dayName, onDay, type LearnerCourse, type Paper, type RoleHomeData } from "@/lib/roleHome";
import { inWords } from "@/lib/today";

type Of<C extends RoleHomeData["code"]> = Extract<RoleHomeData, { code: C }>;
const next = (iso: string) => new Date(new Date(`${iso.slice(0, 10)}T00:00:00Z`).getTime() + 86_400_000).toISOString().slice(0, 10);

// ── Contratista ─────────────────────────────────────────────────────────────

const FIRST = 8;

function paperText(p: Paper, today: string): { when: string | null; title: string; text: string; action: string } {
  const at = p.expires_on ? onDay(p.expires_on, today) : null;
  switch (p.state) {
    case "expired": return { when: at ? `Venció ${at}` : "Vencido", title: p.name, text: "Sube el documento nuevo.", action: "Subir el nuevo" };
    case "expiring": return { when: at ? `Vence ${at}` : null, title: `${p.name} vence pronto`, text: "Sube el nuevo antes de esa fecha.", action: "Subir el nuevo" };
    case "pending": return { when: null, title: `Falta ${p.name}`, text: "Es obligatorio para trabajar con esta empresa.", action: "Subir documento" };
    default: return { when: null, title: `Corregir ${p.name}`, text: p.comment ?? "Lo revisaron y falta corregirlo.", action: "Corregir" };
  }
}

export function ContractorMain({ d }: { d: Of<"contractor_admin"> }) {
  const [all, setAll] = useState(false);
  const insurance = d.insurance?.items ?? [];
  return (
    <>
      {d.people && (
        <Block id="gente" title="Tu gente para mañana">
          {d.people.items.length === 0 ? (
            <>
              {none("Todavía no registras a tus trabajadores.")}
              <Link href="/m/ctr" className={button(true)}>Agregar a mi gente</Link>
            </>
          ) : (
            <ul className="border-b border-line">
              {(all ? d.people.items : d.people.items.slice(0, FIRST)).map((p) => (
                <Row key={p.id} name={p.name} sub={p.position} note={p.ok ? "Puede entrar" : `No puede entrar: ${p.notes.join("; ")}`} tone={p.ok ? "text-ok" : "text-bad"}
                  action={p.ok ? undefined : { label: "Ver qué falta", href: `/m/ctr?trabajador=${p.id}` }} />
              ))}
            </ul>
          )}
          {d.people.items.length > FIRST && (
            <button type="button" aria-expanded={all} onClick={() => setAll(!all)} className={LINK}>
              {all ? "Ver solo lo primero" : `Ver a los otros ${d.people.items.length - FIRST}`}
            </button>
          )}
          {d.people.total > d.people.checked && <p className="pt-2 text-muted">Se revisaron las primeras {d.people.checked} personas de {d.people.total}. <Link href="/m/ctr" className={LINK}>Ver a todos</Link></p>}
        </Block>
      )}
      {(insurance.length > 0 || (d.papers && d.papers.length > 0)) && (
        <Block id="papeles" title="Papeles de tu empresa">
          <ul className="border-b border-line">
            {insurance.map((x, i) => (
              <Task key={x.kind} main={i === 0} when={x.until ? `${x.state === "expired" ? "Venció" : "Vence"} ${onDay(x.until, d.today)}` : null}
                title={x.state === "missing" ? `Falta el seguro de ${x.kind} de tu gente` : x.state === "expired" ? `Venció el seguro de ${x.kind} de tu gente` : `El seguro de ${x.kind} de tu gente vence pronto`}
                text={!d.insurance!.blocks_entry ? "Es el SCTR. Renuévalo para que tu gente siga cubierta." : x.state === "expiring" ? `Sin él, tu gente no podrá ingresar desde ${onDay(next(x.until!), d.today)}.` : "Es el SCTR. Sin él, tu gente no puede ingresar."}
                action={x.state === "missing" ? "Subir el seguro" : "Subir el nuevo"} href="/m/ctr#seguro" />
            ))}
            {(d.papers ?? []).map((p, i) => {
              const t = paperText(p, d.today);
              return <Task key={p.id} main={insurance.length === 0 && i === 0} when={t.when} title={t.title} text={t.text} action={t.action} href="/m/ctr#documentos" />;
            })}
          </ul>
        </Block>
      )}
    </>
  );
}

type Code = { id: string; name: string; url: string };

function CodesModal({ onClose, codes, principal }: { onClose: () => void; codes: Code[]; principal: string | null }) {
  const text = (c: Code) => `Hola, ${c.name.split(" ")[0]}. Este es tu código para ingresar${principal ? ` a ${principal}` : ""}. Muéstralo en la puerta: ${c.url}`;
  return (
    <Modal title="Enviar los códigos" onClose={onClose}>
      <p className="text-muted">Elige a cada persona y se abre WhatsApp con su mensaje. Cada código es personal: no lo envíes a otra persona.</p>
      {codes.length === 0 ? <p className="mt-4">Nadie de tu gente tiene fotocheck todavía.</p> : (
        <ul className="mt-4 border-b border-line">
          {codes.map((c) => (
            <li key={c.id} className="flex flex-wrap items-center justify-between gap-3 border-t border-line py-3">
              <span className="font-semibold">{c.name}</span>
              <a href={`https://wa.me/?text=${encodeURIComponent(text(c))}`} target="_blank" rel="noopener noreferrer" className={button(false)}>Enviar por WhatsApp<span className="sr-only">: {c.name}</span></a>
            </li>
          ))}
        </ul>
      )}
    </Modal>
  );
}

export function ContractorSide({ d }: { d: Of<"contractor_admin"> }) {
  const [codes, setCodes] = useState<Code[] | null>(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  async function open() {
    setBusy(true);
    setError(null);
    try {
      setCodes((await api<{ data: Code[] }>("/dsh/home/codes", { withCompany: true })).data);
    } catch (e) {
      setError(e instanceof ApiError ? (e.detail ?? e.title) : "No se pudieron preparar los códigos.");
    } finally {
      setBusy(false);
    }
  }
  return (
    <>
      <Panel id="puerta" title="En la puerta" strong>
        <p className="text-muted">Cada persona muestra su código QR. Puedes enviárselo por WhatsApp.</p>
        <button type="button" onClick={open} disabled={busy} className={`${button(false)} mt-4`}>{busy ? "Preparando…" : "Enviar los códigos"}</button>
        {error && <p role="alert" className="mt-2 text-bad">{error}</p>}
      </Panel>
      {d.contact && (
        <Panel id="contacto" title="Con quién hablar">
          <p className="text-muted">{d.contact.name}, {d.contact.role}{d.principal ? ` de ${d.principal}` : ""}.</p>
          <a href={`mailto:${d.contact.email}`} className={LINK}>Escribirle</a>
        </Panel>
      )}
      {codes && <CodesModal codes={codes} principal={d.principal} onClose={() => setCodes(null)} />}
    </>
  );
}

// ── Capacitador ─────────────────────────────────────────────────────────────

export function TrainerMain({ d }: { d: Of<"trainer"> }) {
  return (
    <>
      {d.grading && (
        <Block id="calificar" title="Lo que depende de ti">
          {d.grading.length === 0 ? none("No tienes exámenes por calificar.") : (
            <ul className="border-b border-line">
              {d.grading.map((g, i) => (
                <Task key={g.id} main={i === 0} title={`Calificar ${g.count === 1 ? "un examen" : `${inWords(g.count)} exámenes`} de ${g.title}`} text={g.count === 1 ? "Sin la nota, esa persona no puede terminar el curso." : "Sin la nota, esas personas no pueden terminar el curso."}
                  action="Calificar" href={"/m/aul/calificar"} />
              ))}
            </ul>
          )}
        </Block>
      )}
      {d.questions && (
        <Block id="consultas" title="Mensajes sin responder">
          {d.questions.items.length === 0 ? none("No tienes consultas sin responder.") : (
            <>
              <ul className="border-b border-line">
                {d.questions.items.map((q) => (
                  <Task key={q.id} main={false} title={q.title} text={q.late ? `De ${q.course}. Ya pasó el plazo para responder.` : `De ${q.course}.`} action="Responder" href={`/m/aul/foros/${q.forum_id}?tema=${q.id}`} />
                ))}
              </ul>
              {d.questions.total > d.questions.items.length && <Link href="/m/aul/foros" className={LINK}>Ver las {d.questions.total} consultas</Link>}
            </>
          )}
        </Block>
      )}
      {d.classes && (
        <Block id="clases" title="Tus próximas clases">
          {d.classes.length === 0 ? none("No tienes clases programadas.") : (
            <Pairs items={d.classes.map((c) => ({ key: c.id, left: dayName(c.on, d.today), right: [c.title, c.at, c.place].filter(Boolean).join(", "), href: recordsHref("CAP", "training_sessions", { open: c.id }) }))} />
          )}
        </Block>
      )}
    </>
  );
}

export function TrainerSide({ d }: { d: Of<"trainer"> }) {
  const c = d.classes?.[0];
  const lagging = d.lagging?.courses ?? [];
  return (
    <>
      {c && (
        <Panel id="preparar" title={`Prepara la clase ${/^(hoy|mañana)$/.test(dayName(c.on, d.today)) ? `de ${dayName(c.on, d.today)}` : `del ${dayName(c.on, d.today)}`}`} strong>
          <p className="text-muted">Revisa la lista de asistencia antes de empezar.</p>
          <Link href={recordsHref("CAP", "training_sessions", { open: c.id })} className={`${button(false)} mt-4`}>Abrir la lista</Link>
        </Panel>
      )}
      {lagging.length > 0 && (
        <Panel id="atras" title="Quién se está quedando atrás">
          <ul>
            {lagging.map((x) => (
              <li key={x.id} className="border-t border-line py-3">
                <p className="text-muted">{x.names.join(", ")}{x.total > x.names.length ? ` y ${x.total - x.names.length} más` : ""} {x.total === 1 ? "no avanza" : "no avanzan"} hace más de {d.lagging!.days} días en {x.title}.</p>
                <Link href={"/m/aul/mis-cursos"} className={LINK}>{x.can_message ? "Enviarles un mensaje" : "Ver el curso"}<span className="sr-only">: {x.title}</span></Link>
              </li>
            ))}
          </ul>
        </Panel>
      )}
    </>
  );
}

// ── Participante externo ────────────────────────────────────────────────────

function lessonText(c: LearnerCourse): string {
  const n = c.next!;
  const minutes = n.minutes ? ` Dura ${n.minutes} minutos.` : "";
  return n.exam ? `${c.exam?.attempts_left != null ? (c.exam.attempts_left === 1 ? "Te queda un intento." : `Tienes ${inWords(c.exam.attempts_left)} intentos.`) : "Ya puedes darlo."}` : `Parte ${n.number} de ${c.total}.${minutes}`;
}

export function LearnerMain({ d }: { d: Of<"external_learner"> }) {
  const courses = d.courses ?? [];
  return (
    <>
      {d.courses && (
        <Block id="seguir" title="Sigue donde te quedaste">
          {courses.length === 0 ? none("No tienes cursos en marcha.") : (
            <ul className="border-b border-line">
              {courses.map((c, i) => [
                c.next && <Task key={c.id} main={i === 0} title={`${c.title}: ${c.next.title}`} text={lessonText(c)} action={c.done === 0 ? "Empezar" : "Continuar"} href={`/aula/${c.id}`} />,
                c.exam && !(c.next?.exam) && (
                  <li key={`${c.id}-ex`} className="border-t border-line py-5">
                    <h3 className="text-[17px] font-semibold leading-snug">{c.exam.title}</h3>
                    <p className="mt-0.5 text-muted">{c.exam.waiting ? "Ya lo entregaste. Tu profesor lo está calificando." : `${c.exam.open ? "Ya puedes darlo." : (c.exam.reason ?? "Se abre al terminar las lecciones.")}${c.exam.attempts_left != null ? ` ${c.exam.attempts_left === 1 ? "Te queda un intento." : `Tienes ${inWords(c.exam.attempts_left)} intentos.`}` : ""}`}</p>
                  </li>
                ),
              ])}
            </ul>
          )}
        </Block>
      )}
      {d.certificates && d.certificates.length > 0 && (
        <Block id="certificados" title="Tus certificados">
          <ul className="border-b border-line">
            {d.certificates.map((x) => (
              <li key={x.id} className="flex flex-wrap justify-between gap-x-6 gap-y-1 border-t border-line py-3">
                <span className="font-semibold">{x.title}</span>
                <span className={x.status === "validated" ? "text-ok" : "text-amber-ink"}>{x.status === "validated" ? (x.issued_on ? `Obtenido el ${dayName(x.issued_on, "1970-01-01")}` : "Obtenido") : "Lo está revisando el responsable de SST"}</span>
              </li>
            ))}
          </ul>
          <Link href="/m/cap" className={LINK}>Ver mis certificados</Link>
        </Block>
      )}
    </>
  );
}

export function LearnerSide({ d }: { d: Of<"external_learner"> }) {
  const c = d.courses?.[0];
  if (!c || c.total === 0) return null;
  return (
    <Panel id="avance" title="Tu avance" strong>
      <p className="text-muted">Completaste {c.done} de {c.total} partes de {c.title}.</p>
      <div className="mt-4 h-2.5 overflow-hidden rounded-full bg-line" role="img" aria-label={`${c.done} de ${c.total} partes completadas`}>
        <div className="h-full bg-ok" style={{ width: `${Math.round((c.done / c.total) * 100)}%` }} />
      </div>
    </Panel>
  );
}
