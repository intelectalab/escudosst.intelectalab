"use client";

// Inicio propio de cada rol (diseño «inicio por rol»): la lista principal y la columna lateral. Todo sale de /dsh/home; lo
// que no tiene un registro real detrás no se muestra.

import Link from "next/link";
import { useState } from "react";
import { useApp } from "@/components/AppContext";
import { recordsHref } from "@/lib/records";
import { dayName, onDay, people, type Due, type Person, type RoleHomeData, type RouteStop } from "@/lib/roleHome";
import { inWords } from "@/lib/today";

type Of<C extends RoleHomeData["code"]> = Extract<RoleHomeData, { code: C }>;
const cap = (s: string) => s.charAt(0).toUpperCase() + s.slice(1);
const LINK = "inline-flex min-h-11 items-center font-semibold text-brand underline underline-offset-4";
const button = (main: boolean) =>
  `inline-flex min-h-11 shrink-0 items-center justify-center rounded border border-brand px-5 font-semibold ${main ? "bg-brand text-white hover:bg-brand-strong" : "bg-surface text-brand hover:bg-brand-soft/50"}`;

function Block({ id, title, children }: { id: string; title: string; children: React.ReactNode }) {
  return (
    <section aria-labelledby={id}>
      <h2 id={id} className="pb-3 font-display text-xl font-semibold">{title}</h2>
      {children}
    </section>
  );
}

function Panel({ id, title, children, strong = false }: { id: string; title: string; children: React.ReactNode; strong?: boolean }) {
  return (
    <section aria-labelledby={id} className={strong ? "rounded-md bg-brand-soft/60 p-6" : ""}>
      <h2 id={id} className="font-display text-xl font-semibold">{title}</h2>
      <div className="mt-2">{children}</div>
    </section>
  );
}

/** Fila «nombre · estado · acción». */
function Row({ name, sub, note, tone = "text-muted", action }: { name: string; sub?: string | null; note: React.ReactNode; tone?: string; action?: { label: string; href: string } }) {
  return (
    <li className="flex flex-col gap-x-6 gap-y-1 border-t border-line py-4 sm:flex-row">
      <div className="min-w-0 sm:w-52 sm:shrink-0">
        <p className="font-semibold">{name}</p>
        {sub && <p className="text-sm text-muted">{sub}</p>}
      </div>
      <p className={`min-w-0 flex-1 ${tone}`}>{note}</p>
      {action && <Link href={action.href} className="inline-flex min-h-11 shrink-0 items-center self-start font-semibold text-brand underline underline-offset-4 sm:min-h-0">{action.label}<span className="sr-only">: {name}</span></Link>}
    </li>
  );
}

/** Fila con botón: cuándo, qué, por qué. */
function Task({ when, title, text, action, href, main }: { when?: string | null; title: string; text?: string | null; action: string; href: string; main: boolean }) {
  return (
    <li className="flex flex-col gap-4 border-t border-line py-5 sm:flex-row sm:items-center sm:justify-between sm:gap-8">
      <div className="min-w-0">
        {when && <p className="text-sm font-semibold text-amber-ink">{when}</p>}
        <h3 className="text-[17px] font-semibold leading-snug">{title}</h3>
        {text && <p className="mt-0.5 text-muted">{text}</p>}
      </div>
      <Link href={href} className={button(main)}>{action}<span className="sr-only">: {title}</span></Link>
    </li>
  );
}

function Pairs({ items }: { items: { key: string; left: string; right: React.ReactNode; href?: string }[] }) {
  return (
    <ul>
      {items.map((x) => (
        <li key={x.key} className="flex gap-4 border-t border-line py-3">
          <span className="w-28 shrink-0 font-semibold first-letter:uppercase">{x.left}</span>
          <span className="min-w-0 text-muted">{x.href ? <Link href={x.href} className="hover:text-brand hover:underline">{x.right}</Link> : x.right}</span>
        </li>
      ))}
    </ul>
  );
}

const none = (text: string) => <p className="border-t border-line py-5 text-muted">{text}</p>;

// ── Jefe de área ────────────────────────────────────────────────────────────

const FIRST = 5;

function personNote(p: Person, today: string): [React.ReactNode, string] {
  if (p.state === "no") return [`No puede trabajar: ${p.notes.join("; ")}`, "text-bad"];
  if (p.state === "warn") return [`Puede trabajar, pero le falta: ${p.notes.join("; ")}`, "text-amber-ink"];
  if (p.state === "away") return [p.until ? `Hoy no está. Su ausencia termina ${onDay(p.until, today)}` : "Hoy no está", "text-muted"];
  if (p.state === "unknown") return ["Sin fotocheck: no se puede comprobar", "text-muted"];
  return ["Puede trabajar", "text-ok"];
}

function AreaLeadMain({ d }: { d: Of<"area_lead"> }) {
  const [all, setAll] = useState(false);
  if (!d.people) return null;
  const { items, total, checked } = d.people;
  return (
    <Block id="gente" title="Quién puede trabajar hoy">
      {items.length === 0 ? none("Todavía no hay trabajadores en tu área.") : (
        <ul className="border-b border-line">
          {(all ? items : items.slice(0, FIRST)).map((p) => {
            const [note, tone] = personNote(p, d.today);
            return <Row key={p.id} name={p.name} sub={p.position} note={note} tone={tone}
              action={p.credential_id && (p.state === "no" || p.state === "warn") ? { label: "Ver qué falta", href: recordsHref("FOT", "credentials", { open: p.credential_id }) } : undefined} />;
          })}
        </ul>
      )}
      <div className="flex flex-wrap gap-x-6">
        {items.length > FIRST && <button type="button" aria-expanded={all} onClick={() => setAll(!all)} className={LINK}>{all ? "Ver solo lo primero" : `Ver a ${items.length - FIRST === 1 ? "la otra persona" : `las otras ${items.length - FIRST} personas`}`}</button>}
        {total > checked && <Link href={recordsHref("FOT", "credentials")} className={LINK}>Ver los fotochecks de {total} personas</Link>}
      </div>
    </Block>
  );
}

function AreaLeadSide({ d, usable }: { d: Of<"area_lead">; usable: (c: string) => boolean }) {
  return (
    <>
      {d.talk && (
        <Panel id="charla" title={d.talk.done ? "La charla de hoy" : "Antes de empezar"} strong>
          <p className="text-muted">{d.talk.done ? `Ya se dio: ${d.talk.topic}.` : d.talk.topic ? `Falta cerrar la charla de 5 minutos: ${d.talk.topic}.` : "Falta la charla de 5 minutos."}</p>
          {(d.talk.done || d.talk.id || d.talk.can_create) && (
            <Link href={d.talk.id ? recordsHref("CH5", "safety_talks", { open: d.talk.id }) : "/m/ch5"} className={d.talk.done ? LINK : `${button(true)} mt-4`}>
              {d.talk.done ? "Ver la charla" : d.talk.id ? "Continuar la charla" : "Empezar la charla"}
            </Link>
          )}
        </Panel>
      )}
      {usable("ACT") && (
        <Panel id="peligro" title="Si algo no está bien">
          <p className="text-muted">Avísalo con una foto. Le llega al equipo de SST.</p>
          <Link href="/m/act" className={`${button(false)} mt-3`}>Reportar un peligro</Link>
        </Panel>
      )}
      {d.week.length > 0 && (
        <Panel id="semana" title="Te toca esta semana">
          <Pairs items={d.week.map((x) => ({ key: x.id, left: dayName(x.due, d.today), right: x.title, href: recordsHref(x.module, x.table, { open: x.id }) }))} />
        </Panel>
      )}
    </>
  );
}

// ── Supervisor de SST ───────────────────────────────────────────────────────

function stopText(s: RouteStop): { title: string; text: string | null; action: string } {
  const place = s.place ? ` en ${s.place}` : "";
  const crew = s.person ? `${s.person}${s.crew > 0 ? ` y ${s.crew === 1 ? "una persona más" : `${inWords(s.crew)} personas más`}` : ""}` : null;
  switch (s.kind) {
    case "permit_pending": return { title: `Autorizar: ${s.title}${place}`, text: crew ? `${crew} ${s.crew > 0 ? "esperan" : "espera"} para comenzar.` : s.text, action: "Revisar el permiso" };
    case "permit_active": return { title: `Trabajo en curso: ${s.title}${place}`, text: crew ?? s.text, action: "Ver el permiso" };
    case "inspection": return { title: `Inspección: ${s.title}`, text: s.place, action: "Empezar la revisión" };
    case "verify": return { title: `Volver a ver: ${s.title}`, text: s.person ? `${s.person} dice que ya está resuelto. Falta que lo confirmes.` : "Dicen que ya está resuelto. Falta que lo confirmes.", action: "Confirmar" };
  }
}

function SupervisorMain({ d }: { d: Of<"sst_supervisor"> }) {
  return (
    <Block id="recorrido" title="Tu recorrido de hoy">
      {d.route.length === 0 ? none("Hoy no tienes permisos, inspecciones ni correcciones por confirmar.") : (
        <ul className="border-b border-line">
          {d.route.map((s, i) => {
            const t = stopText(s);
            return <Task key={s.id} main={i === 0} when={s.at ? `A las ${s.at}` : null} title={t.title} text={t.text} action={t.action} href={recordsHref(s.module, s.table, { open: s.id })} />;
          })}
        </ul>
      )}
    </Block>
  );
}

function SupervisorSide({ d, usable }: { d: Of<"sst_supervisor">; usable: (c: string) => boolean }) {
  return (
    <>
      {d.blocked && (
        <Panel id="noentra" title="Quién no puede entrar hoy" strong>
          {d.blocked.items.length === 0 ? <p className="text-muted">Nadie con fotocheck está bloqueado.</p> : (
            <ul>
              {d.blocked.items.map((x) => (
                <li key={x.id} className="border-t border-line py-3">
                  <Link href={recordsHref("FOT", "credentials", { open: x.credential_id })} className="font-semibold hover:text-brand hover:underline">{x.name}</Link>
                  <p className="text-bad">{x.note}{x.more > 0 ? ` y ${x.more} más` : ""}</p>
                </li>
              ))}
            </ul>
          )}
          {d.blocked.total > d.blocked.items.length && <Link href={recordsHref("FOT", "credentials", { filters: { status: "not_enabled" } })} className={LINK}>Ver a los {d.blocked.total}</Link>}
        </Panel>
      )}
      {d.reports && (
        <Panel id="avisos" title="Lo que reportó la gente">
          <p className="text-muted">
            {d.reports.recent === 0 ? "Desde ayer no llegaron avisos." : `Desde ayer ${d.reports.recent === 1 ? "llegó un aviso" : `llegaron ${inWords(d.reports.recent)} avisos`}.`}{" "}
            {d.reports.unassigned === 0 ? "Todos tienen responsable." : `${cap(d.reports.unassigned === 1 ? "uno" : inWords(d.reports.unassigned))} ${d.reports.unassigned === 1 ? "sigue" : "siguen"} sin responsable.`}
          </p>
          {d.reports.unassigned > 0 && <Link href={recordsHref("ACT", "substandard_reports")} className={LINK}>{d.reports.unassigned === 1 ? "Asignar el que falta" : "Asignar los que faltan"}</Link>}
        </Panel>
      )}
      {usable("ACC") && (
        <Panel id="accidente" title="Si pasa algo">
          <p className="text-muted">Registra un accidente y te decimos a quién avisar y en qué plazo.</p>
          <Link href="/m/acc" className={`${button(false)} mt-3`}>Registrar un accidente</Link>
        </Panel>
      )}
    </>
  );
}

// ── Salud ───────────────────────────────────────────────────────────────────

const order = (id: string) => recordsHref("EMO", "medical_exam_orders", { open: id });

function DoctorMain({ d }: { d: Of<"occupational_doctor"> }) {
  return (
    <>
      {d.appointments && (
        <Block id="citas" title="Citas de hoy">
          {d.appointments.length === 0 ? none("Hoy no hay exámenes programados.") : (
            <ul className="border-b border-line">
              {d.appointments.map((a) => <Row key={a.id} name={a.name} sub={a.at} note={a.attended ? `${a.exam} · ya atendido` : a.exam} action={{ label: "Abrir ficha", href: order(a.id) }} />)}
            </ul>
          )}
        </Block>
      )}
      {d.conclusions && d.conclusions.total > 0 && (
        <Block id="conclusion" title="Esperan tu conclusión">
          <p className="pb-3 text-muted">{d.conclusions.total === 1 ? "Un examen ya tiene" : `${cap(d.conclusions.total === 1 ? "uno" : inWords(d.conclusions.total))} exámenes ya tienen`} resultados. Falta que emitas la aptitud.</p>
          <ul className="border-b border-line">
            {d.conclusions.items.map((x, i) => <Task key={x.id} main={i === 0} title={x.name} text={x.exam} action="Revisar resultados" href={order(x.id)} />)}
          </ul>
          {d.conclusions.total > d.conclusions.items.length && <Link href={recordsHref("EMO", "medical_exam_orders", { filters: { status: "result_registered" } })} className={LINK}>Ver los {d.conclusions.total}</Link>}
        </Block>
      )}
    </>
  );
}

function DoctorSide({ d }: { d: Of<"occupational_doctor"> }) {
  return (
    <>
      <Panel id="privado" title="Los diagnósticos son reservados" strong>
        <p className="text-muted">El resto de la empresa ve únicamente si la persona es apta. Para abrir una ficha te pediremos tu clave, y el acceso queda registrado.</p>
      </Panel>
      {d.returns && d.returns.length > 0 && (
        <Panel id="regresan" title="Regresan pronto al trabajo">
          <Pairs items={d.returns.map((x) => ({ key: x.id, left: dayName(x.back_on, d.today), right: x.name }))} />
        </Panel>
      )}
      {d.due && d.due.total > 0 && (
        <Panel id="vencen" title={`Por vencer en ${d.due.days} días`}>
          <p className="text-muted">{cap(people(d.due.total))} {d.due.total === 1 ? "necesita" : "necesitan"} examen y no {d.due.total === 1 ? "tiene" : "tienen"} cita.</p>
          <Link href="/m/emo#por-citar" className={LINK}>Ver a quiénes</Link>
        </Panel>
      )}
    </>
  );
}

function DueList({ due, today }: { due: Due; today: string }) {
  return (
    <Block id="citar" title="Por citar">
      {due.items.length === 0 ? none(`Nadie necesita cita: todos tienen aptitud por más de ${due.days} días o ya están citados.`) : (
        <ul className="border-b border-line">
          {due.items.map((x, i) => (
            <Task key={x.id} main={i === 0} when={!x.until ? "Sin examen registrado" : x.until < today ? `Venció ${onDay(x.until, today)}` : `Vence ${onDay(x.until, today)}`}
              title={x.name} text={[x.position, x.site].filter(Boolean).join(" · ") || null} action={due.can_create ? "Elegir fecha" : "Ver"} href={`/m/emo?citar=${x.id}#por-citar`} />
          ))}
        </ul>
      )}
      {due.total > due.items.length && <Link href="/m/emo#por-citar" className={LINK}>Ver a las {due.total} personas</Link>}
    </Block>
  );
}

function HealthMain({ d }: { d: Of<"health_staff"> }) {
  return (
    <>
      {d.schedule && <DueList due={d.schedule} today={d.today} />}
      {d.certificates && d.certificates.total > 0 && (
        <Block id="certificados" title="Descansos por completar">
          <ul className="border-b border-line">
            {d.certificates.items.map((x) => (
              <Task key={x.id} main={false} title={x.received ? `${x.name}: falta registrar su certificado` : `${x.name}: falta recibir su certificado`}
                text={`Descanso del ${dayName(x.starts_on, "1970-01-01")} al ${dayName(x.ends_on, "1970-01-01")}.`} action={x.received ? "Registrar" : "Ver el descanso"} href={recordsHref("DES", "absences", { open: x.id })} />
            ))}
          </ul>
          {d.certificates.total > d.certificates.items.length && <Link href="/m/des" className={LINK}>Ver los {d.certificates.total}</Link>}
        </Block>
      )}
    </>
  );
}

function HealthSide({ d }: { d: Of<"health_staff"> }) {
  return (
    <>
      {d.appointments && (
        <Panel id="citashoy" title="Citas de hoy" strong>
          {d.appointments.length === 0 ? <p className="text-muted">Hoy no hay exámenes programados.</p> : <Pairs items={d.appointments.slice(0, 6).map((a) => ({ key: a.id, left: a.at, right: a.name, href: order(a.id) }))} />}
          {d.appointments.length > 6 && <Link href={recordsHref("EMO", "medical_exam_orders")} className={LINK}>Ver todo el día</Link>}
        </Panel>
      )}
      {d.clinic && d.clinic.total > 0 && (
        <Panel id="clinica" title="Falta el resultado">
          <ul>
            {d.clinic.items.map((x) => (
              <li key={x.id} className="border-t border-line py-3">
                <Link href={order(x.id)} className="font-semibold hover:text-brand hover:underline">{x.name}</Link>
                <p className="text-muted">{[x.clinic, x.days === null ? null : x.days <= 0 ? "atendido hoy" : `atendido hace ${x.days === 1 ? "un día" : `${x.days} días`}`].filter(Boolean).join(" · ")}</p>
              </li>
            ))}
          </ul>
          {d.clinic.total > d.clinic.items.length && <Link href={recordsHref("EMO", "medical_exam_orders", { filters: { status: "attended" } })} className={LINK}>Ver los {d.clinic.total}</Link>}
        </Panel>
      )}
    </>
  );
}

// ── Recursos Humanos ────────────────────────────────────────────────────────

function HrMain({ d }: { d: Of<"hr"> }) {
  const days = [...new Set((d.starters ?? []).map((s) => s.hire_on))];
  return (
    <>
      {d.starters && days.length === 0 && <Block id="empiezan" title="Quién empieza">{none("Nadie ingresa en los próximos 14 días.")}</Block>}
      {days.map((day, i) => (
        <Block key={day} id={`empiezan-${i}`} title={`Empiezan ${onDay(day, d.today)}`}>
          <ul className="border-b border-line">
            {d.starters!.filter((s) => s.hire_on === day).map((s) => (
              <Row key={s.id} name={s.name} sub={s.position} note={s.missing.length ? `Falta: ${s.missing.join("; ")}` : "Tiene todo listo"} tone={s.missing.length ? "text-bad" : "text-ok"}
                action={s.missing.length ? { label: "Completar", href: recordsHref("TRB", "workers", { open: s.id }) } : undefined} />
            ))}
          </ul>
        </Block>
      ))}
      {d.risst && d.risst.pending > 0 && (
        <Block id="reglamento" title="Reglamento interno">
          <ul className="border-b border-line">
            <Task main title={`Entregar el reglamento a ${people(d.risst.pending)}`} text={d.risst.recent > 0 ? `${cap(people(d.risst.recent))} ${d.risst.recent === 1 ? "ingresó" : "ingresaron"} este mes. Falta su cargo firmado.` : "Falta su cargo firmado."}
              action={d.risst.can_deliver ? "Entregar" : "Ver a quiénes"} href={recordsHref("RIS", "risst_deliveries")} />
          </ul>
        </Block>
      )}
    </>
  );
}

function HrSide({ d }: { d: Of<"hr"> }) {
  const p = d.sctr?.policy;
  return (
    <>
      {d.absent && (
        <Panel id="ausentes" title="Quién no está hoy" strong>
          {d.absent.items.length === 0 ? <p className="text-muted">No hay ausencias registradas para hoy.</p> : (
            <ul>{d.absent.items.map((x) => <li key={x.id} className="border-t border-line py-3"><span className="font-semibold">{x.name}</span><p className="text-muted">Vuelve {onDay(x.back_on, d.today)}</p></li>)}</ul>
          )}
          {d.absent.total > d.absent.items.length && <Link href="/m/des" className={LINK}>Ver a los {d.absent.total}</Link>}
        </Panel>
      )}
      {d.sctr && (
        <Panel id="seguro" title="Seguro de trabajo de riesgo">
          <p className="text-muted">{p ? `La póliza de ${p.kind} cubre a ${people(p.people)} y vence ${onDay(p.ends_on, d.today)}.` : "No hay una póliza propia vigente registrada."}</p>
          <Link href={p ? recordsHref("SCT", "sctr_policies", { open: p.id }) : "/m/sct"} className={LINK}>{p ? "Ver la póliza" : "Ir a los seguros"}</Link>
        </Panel>
      )}
      <Panel id="salud" title="Sobre la salud del personal">
        <p className="text-muted">Aquí ves si a una persona le falta su examen. El diagnóstico solo lo conoce el médico.</p>
      </Panel>
    </>
  );
}

export function RoleMain({ d }: { d: RoleHomeData }) {
  switch (d.code) {
    case "area_lead": return <AreaLeadMain d={d} />;
    case "sst_supervisor": return <SupervisorMain d={d} />;
    case "occupational_doctor": return <DoctorMain d={d} />;
    case "health_staff": return <HealthMain d={d} />;
    case "hr": return <HrMain d={d} />;
  }
}

export function RoleSide({ d }: { d: RoleHomeData }) {
  const { modules } = useApp();
  const usable = (code: string) => modules.some((m) => m.code === code && m.role_can_use && (m.mode === "enabled" || m.mode === "read_only"));
  switch (d.code) {
    case "area_lead": return <AreaLeadSide d={d} usable={usable} />;
    case "sst_supervisor": return <SupervisorSide d={d} usable={usable} />;
    case "occupational_doctor": return <DoctorSide d={d} />;
    case "health_staff": return <HealthSide d={d} />;
    case "hr": return <HrSide d={d} />;
  }
}
