"use client";

// Reglas del aula con el valor que rige y de dónde viene: del curso, de la empresa o el general de EscudoSST (ESC-AUL-22).

import { useEffect, useState } from "react";
import { api } from "@/lib/api";
import { Chip } from "./Summary";

type Row = { key: string; group: string; label: string; unit: string | null; value: number | string | boolean | null; origin: "course" | "company" | "platform" | "none"; per_course: boolean };
export type Params = { rows: Row[]; new_course: { sequential: boolean; commitment: boolean } };

const ORIGIN = { course: "De este curso", company: "De tu empresa", platform: "General de EscudoSST", none: "Sin definir" } as const;
const text = (r: Row) => (r.value === null ? "—" : typeof r.value === "boolean" ? (r.value ? "Sí" : "No") : typeof r.value === "string" ? r.value : `${r.value} ${r.unit ?? ""}`.trim());

export function useAulaParams(courseId?: string): Params | null {
  const [data, setData] = useState<Params | null>(null);
  useEffect(() => {
    let live = true;
    api<{ data: Params }>(`/aul/admin/params${courseId ? `?course_id=${courseId}` : ""}`, { withCompany: true }).then((r) => live && setData(r.data)).catch(() => live && setData(null));
    return () => { live = false; };
  }, [courseId]);
  return data;
}

/** Ayuda de un campo que se puede dejar vacío. */
export function inherits(p: Params | null, key: string, none: string): string {
  const r = p?.rows.find((x) => x.key === key);
  return !r || r.value === null ? `Vacío: ${none}.` : `Vacío: ${text(r)}, el valor ${r.origin === "company" ? "de tu empresa" : "general"}.`;
}

export function AulaParamsList({ courseId }: { courseId: string }) {
  const p = useAulaParams(courseId);
  if (!p) return null;
  return (
    <details className="rounded-xl border border-line bg-surface p-4 text-sm">
      <summary className="cursor-pointer font-display font-semibold">Reglas que rigen en este curso y de dónde vienen</summary>
      <p className="mt-2 text-muted">Las de la empresa se cambian en Aula virtual › Ajustes. Cada evaluación puede tener las suyas.</p>
      {[...new Set(p.rows.map((r) => r.group))].map((g) => (
        <div key={g} className="mt-4">
          <h4 className="font-semibold">{g}</h4>
          <ul className="divide-y divide-line">
            {p.rows.filter((r) => r.group === g).map((r) => (
              <li key={r.key} className="flex flex-wrap items-center justify-between gap-2 py-2">
                <span className="min-w-0">{r.label}</span>
                <span className="flex items-center gap-2"><b>{text(r)}</b><Chip tone={r.origin === "none" ? "warn" : r.origin === "platform" ? "na" : "ok"}>{ORIGIN[r.origin]}</Chip></span>
              </li>
            ))}
          </ul>
        </div>
      ))}
    </details>
  );
}
