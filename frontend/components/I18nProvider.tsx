"use client";

import { createContext, useCallback, useContext, useEffect, useMemo, useState } from "react";
import {
  DEFAULT_LOCALE,
  normalizeLocale,
  translate,
  translateGroup,
  translateModuleDesc,
  translateModuleName,
  type I18nKey,
  type Locale,
} from "@/lib/i18n";

const STORAGE_KEY = "escudo.locale";

type I18nContextValue = {
  locale: Locale;
  setLocale: (next: Locale) => void;
  t: (key: I18nKey) => string;
  groupTitle: (title: string) => string;
  moduleName: (code: string, fallback: string) => string;
  moduleDesc: (code: string, fallback: string) => string;
};

const I18nContext = createContext<I18nContextValue>({
  locale: DEFAULT_LOCALE,
  setLocale: () => undefined,
  t: (k) => translate(DEFAULT_LOCALE, k),
  groupTitle: (title) => title,
  moduleName: (_c, fallback) => fallback,
  moduleDesc: (_c, fallback) => fallback,
});

export function I18nProvider({ children }: { children: React.ReactNode }) {
  const [locale, setLocaleState] = useState<Locale>(DEFAULT_LOCALE);

  useEffect(() => {
    try {
      const saved = localStorage.getItem(STORAGE_KEY);
      if (saved) setLocaleState(normalizeLocale(saved));
    } catch {
      /* sin almacenamiento */
    }
  }, []);

  useEffect(() => {
    if (typeof document !== "undefined") {
      document.documentElement.lang = locale;
    }
  }, [locale]);

  const setLocale = useCallback((next: Locale) => {
    const clean = normalizeLocale(next);
    setLocaleState(clean);
    try {
      localStorage.setItem(STORAGE_KEY, clean);
    } catch {
      /* sin almacenamiento */
    }
  }, []);

  const value = useMemo<I18nContextValue>(
    () => ({
      locale,
      setLocale,
      t: (k) => translate(locale, k),
      groupTitle: (title) => translateGroup(locale, title),
      moduleName: (code, fallback) => translateModuleName(locale, code, fallback),
      moduleDesc: (code, fallback) => translateModuleDesc(locale, code, fallback),
    }),
    [locale, setLocale],
  );

  return <I18nContext.Provider value={value}>{children}</I18nContext.Provider>;
}

export function useI18n(): I18nContextValue {
  return useContext(I18nContext);
}
