// Inicio de cada persona (M-DSH SCR-DSH-01): convierte las alertas del tablero en tareas con palabras de todos los días y
// ofrece, según el rol, lo que más hace. Aquí solo hay textos y orden: los datos llegan de /dsh/overview, /dsh/home y /fir/pending.

export type TodayTask = { key: string; tone: "bad" | "amber" | "plain"; when?: string; title: string; text: string; action: string; href: string };

type Phrase = { one: string; many: (n: number) => string; text: string; action: string; actionMany?: string; rank: number };

/** Clave = tabla de los registros de la alerta (y su texto, cuando una tabla tiene dos alertas). */
const PHRASES: Record<string, Phrase> = {
  event_notifications: {
    rank: 1, action: "Completar el aviso",
    one: "Falta avisar un accidente a la autoridad", many: (n) => `Falta avisar ${n} accidentes a la autoridad`, text: "El plazo ya venció. Regístralo cuanto antes.",
  },
  sctr_policies: {
    rank: 2, action: "Ver las pólizas",
    one: "Venció un seguro de trabajo de riesgo (SCTR)", many: (n) => `Vencieron ${n} seguros de trabajo de riesgo (SCTR)`, text: "Sin seguro vigente, esas personas no deberían hacer trabajos de alto riesgo.",
  },
  electronic_mailboxes: {
    rank: 2, action: "Registrar la revisión",
    one: "Nadie revisó las casillas electrónicas el último día hábil", many: () => "Hay días hábiles sin revisar las casillas electrónicas", text: "Lo que llega ahí cuenta como notificado ese mismo día: puede haber plazos corriendo.",
  },
  corrective_actions: {
    rank: 3, action: "Ponerla al día", actionMany: "Ver cuáles",
    one: "Una corrección prometida está atrasada", many: (n) => `${n} correcciones prometidas están atrasadas`, text: "Pasó la fecha acordada y el problema sigue abierto.",
  },
  substandard_reports: {
    rank: 4, action: "Ver y responder",
    one: "Alguien avisó de un peligro y espera respuesta", many: (n) => `${n} avisos de peligro esperan respuesta`, text: "Quien avisó quiere saber que lo leíste.",
  },
  inspections: {
    rank: 5, action: "Hacerla ahora", actionMany: "Ver cuáles",
    one: "Una inspección quedó sin hacer", many: (n) => `${n} inspecciones quedaron sin hacer`, text: "Estaban programadas para una fecha que ya pasó.",
  },
  fitness_status: {
    rank: 6, action: "Ver a quiénes",
    one: "Una persona necesita renovar su examen médico", many: (n) => `${n} personas necesitan renovar su examen médico`, text: "Su aptitud vence en los próximos 30 días.",
  },
  ppe_deliveries: {
    rank: 7, action: "Ver qué cambiar",
    one: "Hay que cambiar un equipo de protección", many: (n) => `Hay que cambiar ${n} equipos de protección`, text: "Llegan al final de su vida útil en los próximos 30 días.",
  },
  credentials: {
    rank: 8, action: "Ver a quiénes",
    one: "Un fotocheck está por vencer", many: (n) => `${n} fotochecks están por vencer`, text: "Al vencer, esas personas no podrán pasar el control de ingreso.",
  },
  "iperc_matrices:overdue": {
    rank: 9, action: "Revisar",
    one: "Toca revisar los peligros de un puesto (IPERC)", many: (n) => `Toca revisar los peligros de ${n} puestos (IPERC)`, text: "La fecha de revisión ya pasó.",
  },
  "iperc_matrices:draft": {
    rank: 10, action: "Terminar y aprobar",
    one: "Una matriz IPERC espera aprobación", many: (n) => `${n} matrices IPERC esperan aprobación`, text: "Mientras no se apruebe, no cuenta como vigente.",
  },
};

export type AlertLike = { module: string; tone: "bad" | "amber"; count: number; text: string; link: { table: string | null } };

export function phraseOf(a: AlertLike): Phrase {
  const t = a.link.table ?? (a.module === "NOT" ? "electronic_mailboxes" : "");
  const found = t === "iperc_matrices" ? PHRASES[a.text.includes("vencida") ? "iperc_matrices:overdue" : "iperc_matrices:draft"] : PHRASES[t];
  // Una alerta nueva del servidor que aún no tiene frase se muestra con su propio texto: nunca se pierde.
  return found ?? { rank: 50, one: `1 · ${a.text}`, many: (n) => `${n} · ${a.text}`, text: "", action: "Ver" };
}

const WORDS = ["cero", "una", "dos", "tres", "cuatro", "cinco", "seis", "siete", "ocho", "nueve", "diez"];
export const inWords = (n: number) => WORDS[n] ?? String(n);

/** Primer nombre, sin el título profesional: «Dra. Verónica Palomino» → «Verónica». */
export function firstName(full: string): string {
  const parts = full.trim().split(/\s+/);
  return parts.find((p) => !/^(dra?|ing|lic|mg|arq|sra?|srta)\.?$/i.test(p)) ?? parts[0] ?? "";
}

/** «Hola, Carla. Hoy tienes tres cosas por atender» */
export function headline(first: string, tasks: number | null): string {
  if (tasks === null) return `Hola, ${first}`;
  if (tasks === 0) return `Hola, ${first}. Hoy no tienes pendientes`;
  return `Hola, ${first}. Hoy tienes ${inWords(tasks)} ${tasks === 1 ? "cosa" : "cosas"} por atender`;
}

/** Lo que se puede hacer desde el inicio: código del módulo → cómo lo diría una persona. */
export const SHORTCUTS: Record<string, string> = {
  INS: "Hacer una inspección",
  ACT: "Avisar de un peligro",
  ACC: "Registrar un accidente",
  CH5: "Dar la charla de 5 minutos",
  PTR: "Autorizar un trabajo de alto riesgo",
  ATS: "Llenar un ATS",
  EPP: "Entregar equipos de protección",
  CAP: "Registrar una capacitación",
  AUL: "Ir al aula virtual",
  FOT: "Ver quién está habilitado",
  EMO: "Ver exámenes y aptitud",
  VMD: "Seguimiento médico",
  DES: "Descansos médicos",
  VUL: "Personas que necesitan cuidado especial",
  TRB: "Buscar a un trabajador",
  IPC: "Ver los peligros por puesto (IPERC)",
  ACR: "Seguir las correcciones",
  INV: "Investigar qué pasó",
  COM: "Ver el Comité",
  PAS: "Ver el programa del año",
  POL: "Leer la política de SST",
  PRE: "Ver el presupuesto",
  EST: "Ver las estadísticas",
  RVD: "Revisión por la dirección",
  AUI: "Ver las auditorías",
  REG: "Ver los registros obligatorios",
  SUN: "Prepararme para SUNAFIL",
  CTR: "Ver contratistas",
  SCT: "Ver el seguro SCTR",
  DOC: "Buscar un documento",
  USR: "Invitar a alguien al sistema",
  TEN: "Cambiar datos de la empresa",
  SUS: "Ver mi plan",
  VTA: "Ver las ventas de cursos",
  CON: "Ver mis clientes",
};

/** Quien solo consulta un módulo lee «Ver…», no «Registrar…». */
const VIEW: Record<string, string> = { INS: "Ver las inspecciones", ACC: "Ver los accidentes", CAP: "Ver las capacitaciones", EPP: "Ver los equipos de protección" };
const LABELS_BY_ROLE: Record<string, Record<string, string>> = {
  account_admin: VIEW,
  management: VIEW,
  external_auditor: VIEW,
  occupational_doctor: VIEW,
  health_staff: VIEW,
  committee_member: { ACC: VIEW.ACC, CAP: VIEW.CAP },
  hr: { INS: VIEW.INS, ACC: VIEW.ACC },
  trainer: { AUL: "Ir a mis cursos", CAP: "Ver las capacitaciones" },
  contractor_admin: { CTR: "Ver los papeles de mi empresa" },
  external_learner: { AUL: "Seguir mis cursos", CAP: "Ver mis certificados", VTA: "Ver mis compras" },
};
export const shortcutLabel = (role: string, code: string) => LABELS_BY_ROLE[role]?.[code] ?? SHORTCUTS[code];

/** Roles que configuran la empresa: solo a ellos se les guía cuando aún no hay trabajadores. */
export const SETUP_ROLES = ["account_admin", "sst_manager", "sst_supervisor", "consultant", "hr"];

const BY_ROLE: Record<string, string[]> = {
  account_admin: ["TRB", "USR", "TEN", "SUS", "SUN", "PAS"],
  consultant: ["INS", "IPC", "PAS", "ACR", "SUN", "TRB"],
  sst_manager: ["INS", "ACC", "TRB", "CAP", "EPP", "SUN"],
  sst_supervisor: ["INS", "PTR", "CH5", "ACC", "EPP", "FOT"],
  committee_member: ["COM", "INS", "PAS", "ACC", "ACR", "DOC"],
  management: ["RVD", "PRE", "EST", "ACC", "SUN", "POL"],
  area_lead: ["CH5", "INS", "ACT", "ATS", "PTR", "FOT"],
  occupational_doctor: ["EMO", "VMD", "DES", "VUL", "TRB", "ACC"],
  health_staff: ["EMO", "DES", "TRB", "VMD", "ACC", "DOC"],
  hr: ["TRB", "CAP", "DES", "SCT", "EMO", "DOC"],
  external_auditor: ["DOC", "REG", "AUI", "INS", "CAP", "ACC"],
  trainer: ["AUL", "CAP"],
  external_learner: ["AUL", "CAP", "VTA"],
  contractor_admin: ["CTR"],
};
const DEFAULT = ["TRB", "INS", "CAP", "ACC", "DOC", "EST"];

/** Hasta seis accesos que el rol puede abrir hoy, los suyos primero. */
export function shortcutsFor(role: string, usable: (code: string) => boolean): string[] {
  const own = BY_ROLE[role] ?? DEFAULT;
  return [...own, ...(BY_ROLE[role] && own.length < 4 ? [] : DEFAULT)].filter((c, i, a) => a.indexOf(c) === i && usable(c)).slice(0, 6);
}
