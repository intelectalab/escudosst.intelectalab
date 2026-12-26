import type { NextConfig } from "next";

// Política de seguridad de contenido (docs/10 §6 «cabeceras de seguridad: CSP estricta»). Lista cerrada de orígenes:
//  - scripts propios y Google Tag Manager / Analytics (solo se cargan con consentimiento analítico); Next.js inserta scripts en
//    línea para hidratar la página, por eso 'unsafe-inline' (sin nonce: el sitio se sirve en caché, ver docs/10 §7);
//  - la API (misma dirección en producción; en desarrollo, localhost:8000) y Google Analytics para las conexiones;
//  - marcos https: mapas, videos de Vimeo, Bunny y YouTube, y los paquetes SCORM, cuyo dominio fija el Dueño en el panel (cada marco
//    corre en su propio dominio, sin acceso a la aplicación); PDF e imágenes propios como blob:;
//  - los videos por partes (HLS) de Cloudflare Stream y Mux. La pantalla de subir un video habla con el servidor de subida de cada
//    proveedor o con el almacenamiento de la empresa: solo ella puede conectarse a cualquier https;
//  - nada de objetos ni plugins, base y formularios solo propios, y la aplicación no se puede incrustar en otro sitio.
// Obligatoria (bloquea lo que no esté en la lista): se verificó en el navegador que ninguna pantalla de la empresa, del panel
// de la plataforma ni del sitio la rompe. CSP_REPORT_ONLY=1 (al compilar) la deja solo avisando, por si hiciera falta
// diagnosticar algo sin bloquear.
const dev = process.env.NODE_ENV !== "production";
const api = (() => {
  try {
    return new URL(process.env.NEXT_PUBLIC_API_URL ?? "http://localhost:8000").origin;
  } catch {
    return "";
  }
})();
const ga = "https://www.googletagmanager.com https://*.googletagmanager.com https://www.google-analytics.com https://*.google-analytics.com https://*.analytics.google.com";

const hls = "https://*.cloudflarestream.com https://stream.mux.com https://*.mux.com";

const csp = (connect: string) => [
  "default-src 'self'",
  `script-src 'self' 'unsafe-inline'${dev ? " 'unsafe-eval'" : ""} https://www.googletagmanager.com https://challenges.cloudflare.com`,
  "style-src 'self' 'unsafe-inline'",
  `img-src 'self' data: blob: https:${api ? ` ${api}` : ""}`,
  "font-src 'self' data:",
  `connect-src 'self'${api ? ` ${api}` : ""} ${ga} ${connect}${dev ? " ws: wss:" : ""}`,
  `media-src 'self' blob:${api ? ` ${api}` : ""} https:`,
  `frame-src 'self' blob: https:${dev ? " http://*.localhost:*" : ""}`,
  "worker-src 'self' blob:",
  "manifest-src 'self'",
  "object-src 'none'",
  "base-uri 'self'",
  "form-action 'self'",
  "frame-ancestors 'self'",
  ...(dev ? [] : ["upgrade-insecure-requests"]),
].join("; ");

const nextConfig: NextConfig = {
  // Sin el botón flotante «N» de las herramientas de Next en desarrollo: tapaba el menú y confundía.
  // Los errores de compilación se siguen mostrando.
  devIndicators: false,
  // Producción en Docker: Next arma una carpeta mínima con su propio servidor (docs/15 §2.2, «output: standalone»).
  output: "standalone",
  // Las pruebas de punta a punta compilan en otra carpeta (NEXT_DIST_DIR=.next-e2e, tools/e2e/correr.sh) para no pisar
  // la del servidor de desarrollo.
  distDir: process.env.NEXT_DIST_DIR || ".next",
  // Sin la cabecera «X-Powered-By: Next.js» (no dar pistas de la tecnología).
  poweredByHeader: false,
  async headers() {
    const key = process.env.CSP_REPORT_ONLY === "1" ? "Content-Security-Policy-Report-Only" : "Content-Security-Policy";
    return [
      { source: "/:path*", headers: [{ key, value: csp(hls) }] },
      // La última regla que coincide manda. Se abre con una carga completa de la página, para que rija esta política.
      { source: "/m/aul/videos/subir", headers: [{ key, value: csp("https:") }] },
    ];
  },
};

export default nextConfig;
