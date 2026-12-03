// Mapa de riesgos (M-MAP): leyenda con el vínculo de cada pictograma al IPERC o al equipo de emergencia.

import { api, API_URL } from "./api";
import { session } from "./session";

export type LegendMarker = {
  id: string;
  marker_type: string;
  pictogram_code: string | null;
  x_pct: number;
  y_pct: number;
  label: string | null;
  notes: string | null;
  location: string;
  iperc: {
    row_id: string;
    row_number: number;
    hazard: string;
    risk: string;
    level: string | null;
    color: string | null;
    matrix_id: string;
    matrix_code: string;
    matrix_title: string;
    version_number: number;
    version_status: string;
    stale: boolean;
    controls: { hierarchy: string; label: string; description: string }[];
  } | null;
  equipment: { id: string; code: string; type: string; location: string | null; expired?: boolean } | null;
};

export type Legend = {
  map: {
    id: string;
    title: string;
    floor_label: string | null;
    version_number: number;
    status: string;
    approved_at: string | null;
    effective_on: string | null;
    plan_file_id: string;
    site_name: string;
    area_name: string | null;
    approved_by_name: string | null;
    place: string;
  };
  markers: LegendMarker[];
};

export const MAP_STATUS: Record<string, string> = { draft: "Borrador", in_review: "En revisión", approved: "Aprobado", effective: "Vigente", review_required: "Requiere revisión", superseded: "Reemplazado" };

/** SCR-MAP-01: mapa de la lista por sede y piso con su semáforo de coherencia con el IPERC. */
export type MapOverview = {
  id: string; title: string; floor_label: string | null; version_number: number; status: string; plan_file_id: string; plan_mime: string | null;
  site_id: string; site_name: string; area_name: string | null; stale: number; unmarked: number; coherence: "green" | "amber" | "red";
};
export type CurrentMap = { id: string; title: string; floor_label: string | null; version_number: number; status: string; site_name: string } | null;

export const mapApi = {
  legend: (id: string) => api<{ data: Legend }>(`/map/maps/${id}/legend`, { withCompany: true }),
  overview: () => api<{ data: MapOverview[] }>("/map/overview", { withCompany: true }),
  /** Mapa vigente de la sede (para abrirlo desde inducciones y simulacros). */
  current: (siteId?: string | null) => api<{ data: CurrentMap }>(`/map/current${siteId ? `?site_id=${siteId}` : ""}`, { withCompany: true }),
};

/** Descarga el plano con la sesión activa y devuelve un objectURL (revócalo al terminar). Si el plano es un PDF, el servidor
 *  entrega su primera página como imagen; width pide una imagen más chica (miniaturas). */
export async function planUrl(fileId: string, width?: number): Promise<string> {
  const r = await fetch(`${API_URL}/api/v1/files/${fileId}/preview${width ? `?w=${width}` : ""}`, { headers: { Authorization: `Bearer ${session.getToken()}`, "X-Company-Id": session.getCompanyId() ?? "" } });
  if (!r.ok) throw new Error("No pudimos abrir el plano.");
  return URL.createObjectURL(await r.blob());
}

/** RN-MAP-07: pictograma de la biblioteca controlada NTP 399.010-1 (activo y con imagen). */
export type LibraryPictogram = { id: string; ntp_code: string; name: string; marker_type: string };
export const pictogramsApi = {
  list: () => api<{ data: LibraryPictogram[] }>("/map/pictograms", { withCompany: true }),
};

/** Imagen de un pictograma de la biblioteca como objectURL (revócalo al terminar). */
export async function pictogramImageUrl(id: string): Promise<string> {
  const r = await fetch(`${API_URL}/api/v1/map/pictograms/${id}/image`, { headers: { Authorization: `Bearer ${session.getToken()}`, "X-Company-Id": session.getCompanyId() ?? "" } });
  if (!r.ok) throw new Error("No pudimos abrir el pictograma.");
  return URL.createObjectURL(await r.blob());
}
