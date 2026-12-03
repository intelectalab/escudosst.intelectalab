// SCR-WEB-01 · Portada del sitio público. Textos propios basados en docs/00 (problema, producto y diferenciadores);
// sin promesas de tiempos ni condiciones comerciales no decididas (docs/07 §1.5).

import type { Metadata } from "next";
import Link from "next/link";
import { DashboardMock, FotocheckMock, ReportMock, StepArt, SunafilMock } from "@/components/site/Mockups";
import { FinalCta, PlanCards, SectionTitle, TextLink, TrustSeals } from "@/components/site/Sections";
import { FaqJsonLd, FaqList, TestimonialCards } from "@/components/site/FaqTestimonials";
import { Reveal } from "@/components/site/Reveal";
import { ReviewsBlock } from "@/components/site/ReviewsBlock";
import { Icon } from "@/components/ui/Icon";
import { contactHref, getBlogPosts, getFaqs, getHome, getModules, getPricing, getSite, getTestimonials, homeVideo, whatsappLink } from "@/lib/site";
import { highlightParts, homeSection, type HomeKey } from "@/lib/home";
import { ModuleTabs } from "@/components/site/ModuleTabs";
import { DemoVideoPlayer } from "@/components/site/DemoVideoPlayer";

export const metadata: Metadata = {
  title: "EscudoSST · Cumple la Ley 29783 y llega preparado a SUNAFIL",
  description: "Gestión de seguridad y salud en el trabajo para empresas peruanas: IPERC, inspecciones, capacitaciones, EPP, accidentes y el expediente para SUNAFIL en un solo lugar.",
};

// Antes (Excel, Word y papel) → con EscudoSST.
const PAINS = [
  ["file", "Registros obligatorios armados a mano y siempre incompletos", "Los registros se llenan solos con lo que ya registras"],
  ["clock", "Vencimientos de EMO, SCTR, EPP y capacitaciones que se pasan", "Te avisamos antes de que venza cada uno"],
  ["people", "Trabajadores que no reportan porque no quieren instalar otra app", "Reportan escaneando un QR, sin instalar nada"],
  ["history", "Días juntando evidencias cuando llega la inspección", "El expediente por trabajador se arma en minutos"],
];

const PILLARS = [
  ["tag", "Planificar", "Línea base, política, requisitos legales, plan y programa anual, IPERC y comité."],
  ["shield", "Operar en campo", "Inspecciones, actos y condiciones, charlas de 5 minutos, ATS, PETAR, EPP y emergencias."],
  ["heart", "Personas y salud", "Capacitaciones con certificados verificables, fotocheck con QR, EMO y aptitud en una base médica separada."],
  ["history", "Eventos y mejora", "Accidentes, investigación, acciones correctivas, auditorías, estadísticas y los registros obligatorios."],
  ["building", "Contratistas", "Acreditación, SCTR vigente e ingreso a obra o planta con QR."],
  ["check", "Demostrar cumplimiento", "Modo Inspección SUNAFIL: el expediente por trabajador y periodo se arma solo."],
];

const STEPS = [
  ["Regístrate con tu RUC", "Crea tu cuenta con los datos de tu empresa en pocos pasos."],
  ["Conoce tu punto de partida", "La línea base te dice qué cumples hoy y qué te falta."],
  ["Configura tu empresa", "Sedes, áreas, puestos y trabajadores; o carga tu Excel."],
  ["Opera el día a día", "Inspecciones, capacitaciones y reportes desde la web o el celular."],
  ["Llega preparado", "Genera el expediente de SUNAFIL cuando lo necesites."],
];

export default async function HomePage() {
  const [site, pricing, modules, faqs, testimonials, home, posts] = await Promise.all([getSite(), getPricing(), getModules(), getFaqs(), getTestimonials(), getHome(), getBlogPosts()]);
  // Textos y secciones visibles según Sitio web › Portada (lo no cambiado es el texto de fábrica).
  const sec = (k: HomeKey) => homeSection(home.sections, k);
  const s = site.settings;
  const planOf = (code: string) => modules.find((m) => m.code === code)?.from_plan;
  const planName = (code?: string | null) => pricing.plans.find((p) => p.code === code)?.name;
  const totalModules = modules.filter((m) => !m.is_addon).length;

  const FEATURES = [
    {
      eyebrow: "Modo Inspección SUNAFIL",
      title: "El expediente para SUNAFIL, listo cuando lo pidan",
      text: "Elige al trabajador y el periodo: EscudoSST junta inducción, EPP, EMO, capacitaciones e IPERC, te dice qué falta y te deja corregirlo. Compártelo con un enlace que vence.",
      bullets: ["Evidencias por trabajador y periodo", "Lo que falta, con enlace para corregir", "Enlace temporal para el inspector"],
      module: "SUN",
      art: <SunafilMock />,
    },
    {
      eyebrow: "Fotocheck SST con QR",
      title: "En campo se sabe al instante quién está habilitado",
      text: "El fotocheck se habilita solo si el trabajador tiene sus requisitos al día. El supervisor escanea el QR y ve si puede ingresar.",
      bullets: ["Requisitos configurables por tipo de fotocheck", "Verificación pública por QR", "Vencimientos que avisan antes"],
      module: "FOT",
      art: <FotocheckMock />,
    },
    {
      eyebrow: "Reporte sin app",
      title: "Tu equipo reporta por QR o WhatsApp, sin instalar nada",
      text: "Cualquier trabajador reporta un acto o condición subestándar escaneando un QR o escribiendo por WhatsApp. El reporte llega al responsable con foto y ubicación.",
      bullets: ["Sin descargas ni contraseñas", "Foto y ubicación del reporte", "Seguimiento hasta cerrarlo"],
      module: "ACT",
      art: <ReportMock />,
    },
  ];

  return (
    <>
      {/* Héroe: claro y cercano (fondo suave, maqueta del panel y avisos flotantes) */}
      <section className="relative overflow-hidden bg-gradient-to-b from-[#EAF3FC] via-[#F5F9FE] to-white">
        <div className="absolute -right-40 -top-40 h-[30rem] w-[30rem] rounded-full bg-[#1b6fb7]/12 blur-3xl" aria-hidden="true" />
        <div className="absolute -left-24 bottom-0 h-72 w-72 rounded-full bg-[#F4B90F]/15 blur-3xl" aria-hidden="true" />
        <div className="relative mx-auto grid max-w-[1360px] grid-cols-1 items-center gap-12 px-4 py-14 sm:py-20 lg:grid-cols-[1.05fr_1fr] lg:px-8 lg:py-24">
          <div className="space-y-6">
            <p className="inline-flex items-center gap-2 rounded-full bg-white px-3.5 py-1.5 text-xs font-bold uppercase tracking-wider text-[var(--site-action)] shadow-sm ring-1 ring-[var(--site-border)]">
              <Icon name="shield" size={14} /> {sec("hero").eyebrow}
            </p>
            <h1 className="font-display text-[34px] font-bold leading-[1.12] text-[var(--site-navy-title)] sm:text-[50px]">
              {highlightParts(sec("hero").title).map((p, i) =>
                p.hl ? (
                  // Subrayado como fondo de cada línea: si el resaltado pasa a otra línea, cada parte lleva el suyo.
                  <span key={i} className="site-hl text-[var(--site-action)]">
                    {p.t}
                  </span>
                ) : (
                  <span key={i}>{p.t}</span>
                ),
              )}
            </h1>
            <p className="max-w-xl text-[18px] leading-relaxed text-[var(--site-text-2)]">
              {sec("hero").text}
            </p>
            <ul className="grid grid-cols-1 gap-2.5 text-[15px] text-[var(--site-text)] sm:grid-cols-2">
              {["Registros obligatorios ordenados", "Avisos antes de cada vencimiento", "Reportes de tu equipo sin instalar apps", "Datos médicos en una base separada"].map((b) => (
                <li key={b} className="flex items-center gap-2">
                  <span className="grid h-5 w-5 shrink-0 place-items-center rounded-full bg-[#22A35A] text-white">
                    <Icon name="check" size={12} />
                  </span>
                  {b}
                </li>
              ))}
            </ul>
            <div className="flex flex-col gap-3 pt-2 sm:flex-row">
              <a href={contactHref(s, "trial")} data-track="portada-prueba-1" className="site-btn site-btn-primary shadow-[0_10px_24px_-10px_#1b6fb7]">
                Prueba gratis <Icon name="chevron" size={16} />
              </a>
              <a href={contactHref(s, "demo")} data-track="portada-demo-2" className="site-btn site-btn-outline bg-white">
                Agenda una demo
              </a>
            </div>
          </div>
          <div className="relative px-2 sm:px-6">
            <div className="absolute inset-4 -rotate-2 rounded-[28px] bg-[var(--site-navy)]/90 shadow-xl" aria-hidden="true" />
            <div className="site-float relative">
              <div className="rotate-1 transition-transform duration-500 hover:rotate-0">
                <div data-motion="art"><DashboardMock /></div>
              </div>
            </div>
            {/* Avisos flotantes: ejemplos del tipo de alertas que da el sistema */}
            <div className="site-float absolute -left-2 top-6 hidden items-center gap-2.5 rounded-2xl bg-white px-3.5 py-2.5 text-sm shadow-lg ring-1 ring-[var(--site-border)] sm:flex">
              <span className="grid h-8 w-8 place-items-center rounded-xl bg-[#22A35A]/12 text-[#167A42]">
                <Icon name="check" size={16} />
              </span>
              <span>
                <b className="block leading-tight text-[var(--site-navy-title)]">Expediente listo</b>
                <span className="text-xs text-[var(--site-text-2)]">Sin evidencias faltantes</span>
              </span>
            </div>
            <div className="site-float-late absolute -bottom-4 right-0 hidden items-center gap-2.5 rounded-2xl bg-white px-3.5 py-2.5 text-sm shadow-lg ring-1 ring-[var(--site-border)] sm:flex">
              <span className="grid h-8 w-8 place-items-center rounded-xl bg-[#F4B90F]/20 text-[#6b5003]">
                <Icon name="bell" size={16} />
              </span>
              <span>
                <b className="block leading-tight text-[var(--site-navy-title)]">3 vencimientos esta semana</b>
                <span className="text-xs text-[var(--site-text-2)]">Te avisamos antes</span>
              </span>
            </div>
          </div>
        </div>
        <div className="site-stripe h-1.5" aria-hidden="true" />
      </section>

      {/* Problema */}
      {sec("problem").visible && (
      <section id="problema" className="scroll-mt-24 bg-[var(--site-surface)] px-4 py-16 lg:px-8">
        <div className="mx-auto max-w-[1360px] space-y-10">
          <Reveal>
            <SectionTitle eyebrow={sec("problem").eyebrow} title={sec("problem").title} text={sec("problem").text} />
          </Reveal>
          <ul className="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
            {PAINS.map(([icon, before, after], i) => (
              <li key={before}>
                <Reveal delay={i * 90} className="h-full">
                  <div className="site-card site-card-hover flex h-full flex-col overflow-hidden">
                    <div className="flex flex-1 flex-col gap-3 p-5">
                      <span className="grid h-11 w-11 place-items-center rounded-xl bg-[var(--site-red)]/10 text-[var(--site-red)]">
                        <Icon name={icon} size={20} />
                      </span>
                      <p className="text-xs font-bold uppercase tracking-wider text-[var(--site-text-2)]">Hoy</p>
                      <p className="font-semibold text-[var(--site-text)]">{before}</p>
                    </div>
                    <div className="flex items-start gap-2.5 border-t border-[#22A35A]/15 bg-[#22A35A]/8 p-5">
                      <span className="mt-0.5 grid h-6 w-6 shrink-0 place-items-center rounded-full bg-[#22A35A] text-white">
                        <Icon name="check" size={13} />
                      </span>
                      <p className="text-sm font-semibold text-[#14653A]">{after}</p>
                    </div>
                  </div>
                </Reveal>
              </li>
            ))}
          </ul>
        </div>
      </section>

      )}

      {/* Pilares */}
      {sec("pillars").visible && (
      <section id="pilares" className="scroll-mt-24 px-4 py-20 lg:px-8">
        <div className="mx-auto max-w-[1360px] space-y-12">
          <SectionTitle eyebrow={sec("pillars").eyebrow} title={sec("pillars").title} text={sec("pillars").text.replaceAll("{modulos}", String(totalModules))} />
          <div className="grid-cols-1 grid gap-5 sm:grid-cols-2 lg:grid-cols-3">
            {PILLARS.map(([icon, title, text], i) => (
              <article key={title} className="site-card site-card-hover group relative overflow-hidden p-6">
                {/* Número decorativo dibujado por CSS (no es texto del contenido). */}
                <span data-n={`0${i + 1}`} className="absolute right-4 top-3 font-display text-5xl font-bold text-[var(--site-surface)] transition-colors before:content-[attr(data-n)] group-hover:text-[#1b6fb7]/10" aria-hidden="true" />
                <span className="relative grid h-12 w-12 place-items-center rounded-xl bg-gradient-to-br from-[#1b6fb7] to-[#0D3B6E] text-white shadow-md">
                  <Icon name={icon} size={22} />
                </span>
                <h3 className="relative mt-4 font-display text-lg font-bold text-[var(--site-navy-title)]">{title}</h3>
                <p className="relative mt-1.5 text-[15px] leading-relaxed text-[var(--site-text-2)]">{text}</p>
              </article>
            ))}
          </div>
          <p className="text-center">
            <TextLink href="/producto">Ver todos los módulos</TextLink>
          </p>
        </div>
      </section>

      )}

      {/* Pestañas de módulos: al tocar una cambian la imagen y lo que hace */}
      {sec("modules").visible && (
        <section id="modulos" className="scroll-mt-24 px-4 pb-20 lg:px-8">
          <div className="mx-auto max-w-[1200px] space-y-10">
            <SectionTitle eyebrow={sec("modules").eyebrow} title={sec("modules").title} text={sec("modules").text} />
            <ModuleTabs plans={Object.fromEntries(["IPC", "INS", "CAP", "EPP", "ACC"].map((c) => [c, planName(planOf(c))]))} />
          </div>
        </section>
      )}

      {/* Diferenciadores con maqueta */}
      {sec("features").visible && (
      <section id="funciones" className="scroll-mt-24 bg-[var(--site-surface)] px-4 py-20 lg:px-8">
        <div className="mx-auto max-w-[1360px] space-y-24">
          {FEATURES.map((f, i) => {
            const plan = planName(planOf(f.module));
            return (
              <div key={f.module} className={`grid grid-cols-1 items-center gap-10 lg:grid-cols-2 lg:gap-16 [&>*]:min-w-0 ${i % 2 ? "lg:[&>*:first-child]:order-2" : ""}`}>
                <div className="space-y-5">
                  <p className="site-eyebrow">{f.eyebrow}</p>
                  <h2 className="font-display text-[28px] font-bold leading-tight text-[var(--site-navy-title)] sm:text-[34px]">{f.title}</h2>
                  <p className="text-[17px] leading-relaxed text-[var(--site-text-2)]">{f.text}</p>
                  <ul className="space-y-2.5">
                    {f.bullets.map((b) => (
                      <li key={b} className="flex items-center gap-2.5 font-semibold text-[var(--site-text)]">
                        <span className="grid h-6 w-6 place-items-center rounded-full bg-[#22A35A]/15 text-[#187A42]">
                          <Icon name="check" size={13} />
                        </span>
                        {b}
                      </li>
                    ))}
                  </ul>
                  {plan && (
                    <p className="text-sm text-[var(--site-text-2)]">
                      Incluido desde el plan <b className="text-[var(--site-navy)]">{plan}</b>
                    </p>
                  )}
                  <div className="flex flex-col gap-3 sm:flex-row">
                    <a href={contactHref(s, "trial")} data-track="portada-prueba-3" className="site-btn site-btn-primary">
                      Probar gratis
                    </a>
                    <a href={contactHref(s, "demo")} data-track="portada-demo-4" className="site-btn site-btn-outline">
                      Ver demo
                    </a>
                  </div>
                </div>
                <Reveal delay={120}><div data-motion="art">{f.art}</div></Reveal>
              </div>
            );
          })}
        </div>
      </section>

      )}

      {/* Cómo funciona */}
      {sec("how").visible && (
      <section id="como-funciona" className="scroll-mt-24 px-4 py-20 lg:px-8">
        <div className="mx-auto max-w-[1360px] space-y-12">
          <SectionTitle eyebrow={sec("how").eyebrow} title={sec("how").title} />
          <ol className="grid-cols-1 grid gap-5 sm:grid-cols-2 lg:grid-cols-5">
            {STEPS.map(([title, text], i) => (
              <li key={title} className="site-card relative flex flex-col items-center p-5 text-center">
                <span className="absolute -top-3 left-1/2 grid h-7 w-7 -translate-x-1/2 place-items-center rounded-full bg-[var(--site-action)] text-sm font-bold text-white shadow-md">{i + 1}</span>
                <StepArt step={i + 1} />
                <h3 className="mt-2 font-display font-bold text-[var(--site-navy-title)]">{title}</h3>
                <p className="mt-1 text-sm text-[var(--site-text-2)]">{text}</p>
              </li>
            ))}
          </ol>
          <p className="text-center">
            <TextLink href="/como-funciona">Ver el recorrido completo</TextLink>
          </p>
        </div>
      </section>

      )}

      {/* Demostración */}
      {sec("demo").visible && (
      <section id="demostracion" className="scroll-mt-24 px-4 pb-20 lg:px-8">
        <Reveal className="mx-auto max-w-[1360px]">
          <div className="relative grid grid-cols-1 items-center gap-8 overflow-hidden rounded-3xl border border-[var(--site-border)] bg-gradient-to-br from-[#EAF3FC] to-white p-8 shadow-sm sm:p-12 lg:grid-cols-[1fr_1.15fr] lg:gap-12">
            <div className="absolute -right-16 -top-16 h-56 w-56 rounded-full bg-[#F4B90F]/20 blur-2xl" aria-hidden="true" />
            <div className="relative space-y-4">
              <p className="site-eyebrow">{sec("demo").eyebrow}</p>
              <h2 className="font-display text-[28px] font-bold leading-tight text-[var(--site-navy-title)] sm:text-[34px]">{sec("demo").title}</h2>
              <p className="text-[17px] leading-relaxed text-[var(--site-text-2)]">{sec("demo").text}</p>
              <div className="flex flex-col gap-3 pt-1 sm:flex-row">
                <a href={contactHref(s, "demo")} data-track="portada-demo-5" className="site-btn site-btn-primary">
                  Agenda una demo <Icon name="chevron" size={16} />
                </a>
                {s.interactive_demo_url ? (
                  <a href={s.interactive_demo_url} target="_blank" rel="noopener noreferrer" className="site-btn site-btn-outline bg-white">
                    <Icon name="play" size={16} /> Ver la demo ahora
                  </a>
                ) : (
                  <a href={contactHref(s, "trial")} data-track="portada-prueba-6" className="site-btn site-btn-outline bg-white">
                    Probar gratis
                  </a>
                )}
              </div>
              <ul className="space-y-3 pt-3">
                {(
                  [
                    ["clock", "Te escribimos para coordinar el día y la hora"],
                    ["people", "Un asesor te muestra el sistema en vivo"],
                    ["tag", "Te recomendamos el plan según tu empresa"],
                  ] as const
                ).map(([icon, text]) => (
                  <li key={text} className="flex items-center gap-3 rounded-2xl bg-white p-4 text-[15px] font-semibold text-[var(--site-navy-title)] shadow-sm ring-1 ring-[var(--site-border)]">
                    <span className="grid h-10 w-10 shrink-0 place-items-center rounded-xl bg-[var(--site-surface)] text-[var(--site-action)]">
                      <Icon name={icon} size={18} />
                    </span>
                    {text}
                  </li>
                ))}
                {whatsappLink(s) && (
                  <li className="text-sm text-[var(--site-text-2)]">
                    ¿Una duda rápida?{" "}
                    <a href={whatsappLink(s)!} target="_blank" rel="noopener noreferrer" className="font-bold text-[#167A42] hover:underline">
                      Escríbenos por WhatsApp
                    </a>
                  </li>
                )}
              </ul>
            </div>
            <div className="relative min-w-0">
              <DemoVideoPlayer video={homeVideo(s)} />
            </div>
          </div>
        </Reveal>
      </section>

      )}

      {/* Planes */}
      {sec("plans").visible && pricing.plans.length > 0 && (
        <section id="planes" className="scroll-mt-24 bg-[var(--site-surface)] px-4 py-20 lg:px-8">
          <div className="mx-auto max-w-[1360px] space-y-12">
            <SectionTitle eyebrow={sec("plans").eyebrow} title={sec("plans").title} text={sec("plans").text} />
            <PlanCards plans={pricing.plans} s={s} compact />
            <p className="text-center">
              <TextLink href="/planes">Comparar planes módulo por módulo</TextLink>
            </p>
          </div>
        </section>
      )}

      {/* Testimonios (solo los aprobados con permiso del autor o rotulados «Ejemplo») */}
      {sec("testimonials").visible && testimonials.length > 0 && (
        <section id="testimonios" className="scroll-mt-24 px-4 py-20 lg:px-8">
          <div className="mx-auto max-w-[1360px] space-y-10">
            <Reveal>
              <SectionTitle eyebrow={sec("testimonials").eyebrow} title={sec("testimonials").title} />
            </Reveal>
            <Reveal>
              <TestimonialCards items={testimonials.slice(0, 6)} />
            </Reveal>
          </div>
        </section>
      )}

      {/* Reseñas de Google: solo si hay una copia vigente (Sitio web › Reseñas de Google) */}
      {sec("reviews").visible && <ReviewsBlock />}

      {/* Preguntas frecuentes */}
      {sec("faq").visible && faqs.length > 0 && (
        <section id="preguntas-frecuentes" className="scroll-mt-24 bg-[var(--site-surface)] px-4 py-20 lg:px-8">
          <FaqJsonLd faqs={faqs} />
          <div className="mx-auto grid max-w-[1200px] grid-cols-1 gap-10 lg:grid-cols-[1fr_1.6fr]">
            <Reveal className="space-y-4">
              <SectionTitle eyebrow={sec("faq").eyebrow} title={sec("faq").title} center={false} />
              <p className="text-[var(--site-text-2)]">{sec("faq").text}</p>
              <div className="flex flex-col gap-3 sm:flex-row">
                <Link href="/demo?tipo=contacto" className="site-btn site-btn-outline bg-white">
                  Hacer una consulta
                </Link>
                <TextLink href="/preguntas-frecuentes">Ver todas</TextLink>
              </div>
            </Reveal>
            <Reveal>
              <FaqList faqs={faqs.slice(0, 6)} />
            </Reveal>
          </div>
        </section>
      )}

      {/* Sellos */}
      {sec("seals").visible && (
        <section id="sellos" className="scroll-mt-24 px-4 py-14 lg:px-8">
          <div className="mx-auto max-w-[1360px]">
            <TrustSeals />
          </div>
        </section>
      )}

      {posts.length > 0 && (
        <section id="blog" className="scroll-mt-24 px-4 py-14 lg:px-8">
          <div className="mx-auto max-w-[1360px] space-y-6">
            <h2 className="font-display text-2xl font-bold">Del blog</h2>
            <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
              {posts.map((p) => (
                <a key={p.link} href={p.link} target="_blank" rel="noopener" className="space-y-2 rounded-2xl border border-line bg-surface p-5 hover:border-brand">
                  <span className="text-xs text-muted">{p.date ? new Date(p.date).toLocaleDateString("es-PE") : ""}</span>
                  <b className="block leading-snug">{p.title}</b>
                  {p.excerpt && <span className="block text-sm text-muted">{p.excerpt}</span>}
                </a>
              ))}
            </div>
          </div>
        </section>
      )}

      <FinalCta s={s} />
    </>
  );
}
