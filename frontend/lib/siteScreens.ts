// Pantallas de «Sitio web» del panel: a qué parte pertenece cada una (ventas, atención, contenido o ajustes) y si Soporte la abre.
// El menú, las pestañas, el buscador y el aviso de «no es parte de tu rol» salen de aquí. El servidor decide con las mismas
// reglas (App\Core\Auth\PlatformAccess).

import { canView, type PlatformSection } from "@/components/PlatformContext";
import type { User } from "@/lib/types";

export type SiteScreen = { href: string; label: string; icon: string; sections: PlatformSection[]; support?: boolean };

export const SITE = "/plataforma/sitio";

const screen = (path: string, label: string, icon: string, sections: PlatformSection[], support = false): SiteScreen => ({ href: path ? `${SITE}/${path}` : SITE, label, icon, sections, support });
const SALES: PlatformSection[] = ["site_sales"];
const CARE: PlatformSection[] = ["site_care"];
const CONTENT: PlatformSection[] = ["site_content"];
const SETTINGS: PlatformSection[] = ["site_settings"];

export const SITE_GROUPS: { title: string; items: SiteScreen[] }[] = [
  { title: "Resumen", items: [screen("metricas", "Resumen y métricas", "chart", CONTENT)] },
  {
    title: "Ventas",
    items: [
      screen("solicitudes", "Solicitudes", "inbox", SALES, true),
      screen("cotizaciones", "Cotizaciones", "receipt", ["site_sales", "billing"]),
      screen("agenda", "Agenda de demos", "calendar", SALES, true),
      screen("interesados", "Interesados", "people", SALES, true),
      screen("partners", "Partners y referidos", "link", SALES),
    ],
  },
  {
    title: "Atención",
    items: [
      screen("reclamos", "Libro de Reclamaciones", "book", CARE, true),
      screen("ayuda", "Centro de ayuda", "help", ["site_care", "site_content"], true),
      screen("chatbot", "Chatbot", "bot", CARE, true),
      screen("estado", "Estado del servicio", "activity", CARE, true),
    ],
  },
  {
    title: "Contenido",
    items: [
      screen("portada", "Portada", "layout", CONTENT),
      screen("video", "Video de la portada", "video", CONTENT),
      screen("paginas", "Páginas", "layout", CONTENT),
      screen("contenido", "Preguntas y testimonios", "chat", CONTENT, true),
      screen("casos", "Casos de éxito", "trophy", CONTENT, true),
      screen("recursos", "Recursos descargables", "download", CONTENT),
      screen("calculadora", "Calculadora de multas", "calculator", CONTENT),
      screen("calculadora-ahorro", "Calculadora de ahorro", "percent", CONTENT),
      screen("novedades", "Novedades del producto", "sparkle", CONTENT, true),
      screen("integraciones", "Integraciones", "plug", CONTENT),
      screen("autodiagnostico", "Autodiagnóstico", "clipboard", CONTENT),
      screen("medios", "Biblioteca de medios", "image", ["site_content", "site_care"], true),
      screen("lineamientos", "Lineamientos de contenido", "checklist", CONTENT),
    ],
  },
  {
    title: "Campañas",
    items: [
      screen("campanas", "Campañas", "megaphone", CONTENT),
      screen("ventanas", "Ventanas emergentes", "window", CONTENT),
      screen("webinars", "Webinars", "video", CONTENT, true),
      screen("boletin", "Boletín", "mail", CONTENT),
      screen("resenas", "Reseñas de Google", "star", CONTENT),
    ],
  },
  {
    title: "Ajustes",
    items: [
      screen("", "Contacto y WhatsApp", "phone", SETTINGS),
      screen("marca", "Logo y menú", "palette", SETTINGS),
      screen("politicas", "Políticas", "file", SETTINGS),
      screen("confianza", "Subencargados", "server", SETTINGS),
      screen("seo", "SEO y redirecciones", "search", SETTINGS),
      screen("crm", "Conexión con el CRM", "refresh", SETTINGS),
    ],
  },
];

export const canOpenScreen = (user: User, s: SiteScreen): boolean => (user.platform_role === "support" ? !!s.support : canView(user, s.sections));

/** Los grupos con solo lo que el rol puede abrir. */
export const visibleSiteGroups = (user: User) => SITE_GROUPS.map((g) => ({ ...g, items: g.items.filter((s) => canOpenScreen(user, s)) })).filter((g) => g.items.length > 0);

/** La pantalla queda marcada también en sus subpáginas (el editor de una página, un caso, una cotización…). */
export const isOnScreen = (pathname: string, s: SiteScreen): boolean => pathname === s.href || (s.href !== SITE && pathname.startsWith(`${s.href}/`));

export const siteScreenOf = (pathname: string): SiteScreen | null => SITE_GROUPS.flatMap((g) => g.items).find((s) => isOnScreen(pathname, s)) ?? null;

/** A dónde lleva «Sitio web»: Contacto para el Dueño, como siempre; para los demás, su primera pantalla. */
export function siteEntry(user: User): (SiteScreen & { only: boolean }) | null {
  const mine = visibleSiteGroups(user).flatMap((g) => g.items);
  const first = mine.find((s) => s.href === SITE) ?? mine[0];
  return first ? { ...first, only: mine.length === 1 } : null;
}
