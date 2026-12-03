"use client";

// Reportes de la sección 11 de M-FOT y M-EMO, sin datos clínicos:
//  - FOT: estado de habilitación por área y tipo (con los no habilitados y el requisito que falta) e historial de
//    verificaciones por trabajador y punto de acceso (Excel).
//  - EMO: cumplimiento por sede y puesto, aptitud agregada (los grupos chicos no se muestran) y trabajadores con
//    restricciones funcionales.

import { useEffect, useState } from "react";
import { api, type ApiError } from "@/lib/api";
import { downloadFile } from "@/lib/records";
import { Button } from "@/components/ui/Button";

const msgOf = (e: unknown) => (e as ApiError).detail ?? (e as ApiError).title;

function useData<T>(path: string) {
  const [d, setD] = useState<T | null>(null);
  const [error, setError] = useState<string | null>(null);
  useEffect(() => {
    api<{ data: T }>(path, { withCompany: true }).then((r) => setD(r.data)).catch((e: ApiError) => setError(msgOf(e)));
  }, [path]);
  return { d, error };
}

function Download({ path, file, label }: { path: string; file: string; label: string }) {
  const [busy, setBusy] = useState(false);
  const [msg, setMsg] = useState<string | null>(null);
  return (
    <span className="inline-flex flex-wrap items-center gap-2">
      <Button icon="download" loading={busy} onClick={async () => {
        setBusy(true);
        setMsg(null);
        try { await downloadFile(path, file); } catch (e) { setMsg(msgOf(e)); } finally { setBusy(false); }
      }}>{label}</Button>
      {msg && <span role="alert" className="text-sm text-bad">{msg}</span>}
    </span>
  );
}

type Enablement = {
  groups: { area: string; type: string; total: number; enabled: number; observation: number; expiring: number; not_enabled: number; revoked: number }[];
  not_enabled: { id: string; worker: string; area: string; type: string; number: string; missing: string[] }[];
};

export function FotReports() {
  const { d, error } = useData<Enablement>("/fot/reports/enablement");
  const today = new Date().toLocaleDateString("en-CA", { timeZone: "America/Lima" });
  const [from, setFrom] = useState(`${today.slice(0, 7)}-01`);
  const [to, setTo] = useState(today);
  return (
    <div className="space-y-4">
      <div>
        <h4 className="mb-2 text-sm font-semibold">Estado de habilitación por área y tipo</h4>
        {error ? <p className="text-sm text-muted">{error}</p> : !d ? <div className="h-24 animate-pulse rounded-lg bg-bg" /> : d.groups.length === 0 ? <p className="text-sm text-muted">Aún no hay fotochecks emitidos.</p> : (
          <div className="overflow-x-auto">
            <table className="w-full text-left text-sm">
              <thead className="border-b border-line text-xs text-muted">
                <tr><th className="py-1 pr-2">Área</th><th className="py-1 pr-2">Tipo</th><th className="py-1 pr-2 text-right">Total</th><th className="py-1 pr-2 text-right">Habilitados</th>
                  <th className="py-1 pr-2 text-right">Con observación</th><th className="py-1 pr-2 text-right">Por vencer</th><th className="py-1 pr-2 text-right">No habilitados</th><th className="py-1 text-right">Revocados</th></tr>
              </thead>
              <tbody>{d.groups.map((g) => (
                <tr key={`${g.area}|${g.type}`} className="border-b border-line last:border-0">
                  <td className="py-1 pr-2">{g.area}</td><td className="py-1 pr-2">{g.type}</td><td className="py-1 pr-2 text-right">{g.total}</td><td className="py-1 pr-2 text-right">{g.enabled}</td>
                  <td className="py-1 pr-2 text-right">{g.observation}</td><td className="py-1 pr-2 text-right">{g.expiring}</td><td className="py-1 pr-2 text-right font-semibold text-bad">{g.not_enabled}</td><td className="py-1 text-right">{g.revoked}</td>
                </tr>
              ))}</tbody>
            </table>
          </div>
        )}
        {d && d.not_enabled.length > 0 && (
          <div className="mt-3">
            <h4 className="mb-1 text-xs font-semibold text-muted">No habilitados y requisito que falta</h4>
            <ul className="space-y-1 text-sm">{d.not_enabled.slice(0, 50).map((r) => (
              <li key={r.id}><b>{r.worker}</b> <span className="text-muted">· {r.area} · {r.type} · {r.number}</span> — {r.missing.join("; ") || "Revisa sus requisitos"}</li>
            ))}</ul>
            {d.not_enabled.length > 50 && <p className="mt-1 text-xs text-muted">Y {d.not_enabled.length - 50} más en el Excel.</p>}
          </div>
        )}
        <div className="mt-2"><Download path="/fot/reports/enablement.xlsx" file="fotochecks-habilitacion.xlsx" label="Habilitación por área y tipo (Excel)" /></div>
      </div>
      <div className="flex flex-wrap items-end gap-2">
        <label className="text-xs font-semibold text-muted">Desde<input type="date" className="input mt-1 block !w-auto" value={from} max={to} onChange={(e) => setFrom(e.target.value)} /></label>
        <label className="text-xs font-semibold text-muted">Hasta<input type="date" className="input mt-1 block !w-auto" value={to} min={from} onChange={(e) => setTo(e.target.value)} /></label>
        <Download path={`/fot/reports/verifications.xlsx?from=${from}&to=${to}`} file={`fotochecks-verificaciones-${from}-${to}.xlsx`} label="Verificaciones por trabajador y punto de acceso (Excel)" />
      </div>
    </div>
  );
}

type Row = { name: string; total: number; valid: number; expiring: number; expired: number; none: number; pct: number | null };
type Compliance = { days: number; by_site: Row[]; by_position: Row[] };
type FitGroup = { total: number; shown: boolean; fit: number | null; fit_with_restrictions: number | null; unfit: number | null; none: number | null };
type Fitness = { min_group: number; total: FitGroup; by_site: (FitGroup & { name: string })[] };
type Restriction = { worker_id: string; full_name: string; site: string | null; area: string | null; position: string | null; work_restrictions: string; valid_until: string | null };

const n = (v: number | null) => (v == null ? "—" : String(v));

function ComplianceTable({ title, rows }: { title: string; rows: Row[] }) {
  return (
    <div className="overflow-x-auto">
      <table className="w-full text-left text-sm">
        <thead className="border-b border-line text-xs text-muted">
          <tr><th className="py-1 pr-2">{title}</th><th className="py-1 pr-2 text-right">Activos</th><th className="py-1 pr-2 text-right">Vigente</th><th className="py-1 pr-2 text-right">Por vencer</th>
            <th className="py-1 pr-2 text-right">Vencido</th><th className="py-1 pr-2 text-right">Sin EMO</th><th className="py-1 text-right">Cumplimiento</th></tr>
        </thead>
        <tbody>{rows.map((r) => (
          <tr key={r.name} className="border-b border-line last:border-0">
            <td className="py-1 pr-2">{r.name}</td><td className="py-1 pr-2 text-right">{r.total}</td><td className="py-1 pr-2 text-right">{r.valid}</td><td className="py-1 pr-2 text-right">{r.expiring}</td>
            <td className="py-1 pr-2 text-right">{r.expired}</td><td className="py-1 pr-2 text-right">{r.none}</td><td className="py-1 text-right font-semibold">{r.pct == null ? "—" : `${r.pct} %`}</td>
          </tr>
        ))}</tbody>
      </table>
    </div>
  );
}

export function EmoReports() {
  const c = useData<Compliance>("/emo/reports/compliance");
  const f = useData<Fitness>("/emo/reports/fitness");
  const r = useData<Restriction[]>("/emo/reports/restrictions");
  return (
    <div className="space-y-5">
      <div className="space-y-2">
        <h4 className="text-sm font-semibold">Cumplimiento de EMO por sede y puesto</h4>
        {c.error ? <p className="text-sm text-muted">{c.error}</p> : !c.d ? <div className="h-24 animate-pulse rounded-lg bg-bg" /> : (
          <>
            <p className="text-xs text-muted">«Por vencer»: dentro de {c.d.days} días. Sin datos clínicos.</p>
            <div className="grid gap-4 lg:grid-cols-2"><ComplianceTable title="Sede" rows={c.d.by_site} /><ComplianceTable title="Puesto" rows={c.d.by_position} /></div>
          </>
        )}
        <Download path="/emo/reports/compliance.xlsx" file="emo-cumplimiento.xlsx" label="Cumplimiento por sede y puesto (Excel)" />
      </div>
      <div className="space-y-2">
        <h4 className="text-sm font-semibold">Aptitud agregada</h4>
        {f.error ? <p className="text-sm text-muted">{f.error}</p> : !f.d ? <div className="h-16 animate-pulse rounded-lg bg-bg" /> : (
          <>
            <table className="w-full text-left text-sm">
              <thead className="border-b border-line text-xs text-muted">
                <tr><th className="py-1 pr-2">Sede</th><th className="py-1 pr-2 text-right">Trabajadores</th><th className="py-1 pr-2 text-right">Apto</th><th className="py-1 pr-2 text-right">Apto con restricciones</th>
                  <th className="py-1 pr-2 text-right">No apto</th><th className="py-1 text-right">Sin aptitud vigente</th></tr>
              </thead>
              <tbody>{[{ ...f.d.total, name: "Toda la empresa" }, ...f.d.by_site].map((g) => (
                <tr key={g.name} className="border-b border-line last:border-0">
                  <td className="py-1 pr-2">{g.name}</td><td className="py-1 pr-2 text-right">{g.total}</td>
                  {g.shown ? <><td className="py-1 pr-2 text-right">{n(g.fit)}</td><td className="py-1 pr-2 text-right">{n(g.fit_with_restrictions)}</td><td className="py-1 pr-2 text-right">{n(g.unfit)}</td><td className="py-1 text-right">{n(g.none)}</td></>
                    : <td colSpan={4} className="py-1 text-right text-xs text-muted">Grupo menor a {f.d?.min_group}: no se muestra</td>}
                </tr>
              ))}</tbody>
            </table>
            <p className="text-xs text-muted">Para proteger datos de salud, un grupo de menos de {f.d.min_group} personas no se muestra.</p>
          </>
        )}
      </div>
      <div className="space-y-2">
        <h4 className="text-sm font-semibold">Trabajadores con restricciones funcionales</h4>
        {r.error ? <p className="text-sm text-muted">{r.error}</p> : !r.d ? <div className="h-16 animate-pulse rounded-lg bg-bg" /> : r.d.length === 0 ? <p className="text-sm text-muted">Nadie tiene restricciones funcionales vigentes.</p> : (
          <ul className="space-y-1 text-sm">{r.d.slice(0, 50).map((x) => (
            <li key={x.worker_id}><b>{x.full_name}</b> <span className="text-muted">· {[x.site, x.area, x.position].filter(Boolean).join(" · ")}{x.valid_until ? ` · hasta ${x.valid_until.slice(0, 10).split("-").reverse().join("/")}` : ""}</span> — {x.work_restrictions}</li>
          ))}</ul>
        )}
        <p className="text-xs text-muted">Solo la restricción operativa que fijó el médico, sin diagnósticos.</p>
        <Download path="/emo/reports/restrictions.xlsx" file="emo-restricciones-funcionales.xlsx" label="Restricciones funcionales (Excel)" />
      </div>
    </div>
  );
}
