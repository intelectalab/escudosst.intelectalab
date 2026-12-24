"use client";

// Lo primero del Inicio: qué depende de la persona hoy, dicho con palabras simples y con un botón para resolverlo; al lado,
// lo que más hace según su rol, el avance del año y la preparación ante SUNAFIL. Los indicadores siguen completos debajo.

import Link from "next/link";
import { useEffect, useState } from "react";
import { useApp } from "@/components/AppContext";
import type { Home } from "@/components/dsh/HomeBlocks";
import { RoleMain, RoleSide } from "@/components/dsh/RoleHome";
import { Icon } from "@/components/ui/Icon";
import { api } from "@/lib/api";
import { recordsHref } from "@/lib/records";
import { coveredBy, OWN_HOME, roleTasks, TASKS_FIRST } from "@/lib/roleHome";
import { phraseOf, shortcutLabel, shortcutsFor, type AlertLike, type TodayTask } from "@/lib/today";

type Signature = { id: string; subject_module: string; subject_type: string; subject_id: string; subject_label: string | null; requested_by_name: string | null; mine?: boolean };

const day = (iso: string) => new Intl.DateTimeFormat("es-PE", { weekday: "long", day: "numeric", month: "long", timeZone: "UTC" }).format(new Date(`${iso.slice(0, 10)}T00:00:00Z`));
const hrefFor = (code: string) => (code === "SUS" ? "/cuenta/suscripcion" : code === "CON" ? "/consultora" : `/m/${code.toLowerCase()}`);
const moduleOn = (mode: string) => mode === "enabled" || mode === "read_only";

/** Tareas de hoy: firmas pendientes, aprobaciones (Gerencia) y alertas del tablero, de lo más urgente a lo menos. */
export function useTodayTasks(alerts: (AlertLike & { href: string })[] | null, home: Home | null): TodayTask[] | null {
  const { modules } = useApp();
  const fir = modules.some((m) => m.code === "FIR" && m.role_can_use && moduleOn(m.mode));
  const [signs, setSigns] = useState<Signature[]>([]);
  useEffect(() => {
    if (!fir) return setSigns([]);
    let live = true;
    api<{ data: Signature[] }>("/fir/pending", { withCompany: true })
      .then((r) => live && setSigns(r.data.filter((x) => x.mine)))
      .catch(() => live && setSigns([]));
    return () => {
      live = false;
    };
  }, [fir]);

  if (!alerts) return null;
  const covered = coveredBy(home?.role);
  const named = roleTasks(home?.role);
  // El auditor externo solo consulta: los pendientes de la empresa no le tocan a él.
  const own = home?.role?.code === "external_auditor" ? [] : alerts;
  const fromAlerts = own.filter((a) => !covered.includes(a.link.table ?? ""))
    .map((a) => ({ a, p: phraseOf(a) }))
    .sort((x, y) => x.p.rank - y.p.rank)
    .map(({ a, p }): TodayTask => ({
      key: `${a.module}-${a.text}`, tone: a.tone, when: a.tone === "bad" ? "Atrasado" : undefined,
      title: a.count === 1 ? p.one : p.many(a.count), text: p.text, action: a.count > 1 ? (p.actionMany ?? p.action) : p.action, href: a.href,
    }));
  const approvals = (home?.management?.pending ?? []).map((x): TodayTask => ({
    key: `${x.table}-${x.id}`, tone: "plain", when: x.since ? `Espera desde el ${day(x.since)}` : undefined,
    title: `Falta tu decisión: ${x.kind}`, text: x.name, action: "Revisar y decidir",
    href: x.module === "IPC" ? `/m/ipc?t=matrices&matriz=${x.id}` : recordsHref(x.module, x.table, { open: x.id }),
  }));
  const signatures = signs.map((x): TodayTask => ({
    key: x.id, tone: "plain", title: `Falta tu firma${x.subject_label ? `: ${x.subject_label}` : ""}`,
    text: x.requested_by_name ? `Te la pidió ${x.requested_by_name}.` : "Léelo antes de firmar.", action: "Leer y firmar",
    href: recordsHref(x.subject_module, x.subject_type, { open: x.subject_id }),
  }));
  return [...approvals, ...fromAlerts.filter((x) => x.tone === "bad"), ...named, ...signatures, ...fromAlerts.filter((x) => x.tone !== "bad")];
}

const FIRST = 4;

export function HomeToday({ tasks, home, year, empty, site }: { tasks: TodayTask[] | null; home: Home | null; year: number; empty: boolean; site?: string }) {
  const { company, modules } = useApp();
  const [all, setAll] = useState(false);
  const usable = (code: string) => modules.some((m) => m.code === code && m.role_can_use && moduleOn(m.mode));
  const shortcuts = shortcutsFor(company.role.code, usable);
  const shown = all ? tasks : tasks?.slice(0, FIRST);
  const upcoming = home?.role?.code === "external_auditor" ? [] : home?.actions?.items.filter((x) => x.status !== "overdue" && x.due_on) ?? [];
  const passt = home?.passt && home.passt.total > 0 ? home.passt : null;
  const score = home?.management?.sunafil?.score;
  const role = tasks && !empty ? (home?.role ?? null) : null;

  // La acción más importante va en azul: la primera de la lista principal, sea la del rol o la de tareas.
  const second = role !== null && !TASKS_FIRST.includes(role.code);

  return (
    <div className="grid items-start gap-x-12 gap-y-9 xl:grid-cols-[minmax(0,1fr)_20rem]">
      <div className="min-w-0 space-y-10">
        {role && <RoleMain d={role} />}
        {tasks && !((empty || second) && tasks.length === 0) && (
          <section aria-labelledby="hoy">
            <h2 id="hoy" className="pb-3 font-display text-xl font-semibold">{role?.code === "consultant" ? `Lo que depende de ti en ${company.name}` : "Lo que depende de ti"}</h2>
            {tasks.length === 0 ? (
              <p className="flex items-center gap-2 border-t border-line py-5 text-ok"><Icon name="check" size={18} /> No tienes nada pendiente ni por vencer.</p>
            ) : (
              <ul className="border-b border-line">
                {shown!.map((t, i) => (
                  <li key={t.key} className="flex flex-col gap-4 border-t border-line py-5 sm:flex-row sm:items-center sm:justify-between sm:gap-8">
                    <div className="min-w-0">
                      {t.when && <p className={`text-sm font-semibold ${t.tone === "bad" ? "text-bad" : "text-amber-ink"}`}>{t.when}</p>}
                      <h3 className="text-[17px] font-semibold leading-snug">{t.title}</h3>
                      {t.text && <p className="mt-0.5 text-muted">{t.text}</p>}
                    </div>
                    <Link
                      href={t.href}
                      className={`inline-flex min-h-11 shrink-0 items-center justify-center rounded border border-brand px-5 font-semibold ${i === 0 && !second ? "bg-brand text-white hover:bg-brand-strong" : "bg-surface text-brand hover:bg-brand-soft/50"}`}
                    >
                      {t.action}
                      <span className="sr-only">: {t.title}</span>
                    </Link>
                  </li>
                ))}
              </ul>
            )}
            {tasks.length > FIRST && (
              <button type="button" onClick={() => setAll(!all)} aria-expanded={all} className="min-h-11 font-semibold text-brand underline underline-offset-4">
                {all ? "Ver solo lo primero" : `Ver ${tasks.length - FIRST} más`}
              </button>
            )}
          </section>
        )}

        {shortcuts.length > 0 && (
          <section aria-labelledby="hacer">
            <h2 id="hacer" className="pb-3 font-display text-xl font-semibold">¿Qué quieres hacer?</h2>
            <ul className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
              {shortcuts.map((c) => (
                <li key={c}>
                  <Link href={hrefFor(c)} className="flex h-full min-h-14 items-center justify-between gap-3 rounded border border-line bg-surface px-4 py-3 font-semibold leading-snug hover:border-brand hover:text-brand">
                    {shortcutLabel(company.role.code, c)}
                    <Icon name="chevron" size={16} className="shrink-0 text-brand" />
                  </Link>
                </li>
              ))}
            </ul>
          </section>
        )}

        {upcoming.length > 0 && (
          <section aria-labelledby="viene">
            <h2 id="viene" className="pb-3 font-display text-xl font-semibold">Lo que viene</h2>
            <ul className="border-b border-line">
              {upcoming.map((x) => (
                <li key={x.id} className="border-t border-line">
                  <Link href={recordsHref("ACR", "corrective_actions", { open: x.id })} className="flex flex-col gap-x-6 py-3.5 hover:text-brand sm:flex-row">
                    <span className="shrink-0 font-semibold first-letter:uppercase sm:w-52">{day(x.due_on)}</span>
                    <span className="min-w-0 text-muted">{x.title}{x.responsible ? ` · lo ve ${x.responsible}` : ""}</span>
                  </Link>
                </li>
              ))}
            </ul>
          </section>
        )}
      </div>

      <div className="grid gap-9 md:grid-cols-2 xl:grid-cols-1">
        {role && <RoleSide d={role} site={site} />}
        {usable("SUN") && !empty && role?.code !== "external_auditor" && !OWN_HOME.includes(company.role.code) && (
          <section aria-labelledby="sunafil" className="rounded-md border border-line bg-surface p-6">
            <h2 id="sunafil" className="font-display text-xl font-semibold">Si SUNAFIL viniera hoy</h2>
            <p className="mt-1.5 text-muted">
              {typeof score === "number"
                ? `La última revisión dio ${score} de 100${home?.management?.sunafil?.gaps ? ` y encontró ${home.management.sunafil.gaps} puntos por completar` : ""}.`
                : "Revisa en minutos qué podrías mostrar y qué te falta."}
            </p>
            <Link href="/m/sun" className="mt-2 inline-flex min-h-11 items-center font-semibold text-brand underline underline-offset-4">Ver qué me falta</Link>
          </section>
        )}
        {passt && (
          <section aria-labelledby="anio">
            <h2 id="anio" className="font-display text-xl font-semibold">El programa de {year}</h2>
            <p className="mt-1.5 text-muted">
              {passt.done >= passt.total ? `Se hicieron las ${passt.total} actividades del año.` : `Van ${passt.done} de ${passt.total} actividades. ${passt.total - passt.done === 1 ? "Falta una" : `Faltan ${passt.total - passt.done}`}.`}
            </p>
            <div className="mt-4 h-2.5 overflow-hidden rounded-full bg-line" role="img" aria-label={`${passt.done} de ${passt.total} actividades hechas`}>
              <div className="h-full bg-ok" style={{ width: `${passt.pct ?? 0}%` }} />
            </div>
            {usable("PAS") && <Link href="/m/pas" className="mt-2 inline-flex min-h-11 items-center font-semibold text-brand underline underline-offset-4">Ver el programa</Link>}
          </section>
        )}
      </div>
    </div>
  );
}
