// Estructura del sitio web público (M-WEB): barra de anuncio, cabecera, contenido, pie y WhatsApp flotante.
// Se arma en el servidor con los datos que el dueño edita en el panel (Sitio web → Marca y ajustes).

import Link from "next/link";
import { ChatbotWidget } from "@/components/site/ChatbotWidget";
import { CookieBanner } from "@/components/site/CookieBanner";
import { SiteFooter } from "@/components/site/SiteFooter";
import { SiteHeader } from "@/components/site/SiteHeader";
import { GoogleAnalytics } from "@/components/site/GoogleAnalytics";
import { PopupWidget } from "@/components/site/PopupWidget";
import { RefCapture } from "@/components/site/RefCapture";
import { SiteMotion } from "@/components/site/SiteMotion";
import { SiteTracker } from "@/components/site/SiteTracker";
import { WebVitals } from "@/components/site/WebVitals";
import { WhatsAppFloat } from "@/components/site/WhatsAppFloat";
import { hiddenHomeAnchors } from "@/lib/home";
import { ldJson, organizationLd } from "@/lib/seo";
import { assetUrl, contactHref, getBlogPosts, getFaqs, getHome, getPricing, getSite, getTestimonials } from "@/lib/site";

export default async function SiteLayout({ children }: { children: React.ReactNode }) {
  const [site, home, pricing, testimonials, faqs, posts] = await Promise.all([getSite(), getHome(), getPricing(), getTestimonials(), getFaqs(), getBlogPosts()]);
  // El menú no enlaza a secciones de la portada apagadas o sin datos.
  const hiddenAnchors = hiddenHomeAnchors(home.sections, { plans: pricing.plans.length, testimonials: testimonials.filter((t) => !t.is_example).length, faqs: faqs.length, posts: posts.length });
  const s = site.settings;
  const bar = s.announcement_bar;

  return (
    <div className="site flex min-h-screen flex-col overflow-x-clip">
      <script type="application/ld+json" dangerouslySetInnerHTML={ldJson(organizationLd(s, assetUrl(s.logo_file_id)))} />
      <a href="#contenido" className="sr-only focus:not-sr-only focus:fixed focus:left-3 focus:top-3 focus:z-50 focus:rounded-lg focus:bg-white focus:px-4 focus:py-2 focus:font-semibold">
        Saltar al contenido
      </a>
      {bar?.text && (
        <div className="bg-[var(--site-navy)] text-white">
          <div className="mx-auto flex max-w-[1360px] items-center justify-center gap-3 px-4 py-2 text-center text-sm">
            <span className="hidden h-2 w-2 shrink-0 rounded-full bg-[var(--site-amber)] sm:inline-block" aria-hidden="true" />
            <span>{bar.text}</span>
            {bar.link && (
              <Link href={bar.link} className="shrink-0 font-bold text-[var(--site-amber)] underline-offset-2 hover:underline">
                Ver más →
              </Link>
            )}
          </div>
        </div>
      )}
      <SiteHeader
        trialHref={contactHref(s, "trial")}
        demoHref={contactHref(s, "demo")}
        blogUrl={s.blog_url}
        menu={site.menu}
        hiddenAnchors={hiddenAnchors}
        logoUrl={assetUrl(s.logo_file_id)}
        brandName={s.trade_name || "EscudoSST"}
      />
      <main id="contenido" className="flex-1">
        {children}
      </main>
      <SiteFooter site={site} />
      <ChatbotWidget hasWhatsApp={!!s.whatsapp_number} />
      <WhatsAppFloat number={s.whatsapp_number} message={s.whatsapp_default_message || "Hola, quiero conocer EscudoSST"} />
      <CookieBanner />
      <PopupWidget />
      <GoogleAnalytics id={s.google?.ga4 ?? null} />
      <RefCapture />
      <SiteTracker />
      <WebVitals />
      <SiteMotion />
    </div>
  );
}
