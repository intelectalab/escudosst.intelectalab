import type { Metadata } from "next";
import localFont from "next/font/local";
import "./globals.css";
import { themeBootScript } from "@/lib/theme";
import { DocumentPreviewHost } from "@/components/DocumentPreview";
import { MedicalKeyHost } from "@/components/modules/MedicalGate";
import { DialogHost } from "@/components/ui/Dialogs";
import { I18nProvider } from "@/components/I18nProvider";

// La letra (Libre Franklin, licencia SIL OFL 1.1) va dentro del proyecto: así compilar no depende de Google Fonts.
const body = localFont({ src: "./fonts/LibreFranklin-latin.woff2", variable: "--font-body", weight: "400 700", display: "swap" });
const title = localFont({ src: "./fonts/LibreFranklin-latin.woff2", variable: "--font-title", weight: "400 700", display: "swap" });

const API = process.env.API_INTERNAL_URL ?? process.env.NEXT_PUBLIC_API_URL ?? "http://localhost:8000";
const PUBLIC_API = process.env.NEXT_PUBLIC_API_URL ?? "http://localhost:8000";

// El favicon lo sube el dueño en Sitio web › Marca y menú; se consulta con caché de un minuto.
export async function generateMetadata(): Promise<Metadata> {
  let favicon: string | null = null;
  let verification: string | null = null;
  try {
    const res = await fetch(`${API}/api/v1/public/site`, { next: { revalidate: 60 } });
    const s = ((await res.json()) as { data?: { settings?: { favicon_file_id?: string | null; google?: { verification?: string | null } } } }).data?.settings;
    favicon = s?.favicon_file_id ?? null;
    verification = s?.google?.verification ?? null;   // Search Console (Sitio web › SEO y redirecciones)
  } catch {
    favicon = null;
  }
  return {
    title: "EscudoSST",
    description: "Gestión de Seguridad y Salud en el Trabajo",
    ...(favicon ? { icons: { icon: `${PUBLIC_API}/api/v1/public/site/assets/${favicon}` } } : {}),
    ...(verification ? { verification: { google: verification } } : {}),
  };
}

export default function RootLayout({
  children,
}: Readonly<{
  children: React.ReactNode;
}>) {
  return (
    <html lang="es" suppressHydrationWarning>
      <head>
        <script dangerouslySetInnerHTML={{ __html: themeBootScript }} />
      </head>
      <body className={`${body.variable} ${title.variable} font-sans antialiased`}>
        <I18nProvider>
          {children}
          <DocumentPreviewHost />
          <MedicalKeyHost />
          <DialogHost />
        </I18nProvider>
      </body>
    </html>
  );
}
