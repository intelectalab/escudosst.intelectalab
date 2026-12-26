// Catálogo de indicadores y filtro de población (M-DSH, RN-DSH-09 y RN-DSH-13).

/** Meta del año: sale del objetivo SST que enlaza el indicador, no se escribe en el catálogo. */
export type Goal = { objective: string; value: number; unit: string | null };
export const goalText = (g: Goal) => `Meta del año: ${g.value}${g.unit ? ` ${g.unit}` : ""}, del objetivo «${g.objective}».`;

export type CatalogState = "active" | "disabled" | "locked" | "pending" | "missing_parameter";
export type CatalogItem = {
  code: string; name: string; module: string; module_name: string | null; formula: string | null; unit: string | null; direction: string; granularity: string;
  by_population: boolean; by_area: boolean; main: boolean; custom: boolean; green: number | null; amber: number | null; is_active: boolean; goal: Goal | null;
  parameter: string | null; parameter_name: string | null; state: CatalogState; reason: string | null; required_plan: string | null;
};

export const STATES: Record<CatalogState, { label: string; chip: string }> = {
  active: { label: "Activo", chip: "bg-ok-soft text-ok" },
  disabled: { label: "Desactivado", chip: "bg-bg text-muted" },
  missing_parameter: { label: "Parámetros pendientes", chip: "bg-amber-soft text-amber-ink" },
  pending: { label: "Pendiente", chip: "bg-amber-soft text-amber-ink" },
  locked: { label: "Fuera de tu plan", chip: "bg-bg text-muted" },
};

export const GRANULARITY: Record<string, string> = { daily: "se mide cada día", monthly: "se mide cada mes", quarterly: "se mide cada trimestre", yearly: "se mide cada año" };

/** Por qué un indicador no se está calculando, en palabras. */
export function stateText(k: Pick<CatalogItem, "state" | "reason" | "required_plan" | "parameter" | "parameter_name">): string | null {
  if (k.state === "pending") return k.reason;
  if (k.state === "locked") return k.required_plan ? `Disponible desde el plan ${k.required_plan}.` : "Tu plan no incluye este módulo.";
  if (k.state === "missing_parameter") return `Falta definir «${k.parameter_name ?? k.parameter}» en los parámetros legales. No se calcula con un valor supuesto.`;
  return null;
}

export type Population = "" | "all" | "own" | "contractor";
export const POPULATIONS: { value: Population; label: string }[] = [
  { value: "", label: "Como lo mide mi empresa" },
  { value: "all", label: "Toda la fuerza laboral" },
  { value: "own", label: "Personal propio" },
  { value: "contractor", label: "Contratistas" },
];
export const populationLabel = (p: string | null | undefined) => POPULATIONS.find((x) => x.value === p)?.label ?? "Toda la fuerza laboral";
