// Base local del navegador (IndexedDB) en memoria y comparaciones de Testing Library (toBeInTheDocument…).
import "fake-indexeddb/auto";
import "@testing-library/jest-dom/vitest";
import { cleanup } from "@testing-library/react";
import { afterEach } from "vitest";

afterEach(() => cleanup());

// Node 22+ trae un localStorage propio que, sin archivo, queda vacío y tapa el de jsdom: se usa uno en memoria.
if (typeof globalThis.localStorage?.setItem !== "function") {
  const data = new Map<string, string>();
  const mem: Storage = {
    get length() { return data.size; },
    clear: () => data.clear(),
    getItem: (k) => data.get(k) ?? null,
    key: (i) => [...data.keys()][i] ?? null,
    removeItem: (k) => void data.delete(k),
    setItem: (k, v) => void data.set(k, String(v)),
  };
  Object.defineProperty(globalThis, "localStorage", { value: mem, configurable: true });
}
