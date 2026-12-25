"use client";

// Inicio de la app del trabajador (docs/07 §5.2): tarjetas grandes en este orden: fotocheck, pendientes, reportar,
// capacitaciones y cursos, EPP, resultados médicos y elección del comité (solo con votación abierta).

import Link from "next/link";
import { Icon } from "@/components/ui/Icon";
import { InstallAppCard } from "@/components/worker/InstallApp";
import { BigCard } from "@/components/worker/WorkerUi";
import { useWorker } from "@/components/worker/WorkerContext";
import { inWords } from "@/lib/today";
import { FITNESS, fmtDate } from "@/lib/workerApp";
import { limaDay } from "@/lib/limaDay";

const WORK_TITLE: Record<string, string> = { ok: ". Puedes trabajar hoy", warn: ". Puedes trabajar hoy", no: ". Hoy no puedes trabajar todavía", away: ". Hoy no te toca trabajar" };

/** Qué pasó con su reporte, dicho con palabras simples. */
function reportText(r: { status: string; assigned: string | null }): string {
  if (r.status === "closed") return "Ya se resolvió. Gracias por avisar.";
  if (r.status === "rejected") return "Se revisó y no requiere acción. Toca para ver por qué.";
  if (["action_assigned", "escalated"].includes(r.status)) return "Ya se está trabajando para arreglarlo.";
  if (r.assigned) return `${r.assigned} lo está viendo.`;
  return r.status === "received" ? "Lo recibió el equipo de SST." : "El equipo de SST ya lo revisó.";
}

export default function WorkerHomePage() {
  const { home } = useWorker();
  const { modules: m, summary: s, worker: w } = home;
  const cred = s.credential;
  const enabled = (cred?.status === "enabled" || cred?.status === "expiring") && (!cred.expires_on || cred.expires_on >= limaDay());
  const e = s.election;
  const { work, tasks, report, talk } = home.today;

  return (
    <>
      <div>
        <h1 className="text-balance font-display text-[28px] font-semibold leading-tight tracking-[-0.02em]">Hola, {w.first_name}{WORK_TITLE[work?.state ?? ""] ?? ""}</h1>
        {work?.state === "ok" && <p className="mt-1 text-[17px] text-ok">Tu fotocheck está habilitado. Puedes pasar el control de ingreso.</p>}
        {work?.state === "warn" && <p className="mt-1 text-[17px] text-amber-ink">Todavía te falta: {work.notes.join("; ")}</p>}
        {work?.state === "no" && <p className="mt-1 text-[17px]"><span className="text-bad">Te falta: {work.notes.join("; ")}</span> Habla con el área de SST.</p>}
        {work?.state === "away" && work.until && <p className="mt-1 text-[17px] text-muted">Tu ausencia termina el {fmtDate(work.until)}.</p>}
        {!work && <p className="mt-1 text-muted">{[w.position, w.site].filter(Boolean).join(" · ") || "Tu app de seguridad y salud"}</p>}
      </div>
      {tasks.length > 0 && (
        <section aria-labelledby="hacer" className="rounded-2xl border border-line bg-surface p-5">
          <h2 id="hacer" className="font-display text-xl font-semibold">{s.pending === 1 ? "Tienes una cosa por hacer" : `Tienes ${inWords(s.pending)} cosas por hacer`}</h2>
          <ul className="mt-2">
            {tasks.map((x, i) => (
              <li key={`${x.kind}-${x.id}`} className="border-t border-line py-4">
                <p className="font-semibold leading-snug">{x.title}</p>
                {x.detail && <p className="text-muted">{x.detail}</p>}
                <Link href={x.kind === "course" ? `/mi/cursos/${x.id}` : x.kind === "election" ? "/mi/comite" : "/mi/pendientes"}
                  className={`mt-3 inline-flex min-h-12 w-full items-center justify-center rounded border border-brand px-5 font-semibold ${i === 0 ? "bg-brand text-white" : "bg-surface text-brand"}`}>
                  {x.kind === "course" ? "Ir al curso" : x.kind === "survey" ? "Responder" : x.kind === "election" ? "Votar" : "Leer y firmar"}<span className="sr-only">: {x.title}</span>
                </Link>
              </li>
            ))}
          </ul>
          {s.pending > tasks.length && <Link href="/mi/pendientes" className="inline-flex min-h-11 items-center font-semibold text-brand underline underline-offset-4">Ver todo lo pendiente</Link>}
        </section>
      )}
      {(m.ACT || m.ACC) && (
        <Link href="/mi/reportar" className="flex min-h-[60px] items-center justify-between rounded-md bg-[#f4b90f] px-5 text-[19px] font-bold text-[#00254d] hover:brightness-95">
          Avisar de un peligro <Icon name="chevron" size={20} />
        </Link>
      )}
      {report && (
        <section aria-labelledby="reporte" className="rounded-2xl border border-line bg-surface p-5">
          <h2 id="reporte" className="font-display text-xl font-semibold">Tu último reporte</h2>
          <p className="mt-1 line-clamp-2 font-semibold">{report.description}</p>
          <p className="text-muted">{reportText(report)}</p>
          <Link href="/mi/reportar" className="inline-flex min-h-11 items-center font-semibold text-brand underline underline-offset-4">Ver mis reportes</Link>
        </section>
      )}
      {talk && (
        <section aria-labelledby="charla" className="rounded-2xl border border-line bg-surface p-5">
          <h2 id="charla" className="font-display text-xl font-semibold">Hoy en tu área</h2>
          <p className="mt-1 text-muted">{talk.at ? `${talk.at} · ` : ""}Charla{talk.speaker ? ` con ${talk.speaker}` : ""}: {talk.topic}</p>
        </section>
      )}
      <InstallAppCard />
      <nav aria-label="Tu app" className="space-y-3">
        {m.FOT && (
          <BigCard href="/mi/fotocheck" icon="idcard" title="Mi fotocheck" tone={enabled ? "ok" : "bad"}
            line={!cred ? "Aún no tienes fotocheck" : enabled ? `Habilitado${cred.expires_on ? ` · vence ${fmtDate(cred.expires_on)}` : ""}` : "No habilitado · toca para ver por qué"} />
        )}
        <BigCard href="/mi/pendientes" icon="checklist" title="Mis pendientes" tone={s.pending ? "amber" : "ok"}
          line={s.pending ? `Tienes ${s.pending} por hacer` : "Todo al día. ¡Gracias por cuidarte!"} badge={s.pending || null} />
        <BigCard href="/mi/avisos" icon="bell" title="Mis avisos" tone={s.notices ? "brand" : "ok"}
          line={s.notices ? `Tienes ${s.notices} aviso(s) sin leer` : "No tienes avisos nuevos"} badge={s.notices || null} />
        {m.IPC && <BigCard href="/mi/iperc" icon="shield" title="Mi IPERC" line="Los peligros de tu puesto y cómo cuidarte" />}
        {m.RIS && <BigCard href="/mi/risst" icon="book" title="RISST" line="El reglamento interno de SST: léelo y firma «Recibí el RISST»" />}
        {m.MAP && <BigCard href="/mi/mapa" icon="map" title="Mapa de riesgos" line="El mapa de tu sede: toca un pictograma para ver el riesgo" />}
        {(m.ACT || m.ACC) && <BigCard href="/mi/reportar" icon="megaphone" title="Reportar" tone="amber" line={m.ACC ? "Acto o condición insegura, incidente o accidente, con foto" : "Acto o condición insegura, con foto"} />}
        {m.PTR && <BigCard href="/mi/petar" icon="shield" title="Mis permisos de trabajo" line="Los PETAR vigentes en los que estás autorizado" />}
        {m.SIM && <BigCard href="/mi/simulacros" icon="alert" title="Simulacros y mi brigada" line="Confirma tu participación y mira tu brigada de emergencia" />}
        {m.ACR && <BigCard href="/mi/acciones" icon="checklist" title="Mis acciones" line="Las acciones a tu cargo y su evidencia con la cámara" />}
        {(m.CAP || m.AUL) && (
          <BigCard href="/mi/capacitaciones" icon="graduation" title={m.AUL ? "Mis capacitaciones y cursos" : "Mis capacitaciones"}
            line={[s.certificates ? `${s.certificates} certificado(s)` : null, m.AUL && s.courses ? `${s.courses} curso(s) por terminar` : null].filter(Boolean).join(" · ") || "Tus constancias y certificados"} />
        )}
        {m.EPP && (
          <BigCard href="/mi/epp" icon="hardhat" title="Mi EPP" tone={s.ppe?.unsigned ? "amber" : "brand"}
            line={!s.ppe?.total ? "Sin entregas registradas" : s.ppe.unsigned ? `${s.ppe.unsigned} entrega(s) por firmar` : s.ppe.expiring ? `${s.ppe.expiring} por vencer pronto` : `${s.ppe.total} entrega(s) vigentes`} />
        )}
        {m.EMO && (
          <BigCard href="/mi/salud" icon="heart" title="Mis resultados médicos"
            line={s.fitness ? `${FITNESS[s.fitness.status] ?? s.fitness.status}${s.fitness.valid_until ? ` · hasta ${fmtDate(s.fitness.valid_until)}` : ""}` : "Te pediremos tu PIN"} />
        )}
        {m.COM && e && e.on_roll && (
          <BigCard href="/mi/comite" icon="people" title="Elección del comité" tone={e.has_voted ? "ok" : "brand"}
            line={e.has_voted ? "Ya votaste. ¡Gracias!" : `Vota hasta el ${fmtDate(e.voting_closes_at, true)}`} />
        )}
        <BigCard href="/mi/ficha" icon="user" title="Mi ficha" line="Tus datos, tu celular, tu contacto de emergencia y cómo recibir avisos" />
        <BigCard href="/mi/legajo" icon="book" title="Mi legajo" line="Tus documentos y hasta cuándo valen" />
        <BigCard href="/mi/privacidad" icon="shield" title="Mis datos personales" line="Tus consentimientos y tus derechos ARCO" />
        <BigCard href="/mi/accesos" icon="shield" title="Mis accesos" line="Quién consultó tus datos sensibles" />
      </nav>
    </>
  );
}
