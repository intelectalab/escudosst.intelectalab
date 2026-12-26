// Inicio del panel de la plataforma: tipos de /internal/home y las frases de cada pendiente.

import { formatPrice } from "@/lib/plans";
import { inWords } from "@/lib/today";

type List<T> = { total: number; items: T[] };
export type SetupItem = { key: "legal_address" | "complaints" | "privacy" | "sales" | "payment" | "email" | "phone" | "whatsapp" | "support" | "price" | "testimonials" | "antivirus" | "captcha"; done: boolean; value: string | null };
export type PlatformHome = {
  setup: SetupItem[];
  requests: List<{ id: string; type: "demo" | "contact" | "quote"; name: string; plan: string | null; headcount: number | null; at: string }> | null;
  payments: List<{ id: string; name: string; at: string }> | null;
  late: List<{ account_id: string; name: string; plan: string; status: string; at: string | null }> | null;
  idle: (List<{ account_id: string; name: string; plan: string; trial: boolean; phone: string | null; days: number | null }> & { after_days: number }) | null;
  trials: List<{ account_id: string; name: string; days: number }> | null;
  month: { active: number; new: number; gone: number } | null;
  tickets: List<{ id: string; topic: string; subject: string; person: string; name: string; at: string }> | null;
  topics: { total: number; top: { topic: string; count: number } | null } | null;
};
export type PlatformTask = { key: string; when: string | null; title: string; text: string | null; action: string; href: string };

/** «Hace 40 minutos», «Hace 2 horas», «Hace 3 días». */
export function waiting(at: string, now: number): string {
  const min = Math.max(0, Math.floor((now - new Date(at).getTime()) / 60_000));
  if (min < 1) return "Ahora mismo";
  if (min < 60) return `Hace ${min === 1 ? "un minuto" : `${min} minutos`}`;
  const h = Math.floor(min / 60);
  if (h < 24) return `Hace ${h === 1 ? "una hora" : `${h} horas`}`;
  const d = Math.floor(h / 24);
  return `Hace ${d === 1 ? "un día" : `${d} días`}`;
}

const SETUP: Record<SetupItem["key"], { icon: string; title: string; href: string; urgent?: true; text: (x: SetupItem) => string }> = {
  legal_address: { urgent: true, icon: "building", title: "Domicilio legal", href: "/plataforma/sitio#legal", text: (x) => x.value ?? "Falta: va en el pie y en el Libro de Reclamaciones" },
  complaints: { urgent: true, icon: "book", title: "Libro de Reclamaciones", href: "/plataforma/sitio#legal", text: (x) => x.value ?? "Falta el responsable y su correo" },
  privacy: { urgent: true, icon: "lock", title: "Correo de privacidad", href: "/plataforma/sitio#contacto", text: (x) => x.value ?? "Falta: ahí piden ver o borrar sus datos" },
  sales: { urgent: true, icon: "inbox", title: "Correo de ventas", href: "/plataforma/sitio#contacto", text: (x) => x.value ?? "Falta: ahí te avisamos cada solicitud" },
  payment: { urgent: true, icon: "wallet", title: "Datos para pagar", href: "/plataforma/sitio/cotizaciones#datos-pago", text: (x) => x.value ?? "Faltan: sin ellos no se envían cotizaciones" },
  phone: { urgent: true, icon: "phone", title: "Teléfono", href: "/plataforma/sitio#contacto", text: (x) => x.value ?? "Falta: va al pie del sitio" },
  email: { urgent: true, icon: "mail", title: "Correo de contacto", href: "/plataforma/sitio#contacto", text: (x) => x.value ?? "Falta: va al pie del sitio" },
  whatsapp: { icon: "chat", title: "WhatsApp de ventas", href: "/plataforma/sitio#whatsapp", text: (x) => x.value ?? "Falta: activa el botón del sitio" },
  support: { icon: "help", title: "Correo de soporte", href: "/plataforma/sitio#contacto", text: (x) => x.value ?? "Falta: va al pie, para clientes" },
  price: {
    icon: "receipt", title: "Precio de Consultora", href: "/plataforma/planes#plan-consultora",
    text: (x) => (x.value === null ? "Falta ponerlo" : `${formatPrice(x.value)}${x.done ? "" : ": revísalo y guarda el plan"}`),
  },
  testimonials: {
    icon: "star", title: "Testimonios", href: "/plataforma/sitio/contenido?tab=testimonials",
    text: (x) => (!x.done ? "Falta publicar uno real" : x.value === "1" ? "Uno publicado" : `${x.value} publicados`),
  },
  antivirus: { icon: "shield", title: "Antivirus", href: "/plataforma/proveedores#proveedor-antivirus", text: (x) => (x.done ? "Encendido" : "Apagado") },
  captcha: { icon: "bot", title: "Captcha", href: "/plataforma/proveedores#proveedor-captcha", text: (x) => (x.done ? "Encendido" : "Apagado: frena robots en los formularios") },
};

/** Tarjetas de lo que falta para salir en vivo: primero lo pendiente. */
export const setupCards = (items: SetupItem[]) =>
  items.map((x) => ({ key: x.key, done: x.done, icon: SETUP[x.key].icon, title: SETUP[x.key].title, href: SETUP[x.key].href, urgent: !!SETUP[x.key].urgent, text: SETUP[x.key].text(x) })).sort((a, b) => Number(a.done) - Number(b.done));

/** Primero quien quiere pagar o contratar, luego quien se atrasó o podría irse. */
export function platformTasks(d: PlatformHome, support: boolean, now: number): PlatformTask[] {
  const out: PlatformTask[] = [];
  for (const p of d.payments?.items ?? []) out.push({ key: `p-${p.id}`, when: waiting(p.at, now), title: `${p.name} envió su constancia de pago`, text: "Confírmalo para que reciba su acceso.", action: "Revisar el pago", href: `/plataforma/sitio/cotizaciones/${p.id}` });
  for (const r of d.requests?.items ?? []) {
    const size = r.headcount ? `Tiene ${r.headcount} trabajadores.` : null;
    out.push({ key: `r-${r.id}`, when: waiting(r.at, now), text: size,
      title: r.type === "quote" ? (r.plan ? `${r.name} quiere el plan ${r.plan}` : `${r.name} pidió una cotización`) : r.type === "demo" ? `${r.name} quiere ver una demostración` : `${r.name} escribió desde el sitio web`,
      action: r.type === "quote" && !support ? "Preparar cotización" : "Ver la solicitud", href: r.type === "quote" && !support ? `/plataforma/sitio/cotizaciones/nueva?solicitud=${r.id}` : "/plataforma/sitio/solicitudes" });
  }
  if (support) return out;
  if (d.tickets && d.tickets.total > 0) out.push({ key: "tickets", when: waiting(d.tickets.items[0].at, now), title: d.tickets.total === 1 ? "Una empresa espera respuesta a su consulta" : `${d.tickets.total} consultas de empresas esperan respuesta`, text: `La que más espera: ${d.tickets.items[0].name}.`, action: "Ver las consultas", href: "/plataforma/consultas" });
  for (const x of d.late?.items ?? []) out.push({ key: `l-${x.account_id}-${x.name}`, when: null, title: `El pago de ${x.name} está atrasado`, text: `Plan ${x.plan}. ${x.status === "read_only" ? "Su cuenta ya está en solo lectura." : "Su cuenta sigue funcionando por ahora."}`, action: "Ver la cuenta", href: `/plataforma/cuentas/${x.account_id}` });
  for (const x of d.idle?.items ?? []) out.push({ key: `i-${x.account_id}-${x.name}`, when: null, title: x.days === null ? `${x.name} todavía no ha entrado al sistema` : `${x.name} no entra hace ${x.days} días`, text: `${x.trial ? "Está en su prueba gratis" : `Tiene el plan ${x.plan}`}.${x.phone ? ` Teléfono: ${x.phone}.` : ""}`, action: "Ver la cuenta", href: `/plataforma/cuentas/${x.account_id}` });
  return out;
}

export function platformHeadline(first: string, d: PlatformHome | null, support: boolean, now: number): { title: string; text: string | null } {
  if (!d) return { title: `Hola, ${first}`, text: null };
  if (support) {
    const t = d.tickets;
    if (!t || t.total === 0) return { title: `Hola, ${first}. Nadie espera ayuda ahora`, text: null };
    const p = t.items[0];
    return { title: `${first}, ${t.total === 1 ? "una persona espera" : `${inWords(t.total)} personas esperan`} ayuda`, text: `${t.total === 1 ? "Es" : "La que más espera es"} ${p.person}, desde ${waiting(p.at, now).toLowerCase().replace("ahora mismo", "ahora")}.` };
  }
  const n = (d.requests?.total ?? 0) + (d.payments?.total ?? 0);
  const idle = d.idle?.total ?? 0;
  const text = idle === 0 ? null : idle === 1 ? "Una empresa dejó de entrar y podría irse." : `${idle} empresas no entran hace días y podrían irse.`;
  if (n === 0) return { title: `Hola, ${first}. Ninguna solicitud espera tu respuesta`, text };
  return { title: `${first}, ${n === 1 ? "una solicitud espera" : `${inWords(n)} solicitudes esperan`} tu respuesta`, text };
}
