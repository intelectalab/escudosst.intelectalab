"use client";

// Inicio de la app del trabajador (docs/07 §5.2): tarjetas grandes en este orden: fotocheck, pendientes, reportar,
// capacitaciones y cursos, EPP, resultados médicos y elección del comité (solo con votación abierta).

import Link from "next/link";
import { Icon } from "@/components/ui/Icon";
import { InstallAppCard } from "@/components/worker/InstallApp";
import { BigCard } from "@/components/worker/WorkerUi";
import { useWorker } from "@/components/worker/WorkerContext";
import { FITNESS, fmtDate } from "@/lib/workerApp";

export default function WorkerHomePage() {
  const { home } = useWorker();
  const { modules: m, summary: s, worker: w } = home;
  const cred = s.credential;
  const enabled = (cred?.status === "enabled" || cred?.status === "expiring") && (!cred.expires_on || cred.expires_on >= new Date().toISOString().slice(0, 10));
  const e = s.election;

  return (
    <>
      <div>
        <h1 className="font-display text-[28px] font-semibold leading-tight tracking-[-0.02em]">Hola, {w.first_name}</h1>
        {m.FOT && cred ? (
          <p className="mt-1 text-[17px] text-muted">
            {enabled ? <><b className="text-ok">Tu fotocheck está habilitado.</b> Puedes pasar el control de ingreso.</> : <><b className="text-bad">Tu fotocheck no está habilitado.</b> Toca «Mi fotocheck» para ver por qué.</>}
          </p>
        ) : (
          <p className="mt-1 text-muted">{[w.position, w.site].filter(Boolean).join(" · ") || "Tu app de seguridad y salud"}</p>
        )}
      </div>
      {(m.ACT || m.ACC) && (
        <Link href="/mi/reportar" className="flex min-h-[60px] items-center justify-between rounded-md bg-[#f4b90f] px-5 text-[19px] font-bold text-[#00254d] hover:brightness-95">
          Avisar de un peligro <Icon name="chevron" size={20} />
        </Link>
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
