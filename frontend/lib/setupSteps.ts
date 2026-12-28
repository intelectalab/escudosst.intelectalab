// Primeros pasos de la plataforma (Panel › Inicio): textos de cada paso y a dónde lleva «Ir ahora».
// El servidor solo dice qué está y qué falta (App\Modules\SUS\Services\SetupSteps); nunca envía lo guardado.

export type SetupStep = { key: string; optional: boolean; done: boolean; auto: boolean; marked_by: string | null; marked_at: string | null; missing: string[] };
export type SetupView = SetupStep & { title: string; why: string; href: string };

const SITE = "/plataforma/sitio";

const TEXT: Record<string, { title: string; why: string; href: string }> = {
  contact: { title: "Escribe los correos y el teléfono de contacto", why: "Ahí te avisamos cada solicitud del sitio y las fallas del sistema.", href: `${SITE}#contact_email` },
  support: { title: "Escribe el correo de soporte", why: "Los clientes lo ven en el pie del sitio para pedir ayuda.", href: `${SITE}#support_email` },
  legal_data: { title: "Completa el domicilio legal y el responsable de reclamos", why: "Van en el pie y en el Libro de Reclamaciones, que tiene plazo legal.", href: `${SITE}#legal_address` },
  payment: { title: "Escribe cómo pagan las empresas", why: "Sin estos datos no se pueden enviar cotizaciones.", href: `${SITE}/cotizaciones#datos-pago` },
  prices: { title: "Revisa los precios de los planes", why: "Se muestran en el sitio y se usan en las cotizaciones. Al guardar un plan, su precio queda confirmado.", href: "/plataforma/planes#planes-empresa" },
  legal_texts: { title: "Publica los textos legales", why: "Términos, privacidad y cookies reemplazan a los textos de prueba.", href: `${SITE}/politicas` },
  mail: { title: "Conecta el servidor de correo", why: "Por ahí salen las invitaciones, los códigos y los avisos.", href: "/plataforma/proveedores#proveedor-email" },
  team: { title: "Invita a otra persona al equipo", why: "Si pierdes el acceso, alguien más puede entrar al panel.", href: "/plataforma/equipo?invitar=1" },
  privacy: { title: "Escribe el correo de privacidad", why: "El sistema guarda datos de salud: ahí las personas piden ver, corregir o borrar los suyos.", href: `${SITE}#privacy_email` },
  mfa: { title: "Activa la verificación en dos pasos en todo el equipo", why: "Con datos de salud de por medio, una contraseña robada no debe bastar para entrar.", href: "/plataforma/equipo#personas" },
  remote_backup: { title: "Guarda las copias fuera del servidor", why: "Si el servidor se pierde, los registros médicos se recuperan desde otro lugar.", href: "/plataforma/proveedores#proveedor-backups" },
  restore_test: { title: "Prueba que las copias se pueden recuperar", why: "Incluye la base médica. Una copia que no abre no sirve.", href: "/plataforma/salud#restauracion" },
  sat_form: { title: "Revisa el formulario de accidentes del Ministerio", why: "Si salió una norma nueva, la ficha de las empresas debe cambiar.", href: "/plataforma/catalogos?tab=satforms" },
  whatsapp: { title: "WhatsApp de ventas", why: "Pone un botón verde en el sitio para que los visitantes te escriban por WhatsApp.", href: `${SITE}#whatsapp_number` },
  calendar: { title: "Google o Microsoft", why: "Cada demo que pidan en el sitio entra a tu calendario con su enlace de videollamada.", href: "/plataforma/proveedores#proveedor-google" },
  ai: { title: "Asistente IA", why: "Ayuda cuando la biblioteca no tiene la respuesta. Tiene costo por uso.", href: "/plataforma/proveedores#proveedor-ai" },
  testimonials: { title: "Testimonios", why: "Publica la opinión real de un cliente, con su autorización.", href: `${SITE}/contenido?tab=testimonials` },
  captcha: { title: "Captcha", why: "Frena robots en los formularios del sitio.", href: "/plataforma/proveedores#proveedor-captcha" },
  antivirus: { title: "Antivirus", why: "Revisa cada archivo que se sube.", href: "/plataforma/proveedores#proveedor-antivirus" },
};

/** Cuando falta solo una parte, el botón lleva directo a esa casilla. */
const FIELD: Record<string, string> = {
  "correo de contacto": `${SITE}#contact_email`,
  "correo de ventas": `${SITE}#sales_email`,
  teléfono: `${SITE}#contact_phone`,
  "domicilio legal": `${SITE}#legal_address`,
  "nombre y correo del responsable de reclamos": `${SITE}#complaints_officer_name`,
};

export function setupView(steps: SetupStep[]) {
  const all: SetupView[] = steps.filter((s) => TEXT[s.key]).map((s) => ({ ...s, ...TEXT[s.key], href: FIELD[s.missing[0]] ?? TEXT[s.key].href }));
  const main = all.filter((s) => !s.optional);
  return {
    total: main.length,
    done: main.filter((s) => s.done).length,
    pending: main.filter((s) => !s.done),
    ready: main.filter((s) => s.done),
    optional: [...all.filter((s) => s.optional && !s.done), ...all.filter((s) => s.optional && s.done)],
  };
}

/** «Falta: correo de ventas y teléfono.» */
export function missingText(list: string[]): string | null {
  if (list.length === 0) return null;
  return `Falta: ${list.length === 1 ? list[0] : `${list.slice(0, -1).join(", ")} y ${list[list.length - 1]}`}.`;
}
