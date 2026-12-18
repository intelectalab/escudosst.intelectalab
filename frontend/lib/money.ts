/**
 * Dinero en soles (docs/02 §9): en TypeScript el monto viaja como texto decimal y las cuentas se hacen en céntimos
 * ENTEROS, nunca sumando decimales con number (0.1 + 0.2). Un entero es exacto hasta 9 billones de céntimos,
 * muy por encima de cualquier monto del sistema. `number` decimal solo se usa para mostrar o enviar ya redondeado.
 */
export type Amount = string | number | null | undefined;

/** Céntimos exactos de un monto («118.5» → 11850). Redondea al céntimo (mitad hacia arriba). Vacío o inválido → 0. */
export function cents(v: Amount): number {
  if (v === null || v === undefined || v === "") return 0;
  // Un number se toma por su forma decimal corta (0.1 → «0.1»), no por su valor binario.
  const s = (typeof v === "number" ? (Number.isFinite(v) ? v.toFixed(6) : "0") : String(v)).trim().replace(",", ".");
  const m = /^(-)?(\d*)(?:\.(\d*))?$/.exec(s);
  if (!m || (m[2] === "" && (m[3] ?? "") === "")) return 0;
  const frac = (m[3] ?? "").padEnd(3, "0");
  const c = Number(m[2] || "0") * 100 + Number(frac.slice(0, 2)) + (Number(frac[2]) >= 5 ? 1 : 0);
  return m[1] ? -c : c;
}

/** Texto decimal con 2 decimales (11850 → «118.50»). */
export function fromCents(c: number): string {
  const a = Math.abs(Math.round(c));
  return `${c < 0 ? "-" : ""}${Math.floor(a / 100)}.${String(a % 100).padStart(2, "0")}`;
}

/** Normaliza un monto a texto con 2 decimales. */
export const dec = (v: Amount): string => fromCents(cents(v));

export const add = (...vs: Amount[]): string => fromCents(vs.reduce<number>((t, v) => t + cents(v), 0));
export const sub = (a: Amount, b: Amount): string => fromCents(cents(a) - cents(b));
/** Monto × cantidad entera (cupos, meses). */
export const times = (a: Amount, n: number): string => fromCents(cents(a) * Math.trunc(n));
/** −1, 0 o 1 al comparar dos montos al céntimo. */
export const cmp = (a: Amount, b: Amount): number => Math.sign(cents(a) - cents(b));
export const isPositive = (a: Amount): boolean => cents(a) > 0;

/** División entera de céntimos con redondeo mitad hacia arriba (lejos del cero). */
function roundDiv(n: number, d: number): number {
  const q = Math.trunc(n / d);
  const r = n - q * d;
  return Math.abs(r) * 2 >= Math.abs(d) ? q + Math.sign(n) * Math.sign(d) : q;
}

/** Porcentaje de un monto, redondeado al céntimo. `pct` admite hasta 2 decimales (15.5 % → 1550 centésimas). */
export const percent = (a: Amount, pct: Amount): string => fromCents(roundDiv(cents(a) * cents(pct), 10000));

/** Monto ÷ n redondeado al céntimo (p. ej., el equivalente mensual de un pago anual). */
export const divide = (a: Amount, n: number): string => (Math.trunc(n) === 0 ? "0.00" : fromCents(roundDiv(cents(a), Math.trunc(n))));

/** Número para mostrar o enviar (ya exacto al céntimo). */
export const num = (v: Amount): number => Number(dec(v));

/** «S/ 1,234.50». */
export function formatSoles(v: Amount): string {
  const c = cents(v);
  const [int, frac] = fromCents(Math.abs(c)).split(".");
  return `${c < 0 ? "− " : ""}S/ ${int.replace(/\B(?=(\d{3})+(?!\d))/g, ",")}.${frac}`;
}
