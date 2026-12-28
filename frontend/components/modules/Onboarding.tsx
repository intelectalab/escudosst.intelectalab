"use client";

// Primeros pasos de una empresa nueva (docs/07 §3.3 «onboarding», M-TEN y M-USR): barra de pasos numerados con
// progreso, un paso a la vez, que se muestra en el Inicio mientras la empresa no tenga sedes, puestos o trabajadores, hasta terminarla u ocultarla.
// 1 Datos de la empresa · 2 Sedes · 3 Áreas y puestos · 4 Trabajadores (Excel) · 5 Invitar usuarios · 6 Línea base.
// Cada paso se completa aquí mismo o enlaza a su módulo. Avance: GET /ten/onboarding.

import Link from "next/link";
import { useCallback, useEffect, useState } from "react";
import { useApp } from "@/components/AppContext";
import { api } from "@/lib/api";
import { records, recordsHref, uploadFile } from "@/lib/records";
import { clearBrandCache } from "@/components/addons/WhiteLabel";
import { Button } from "@/components/ui/Button";
import { FormField } from "@/components/ui/Form";
import { Icon } from "@/components/ui/Icon";
import { LbaWizard } from "./LbaWizard";
import { RefSelect } from "./RefSelect";
import { TrbImport } from "./TrbImport";
import { BTN, errorText } from "./Wizard";

type Company = {
  ruc: string; legal_name: string; trade_name: string | null; ciiu_code: string | null; economic_sector: string | null; risk_level: string | null;
  headcount_declared: number | null; fiscal_address: string | null; phone: string | null; email: string | null;
  // TEN-03: representante legal (el documento llega enmascarado: ****1234) y datos para la ficha legal.
  legal_rep_name?: string | null; legal_rep_document?: string | null; sst_model?: string | null;
  logo_file_id?: string | null; logo_url?: string | null;
  district?: string | null; province?: string | null; department?: string | null;
  sites?: { name: string; address: string | null; district: string | null; is_main: boolean }[];
};
type State = {
  company: Company;
  counts: Record<"sites" | "areas" | "positions" | "workers" | "users" | "assessments", number>;
  steps: { code: string; done: boolean }[];
  completed: boolean;
  dismissed_at: string | null;
  is_new: boolean;
  can: Record<"company" | "sites" | "positions" | "workers" | "users" | "baseline", boolean>;
};

const SECTORS: [string, string][] = [
  ["construction", "Construcción"], ["mining", "Minería"], ["agroindustry", "Agroindustria"], ["manufacturing", "Manufactura"], ["retail", "Comercio"],
  ["services", "Servicios"], ["office", "Oficinas"], ["health", "Salud"], ["education", "Educación"], ["transport", "Transporte"], ["energy", "Energía"], ["other", "Otro"],
];
const RISKS: [string, string][] = [["low", "Bajo"], ["medium", "Medio"], ["high", "Alto"], ["very_high", "Muy alto"]];

const TITLES: Record<string, [string, string]> = {
  company: ["Datos de la empresa", "Sector, nivel de riesgo y dirección: definen el modelo SST y los requisitos."],
  sites: ["Sedes", "Plantas, oficinas, obras o tiendas donde trabaja tu personal."],
  positions: ["Áreas y puestos", "El puesto es la unidad para IPERC, EPP, exámenes y capacitaciones."],
  workers: ["Trabajadores", "Cárgalos desde Excel con su sede y puesto."],
  users: ["Invitar usuarios", "Da acceso a tu equipo con el rol que corresponde."],
  baseline: ["Diagnóstico de línea base", "Mide dónde está tu sistema de gestión y genera las brechas a cerrar."],
};

const storage = () => {
  try {
    return window.localStorage;
  } catch {
    return null;
  }
};

export function Onboarding() {
  const { user, company } = useApp();
  const key = `escudo.onboarding.${user.id}.${company.company_id}`;
  const [s, setS] = useState<State | null>(null);
  const [open, setOpen] = useState<string | null>(null);
  const [seen, setSeen] = useState<string[]>([]);   // pasos ya abiertos: conservan lo escrito al ir y volver
  const [hidden, setHidden] = useState(false);
  const [wizard, setWizard] = useState<"trb" | "lba" | null>(null);

  const load = useCallback(() => {
    api<{ data: State }>("/ten/onboarding", { withCompany: true })
      .then((r) => {
        setS(r.data);
        setOpen((o) => o ?? r.data.steps.find((x) => !x.done)?.code ?? null);
      })
      .catch(() => setS(null));
  }, []);
  useEffect(() => {
    const local = storage()?.getItem(key);
    if (local === "dismissed") setHidden(true);
    else load();
  }, [key, load]);

  // Una vez visto, se mantiene hasta terminarlo u ocultarlo (aunque ya haya sedes, puestos y trabajadores).
  const started = typeof window !== "undefined" && storage()?.getItem(key) === "started";
  const visible = !!s && !hidden && !s.dismissed_at && !s.completed && (s.is_new || started);
  useEffect(() => {
    if (visible && !started) storage()?.setItem(key, "started");
  }, [visible, started, key]);
  // Con un asistente abierto no se quita aunque ese paso complete la lista: se perdía su pantalla de resultado.
  if (!s || (!visible && !wizard)) return null;

  const done = s.steps.filter((x) => x.done).length;
  const pct = Math.round((done / s.steps.length) * 100);
  const at = Math.max(0, s.steps.findIndex((x) => x.code === open));
  const current = s.steps[at].code;
  const go = (code: string) => {
    setSeen((x) => [...new Set([...x, current, code])]);
    setOpen(code);
  };
  const dismiss = async () => {
    storage()?.setItem(key, "dismissed");
    setHidden(true);
    if (s.can.company) await api("/ten/onboarding/dismiss", { method: "POST", withCompany: true }).catch(() => undefined);
  };

  return (
    <div className="space-y-4">
    {s.counts.workers === 0 && s.can.workers && <PeopleWays s={s} onImport={() => setWizard("trb")} onStep={(c) => { go(c); document.getElementById("primeros-pasos")?.scrollIntoView({ behavior: "smooth" }); }} onSaved={load} />}
    <section id="primeros-pasos" className="scroll-mt-20 rounded-xl border border-line bg-surface" aria-label="Primeros pasos">
      <div className="flex flex-wrap items-start justify-between gap-3 border-b border-line px-4 py-3 sm:px-5">
        <div>
          <h2 className="font-display text-lg font-semibold">Primeros pasos</h2>
          <p className="text-sm text-muted">Configura {company.name} en seis pasos. Puedes hacerlos en el orden que quieras.</p>
        </div>
        <button type="button" className="text-sm font-semibold text-muted hover:text-fg" onClick={dismiss}>Ocultar</button>
      </div>
      <div className="px-4 pt-3 sm:px-5">
        <div className="h-1.5 overflow-hidden rounded-full bg-bg" role="progressbar" aria-valuenow={pct} aria-valuemin={0} aria-valuemax={100} aria-label="Avance de los primeros pasos">
          <div className="h-full bg-brand transition-all" style={{ width: `${pct}%` }} />
        </div>
        <p className="mt-1 text-xs text-muted">{done} de {s.steps.length} pasos listos</p>
      </div>
      <ol className="grid grid-cols-2 gap-2 px-4 pt-3 sm:grid-cols-3 sm:px-5 xl:grid-cols-6">
        {s.steps.map((st, i) => (
          <li key={st.code}>
            <button type="button" aria-current={st.code === current ? "step" : undefined} onClick={() => go(st.code)}
              className={`flex h-full min-h-11 w-full items-center gap-2 rounded-lg border px-2.5 py-2 text-left ${st.code === current ? "border-brand bg-brand-soft" : "border-line hover:bg-bg"}`}>
              <span aria-hidden="true" className={`grid h-6 w-6 shrink-0 place-items-center rounded-full text-xs font-bold ${st.done ? "bg-ok-soft text-ok" : st.code === current ? "bg-brand text-white" : "bg-brand-soft text-brand-strong"}`}>{st.done ? "✓" : i + 1}</span>
              <span className="min-w-0 text-[13px] font-semibold leading-tight">{TITLES[st.code][0]}<span className="sr-only">{st.done ? " (listo)" : " (falta)"}</span></span>
            </button>
          </li>
        ))}
      </ol>
      <div className="px-4 py-4 sm:px-5">
        {s.steps.map((st) => {
          const [title, hint] = TITLES[st.code];
          if (st.code !== current && !seen.includes(st.code)) return null;
          return (
            <div key={st.code} hidden={st.code !== current}>
              <h3 className="font-semibold">{title}</h3>
              <p className="mb-3 text-sm text-muted">{hint}</p>
              <div className="space-y-3">
                {st.code === "company" && <CompanyStep s={s} onSaved={load} />}
                {st.code === "sites" && <SiteStep s={s} onSaved={load} />}
                {st.code === "positions" && <PositionStep s={s} onSaved={load} />}
                {st.code === "workers" && (
                  <div className="flex flex-wrap items-center gap-2">
                    <span className="text-sm text-muted">{s.counts.workers} trabajador(es) registrados.</span>
                    {s.can.workers && <Button variant="primary" icon="download" disabled={!s.counts.sites || !s.counts.positions} onClick={() => setWizard("trb")}>Importar desde Excel</Button>}
                    <Link className={BTN} href="/m/trb">Ver trabajadores</Link>
                    {(!s.counts.sites || !s.counts.positions) && <p className="w-full text-xs text-amber-ink">Primero crea al menos una sede y un puesto.</p>}
                  </div>
                )}
                {st.code === "users" && (
                  <div className="flex flex-wrap items-center gap-2">
                    <span className="text-sm text-muted">{s.counts.users} usuario(s) con acceso o invitados.</span>
                    <Link className={BTN} href="/m/usr">{s.can.users ? "Invitar usuarios" : "Ver usuarios"}</Link>
                  </div>
                )}
                {st.code === "baseline" && (
                  <div className="flex flex-wrap items-center gap-2">
                    <span className="text-sm text-muted">{s.counts.assessments ? `${s.counts.assessments} diagnóstico(s).` : "Aún no hay diagnóstico."}</span>
                    {s.can.baseline && <Button variant="primary" icon="checklist" onClick={() => setWizard("lba")}>Nuevo diagnóstico</Button>}
                    <Link className={BTN} href="/m/lba">Ir a línea base</Link>
                  </div>
                )}
              </div>
            </div>
          );
        })}
        <div className="mt-4 flex items-center justify-between gap-3 border-t border-line pt-3">
          <Button disabled={at === 0} onClick={() => go(s.steps[at - 1].code)}>Anterior</Button>
          <span className="text-sm text-muted">Paso {at + 1} de {s.steps.length}</span>
          <Button disabled={at === s.steps.length - 1} onClick={() => go(s.steps[at + 1].code)}>Siguiente</Button>
        </div>
      </div>
      {wizard === "trb" && <TrbImport onClose={() => setWizard(null)} onDone={load} />}
      {wizard === "lba" && <LbaWizard onClose={() => setWizard(null)} onDone={load} />}
    </section>
    </div>
  );
}

/** Una forma de registrar a la gente: ícono, qué es y su botón abajo. */
function Way({ icon, title, text, children }: { icon: string; title: string; text: string; children: React.ReactNode }) {
  return (
    <li className="flex flex-col gap-3 rounded-xl border border-line p-4">
      <div className="flex flex-1 gap-3">
        <span className="grid h-9 w-9 shrink-0 place-items-center rounded-lg bg-brand-soft text-brand-strong" aria-hidden="true"><Icon name={icon} size={18} /></span>
        <div className="min-w-0">
          <h3 className="text-[15px] font-semibold leading-snug">{title}</h3>
          <p className="text-[13px] leading-snug text-muted">{text}</p>
        </div>
      </div>
      <div className="[&>*]:w-full [&>*]:justify-center">{children}</div>
    </li>
  );
}

/** Empresa sin trabajadores: tres formas de registrarlos. El enlace es una invitación real con el rol de Recursos Humanos. */
function PeopleWays({ s, onImport, onStep, onSaved }: { s: State; onImport: () => void; onStep: (code: string) => void; onSaved: () => void }) {
  const [open, setOpen] = useState(false);
  const [f, setF] = useState({ full_name: "", email: "" });
  const [busy, setBusy] = useState(false);
  const [msg, setMsg] = useState<[string, boolean] | null>(null);
  // La lista de Excel ubica a cada persona en su sede y su puesto: tienen que existir antes.
  const missing = !s.counts.sites ? "sites" : !s.counts.positions ? "positions" : null;
  async function invite(e: React.FormEvent) {
    e.preventDefault();
    setBusy(true);
    setMsg(null);
    try {
      await api("/company/users", { method: "POST", withCompany: true, body: { full_name: f.full_name.trim(), email: f.email.trim(), role_code: "hr" } });
      setMsg([`Enviamos el enlace a ${f.email.trim()}. Entrará con el rol de Recursos Humanos.`, true]);
      setF({ full_name: "", email: "" });
      setOpen(false);
      onSaved();
    } catch (x) {
      setMsg([errorText(x), false]);
    } finally {
      setBusy(false);
    }
  }
  return (
    <section aria-labelledby="gente-formas" className="space-y-3 rounded-xl border border-line bg-surface p-4 sm:p-5">
      <div className="flex flex-wrap items-baseline justify-between gap-x-6 gap-y-1">
        <h2 id="gente-formas" className="font-display text-lg font-semibold">¿Cómo quieres registrar a tu gente?</h2>
        <p className="text-sm text-muted">¿Prefieres ayuda por videollamada? <a href="/demo" target="_blank" rel="noreferrer" className="font-semibold text-brand underline underline-offset-4">Elegir un horario</a></p>
      </div>
      <ul className={`grid gap-3 ${s.can.users ? "md:grid-cols-3" : "md:grid-cols-2"}`}>
        <Way icon="file" title="Tengo una lista en Excel" text={missing ? `Antes crea al menos ${missing === "sites" ? "una sede" : "un puesto"}: la lista ubica a cada persona en su lugar.` : "La subes y revisas los datos antes de guardarlos."}>
          <Button variant="primary" onClick={() => (missing ? onStep(missing) : onImport())}>{missing === "sites" ? "Crear una sede" : missing === "positions" ? "Crear un puesto" : "Subir mi lista"}</Button>
        </Way>
        <Way icon="user" title="Prefiero escribirlos" text="Los agregas uno por uno.">
          <Link href={recordsHref("TRB", "workers")} className={BTN}>Agregar a una persona</Link>
        </Way>
        {s.can.users && (
          <Way icon="people" title="Que lo haga alguien de mi equipo" text="Le enviamos un enlace por correo a la persona de Recursos Humanos.">
            <Button aria-expanded={open} onClick={() => { setOpen(!open); setMsg(null); }}>Enviar enlace</Button>
          </Way>
        )}
      </ul>
      {open && (
        <form onSubmit={invite} aria-label="Enviar enlace a Recursos Humanos" className="grid gap-3 rounded-xl bg-bg p-4 sm:grid-cols-2 lg:grid-cols-[1fr_1fr_auto] lg:items-end">
          <FormField label="Nombre completo"><input className="input" required minLength={3} maxLength={200} value={f.full_name} onChange={(e) => setF({ ...f, full_name: e.target.value })} /></FormField>
          <FormField label="Correo"><input className="input" required type="email" maxLength={200} value={f.email} onChange={(e) => setF({ ...f, email: e.target.value })} /></FormField>
          <div className="flex gap-2 sm:col-span-2 lg:col-span-1">
            <Button type="submit" variant="primary" loading={busy}>Enviar</Button>
            <Button onClick={() => setOpen(false)}>Cancelar</Button>
          </div>
        </form>
      )}
      {msg && <p role="status" className={`text-sm ${msg[1] ? "text-ok" : "text-bad"}`}>{msg[0]}</p>}
    </section>
  );
}

function CompanyStep({ s, onSaved }: { s: State; onSaved: () => void }) {
  const c = s.company;
  const [f, setF] = useState({
    trade_name: c.trade_name ?? "", ciiu_code: c.ciiu_code ?? "", economic_sector: c.economic_sector ?? "", risk_level: c.risk_level ?? "",
    headcount_declared: c.headcount_declared != null ? String(c.headcount_declared) : "", fiscal_address: c.fiscal_address ?? "", phone: c.phone ?? "", email: c.email ?? "",
    legal_rep_name: c.legal_rep_name ?? "", legal_rep_document: "",
  });
  const [busy, setBusy] = useState(false);
  const [msg, setMsg] = useState<[string, boolean] | null>(null);
  const put = (k: keyof typeof f) => (e: React.ChangeEvent<HTMLInputElement | HTMLSelectElement>) => setF({ ...f, [k]: e.target.value });
  const save = async () => {
    setBusy(true);
    setMsg(null);
    try {
      await api("/ten/company", {
        method: "PATCH", withCompany: true,
        // El documento del representante solo se envía si se escribió uno nuevo (el guardado no se muestra).
        body: Object.fromEntries(Object.entries(f).filter(([k, v]) => k !== "legal_rep_document" || v.trim() !== "")
          .map(([k, v]) => [k, k === "headcount_declared" ? (v === "" ? null : Number(v)) : v.trim() || null])),
      });
      setMsg(["Datos guardados.", true]);
      onSaved();
    } catch (e) {
      setMsg([errorText(e), false]);
    } finally {
      setBusy(false);
    }
  };
  if (!s.can.company) return <p className="text-sm text-muted">{c.legal_name} · RUC {c.ruc}. Pide al administrador de la cuenta que complete los datos de la empresa.</p>;
  return (
    <div className="space-y-3">
      <p className="text-sm"><b>{c.legal_name}</b> · RUC {c.ruc}</p>
      <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
        <FormField label="Nombre comercial"><input className="input" value={f.trade_name} maxLength={200} onChange={put("trade_name")} /></FormField>
        <FormField label="Código CIIU"><input className="input" value={f.ciiu_code} maxLength={5} inputMode="numeric" onChange={put("ciiu_code")} /></FormField>
        <FormField label="Sector">
          <select className="input" value={f.economic_sector} onChange={put("economic_sector")}>
            <option value="">Elige</option>
            {SECTORS.map(([v, l]) => <option key={v} value={v}>{l}</option>)}
          </select>
        </FormField>
        <FormField label="Nivel de riesgo">
          <select className="input" value={f.risk_level} onChange={put("risk_level")}>
            <option value="">Elige</option>
            {RISKS.map(([v, l]) => <option key={v} value={v}>{l}</option>)}
          </select>
        </FormField>
        <FormField label="Trabajadores (aprox.)"><input className="input" type="number" min={0} value={f.headcount_declared} onChange={put("headcount_declared")} /></FormField>
        <FormField label="Dirección fiscal"><input className="input" value={f.fiscal_address} maxLength={300} onChange={put("fiscal_address")} /></FormField>
        <FormField label="Teléfono"><input className="input" value={f.phone} maxLength={30} onChange={put("phone")} /></FormField>
        <FormField label="Correo"><input className="input" type="email" value={f.email} maxLength={200} onChange={put("email")} /></FormField>
        <FormField label="Representante legal"><input className="input" value={f.legal_rep_name} maxLength={200} onChange={put("legal_rep_name")} /></FormField>
        <FormField label="DNI o CE del representante" hint={c.legal_rep_document ? `Guardado: ${c.legal_rep_document}. Escribe uno nuevo solo para cambiarlo.` : "Se guarda cifrado."}>
          <input className="input" value={f.legal_rep_document} maxLength={12} autoComplete="off" onChange={put("legal_rep_document")} />
        </FormField>
      </div>
      <div className="flex flex-wrap items-center gap-3">
        <Button variant="primary" loading={busy} onClick={save}>Guardar datos</Button>
        {msg && <span role="status" className={`text-sm ${msg[1] ? "text-ok" : "text-bad"}`}>{msg[0]}</span>}
      </div>
    </div>
  );
}

function SiteStep({ s, onSaved }: { s: State; onSaved: () => void }) {
  const [f, setF] = useState({ code: "", name: "", address: "" });
  const [busy, setBusy] = useState(false);
  const [msg, setMsg] = useState<[string, boolean] | null>(null);
  const add = async () => {
    setBusy(true);
    setMsg(null);
    try {
      await records.create("TEN", "sites", { code: f.code.trim(), name: f.name.trim(), address: f.address.trim() || null, is_main: s.counts.sites === 0 });
      setF({ code: "", name: "", address: "" });
      setMsg([`Sede «${f.name.trim()}» creada.`, true]);
      onSaved();
    } catch (e) {
      setMsg([errorText(e), false]);
    } finally {
      setBusy(false);
    }
  };
  return (
    <div className="space-y-3">
      <p className="text-sm text-muted">{s.counts.sites} sede(s) registradas. <Link className="font-semibold text-brand hover:underline" href={recordsHref("TEN", "sites")}>Ver sedes</Link></p>
      {s.can.sites && (
        <>
          <div className="grid gap-3 sm:grid-cols-[120px_1fr_1fr]">
            <FormField label="Código"><input className="input" value={f.code} maxLength={20} placeholder="ATE" onChange={(e) => setF({ ...f, code: e.target.value })} /></FormField>
            <FormField label="Nombre"><input className="input" value={f.name} maxLength={200} placeholder="Planta Ate" onChange={(e) => setF({ ...f, name: e.target.value })} /></FormField>
            <FormField label="Dirección"><input className="input" value={f.address} maxLength={300} onChange={(e) => setF({ ...f, address: e.target.value })} /></FormField>
          </div>
          <div className="flex flex-wrap items-center gap-3">
            <Button variant="primary" icon="plus" loading={busy} disabled={!f.code.trim() || !f.name.trim()} onClick={add}>Agregar sede</Button>
            {msg && <span role="status" className={`text-sm ${msg[1] ? "text-ok" : "text-bad"}`}>{msg[0]}</span>}
          </div>
        </>
      )}
    </div>
  );
}

function PositionStep({ s, onSaved }: { s: State; onSaved: () => void }) {
  const [a, setA] = useState({ site_id: "", code: "", name: "" });
  const [p, setP] = useState({ area_id: "", code: "", name: "", is_critical: false });
  const [busy, setBusy] = useState<string | null>(null);
  const [msg, setMsg] = useState<[string, boolean] | null>(null);
  const [v, setV] = useState(0);
  const run = async (what: string, fn: () => Promise<unknown>, ok: string) => {
    setBusy(what);
    setMsg(null);
    try {
      await fn();
      setMsg([ok, true]);
      setV((x) => x + 1);
      onSaved();
    } catch (e) {
      setMsg([errorText(e), false]);
    } finally {
      setBusy(null);
    }
  };
  if (!s.counts.sites) return <p className="text-sm text-amber-ink">Primero crea al menos una sede.</p>;
  return (
    <div className="space-y-4">
      <p className="text-sm text-muted">
        {s.counts.areas} área(s) y {s.counts.positions} puesto(s).{" "}
        <Link className="font-semibold text-brand hover:underline" href={recordsHref("TEN", "positions")}>Ver puestos</Link>
      </p>
      {s.can.sites && (
        <div className="space-y-2 rounded-xl border border-line p-3">
          <p className="text-sm font-semibold">Nueva área</p>
          <div className="grid gap-3 sm:grid-cols-3">
            <FormField label="Sede"><RefSelect key={`s${v}`} module="TEN" table="areas" field="site_id" label="Sede" value={a.site_id} onChange={(id) => setA({ ...a, site_id: id })} /></FormField>
            <FormField label="Código"><input className="input" value={a.code} maxLength={20} placeholder="PRD" onChange={(e) => setA({ ...a, code: e.target.value })} /></FormField>
            <FormField label="Nombre"><input className="input" value={a.name} maxLength={200} placeholder="Producción" onChange={(e) => setA({ ...a, name: e.target.value })} /></FormField>
          </div>
          <Button icon="plus" loading={busy === "a"} disabled={!a.site_id || !a.code.trim() || !a.name.trim()}
            onClick={() => run("a", () => records.create("TEN", "areas", { site_id: a.site_id, code: a.code.trim(), name: a.name.trim() }).then(() => setA({ ...a, code: "", name: "" })), `Área «${a.name.trim()}» creada.`)}>
            Agregar área
          </Button>
        </div>
      )}
      {s.can.positions && (
        <div className="space-y-2 rounded-xl border border-line p-3">
          <p className="text-sm font-semibold">Nuevo puesto</p>
          <div className="grid gap-3 sm:grid-cols-3">
            <FormField label="Área"><RefSelect key={`a${v}`} module="TEN" table="positions" field="area_id" label="Área" value={p.area_id} onChange={(id) => setP({ ...p, area_id: id })} /></FormField>
            <FormField label="Código"><input className="input" value={p.code} maxLength={20} placeholder="OP-PRE" onChange={(e) => setP({ ...p, code: e.target.value })} /></FormField>
            <FormField label="Nombre"><input className="input" value={p.name} maxLength={200} placeholder="Operador de prensa" onChange={(e) => setP({ ...p, name: e.target.value })} /></FormField>
          </div>
          <label className="flex items-center gap-2 text-sm">
            <input type="checkbox" checked={p.is_critical} onChange={(e) => setP({ ...p, is_critical: e.target.checked })} /> Puesto crítico (alto riesgo)
          </label>
          <Button icon="plus" loading={busy === "p"} disabled={!p.code.trim() || !p.name.trim()}
            onClick={() => run("p", () => records.create("TEN", "positions", { area_id: p.area_id || null, code: p.code.trim(), name: p.name.trim(), is_critical: p.is_critical }).then(() => setP({ ...p, code: "", name: "" })), `Puesto «${p.name.trim()}» creado.`)}>
            Agregar puesto
          </Button>
        </div>
      )}
      {msg && <p role="status" className={`text-sm ${msg[1] ? "text-ok" : "text-bad"}`}>{msg[0]}</p>}
    </div>
  );
}

const MODEL: Record<string, string> = { committee: "Comité SST", supervisor: "Supervisor SST" };

/**
 * TEN-03: ficha legal de la empresa en un solo lugar (RUC, razón social, representante, actividad, domicilio y sedes), para
 * tenerla a mano en los registros obligatorios y ante una inspección. Quien puede editar la empresa la cambia aquí mismo.
 */
export function CompanyLegalCard() {
  const [s, setS] = useState<State | null>(null);
  const [edit, setEdit] = useState(false);
  const [logoBusy, setLogoBusy] = useState(false);
  const [logoMsg, setLogoMsg] = useState<[string, boolean] | null>(null);
  const load = useCallback(() => {
    api<{ data: State }>("/ten/onboarding", { withCompany: true }).then((r) => setS(r.data)).catch(() => setS(null));
  }, []);
  useEffect(() => { load(); }, [load]);
  if (!s) return null;
  const c = s.company;
  const sector = SECTORS.find(([v]) => v === c.economic_sector)?.[1];
  const risk = RISKS.find(([v]) => v === c.risk_level)?.[1];
  const place = [c.district, c.province, c.department].filter(Boolean).join(", ");
  const rows: [string, string][] = [
    ["RUC", c.ruc], ["Razón social", c.legal_name], ["Nombre comercial", c.trade_name ?? "—"],
    ["Representante legal", c.legal_rep_name ? `${c.legal_rep_name}${c.legal_rep_document ? ` · ${c.legal_rep_document}` : ""}` : "—"],
    ["Actividad (CIIU)", [c.ciiu_code, sector].filter(Boolean).join(" · ") || "—"], ["Nivel de riesgo", risk ?? "—"],
    ["Trabajadores declarados", c.headcount_declared != null ? String(c.headcount_declared) : "—"],
    ["Modelo SST", c.sst_model ? MODEL[c.sst_model] ?? c.sst_model : "—"],
    ["Domicilio fiscal", [c.fiscal_address, place].filter(Boolean).join(" · ") || "—"],
    ["Contacto", [c.phone, c.email].filter(Boolean).join(" · ") || "—"],
  ];

  async function onPickLogo(file: File) {
    setLogoBusy(true);
    setLogoMsg(null);
    try {
      const up = await uploadFile(file, "TEN");
      await api("/ten/company", { method: "PATCH", withCompany: true, body: { logo_file_id: up.id } });
      clearBrandCache();
      setLogoMsg(["Logo guardado: ahora aparecerá automáticamente en tus certificados, IPERC, tablero, organigrama y demás PDFs.", true]);
      load();
    } catch (e) {
      setLogoMsg([errorText(e), false]);
    } finally {
      setLogoBusy(false);
    }
  }

  async function onRemoveLogo() {
    setLogoBusy(true);
    setLogoMsg(null);
    try {
      await api("/ten/company", { method: "PATCH", withCompany: true, body: { logo_file_id: null } });
      clearBrandCache();
      setLogoMsg(["Logo quitado.", true]);
      load();
    } catch (e) {
      setLogoMsg([errorText(e), false]);
    } finally {
      setLogoBusy(false);
    }
  }

  return (
    <section className="rounded-xl border border-line bg-surface p-4">
      <div className="mb-3 flex flex-wrap items-center justify-between gap-2">
        <h2 className="font-display text-base font-semibold">Ficha legal de la empresa</h2>
        {s.can.company && <Button onClick={() => setEdit((e) => !e)}>{edit ? "Cerrar edición" : "Editar datos"}</Button>}
      </div>

      {/* Logo de la empresa para todos los PDFs */}
      <div className="mb-4 flex flex-wrap items-center gap-4 rounded-xl border border-line bg-bg/50 p-3">
        <div className="grid h-14 w-28 shrink-0 place-items-center overflow-hidden rounded-lg border border-line bg-white p-1.5">
          {c.logo_url ? (
            // eslint-disable-next-line @next/next/no-img-element
            <img src={c.logo_url} alt={`Logo de ${c.legal_name}`} className="max-h-11 max-w-full object-contain" />
          ) : (
            <span className="text-center text-[11px] text-muted">Sin logo</span>
          )}
        </div>
        <div className="min-w-0 flex-1 text-sm">
          <p className="font-semibold">Logo de la empresa para documentos y PDFs</p>
          <p className="text-xs text-muted">Súbelo una sola vez (PNG, JPG o WEBP) y aparecerá automáticamente en tus certificados, IPERC, tablero, organigrama, Plan Anual, actas y demás PDFs.</p>
          {logoMsg && <p role="status" className={`mt-1 text-xs font-medium ${logoMsg[1] ? "text-ok" : "text-bad"}`}>{logoMsg[0]}</p>}
        </div>
        {s.can.company && (
          <div className="flex flex-wrap items-center gap-2">
            <label className={`inline-flex h-9 cursor-pointer items-center gap-1.5 rounded-lg bg-brand px-3 text-xs font-semibold text-white hover:bg-brand-strong ${logoBusy ? "pointer-events-none opacity-60" : ""}`}>
              <Icon name="file" size={14} />
              {logoBusy ? "Subiendo…" : c.logo_url ? "Cambiar logo" : "Subir logo"}
              <input
                type="file"
                accept="image/png,image/jpeg,image/webp"
                className="sr-only"
                disabled={logoBusy}
                onChange={(e) => {
                  const f = e.target.files?.[0];
                  e.target.value = "";
                  if (f) void onPickLogo(f);
                }}
              />
            </label>
            {c.logo_url && (
              <button type="button" disabled={logoBusy} onClick={() => void onRemoveLogo()} className="h-9 rounded-lg border border-line px-3 text-xs font-semibold text-muted hover:border-bad hover:text-bad disabled:opacity-50">
                Quitar
              </button>
            )}
          </div>
        )}
      </div>

      {edit ? <CompanyStep s={s} onSaved={() => { setEdit(false); load(); }} /> : (
        <dl className="grid gap-x-6 gap-y-1.5 text-sm sm:grid-cols-2">
          {rows.map(([k, v]) => <div key={k} className="flex gap-2"><dt className="w-44 shrink-0 text-muted">{k}</dt><dd className="min-w-0 break-words">{v}</dd></div>)}
        </dl>
      )}
      {!edit && (c.sites?.length ?? 0) > 0 && (
        <div className="mt-3 border-t border-line pt-2 text-sm">
          <p className="mb-1 text-xs font-semibold text-muted">Sedes</p>
          <ul className="space-y-0.5">{c.sites!.map((x) => <li key={x.name}>{x.name}{x.is_main ? " (principal)" : ""}{x.address ? ` · ${x.address}` : ""}{x.district ? `, ${x.district}` : ""}</li>)}</ul>
        </div>
      )}
    </section>
  );
}
