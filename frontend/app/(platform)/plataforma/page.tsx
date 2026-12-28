"use client";

// Inicio del panel (diseño «inicio por rol»): quién espera respuesta y cómo va el mes. Cada bloque llega solo si el rol ve esa
// sección; Soporte empieza por las consultas y el Dueño por lo que depende de él.

import Link from "next/link";
import { useEffect, useState } from "react";
import { SetupSteps } from "@/components/platform/SetupSteps";
import { canManage, usePlatformUser } from "@/components/PlatformContext";
import { Block, button, LINK, none, Panel, Row, Task } from "@/components/dsh/RoleHomeParts";
import { api, ApiError } from "@/lib/api";
import { platformHeadline, platformTasks, waiting, type PlatformHome } from "@/lib/platformHome";
import { firstName } from "@/lib/today";

type Check = { key: string; name: string; status: "ok" | "warning" | "error" | "off"; at?: string | null };
const TOPIC: Record<string, string> = { question: "Dudas de uso", problem: "Algo no funciona", suggestion: "Sugerencias", billing: "Plan o facturación" };
const FIRST = 5;
const when = (iso: string) => new Intl.DateTimeFormat("es-PE", { day: "numeric", month: "long", hour: "2-digit", minute: "2-digit", hour12: false, timeZone: "America/Lima" }).format(new Date(iso));

export default function PlataformaInicio() {
  const user = usePlatformUser();
  const sees = (s: string) => !!(user.platform_permissions as Record<string, unknown> | undefined)?.[s];
  const [d, setD] = useState<PlatformHome | null>(null);
  const [checks, setChecks] = useState<Check[] | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [all, setAll] = useState(false);
  const health = sees("health");

  useEffect(() => {
    api<{ data: PlatformHome }>("/internal/home").then((r) => setD(r.data)).catch((e: ApiError) => setError(e.detail ?? e.title));
    if (health) api<{ data: { checks: Check[] } }>("/internal/health").then((r) => setChecks(r.data.checks)).catch(() => setChecks(null));
  }, [health]);

  const support = user.platform_role === "support";
  const now = Date.now();
  const head = platformHeadline(firstName(user.full_name), d, support, now);
  const tasks = d ? platformTasks(d, support, now, canManage(user, "site_sales")) : [];
  const awaits = !!(d?.requests || d?.payments || d?.tickets || d?.late || d?.idle);   // su rol atiende algo de esta lista
  const bad = checks?.filter((c) => c.status === "error") ?? [];
  const backup = checks?.find((c) => c.key === "backups")?.at;
  const tickets = d?.tickets;

  return (
    <div className="mx-auto max-w-[1360px] space-y-8 py-2 lg:px-3 lg:py-4">
      <div className="space-y-1">
        <h1 className="text-balance font-display text-[28px] font-semibold leading-tight tracking-[-0.02em] sm:text-[34px]">{head.title}</h1>
        {head.text && <p className="text-[17px] text-muted">{head.text}</p>}
      </div>
      {error && <p role="alert" className="rounded-lg bg-bad-soft px-4 py-3 text-bad">{error}</p>}
      {!d && !error && <div className="h-72 animate-pulse rounded-xl bg-surface" aria-label="Cargando" />}
      {d?.setup && <SetupSteps initial={d.setup} />}
      {d && (
        <div className="grid items-start gap-x-12 gap-y-9 xl:grid-cols-[minmax(0,1fr)_20rem]">
          <div className="min-w-0 space-y-10">
            {support && tickets && (
              <Block id="esperan" title="Esperan respuesta">
                {tickets.items.length === 0 ? none("Nadie está esperando respuesta.") : (
                  <ul className="border-b border-line">
                    {tickets.items.map((t, i) => <Task key={t.id} main={i === 0} when={waiting(t.at, now)} title={t.subject} text={`${t.person}, de ${t.name}.`} action="Responder" href={`/plataforma/consultas?open=${t.id}`} />)}
                  </ul>
                )}
                {tickets.total > tickets.items.length && <Link href="/plataforma/consultas" className={LINK}>Ver las {tickets.total}</Link>}
              </Block>
            )}
            {(support ? tasks.length > 0 : awaits) && (
              <Block id="depende" title={support ? "También te puede tocar" : "Lo que depende de ti"}>
                {tasks.length === 0 ? none("No hay nada esperando tu respuesta.") : (
                  <ul className="border-b border-line">
                    {(all ? tasks : tasks.slice(0, FIRST)).map((t, i) => <Task key={t.key} main={i === 0 && !support} when={t.when} title={t.title} text={t.text} action={t.action} href={t.href} />)}
                  </ul>
                )}
                {tasks.length > FIRST && <button type="button" onClick={() => setAll(!all)} aria-expanded={all} className={LINK}>{all ? "Ver solo lo primero" : `Ver ${tasks.length - FIRST} más`}</button>}
                {!support && d.idle && canManage(user, "catalogs") && (
                  <p className="pt-2 text-sm text-muted">
                    Te avisamos cuando una empresa no entra hace {d.idle.after_days} {d.idle.after_days === 1 ? "día" : "días"}.{" "}
                    <Link href="/plataforma/catalogos?param=sus.idle_company_days" className="font-semibold text-brand underline underline-offset-4">Cambiar los días</Link>
                  </p>
                )}
              </Block>
            )}
            {d.trials && d.trials.items.length > 0 && (
              <Block id="prueban" title="Están probando el sistema">
                <ul className="border-b border-line">
                  {d.trials.items.map((t) => (
                    <Row key={t.account_id + t.name} name={t.name} note={t.days === 0 ? "Su prueba termina hoy" : t.days === 1 ? "Le queda un día" : `Le quedan ${t.days} días`} tone={t.days <= 4 ? "text-amber-ink" : "text-muted"}
                      action={{ label: "Ver la cuenta", href: `/plataforma/cuentas/${t.account_id}` }} />
                  ))}
                </ul>
                {d.trials.total > d.trials.items.length && <Link href="/plataforma/cuentas" className={LINK}>Ver las {d.trials.total}</Link>}
              </Block>
            )}
          </div>

          <div className="grid gap-9 md:grid-cols-2 xl:grid-cols-1">
            {support && sees("support_access") && (
              <Panel id="entrar" title="Para entrar a una cuenta" strong>
                <p className="text-muted">Pide permiso al administrador de la empresa. El acceso dura poco y queda registrado.</p>
                <Link href="/plataforma/soporte" className={`${button(false)} mt-3`}>Pedir acceso</Link>
              </Panel>
            )}
            {!support && d.month && (
              <Panel id="mes" title="Este mes" strong>
                <dl>
                  {([["Empresas activas", d.month.active], ["Nuevas", d.month.new], ["Se fueron", d.month.gone]] as const).map(([k, v]) => (
                    <div key={k} className="flex justify-between gap-4 border-t border-line py-3"><dt className="font-semibold">{k}</dt><dd>{v}</dd></div>
                  ))}
                </dl>
                <Link href="/plataforma/metricas" className={LINK}>Ver las métricas</Link>
              </Panel>
            )}
            {checks && (
              <Panel id="sistema" title="El sistema">
                <p className="text-muted">
                  {bad.length === 0 ? <b className="text-ok">Funciona con normalidad.</b> : <b className="text-bad">Hay algo por revisar: {bad.map((c) => c.name).join(", ")}.</b>}
                  {backup ? ` La última copia de seguridad se hizo el ${when(backup)}.` : ""}
                </p>
                <Link href="/plataforma/salud" className={LINK}>Ver la salud del sistema</Link>
              </Panel>
            )}
            {support && d.topics?.top && (
              <Panel id="temas" title="Lo que más preguntan esta semana">
                <p className="text-muted">{TOPIC[d.topics.top.topic] ?? d.topics.top.topic}: {d.topics.top.count} de {d.topics.total} {d.topics.total === 1 ? "consulta" : "consultas"}.</p>
              </Panel>
            )}
          </div>
        </div>
      )}
    </div>
  );
}
