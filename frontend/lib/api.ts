// Cliente de la API Laravel (/api/v1). Envía el token Bearer y la empresa activa.
// Los tipos de la API deben generarse desde api/openapi.yaml cuando el equipo lo comparta
// (docs/02-convenciones.md); por ahora están escritos a mano en lib/types.ts.

import { promptDialog } from "@/components/ui/Dialogs";
import { session } from "./session";

export const API_URL = process.env.NEXT_PUBLIC_API_URL ?? "http://localhost:8000";

/** Error en formato problem+json (docs/08-api.md §7). */
export class ApiError extends Error {
  constructor(
    public status: number,
    public type: string,
    public title: string,
    public detail?: string,
    public errors?: Record<string, string[]>,
    /** Campos adicionales del problema (p. ej. «missing» de los registros obligatorios). */
    public extra?: Record<string, unknown>,
  ) {
    super(detail ?? title);
  }
}

type Options = {
  method?: "GET" | "POST" | "PATCH" | "PUT" | "DELETE";
  body?: unknown;
  /** Enviar X-Company-Id con la empresa activa. */
  withCompany?: boolean;
  /** Cabeceras extra (p. ej. la clave de re-autenticación médica). */
  headers?: Record<string, string>;
};

export async function api<T>(path: string, { method = "GET", body, withCompany = false, headers: extra }: Options = {}): Promise<T> {
  const headers: Record<string, string> = { Accept: "application/json", ...extra };
  const token = session.getToken();
  // Con la sesión en cookie (docs/10 §5) no hay token que mandar: lo pone la cookie (ver lib/session.ts).
  if (token && token.includes("|")) headers.Authorization = `Bearer ${token}`;
  if (body !== undefined) headers["Content-Type"] = "application/json";
  if (withCompany) {
    const companyId = session.getCompanyId();
    if (companyId) headers["X-Company-Id"] = companyId;
  }

  let res: Response;
  try {
    res = await fetch(`${API_URL}/api/v1${path}`, {
      method,
      headers,
      body: body === undefined ? undefined : JSON.stringify(body),
    });
  } catch {
    // Sin señal: la acción necesita internet. Con señal: el servidor no respondió (caída breve o red de la empresa).
    const offline = typeof navigator !== "undefined" && navigator.onLine === false;
    throw new ApiError(0, "network_error", "Sin conexión", offline
      ? "No hay conexión a internet: esta acción necesita conexión. Inténtalo de nuevo cuando vuelva la señal."
      : "No pudimos comunicarnos con EscudoSST. Revisa tu conexión e inténtalo en un momento.");
  }

  if (res.status === 204) return undefined as T;

  const data = await res.json().catch(() => ({}));

  if (!res.ok) {
    if (res.status === 401 && data.type === "unauthenticated") {
      const had = !!session.getToken();
      session.clear();
      // La sesión se cerró (inactividad o tiempo máximo): se vuelve al ingreso con el aviso, sin mostrar un error.
      // La promesa queda pendiente a propósito: la pantalla se va y nada más debe reaccionar.
      if (had && typeof window !== "undefined") {
        session.markExpired();
        window.location.assign("/login");
        return new Promise<T>(() => undefined);
      }
    }
    // Aprobar lo que uno mismo preparó, por ser la única persona con ese permiso: se pide el motivo y se reintenta
    // (servidor: Core/Support/Approvers::secondPerson).
    if (res.status === 409 && data.type === "sole_reason_required" && typeof window !== "undefined") {
      const reason = await promptDialog(data.title, { detail: data.detail, placeholder: "Por ejemplo: soy la única persona a cargo de SST en la empresa.", minLength: 10, confirmLabel: "Aprobar con este motivo" });
      if (reason) return api<T>(path, { method, body: { ...(body as object | undefined), sole_reason: reason }, withCompany, headers: extra });
    }
    throw new ApiError(res.status, data.type ?? "error", data.title ?? "Error", data.detail, data.errors, data);
  }

  return data as T;
}
