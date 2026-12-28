// Después de actualizar el sistema, una página abierta desde antes puede pedir un archivo que ya no existe. En vez de dejar la
// pantalla en error, se carga la versión nueva: una sola vez por minuto, para no recargar sin fin, y nunca sin conexión.
const KEY = "escudo.version-reload";
const WAIT_MS = 60_000;

/** ¿El error es de un archivo de la página que no se pudo cargar? */
export function isMissingFile(error: unknown): boolean {
  const e = error as { name?: string; message?: string } | null | undefined;
  return e?.name === "ChunkLoadError" || /Loading (CSS )?chunk .+ failed|dynamically imported module/i.test(e?.message ?? "");
}

/** Carga la versión nueva si corresponde. Devuelve si la página se va a recargar. */
export async function loadNewVersion(error: unknown, reload: () => void = () => window.location.reload()): Promise<boolean> {
  if (!isMissingFile(error) || !navigator.onLine) return false;
  try {
    const last = Number(window.sessionStorage.getItem(KEY) ?? 0);
    if (Date.now() - last < WAIT_MS) return false;
    window.sessionStorage.setItem(KEY, String(Date.now()));
  } catch {
    return false;   // sin dónde anotarlo no se recarga: podría repetirse sin fin
  }
  // La copia guardada para abrir sin señal es de la versión anterior.
  if ("caches" in window) await window.caches.delete("escudo-v1-shell").catch(() => false);
  reload();

  return true;
}
