// Página del sitio armada con bloques (sectores, diferenciadores, consultoras). Solo existe si está publicada.

import type { Metadata } from "next";
import { notFound } from "next/navigation";
import { PageBlocks } from "@/components/site/PageBlocks";
import { PageWhatsAppMessage } from "@/components/site/WhatsAppFloat";
import { assetUrl, getModules, getPage } from "@/lib/site";

export async function pageMetadata(slug: string): Promise<Metadata> {
  const p = await getPage(slug);
  if (!p) return { title: "EscudoSST" };
  const og = assetUrl(p.seo?.og_image_file_id);
  // RN-WEB-08 y SCR-WEB-20: canónica de la pestaña SEO (o la propia dirección) e imagen para redes (Open Graph).
  return {
    title: p.seo?.meta_title || `${p.title} · EscudoSST`,
    description: p.seo?.meta_description || p.summary || undefined,
    robots: p.seo?.noindex ? { index: false } : undefined,
    alternates: { canonical: p.seo?.canonical_url || `/${p.slug}` },
    openGraph: { title: p.seo?.meta_title || p.title, description: p.seo?.meta_description || p.summary || undefined, ...(og ? { images: [og] } : {}) },
  };
}

export async function SitePageView({ slug }: { slug: string }) {
  const [page, modules] = await Promise.all([getPage(slug), getModules()]);
  if (!page) notFound();
  return (
    <>
      <PageWhatsAppMessage message={page.whatsapp_message ?? null} />
      <PageBlocks blocks={page.blocks} modules={modules} />
    </>
  );
}
