"use client";

// Inicio de la empresa (M-DSH, SCR-DSH-01). Primero, lo que depende de la persona y lo que más hace según su rol (HomeToday);
// debajo, a un toque y completos, los indicadores con semáforo, los tableros, el mapa de calor, la historia y la actividad.
// Cada tarjeta explica de dónde sale su valor (numerador / denominador) y lleva al módulo de sus registros.

import { BoardEditorModal, useBoards } from "./Boards";
import { BoardCharts } from "./BoardCharts";
import { KpiHistory } from "./KpiHistory";
import { KpiCatalogModal } from "./KpiCatalogModal";
import { PopulationModal } from "./PopulationModal";
import { POPULATIONS, goalText, populationLabel, type Goal, type Population } from "@/lib/kpiCatalog";
import Link from "next/link";
import { useEffect, useState } from "react";
import { api, ApiError } from "@/lib/api";
import { useApp } from "@/components/AppContext";
import { recordsHref } from "@/lib/records";
import { Modal } from "@/components/ui/Modal";
import { Icon } from "@/components/ui/Icon";
import { ScrollSelect } from "@/components/ui/ScrollSelect";
import { ActionsCard, ActivityCard, HeatCard, ManagementPanel, MonthlyCard, PasstCard, type Home } from "@/components/dsh/HomeBlocks";
import { HomeToday, useTodayTasks } from "@/components/dsh/HomeToday";
import { OWN_HOME, roleHeadline, type Client, type RoleHomeData } from "@/lib/roleHome";
import { firstName, headline, SETUP_ROLES } from "@/lib/today";
import { Onboarding } from "@/components/modules/Onboarding";
import { ElectionHomeCard } from "@/components/modules/ComVoteLinks";

type Kpi = {
  code: string;
  name: string;
  description: string | null;
  module: string;
  module_name: string;
  unit: string;
  direction: string;
  locked: boolean;
  required_plan?: string;
  value?: number | null;
  numerator?: number | null;
  denominator?: number | null;
  label?: string;
  basis?: string;
  color?: "green" | "amber" | "red" | null;
  by_population?: boolean;
  main?: boolean;
  goal?: Goal | null;
  link: Link_;
};

type Link_ = { module: string | null; table: string | null; filters: Record<string, string> };

const limaToday = () => new Intl.DateTimeFormat("en-CA", { timeZone: "America/Lima" }).format(new Date());

/** A dónde lleva una tarjeta: la lista ya filtrada de los registros que la componen. */
const hrefOf = (l: Link_) => (l.module && l.table ? recordsHref(l.module, l.table, { filters: l.filters }) : l.module ? `/m/${l.module.toLowerCase()}` : "/inicio");

type Overview = {
  year: number;
  site_id: string | null;
  area_id?: string | null;
  kpis: Kpi[];
  period_status?: "provisional" | "closed" | "live";
  alerts: { module: string; tone: "bad" | "amber"; count: number; text: string; link: Link_ }[];
  counts: { workers: number; sites: number; positions: number };
  sites: { id: string; name: string }[];
  areas?: { id: string; name: string }[] | null;
  area_options?: { id: string; name: string; site_id: string | null; site_name: string | null }[];
};

const COLORS = {
  green: { card: "border-ok/40", dot: "bg-ok", text: "text-ok", chip: "bg-ok-soft text-ok", label: "En meta" },
  amber: { card: "border-amber-ink/40", dot: "bg-amber-ink", text: "text-amber-ink", chip: "bg-amber-soft text-amber-ink", label: "Atención" },
  red: { card: "border-bad/40", dot: "bg-bad", text: "text-bad", chip: "bg-bad-soft text-bad", label: "Crítico" },
} as const;

const GROUP_NAMES: Record<number, string> = {
  1: "Gestión y configuración", 2: "Planificación", 3: "Riesgos", 4: "Operación en campo", 5: "Personas y salud", 6: "Eventos y mejora", 7: "Contratistas", 8: "Herramientas",
};

const NO_ALERTS: [] = [];

export function Dashboard() {
  const { user, company, modules, companiesCount } = useApp();
  // Solo se enlaza a los registros de un módulo que el rol puede abrir; si no, el indicador se ve sin enlace.
  const canOpen = (l: Link_) => !l.module || modules.some((m) => m.code === l.module && m.role_can_use && (m.mode === "enabled" || m.mode === "read_only"));
  const now = new Date().getFullYear();
  const [year, setYear] = useState(now);
  const [site, setSite] = useState("");
  const [area, setArea] = useState("");
  const [data, setData] = useState<Overview | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [open, setOpen] = useState<Kpi | null>(null);
  const [editBoards, setEditBoards] = useState(false);
  const [colorFilter, setColorFilter] = useState<"red" | "amber" | "green" | "none" | null>(null);
  const { data: boards, reload: reloadBoards } = useBoards();
  const [board, setBoard] = useState("");
  // RN-DSH-09: de quién se muestran los indicadores. Los del tablero principal bastan para el inicio; el resto se pide al abrirlos.
  const [population, setPopulation] = useState<Population>("");
  const [full, setFull] = useState(false);
  const [catalog, setCatalog] = useState(false);
  const [compare, setCompare] = useState(false);
  const [version, setVersion] = useState(0);
  const wantsAll = full || board !== "" || editBoards;
  const [home, setHome] = useState<Home | null>(null);
  const isManagement = company.role.code === "management";
  const isConsultant = company.role.code === "consultant";

  const dsh = modules.find((m) => m.code === "DSH");
  const canSee = !!dsh && dsh.role_can_use && (dsh.mode === "enabled" || dsh.mode === "read_only");

  useEffect(() => {
    if (!canSee) return;
    setError(null);
    const q = new URLSearchParams({ year: String(year) });
    if (site) q.set("site_id", site);
    if (area) q.set("area_id", area);
    if (population) q.set("population", population);
    if (wantsAll) q.set("set", "all");
    let live = true;
    api<{ data: Overview }>(`/dsh/overview?${q}`, { withCompany: true })
      .then((r) => live && setData(r.data))
      .catch((e: ApiError) => live && setError(e.detail ?? e.title));
    return () => { live = false; };
  }, [year, site, area, population, wantsAll, version, canSee]);

  useEffect(() => {
    if (!canSee) return;
    const qh = new URLSearchParams({ year: String(year) });
    if (site) qh.set("site_id", site);
    if (isManagement) qh.set("view", "management");
    setHome(null);
    api<{ data: Home }>(`/dsh/home?${qh}`, { withCompany: true })
      .then(async (r) => {
        if (!isConsultant) return setHome(r.data);
        // La consultora ve primero a sus clientes; si esa consulta falla, queda el inicio general.
        const clients = await api<{ data: Client[] }>("/dsh/clients", { withCompany: true }).then((x) => x.data, () => null);
        setHome(clients ? { ...r.data, role: { code: "consultant", today: limaToday(), clients } } : r.data);
      })
      .catch(() => setHome(null));
  }, [year, site, canSee, isManagement, isConsultant]);

  // Contratista, capacitador y participante externo: sin tablero, pero con su propio inicio.
  const ownRole = !canSee && OWN_HOME.includes(company.role.code);
  const [mine, setMine] = useState<RoleHomeData | null>(null);
  useEffect(() => {
    if (!ownRole) return;
    api<{ data: { role: RoleHomeData | null } }>("/dsh/home/mine", { withCompany: true })
      .then((r) => setMine(r.data.role))
      .catch((e: ApiError) => setError(e.detail ?? e.title));
  }, [ownRole]);

  // Los indicadores se abren a pedido y se recuerda la elección.
  const [showAll, setShowAll] = useState(false);
  useEffect(() => {
    try {
      setShowAll(localStorage.getItem("escudo.home.indicators") === "1");
    } catch {
      /* sin almacenamiento */
    }
  }, []);
  function toggleAll() {
    try {
      localStorage.setItem("escudo.home.indicators", showAll ? "0" : "1");
    } catch {
      /* sin almacenamiento */
    }
    setShowAll(!showAll);
  }

  const first = firstName(user.full_name);
  const active = data?.kpis.filter((k) => !k.locked) ?? [];
  const alerts = data?.alerts.filter((a) => canOpen(a.link)) ?? [];
  const tasks = useTodayTasks(data ? alerts.map((a) => ({ ...a, href: hrefOf(a.link) })) : mine ? NO_ALERTS : null, home);
  // Empresa que recién empieza: cambia el saludo para guiarla. Los filtros y los indicadores siguen disponibles.
  const empty = !!data && !site && !area && data.counts.workers === 0 && SETUP_ROLES.includes(company.role.code);

  const role = mine ?? home?.role;
  // Decisiones y firmas que esperan a la persona (Gerencia las lee en su titular).
  const decisions = tasks?.filter((t) => t.tone === "plain").length ?? 0;
  const own = year === now && !empty && role ? roleHeadline(first, role, decisions) : null;

  const chosen = boards?.boards.find((b) => b.id === board);
  // Los indicadores marcados como línea, barras o semáforo se ven como gráfico; en la grilla quedan las tarjetas.
  const cardCodes = chosen ? (chosen.widgets?.filter((w) => w.type === "card").map((w) => w.code) ?? chosen.kpis) : null;
  const shown = full ? active : active.filter((k) => k.main !== false);
  const inBoard = cardCodes ? cardCodes.map((c) => active.find((k) => k.code === c)).filter((k): k is (typeof active)[number] => !!k) : shown;
  const filtered = colorFilter ? inBoard.filter((k) => (colorFilter === "none" ? !k.color : k.color === colorFilter)) : inBoard;
  const groupOf = (code: string) => modules.find((m) => m.code === code)?.group_number ?? 9;
  const groups = [...new Set(filtered.map((k) => groupOf(k.module)))].sort((a, b) => a - b);
  const count = (c: "green" | "amber" | "red") => shown.filter((k) => k.color === c).length;

  return (
    <div className="mx-auto max-w-[1360px] space-y-8 py-2 lg:px-3 lg:py-4">
      {data?.areas && data.areas.length > 0 && (
        <p role="status" className="rounded-xl bg-brand-soft px-4 py-2 text-sm">Indicadores de tu área: <b>{data.areas.map((x) => x.name).join(", ")}</b>. Los de toda la empresa no se muestran por área.</p>
      )}
      {/* Tarjeta «Elección del comité» del inicio del trabajador (docs/07 §5.2): solo con votación abierta. */}
      {modules.some((m) => m.code === "COM" && m.role_can_use) && <ElectionHomeCard />}
      {/* Cabecera plana (prototipo m-inicio.js) */}
      <div className="flex flex-wrap items-end justify-between gap-3">
        <div className="space-y-1">
          <h1 className="text-balance font-display text-[28px] font-semibold leading-tight tracking-[-0.02em] sm:text-[34px]">{empty ? `Hola, ${first}. Ahora cuéntanos quiénes trabajan contigo` : own?.title ?? headline(first, !mine && year === now && !empty && tasks ? tasks.length : null)}</h1>
          {own?.text && <p className="text-[17px]">{own.text}</p>}
          <p className="text-[17px] text-muted">
            {empty ? `Prepara ${company.name} paso a paso. Puedes parar y seguir otro día.` : `${company.name} · ${new Intl.DateTimeFormat("es-PE", { weekday: "long", day: "numeric", month: "long" }).format(new Date())}`}
          </p>
        </div>
        {canSee && data && (
          <div className="flex flex-wrap items-center gap-2">
            {companiesCount > 1 && (
              <Link href="/grupo" className="inline-flex h-10 items-center rounded-lg border border-line bg-surface px-3 text-sm font-semibold hover:bg-bg">Tablero del grupo ({companiesCount})</Link>
            )}
            <div className={`${showAll ? "flex" : "hidden sm:flex"} flex-wrap items-center gap-2`}>
            <ScrollSelect
              id="dsh-site"
              ariaLabel="Sede"
              value={site}
              onChange={(v) => { setSite(v); setArea(""); }}
              options={[
                { value: "", label: "Todas las sedes" },
                ...data.sites.map((s) => ({ value: s.id, label: s.name })),
              ]}
              className="min-w-[11rem]"
              align="right"
            />
            {data.area_options && data.area_options.length > 0 && (
              <ScrollSelect
                id="dsh-area"
                ariaLabel="Área"
                value={area}
                onChange={setArea}
                options={[
                  { value: "", label: site ? "Todas las áreas de la sede" : "Todas las áreas" },
                  ...data.area_options.map((a) => ({
                    value: a.id,
                    label: a.name,
                    sub: !site && a.site_name ? a.site_name : undefined,
                  })),
                ]}
                className="min-w-[11rem]"
                align="right"
              />
            )}
            <ScrollSelect
              id="dsh-year"
              ariaLabel="Año"
              value={String(year)}
              onChange={(v) => setYear(Number(v))}
              options={[now, now - 1, now - 2].map((y) => ({ value: String(y), label: String(y) }))}
              searchable={false}
              className="w-24"
              align="right"
            />
            {showAll && (
              <ScrollSelect
                id="dsh-population"
                ariaLabel="Población"
                value={population}
                onChange={(v) => setPopulation(v as Population)}
                options={POPULATIONS}
                searchable={false}
                className="min-w-[13rem]"
                align="right"
              />
            )}
            </div>
          </div>
        )}
      </div>

      <Onboarding />
      {!canSee && <HomeToday tasks={mine ? tasks : null} home={mine ? ({ role: mine } as Home) : null} year={year} empty={false} />}
      {error && <p className="rounded-lg bg-bad-soft px-4 py-3 text-bad">{error}</p>}
      {canSee && !data && !error && (
        <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4 2xl:grid-cols-5" aria-busy="true">
          {[0, 1, 2, 3, 4, 5, 6, 7].map((i) => <div key={i} className="h-32 animate-pulse rounded-xl bg-surface shadow-sm" />)}
        </div>
      )}

      {data && <HomeToday tasks={year === now ? tasks : null} home={home} year={data.year} empty={empty} site={site} />}

      {data && (
        <div className="border-t border-line pt-6">
          <button type="button" onClick={toggleAll} aria-expanded={showAll} aria-controls="indicadores"
            className="inline-flex min-h-12 items-center gap-2 rounded border border-line bg-surface px-5 font-semibold hover:border-brand hover:text-brand">
            <Icon name="chart" size={18} /> {showAll ? "Ocultar los indicadores" : "Ver todos los indicadores"}
          </button>
          {!showAll && <p className="mt-2 text-muted">Semáforos, tableros, mapa de calor, historia del año y actividad reciente.</p>}
        </div>
      )}

      {showAll && (
      <div id="indicadores" className="space-y-4">
      {data && data.period_status === "closed" && (
        <p className="rounded-lg border border-line bg-surface px-4 py-2.5 text-sm text-muted">Año {year} cerrado: los indicadores muestran los valores guardados al 31 de diciembre y no cambian aunque se edite un registro de ese año.</p>
      )}
      {data && isManagement && home?.management && <ManagementPanel data={home} />}

      {data && (
        <>
          <div className="grid items-start gap-4 xl:grid-cols-[minmax(0,1fr)_20rem]">
            <div className="min-w-0 space-y-4">
          {!isManagement && home?.passt && <PasstCard data={home.passt} year={home.year} />}
          {/* Indicadores: una sola grilla densa, ordenada por tema */}
          <section aria-label="Indicadores" className="space-y-2">
            <div className="flex flex-wrap items-center justify-between gap-2">
              <h2 className="flex items-center gap-2 font-display text-base font-semibold">
                <span className="grid h-7 w-7 place-items-center rounded-lg bg-brand-soft text-brand-strong"><Icon name="chart" size={15} /></span>
                Indicadores {data.year}
                <span className="hidden text-xs font-normal text-muted lg:inline">· toca uno para ver sus registros; «?» explica el cálculo</span>
              </h2>
              <div className="flex flex-wrap items-center gap-2">
                {boards && boards.boards.some((b) => b.mine) && (
                  <ScrollSelect
                    ariaLabel="Tablero"
                    compact
                    searchable={false}
                    value={board}
                    onChange={setBoard}
                    options={[
                      { value: "", label: "Sin tablero" },
                      ...boards.boards.filter((b) => b.mine).map((b) => ({ value: b.id, label: b.name })),
                    ]}
                    className="min-w-[10rem]"
                  />
                )}
                <div className="inline-flex h-8 overflow-hidden rounded-lg border border-line text-xs font-semibold" role="group" aria-label="Cuántos indicadores ver">
                  {([[false, "Principales"], [true, "Todos"]] as const).map(([v, l]) => (
                    <button key={l} type="button" aria-pressed={full === v && !board} onClick={() => { setFull(v); setBoard(""); }} className={`px-3 ${full === v && !board ? "bg-brand text-white" : "bg-surface hover:bg-bg"}`}>{l}</button>
                  ))}
                </div>
                {!data.areas && (
                  <button type="button" onClick={() => setCompare(true)} className="inline-flex h-8 items-center gap-1.5 rounded-lg border border-line bg-surface px-2.5 text-xs font-semibold text-brand hover:border-brand hover:bg-brand-soft/40">
                    <Icon name="people" size={13} /> Propios y contratistas
                  </button>
                )}
                <button type="button" onClick={() => setCatalog(true)} className="inline-flex h-8 items-center gap-1.5 rounded-lg border border-line bg-surface px-2.5 text-xs font-semibold text-brand hover:border-brand hover:bg-brand-soft/40">
                  <Icon name="checklist" size={13} /> Catálogo
                </button>
                {boards?.can_edit && (
                  <button
                    type="button"
                    onClick={() => setEditBoards(true)}
                    className="inline-flex h-8 items-center gap-1.5 rounded-lg border border-line bg-surface px-2.5 text-xs font-semibold text-brand hover:border-brand hover:bg-brand-soft/40"
                  >
                    <Icon name="cog" size={13} /> Personalizar tableros
                  </button>
                )}
              </div>
              <div className="flex flex-wrap gap-1.5 text-xs" role="group" aria-label="Filtrar indicadores">
                {([[null, `Todos (${shown.length})`, "border-line", ""], ["red", `Crítico (${count("red")})`, "border-bad/40 text-bad", "bg-bad"], ["amber", `Atención (${count("amber")})`, "border-amber-ink/40 text-amber-ink", "bg-amber-ink"], ["green", `En meta (${count("green")})`, "border-ok/40 text-ok", "bg-ok"]] as const).map(([v, label, cls, dot]) => (
                  <button key={String(v)} type="button" onClick={() => setColorFilter(v)} aria-pressed={colorFilter === v}
                    className={`inline-flex h-8 items-center gap-1.5 rounded-full border px-3 font-semibold transition ${cls} ${colorFilter === v ? "bg-bg ring-2 ring-brand/30" : "bg-surface hover:bg-bg"}`}>
                    {dot && <span className={`h-2 w-2 rounded-full ${dot}`} aria-hidden="true" />}{label}
                  </button>
                ))}
              </div>
            </div>
            {population && <p className="text-xs text-muted">Ves: <b className="text-fg">{populationLabel(population)}</b>. Los indicadores marcados «Toda la empresa» no se separan por población.</p>}
            {chosen?.widgets && <BoardCharts widgets={chosen.widgets.filter((w) => active.some((k) => k.code === w.code))} year={data.year} site={site} area={area} />}
            <div className="grid grid-cols-2 gap-2 sm:gap-3 lg:grid-cols-3 2xl:grid-cols-4">
              {groups.flatMap((g) => filtered.filter((k) => groupOf(k.module) === g)).map((k) => {
                const c = k.color ? COLORS[k.color] : null;
                const pct = k.unit === "%" && typeof k.value === "number" ? Math.max(0, Math.min(100, k.value)) : null;
                const edge = k.color === "green" ? "border-l-ok" : k.color === "amber" ? "border-l-amber-ink" : k.color === "red" ? "border-l-bad" : "border-l-line";
                return (
                  <div key={k.code} className={`group flex flex-col rounded-xl border border-l-4 bg-surface p-3 transition hover:border-brand/40 sm:p-4 ${c ? c.card : "border-line"} ${edge}`}>
                    <div className="flex items-center gap-1.5">
                      <span className="truncate text-[11px] font-semibold text-muted">{GROUP_NAMES[groupOf(k.module)]}</span>
                      {c && (
                        <span className={`inline-flex items-center gap-1 rounded-full px-1.5 py-0.5 text-[10px] font-bold ${c.chip}`}>
                          <span className={`h-1.5 w-1.5 rounded-full ${c.dot}`} aria-hidden="true" />{c.label}
                        </span>
                      )}
                      <button onClick={() => setOpen(k)}
                        className="ml-auto grid h-6 w-6 shrink-0 place-items-center rounded-full border border-line text-[11px] font-bold text-muted hover:border-brand hover:text-brand"
                        aria-label={`Cómo se calcula: ${k.name}`} title="¿Cómo se calcula?">?</button>
                    </div>
                    {(() => {
                      const content = (
                        <>
                      <p className="line-clamp-2 min-h-9 shrink-0 text-[13px] font-semibold leading-snug">{k.name}</p>
                      <div className="mt-1 flex items-end justify-between gap-2">
                        <p className={`font-display font-bold leading-none ${k.value === null || k.value === undefined ? "text-lg text-muted" : `text-3xl ${c ? c.text : "text-brand"}`}`}>{k.label}</p>
                        {canOpen(k.link) && <span className="hidden text-[11px] font-semibold text-brand sm:inline">Ver →</span>}
                      </div>
                      {pct !== null && (
                        <div className="mt-2 h-1.5 overflow-hidden rounded-full bg-bg" aria-hidden="true">
                          <div className={`h-full rounded-full ${c ? c.dot : "bg-brand"}`} style={{ width: `${pct}%` }} />
                        </div>
                      )}
                      {population && !k.by_population && <p className="mt-2 text-[11px] font-semibold text-muted">Toda la empresa</p>}
                      <p className="mt-2 line-clamp-2 hidden text-[11px] leading-snug text-muted sm:block">{k.basis}</p>
                        </>
                      );
                      return canOpen(k.link)
                        ? <Link href={hrefOf(k.link)} className="mt-2 flex flex-1 flex-col" title="Ver los registros de este indicador">{content}</Link>
                        : <div className="mt-2 flex flex-1 flex-col">{content}</div>;
                    })()}
                  </div>
                );
              })}
            </div>
            {filtered.length === 0 && !(chosen?.widgets?.some((w) => w.type !== "card")) && <p className="rounded-xl bg-bg px-4 py-3 text-sm text-muted">No hay indicadores con ese estado.</p>}
          </section>
          <KpiHistory key={version} year={data.year} site={site} areaFromHeader={area} population={population} />
          {!isManagement && home?.monthly && <MonthlyCard data={home.monthly} />}
          {home?.actions && <ActionsCard data={home.actions} />}

            </div>
            <aside className="space-y-4">
              <section aria-label="Vencimientos próximos" className="rounded-xl border border-line bg-surface p-4">
                <div className="mb-3 flex items-center justify-between gap-2">
                  <h2 className="font-display text-base font-semibold">Vencimientos próximos</h2>
                  {alerts.length > 0 && <span className="rounded-full bg-bad-soft px-2 py-0.5 text-xs font-bold text-bad">{alerts.length} por atender</span>}
                </div>
                {alerts.length === 0 ? (
                  <p className="flex items-center gap-2 text-sm text-ok"><Icon name="check" size={16} /> {data.year === now ? "Nada vencido ni por vencer." : "Las alertas solo se muestran para el año actual."}</p>
                ) : (
                  <ul className="divide-y divide-line">
                    {alerts.map((a, i) => (
                      <li key={i}>
                        <Link href={hrefOf(a.link)} className="group flex items-center gap-3 py-2.5">
                          <span className={`h-2.5 w-2.5 shrink-0 rounded-full ${a.tone === "bad" ? "bg-bad" : "bg-[#F4B90F]"}`} aria-hidden="true" />
                          <span className="min-w-0 flex-1 text-sm">{a.text}</span>
                          <span className={`font-display text-base font-bold ${a.tone === "bad" ? "text-bad" : "text-amber-ink"}`}>{a.count}</span>
                          <span className="sr-only">{a.tone === "bad" ? "Vencido" : "Por vencer"}</span>
                        </Link>
                      </li>
                    ))}
                  </ul>
                )}
              </section>
              {home?.heatmap && <HeatCard data={home.heatmap} />}
              {home && <ActivityCard items={home.activity} />}
              <section aria-label="Tu empresa" className="rounded-xl border border-line bg-surface p-4">
                <h2 className="mb-3 font-display text-base font-semibold">Tu empresa</h2>
                <ul className="space-y-2 text-sm">
                  {([
                    [data.counts.workers, "Trabajadores activos", recordsHref("TRB", "workers", { filters: { status: "active,on_leave", ...(site ? { current_site_id: site } : {}) } })],
                    [data.counts.sites, "Sedes", recordsHref("TEN", "sites", { filters: { status: "active" } })],
                    [data.counts.positions, "Puestos de trabajo", recordsHref("TEN", "positions", { filters: { status: "active" } })],
                  ] as const).map(([n, label, href]) => (
                    <li key={label}>
                      <Link href={href} className="flex items-center justify-between rounded-lg px-2 py-1.5 hover:bg-bg">
                        <span className="text-muted">{label}</span>
                        <b className="font-display text-lg text-brand">{n}</b>
                      </Link>
                    </li>
                  ))}
                </ul>
              </section>
            </aside>
          </div>

        </>
      )}

      </div>
      )}

      {open && (
        <Modal title={open.name} subtitle={`Módulo: ${open.module_name}`} icon="chart" onClose={() => setOpen(null)} size="sm"
          footer={
            <div className="flex w-full justify-end">
              {canOpen(open.link) && (
                <Link href={hrefOf(open.link)} className="rounded-lg bg-brand px-4 py-2 text-sm font-semibold text-white hover:bg-brand-strong">
                  Ver registros
                </Link>
              )}
            </div>
          }
        >
          <div className="space-y-3 text-sm">
            <p className="font-display text-4xl font-semibold">{open.label}</p>
            <p>{open.basis}</p>
            {open.goal && <p>{goalText(open.goal)}</p>}
            {open.numerator !== null && open.denominator !== null && open.denominator !== undefined && (
              <p className="rounded-lg bg-bg px-3 py-2 text-muted">
                Numerador: <b className="text-fg">{open.numerator}</b> · Denominador: <b className="text-fg">{open.denominator}</b>
              </p>
            )}
            <p className="text-muted">
              {open.direction === "higher_better" ? "Mientras más alto, mejor." : open.direction === "lower_better" ? "Mientras más bajo, mejor." : "Sirve para seguir la tendencia."}
              {" "}{open.color ? "Sus colores se ven y se cambian en el Catálogo." : "Sin color: aún no tiene umbrales fijados en el Catálogo."}
            </p>
          </div>
        </Modal>
      )}
      {catalog && <KpiCatalogModal onClose={() => setCatalog(false)} onChanged={() => { setVersion((n) => n + 1); void reloadBoards(); }} />}
      {compare && data && <PopulationModal year={data.year} site={site} siteName={data.sites.find((s) => s.id === site)?.name ?? "Todas las sedes"} onClose={() => setCompare(false)} />}
      {editBoards && boards && (
        <BoardEditorModal
          data={boards}
          liveKpis={active}
          onClose={() => setEditBoards(false)}
          onSaved={() => void reloadBoards()}
        />
      )}
    </div>
  );
}
