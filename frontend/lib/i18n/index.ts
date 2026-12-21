import { EN, EN_MODULES } from "./en";
import { ES } from "./es";
import { ES_PE, type I18nKey } from "./es-PE";

export type Locale = "es-PE" | "es" | "en";
export type { I18nKey };

export const DEFAULT_LOCALE: Locale = "es-PE";

export const LOCALE_OPTIONS: [Locale, string][] = [
  ["es-PE", "Español (Perú)"],
  ["es", "Español"],
  ["en", "English"],
];

const DICTS: Record<Locale, Record<I18nKey, string>> = {
  "es-PE": ES_PE,
  es: ES,
  en: EN,
};

export function normalizeLocale(v: string | null | undefined): Locale {
  if (v === "es-PE" || v === "es" || v === "en") return v;
  if (v?.toLowerCase().startsWith("en")) return "en";
  if (v?.toLowerCase().startsWith("es")) return "es";
  return DEFAULT_LOCALE;
}

export function translate(locale: Locale, key: I18nKey): string {
  return DICTS[locale]?.[key] ?? ES_PE[key] ?? key;
}

export function translateGroup(locale: Locale, title: string): string {
  const key = `group.${title}` as I18nKey;
  return (DICTS[locale] as Record<string, string>)?.[key] ?? title;
}

export function translateModuleName(locale: Locale, code: string, fallback: string): string {
  if (locale === "en") return EN_MODULES[code.toUpperCase()]?.name ?? fallback;
  return fallback;
}

export function translateModuleDesc(locale: Locale, code: string, fallback: string): string {
  if (locale === "en") return EN_MODULES[code.toUpperCase()]?.desc ?? fallback;
  return fallback;
}
