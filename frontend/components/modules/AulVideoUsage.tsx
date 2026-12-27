"use client";

// Consumo de video por mes, curso y video (ESC-AUL-27), con los videos que nadie vio para decidir si se conservan.

import { useEffect, useState } from "react";
import { api } from "@/lib/api";
import { Chip } from "./Summary";
import { errorText } from "./Wizard";

type Report = {
  month: string; months: { month: string; minutes: number; storage_mb: number }[]; courses: { id: string; title: string; minutes: number; people: number }[];
  videos: { id: string; title: string; size_mb: number | null; minutes: number; people: number; in_use: boolean; idle: boolean }[]; storage_mb: number; limit: number | null;
};
const NAMES = ["enero", "febrero", "marzo", "abril", "mayo", "junio", "julio", "agosto", "septiembre", "octubre", "noviembre", "diciembre"];
const label = (m: string) => `${NAMES[Number(m.slice(5)) - 1]} ${m.slice(0, 4)}`;
const num = (v: number) => v.toLocaleString("es-PE", { maximumFractionDigits: 1 });
const size = (mb: number) => (mb >= 1024 ? `${num(mb / 1024)} GB` : `${num(mb)} MB`);
const people = (n: number) => (n === 1 ? "1 persona" : `${n} personas`);

export function AulVideoUsage() {
  const [month, setMonth] = useState("");
  const [d, setD] = useState<Report | null>(null);
  const [error, setError] = useState<string | null>(null);
  useEffect(() => {
    let live = true;
    api<{ data: Report }>(`/aul/admin/video/usage${month ? `?month=${month}` : ""}`, { withCompany: true }).then((r) => live && setD(r.data)).catch((e) => live && setError(errorText(e)));
    return () => { live = false; };
  }, [month]);
  if (error) return <p role="alert" className="text-sm text-bad">{error}</p>;
  if (!d) return null;
  const now = d.months.find((m) => m.month === d.month);
  const idle = d.videos.filter((v) => v.idle);
  return (
    <section className="space-y-5 rounded-xl border border-line bg-surface p-4 text-sm">
      <div className="flex flex-wrap items-end justify-between gap-3">
        <div>
          <h2 className="font-display font-semibold">Consumo de video</h2>
          <p className="text-muted">Minutos que las personas vieron en los cursos. Los mide el aula, así que pueden diferir un poco de la factura del proveedor.</p>
        </div>
        <label className="font-semibold">Mes
          <select className="input mt-1 font-normal" value={d.month} onChange={(e) => setMonth(e.target.value)}>{d.months.map((m) => <option key={m.month} value={m.month}>{label(m.month)}</option>)}</select>
        </label>
      </div>
      <p><b className="text-lg">{num(now?.minutes ?? 0)}</b> minutos{d.limit ? ` de ${num(d.limit)} que incluye tu plan` : ""} · {size(now?.storage_mb ?? 0)} guardados</p>
      <div className="grid gap-6 lg:grid-cols-2">
        <div>
          <h3 className="font-semibold">Por curso</h3>
          {d.courses.length === 0 ? <p className="py-2 text-muted">Nadie vio videos en este mes.</p> : (
            <ul className="divide-y divide-line">{d.courses.map((c) => <li key={c.id} className="flex justify-between gap-3 py-2"><span className="min-w-0">{c.title}<span className="block text-xs text-muted">{people(c.people)}</span></span><b className="shrink-0">{num(c.minutes)} min</b></li>)}</ul>
          )}
        </div>
        <div>
          <h3 className="font-semibold">Por video</h3>
          {d.videos.length === 0 ? <p className="py-2 text-muted">Todavía no hay videos listos.</p> : (
            <ul className="max-h-80 divide-y divide-line overflow-y-auto">{d.videos.map((v) => <li key={v.id} className="flex justify-between gap-3 py-2"><span className="min-w-0">{v.title}<span className="block text-xs text-muted">{people(v.people)}{v.size_mb ? ` · ${size(v.size_mb)}` : ""}</span></span><b className="shrink-0">{num(v.minutes)} min</b></li>)}</ul>
          )}
        </div>
      </div>
      {idle.length > 0 && (
        <div>
          <h3 className="font-semibold">Nadie los vio en {label(d.month)}</h3>
          <p className="text-muted">Ocupan espacio en tu cuenta de video. Si ya no los necesitas, bórralos en la lista de videos.</p>
          <ul className="divide-y divide-line">{idle.map((v) => <li key={v.id} className="flex flex-wrap items-center justify-between gap-2 py-2"><span>{v.title}{v.size_mb ? ` · ${size(v.size_mb)}` : ""}</span><Chip tone={v.in_use ? "na" : "warn"}>{v.in_use ? "Está en un curso" : "Se puede archivar o borrar"}</Chip></li>)}</ul>
        </div>
      )}
      <details>
        <summary className="cursor-pointer font-semibold text-brand">Ver los últimos 12 meses</summary>
        <table className="mt-2 w-full text-left"><thead className="border-b border-line text-xs text-muted"><tr><th className="py-2">Mes</th><th>Minutos</th><th>Espacio</th></tr></thead>
          <tbody>{d.months.map((m) => <tr key={m.month} className="border-b border-line last:border-0"><td className="py-2">{label(m.month)}</td><td>{num(m.minutes)}</td><td>{size(m.storage_mb)}</td></tr>)}</tbody></table>
      </details>
    </section>
  );
}
