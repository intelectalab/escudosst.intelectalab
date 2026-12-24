// SCR-WEB-01 · Portada del sitio público: fotos de trabajo, pantallas reales del sistema y pocos adornos.
// Los textos, las secciones visibles, los planes, las preguntas y el video se administran en el panel «Sitio web».

import type { Metadata } from "next";
import Link from "next/link";
import { FaqJsonLd, TestimonialCards } from "@/components/site/FaqTestimonials";
import { LandingVideo } from "@/components/site/LandingVideo";
import { ReviewsBlock } from "@/components/site/ReviewsBlock";
import { contactHref, getBlogPosts, getFaqs, getHome, getModules, getPricing, getSite, getTestimonials, homeVideo, soles, whatsappLink } from "@/lib/site";
import { homeSection, type HomeKey } from "@/lib/home";

export const metadata: Metadata = {
  title: "EscudoSST · Cumple la Ley 29783 y llega preparado a SUNAFIL",
  description: "Gestión de seguridad y salud en el trabajo para empresas peruanas: IPERC, inspecciones, capacitaciones, EPP, accidentes y el expediente para SUNAFIL en un solo lugar.",
};

const SEALS = ["Pensado para la Ley 29783", "Datos personales según la Ley 29733", "Datos cifrados en la nube", "Soporte desde Perú"];

const PAINS = [
  ["Registros obligatorios armados a mano y siempre incompletos", "Los registros se llenan solos con lo que ya registras"],
  ["Vencimientos de EMO, SCTR, EPP y capacitaciones que se pasan", "Te avisamos antes de que venza cada uno"],
  ["Trabajadores que no reportan porque no quieren instalar otra app", "Reportan escaneando un QR, sin instalar nada"],
  ["Días juntando evidencias cuando llega la inspección", "El expediente por trabajador se arma en minutos"],
];

const PILLARS = [
  ["Planificar", "Línea base, política, requisitos legales, plan y programa anual, IPERC y comité."],
  ["Operar en campo", "Inspecciones, actos y condiciones, charlas de 5 minutos, ATS, PETAR, EPP y emergencias."],
  ["Personas y salud", "Capacitaciones con certificados verificables, fotocheck con QR, EMO y aptitud en una base médica separada."],
  ["Eventos y mejora", "Accidentes, investigación, acciones correctivas, auditorías, estadísticas y los registros obligatorios."],
  ["Contratistas", "Acreditación, SCTR vigente e ingreso a obra o planta con QR."],
  ["Demostrar cumplimiento", "Modo Inspección SUNAFIL: el expediente por trabajador y periodo se arma solo."],
];

const SECTORS = [
  { name: "Minería", img: "mina", alt: "Trabajadora con casco rojo frente a un tajo abierto", wide: true },
  { name: "Construcción", img: "obra2", alt: "Supervisor y trabajador conversan en una obra", wide: false },
  { name: "Agroindustria", img: "campo", alt: "Trabajador agrícola carga una jaba en el campo", wide: false },
  { name: "Manufactura", img: "planta", alt: "Ingeniera revisa datos en una laptop dentro de una planta", wide: true },
];

const STEPS = [
  ["Regístrate con tu RUC", "Crea tu cuenta con los datos de tu empresa en pocos pasos."],
  ["Conoce tu punto de partida", "La línea base te dice qué cumples hoy y qué te falta."],
  ["Configura tu empresa", "Sedes, áreas, puestos y trabajadores; o carga tu Excel."],
  ["Opera el día a día", "Inspecciones, capacitaciones y reportes desde la web o el celular."],
  ["Llega preparado", "Genera el expediente de SUNAFIL cuando lo necesites."],
];

const WRAP = "mx-auto max-w-[1360px] px-4 lg:px-8";
const H2 = "text-balance font-display text-[30px] font-semibold leading-[1.15] tracking-[-0.02em] text-[var(--site-navy-title)] sm:text-[42px]";
const TXT = "text-[17px] leading-relaxed text-[#4c5664]";
const LINK = "font-bold text-[var(--site-action)] underline underline-offset-[5px] hover:text-[var(--site-action-hover)]";
const HEAD = "grid items-end gap-x-16 gap-y-4 lg:grid-cols-2";
const LINE = "border-[#c8d2dd]";
const img = (name: string) => `/sitio/${name}.jpg`;

/** Foto o captura propia, guardada en /public/sitio. */
function Photo({ name, alt, className, eager = false }: { name: string; alt: string; className: string; eager?: boolean }) {
  // eslint-disable-next-line @next/next/no-img-element -- archivos fijos ya optimizados
  return <img src={img(name)} alt={alt} loading={eager ? "eager" : "lazy"} fetchPriority={eager ? "high" : undefined} className={className} />;
}

export default async function HomePage() {
  const [site, pricing, modules, faqs, allTestimonials, home, posts] = await Promise.all([getSite(), getPricing(), getModules(), getFaqs(), getTestimonials(), getHome(), getBlogPosts()]);
  const s = site.settings;
  const totalModules = String(modules.filter((m) => !m.is_addon).length || 52);
  // Textos y secciones visibles según Sitio web › Portada (lo no cambiado es el texto de fábrica). El título ya no lleva
  // una parte resaltada: si el dueño guardó asteriscos, se quitan.
  const sec = (k: HomeKey) => {
    const x = homeSection(home.sections, k);
    const fill = (t: string) => t.replaceAll("*", "").replaceAll("{modulos}", totalModules);
    return { visible: x.visible, title: fill(x.title), text: fill(x.text) };
  };
  const planFrom = (code: string) => pricing.plans.find((p) => p.code === modules.find((m) => m.code === code)?.from_plan)?.name;
  // Los testimonios de ejemplo no se publican en la portada: solo opiniones reales y aprobadas.
  const testimonials = allTestimonials.filter((t) => !t.is_example);
  const trial = contactHref(s, "trial");
  const demo = contactHref(s, "demo");
  const wa = whatsappLink(s);

  return (
    <>
      {/* Inicio */}
      <section className="grid bg-white lg:grid-cols-2">
        <div className="flex lg:justify-end">
          <div className="flex w-full max-w-[680px] flex-col justify-center gap-6 px-4 py-14 lg:py-20 lg:pl-8 lg:pr-14">
            <h1 className="text-balance font-display text-[38px] font-semibold leading-[1.1] tracking-[-0.025em] text-[var(--site-navy-title)] sm:text-[54px]">{sec("hero").title}</h1>
            <p className="max-w-[500px] text-[19px] leading-relaxed text-[#4c5664]">{sec("hero").text}</p>
            <div className="flex flex-wrap items-center gap-x-7 gap-y-3 pt-1">
              <a href={demo} data-track="portada-demo-2" className="site-btn site-btn-primary min-h-[54px] px-7">Agenda una demo</a>
              <a href={trial} data-track="portada-prueba-1" className="py-2 font-bold text-[var(--site-navy)] underline underline-offset-[5px]">Pruébalo gratis con tu RUC</a>
            </div>
          </div>
        </div>
        <div className="relative min-h-[300px] lg:min-h-[640px]">
          <Photo name="obra" alt="Dos trabajadores con casco y chaleco revisan un registro en obra" eager className="absolute inset-0 h-full w-full object-cover object-[55%_40%]" />
        </div>
      </section>

      {sec("seals").visible && (
        <section id="sellos" aria-label="Garantías" className="bg-[var(--site-navy)] text-white">
          <ul className={`${WRAP} grid gap-x-8 gap-y-3 py-6 text-base sm:grid-cols-2 lg:grid-cols-4`}>
            {SEALS.map((t) => <li key={t}>{t}</li>)}
          </ul>
        </section>
      )}

      {/* Video */}
      {sec("demo").visible && (
        <section id="demostracion" className="scroll-mt-24 bg-white py-16 lg:py-[104px]">
          <div className={`${WRAP} space-y-10`}>
            <div className={HEAD}>
              <h2 className={H2}>{sec("demo").title}</h2>
              <div className="max-w-[520px] space-y-2">
                <p className={TXT}>{sec("demo").text}</p>
                {s.interactive_demo_url && <p><a href={s.interactive_demo_url} target="_blank" rel="noopener noreferrer" className={LINK}>Probar la demo por tu cuenta</a></p>}
                {wa && <p><a href={wa} target="_blank" rel="noopener noreferrer" className={LINK}>Escríbenos por WhatsApp</a></p>}
              </div>
            </div>
            <LandingVideo video={homeVideo(s)} />
          </div>
        </section>
      )}

      {/* Problema */}
      {sec("problem").visible && (
        <section id="problema" className="scroll-mt-24 bg-[var(--site-bg)] py-16 lg:py-[104px]">
          <div className={WRAP}>
            <h2 className={`${H2} max-w-[760px]`}>{sec("problem").title}</h2>
            {sec("problem").text && <p className={`${TXT} mt-4 max-w-[640px]`}>{sec("problem").text}</p>}
            <div className="mt-10 hidden grid-cols-2 gap-x-16 pb-3.5 font-bold md:grid" aria-hidden="true">
              <p className="text-[#4c5664]">Hoy</p>
              <p className="text-[var(--site-navy)]">Con EscudoSST</p>
            </div>
            <dl className="mt-8 border-b border-[#bcc8d5] md:mt-0">
              {PAINS.map(([before, after]) => (
                <div key={before} className="grid gap-x-16 gap-y-2 border-t border-[#bcc8d5] py-6 md:grid-cols-2">
                  <dt className={TXT}>{before}</dt>
                  <dd className="text-[17px] font-bold leading-relaxed text-[var(--site-navy-title)]">{after}</dd>
                </div>
              ))}
            </dl>
          </div>
        </section>
      )}

      {/* Producto */}
      {sec("pillars").visible && (
        <section id="pilares" className="scroll-mt-24 bg-white py-16 lg:py-[104px]">
          <div className={`${WRAP} space-y-12`}>
            <div className={HEAD}>
              <h2 className={H2}>{sec("pillars").title}</h2>
              <p className={`${TXT} max-w-[520px]`}>{sec("pillars").text}</p>
            </div>
            <Photo
              name="app-inicio"
              alt="Inicio de EscudoSST: lo que depende de la persona hoy, sus accesos y el avance del programa anual"
              className={`h-[340px] w-full rounded-md border ${LINE} object-cover object-[32%_0] md:h-auto`}
            />
            <dl className="grid gap-x-14 gap-y-10 md:grid-cols-2 lg:grid-cols-3">
              {PILLARS.map(([title, text]) => (
                <div key={title}>
                  <dt className="pb-2 font-display text-[21px] font-semibold text-[var(--site-navy-title)]">{title}</dt>
                  <dd className={TXT}>{text}</dd>
                </div>
              ))}
            </dl>
            <p><Link href="/producto" className={LINK}>Ver todos los módulos</Link></p>
          </div>
        </section>
      )}

      {/* Módulo por módulo */}
      {sec("modules").visible && (
        <section id="modulos" className="scroll-mt-24 bg-white pb-16 lg:pb-[104px]">
          <div className={WRAP}>
            <div className={`border-t ${LINE} pt-12`}>
              <h2 className="font-display text-[26px] font-semibold text-[var(--site-navy-title)]">{sec("modules").title}</h2>
              <p className={`${TXT} mt-2`}>{sec("modules").text}</p>
              <ul className={`mt-6 border-b ${LINE}`}>
                {["IPC", "INS", "CAP", "EPP", "ACC"].map((c) => modules.find((m) => m.code === c)).filter((m) => !!m).map((m) => (
                  <li key={m.code} className={`grid gap-x-10 gap-y-1 border-t ${LINE} py-5 md:grid-cols-[1fr_1.6fr_auto]`}>
                    <b className="text-[var(--site-navy-title)]">{m.name}</b>
                    <span className="text-[#4c5664]">{m.solves}</span>
                    {planFrom(m.code) && <span className="text-[#4c5664]">Desde el plan {planFrom(m.code)}</span>}
                  </li>
                ))}
              </ul>
            </div>
          </div>
        </section>
      )}

      {/* Lo que lo distingue */}
      {sec("features").visible && (
        <>
          <section id="funciones" className="scroll-mt-24 bg-[var(--site-navy)] py-16 text-white lg:py-[104px]">
            <div className={`${WRAP} grid items-center gap-12 lg:grid-cols-[1fr_1.9fr] lg:gap-16`}>
              <div className="space-y-5 text-[17px] leading-relaxed text-[#dbe6f2]">
                <h2 className="text-balance font-display text-[30px] font-semibold leading-[1.15] tracking-[-0.02em] text-white sm:text-[40px]">El expediente para SUNAFIL, listo cuando lo pidan</h2>
                <p>Elige al trabajador y el periodo. EscudoSST junta inducción, EPP, EMO, capacitaciones e IPERC, te dice qué falta y te deja corregirlo.</p>
                <p>Al inspector le compartes un enlace temporal, que vence.</p>
                {planFrom("SUN") && <p className="text-base">Incluido desde el plan {planFrom("SUN")}.</p>}
                <p><a href={demo} data-track="portada-demo-4" className="font-bold text-[var(--site-amber)] underline underline-offset-[5px]">Pide que te lo mostremos</a></p>
              </div>
              <Photo name="app-sunafil" alt="Autodiagnóstico frente a una inspección: puntaje de 86 sobre 100 y lista de brechas por cerrar" className="h-[320px] w-full rounded-md object-cover object-left-top sm:h-auto" />
            </div>
          </section>

          <section className="bg-white py-16 lg:py-[104px]">
            <div className={`${WRAP} grid items-center gap-14 lg:grid-cols-2 lg:gap-[72px]`}>
              <div className="relative flex min-h-[620px] items-end justify-center overflow-hidden rounded-md bg-[var(--site-navy)]">
                <Photo name="almacen" alt="Trabajadores caminan por los pasillos de un almacén" className="absolute inset-0 h-full w-full object-cover object-[40%_50%]" />
                <Photo name="app-reportar" alt="Pantalla del celular para reportar una condición insegura con foto" className="relative h-[540px] w-[270px] rounded-t-[30px] border-[9px] border-b-0 border-[var(--site-navy-title)] bg-white object-cover object-top" />
              </div>
              <div className="space-y-11">
                <div className="space-y-4">
                  <h2 className={H2}>Tu equipo reporta por QR o WhatsApp, sin instalar nada</h2>
                  <p className={TXT}>Cualquier trabajador reporta un acto o condición subestándar escaneando un QR o escribiendo por WhatsApp. El reporte llega al responsable con foto y ubicación, y se sigue hasta cerrarlo.</p>
                </div>
                <div className={`space-y-3 border-t ${LINE} pt-9`}>
                  <h3 className="font-display text-[25px] font-semibold leading-tight text-[var(--site-navy-title)]">En la puerta se sabe quién está habilitado</h3>
                  <p className={TXT}>El fotocheck se habilita solo si el trabajador tiene sus requisitos al día. El supervisor escanea el QR y ve si puede ingresar.</p>
                  {planFrom("FOT") && <p className="text-base text-[#4c5664]">Fotocheck SST incluido desde el plan {planFrom("FOT")}.</p>}
                </div>
              </div>
            </div>
          </section>
        </>
      )}

      {/* Sectores */}
      <section id="sectores" className="scroll-mt-24 bg-[var(--site-bg)] py-16 lg:py-[104px]">
        <div className={`${WRAP} space-y-11`}>
          <h2 className={`${H2} max-w-[720px]`}>Para el trabajo de tu sector, con sus propios riesgos</h2>
          <div className="grid gap-x-6 gap-y-8 md:grid-cols-5">
            {SECTORS.map((x) => (
              <figure key={x.name} className={x.wide ? "md:col-span-3" : "md:col-span-2"}>
                <Photo name={x.img} alt={x.alt} className="h-[270px] w-full rounded object-cover md:h-[400px]" />
                <figcaption className="pt-3.5 font-display text-xl font-medium text-[var(--site-navy-title)]">{x.name}</figcaption>
              </figure>
            ))}
          </div>
          <p className={TXT}>También para retail, oficinas y clínicas. <Link href="/sectores" className={LINK}>Ver todos los sectores</Link></p>
        </div>
      </section>

      {/* Cómo se empieza */}
      {sec("how").visible && (
        <section id="como-funciona" className="scroll-mt-24 bg-white py-16 lg:py-[104px]">
          <div className={`${WRAP} grid gap-x-[72px] gap-y-10 lg:grid-cols-[1fr_1.7fr]`}>
            <div className="space-y-4">
              <h2 className={H2}>{sec("how").title}</h2>
              <p className={`${TXT} max-w-[380px]`}>Si prefieres verlo antes, un asesor te muestra el sistema en vivo y te recomienda el plan según tu empresa.</p>
              <p className="flex flex-wrap gap-x-7 gap-y-2">
                <a href={demo} data-track="portada-demo-5" className={LINK}>Coordinar una demo</a>
                <Link href="/como-funciona" className={LINK}>Ver el recorrido completo</Link>
              </p>
            </div>
            <ol className={`border-b ${LINE}`}>
              {STEPS.map(([title, text], i) => (
                <li key={title} className={`flex gap-7 border-t ${LINE} py-6`}>
                  <span className="w-8 shrink-0 font-display text-2xl font-medium text-[var(--site-action)]" aria-hidden="true">{i + 1}</span>
                  <div>
                    <h3 className="font-display text-[21px] font-semibold text-[var(--site-navy-title)]">{title}</h3>
                    <p className={`${TXT} pt-1`}>{text}</p>
                  </div>
                </li>
              ))}
            </ol>
          </div>
        </section>
      )}

      {/* Planes: nombres, precios y módulos salen de Sitio web › Planes y precios */}
      {sec("plans").visible && pricing.plans.length > 0 && (
        <section id="planes" className="scroll-mt-24 bg-[var(--site-bg)] py-16 lg:py-[104px]">
          <div className={`${WRAP} space-y-11`}>
            <div className={HEAD}>
              <h2 className={H2}>{sec("plans").title}</h2>
              <p className={`${TXT} max-w-[520px]`}>{sec("plans").text}</p>
            </div>
            <div className={`grid overflow-hidden rounded-md border ${LINE} bg-white sm:grid-cols-2 xl:auto-cols-fr xl:grid-flow-col xl:grid-cols-none`}>
              {pricing.plans.map((p) => {
                const best = p.code === "P";
                const soft = best ? "text-[#dbe6f2]" : "text-[#4c5664]";
                return (
                  <article key={p.code} className={`flex flex-col gap-3.5 border-b border-r px-7 py-9 ${best ? "border-[var(--site-navy)] bg-[var(--site-navy)] text-white" : "border-[#dfe5ec] text-[var(--site-navy-title)]"}`}>
                    <h3 className="flex flex-wrap items-center justify-between gap-2 font-display text-[22px] font-semibold">
                      {p.name}
                      {best && <span className="font-sans text-sm font-bold text-[var(--site-amber)]">Recomendado</span>}
                    </h3>
                    <p className="font-display text-[32px] font-semibold leading-tight">
                      {p.price ? soles(Number(p.price)) : (p.price_label ?? "Solicitar cotización")}
                      {p.price && <span className={`inline-block pl-2 font-sans text-base font-normal ${soft}`}>al mes{p.code === "K" ? " por empresa" : ""}</span>}
                    </p>
                    <p className={`flex-1 text-[17px] leading-relaxed ${soft}`}>{p.description}</p>
                    <p className="text-[17px] font-bold">{p.code === "K" ? "Varias empresas en una cuenta" : `${p.modules_count} módulos`}</p>
                    <a
                      href={`/demo?tipo=cotizacion&plan=${p.code}`}
                      data-track={`portada-plan-${p.code.toLowerCase()}`}
                      className={`rounded border px-4 py-3 text-center font-bold ${best ? "border-white bg-white text-[var(--site-navy)]" : "border-[var(--site-action)] text-[var(--site-action)] hover:bg-[var(--site-surface)]"}`}
                    >
                      Contratar {p.name}
                    </a>
                  </article>
                );
              })}
            </div>
            <p><Link href="/planes" className={LINK}>Comparar los planes módulo por módulo</Link></p>
          </div>
        </section>
      )}

      {/* Testimonios reales y aprobados */}
      {sec("testimonials").visible && testimonials.length > 0 && (
        <section id="testimonios" className="scroll-mt-24 bg-white py-16 lg:py-[104px]">
          <div className={`${WRAP} space-y-10`}>
            <h2 className={H2}>{sec("testimonials").title}</h2>
            <TestimonialCards items={testimonials.slice(0, 6)} />
          </div>
        </section>
      )}

      {sec("reviews").visible && <ReviewsBlock />}

      {/* Preguntas frecuentes */}
      {sec("faq").visible && faqs.length > 0 && (
        <section id="preguntas-frecuentes" className="scroll-mt-24 bg-white py-16 lg:py-[104px]">
          <FaqJsonLd faqs={faqs} />
          <div className={`${WRAP} grid gap-x-[72px] gap-y-8 lg:grid-cols-[1fr_1.7fr]`}>
            <div className="space-y-4">
              <h2 className={H2}>{sec("faq").title}</h2>
              <p className={TXT}>{sec("faq").text}</p>
              <p className="flex flex-wrap gap-x-7 gap-y-2">
                <Link href="/demo?tipo=contacto" className={LINK}>Hacer una consulta</Link>
                <Link href="/preguntas-frecuentes" className={LINK}>Ver todas</Link>
              </p>
            </div>
            <div className={`border-b ${LINE}`}>
              {faqs.slice(0, 6).map((f, i) => (
                <details key={f.question} open={i === 0} className={`group border-t ${LINE} py-5`}>
                  <summary className="flex cursor-pointer list-none justify-between gap-6 text-[19px] font-bold text-[var(--site-navy-title)] [&::-webkit-details-marker]:hidden">
                    {f.question}
                    <span aria-hidden="true" className="text-[26px] font-normal leading-7 text-[var(--site-action)] transition-transform group-open:rotate-45">+</span>
                  </summary>
                  <p className={`${TXT} max-w-[680px] whitespace-pre-line pt-3`}>{f.answer}</p>
                </details>
              ))}
            </div>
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

      {/* Cierre */}
      <section className="grid bg-[var(--site-navy)] text-white lg:grid-cols-2">
        <Photo name="calle" alt="Trabajador con casco azul, de espaldas, en la calle" className="h-[300px] w-full object-cover object-[50%_35%] lg:h-[480px]" />
        <div className="flex max-w-[640px] flex-col justify-center gap-5 px-4 py-14 sm:px-6 lg:px-14">
          <h2 className="text-balance font-display text-[30px] font-semibold leading-[1.15] tracking-[-0.02em] sm:text-[42px]">Deja el Excel y el papel. Ordena tu SST en un solo lugar.</h2>
          <p className="max-w-[460px] text-[17px] leading-relaxed text-[#dbe6f2]">Regístrate con tu RUC y empieza con tu línea base. Te acompañamos en el camino.</p>
          <div className="flex flex-wrap items-center gap-x-7 gap-y-3 pt-1">
            <a href={demo} data-track="cta-final-demo" className="site-btn min-h-[54px] bg-[var(--site-amber)] px-7 text-[var(--site-navy-title)] hover:brightness-95">Agenda una demo</a>
            <a href={trial} data-track="cta-final-prueba" className="py-2 font-bold underline underline-offset-[5px]">Prueba gratis</a>
          </div>
        </div>
      </section>
    </>
  );
}
