// SEO técnico (SCR-WEB-27, RN-WEB-07): datos para sitemap.xml y robots.txt.

const API = process.env.API_INTERNAL_URL ?? process.env.NEXT_PUBLIC_API_URL ?? "http://localhost:8000";

export type SitemapData = { domain: string | null; entries: { path: string; kind: string; last_modified: string | null }[]; noindex: string[] };

/** Páginas fijas del sitio (no salen de la base). Las de la base (sectores, soluciones, casos, políticas) las da la API. */
export const STATIC_PATHS = ["/", "/producto", "/como-funciona", "/planes", "/complementos", "/sectores", "/casos", "/recursos", "/herramientas/calculadora-multas", "/herramientas/autodiagnostico", "/preguntas-frecuentes", "/ayuda", "/partners", "/boletin", "/confianza", "/estado", "/demo", "/demo/agendar", "/prueba-gratis", "/libro-de-reclamaciones", "/integraciones", "/novedades", "/webinars"];

/** Rutas que no deben aparecer en buscadores: panel, aplicación, acceso, enlaces personales y seguimiento de reclamos. */
export const PRIVATE_PATHS = [
  "/plataforma",
  "/inicio",
  "/m/",
  "/cuenta",
  "/soporte",
  "/select-company",
  "/login",
  "/invitacion",
  "/recuperar",
  "/restablecer",
  "/confirmar-correo",
  "/casos/compartir/",
  "/casos/retirar/",
  "/libro-de-reclamaciones/seguimiento",
  "/boletin/confirmar/",
  "/boletin/baja/",
  "/demo/gestionar/",
  "/webinars/gestionar/",
  "/cotizacion/",
  "/verificar/",
  "/reportar/",
  "/seguimiento/",
  "/expediente/",
  "/encuesta/",
  "/votar/",
  "/imprimir/",
  "/l/",
  "/api/",
];

export async function getSitemapData(): Promise<SitemapData> {
  try {
    const res = await fetch(`${API}/api/v1/public/site/sitemap`, process.env.NODE_ENV === "production" ? { next: { revalidate: 300 } } : { cache: "no-store" });
    if (!res.ok) throw new Error();
    return ((await res.json()) as { data: SitemapData }).data;
  } catch {
    return { domain: null, entries: [], noindex: [] };
  }
}

/** Dirección pública del sitio: NEXT_PUBLIC_SITE_URL o el dominio del panel (Sitio web › Contacto). */
export function siteUrl(domain: string | null): string {
  const env = process.env.NEXT_PUBLIC_SITE_URL;
  if (env) return env.replace(/\/$/, "");
  return domain ? `https://${domain.replace(/^https?:\/\//, "").replace(/\/$/, "")}` : "http://localhost:3000";
}

/** Bloque JSON-LD seguro para incrustar en la página (escapa «<» para que no cierre el script). */
export const ldJson = (data: unknown) => ({ __html: JSON.stringify(data).replace(/</g, "\\u003c") });

/**
 * RN-WEB-08: Organization en todo el sitio, con los datos de Sitio web › Marca y ajustes (razón social, RUC, logo, contacto
 * y redes). Solo lo que el dueño llenó; nada inventado.
 */
export function organizationLd(s: { legal_name: string; trade_name: string; ruc: string; legal_address: string | null; primary_domain: string | null; contact_email: string | null; contact_phone: string | null; social_links: Record<string, string> | null }, logoUrl: string | null) {
  const url = siteUrl(s.primary_domain);
  const same = Object.values(s.social_links ?? {}).filter((v) => typeof v === "string" && /^https:\/\//.test(v));
  return {
    "@context": "https://schema.org",
    "@type": "Organization",
    "@id": `${url}/#organizacion`,
    name: s.trade_name || s.legal_name,
    legalName: s.legal_name,
    url,
    taxID: s.ruc,
    ...(logoUrl ? { logo: logoUrl } : {}),
    ...(s.contact_email ? { email: s.contact_email } : {}),
    ...(s.contact_phone ? { telephone: s.contact_phone } : {}),
    ...(s.legal_address ? { address: { "@type": "PostalAddress", streetAddress: s.legal_address, addressCountry: "PE" } } : {}),
    ...(same.length ? { sameAs: same } : {}),
  };
}

/**
 * Criterio 1 de M-WEB: cada plan como Product con su Offer. Con precio configurado va el precio; sin precio, la oferta va
 * sin precio y con la descripción «Solicitar cotización» (RN-SUS-01), sin inventar un monto.
 */
export function plansLd(plans: { code: string; name: string; description: string | null; price: string | null; currency: string }[], base: string, orgName: string) {
  return {
    "@context": "https://schema.org",
    "@graph": plans.map((p) => ({
      "@type": "Product",
      "@id": `${base}/planes#${p.code}`,
      name: `${orgName} ${p.name}`,
      ...(p.description ? { description: p.description } : {}),
      brand: { "@type": "Brand", name: orgName },
      offers: {
        "@type": "Offer",
        url: `${base}/planes`,
        availability: "https://schema.org/InStock",
        ...(p.price && Number(p.price) > 0 ? { price: Number(p.price).toFixed(2), priceCurrency: p.currency || "PEN" } : { description: "Solicitar cotización" }),
      },
    })),
  };
}
