// Siglas y palabras difíciles de cada módulo, para la ventana «¿Cómo funciona?».

const EMO: [string, string] = ["EMO", "Examen Médico Ocupacional: la revisión médica del trabajador al entrar, cada cierto tiempo y al salir. Aquí solo se ve si está apto; nunca el diagnóstico."];
const PASST: [string, string] = ["PASST", "Programa Anual de Seguridad y Salud en el Trabajo: el calendario del año con las actividades, el mes y el responsable."];
const RISST: [string, string] = ["RISST", "Reglamento Interno de Seguridad y Salud en el Trabajo."];
const PETAR: [string, string] = ["PETAR", "Permiso Escrito para Trabajo de Alto Riesgo: por ejemplo, altura o espacios cerrados."];
const IPERC: [string, string] = ["IPERC", "La tabla de peligros, sus riesgos y cómo se controlan."];
const EPP: [string, string] = ["EPP", "Equipo de protección personal: casco, guantes, lentes, arnés…"];
const SCTR: [string, string] = ["SCTR", "Seguro Complementario de Trabajo de Riesgo."];

export const MODULE_TERMS: Record<string, [string, string][]> = {
  LBA: [
    ["Diagnóstico inicial", "El primero que hace la empresa. Los siguientes sirven para comparar si mejoró."],
    ["Diagnóstico anterior", "El que se usa para comparar con el nuevo."],
    ["Archivo del informe", "El informe en PDF o Word, si ya lo hizo un consultor. Es opcional."],
    ["Evidencia", "El archivo que demuestra que se cumple. El sistema no sabe si es el correcto: una persona lo abre y lo da por conforme."],
    ["Brecha", "Algo que no se cumple y hay que corregir."],
  ],
  TRB: [
    ["Ficha", "Todo lo del trabajador en una pantalla, separado en pestañas."],
    ["Legajo", "Una de esas pestañas: la carpeta de sus documentos, como contrato, copia del DNI y constancias."],
    ["Asignación", "En qué sede, área y puesto trabaja, y desde cuándo. Puede tener más de una; la principal es una sola."],
    ["Cese", "El trabajador dejó la empresa. Se registra en su ficha con «Registrar cese». Su historial se conserva."],
    ["Archivar", "Quitar de las listas un registro hecho por error. No es lo mismo que cesar."],
    ["Consentimiento de datos", "El permiso del trabajador para usar sus datos personales. Lo da en persona o con una hoja firmada."],
    EMO, SCTR,
  ],
  DOC: [
    ["Cargo de lectura", "La constancia de que el trabajador recibió y leyó un documento. Se pide después de aprobarlo."],
    ["Versión vigente", "La que se debe usar hoy. Al aprobar una nueva, la anterior pasa a obsoleta."],
    ["Bandeja de aprobación", "Los documentos que esperan revisión. Quien elaboró uno no puede aprobarlo."],
  ],
  FIR: [
    ["Firma electrónica", "La persona confirma con su contraseña, su PIN o su trazo. Queda guardado quién, cuándo y desde qué equipo."],
    ["Código de verificación", "Lo crea el sistema al firmar. Sirve para comprobar después que la firma es real."],
    ["Huella", "Un resumen del contenido firmado. Si alguien lo cambia, la huella ya no coincide y el sistema avisa."],
  ],
  CAP: [
    ["Capacitación", "El tema que se enseña, por ejemplo «Trabajo en altura»."],
    ["Sesión", "Cada fecha en que se dicta esa capacitación, con sus asistentes."],
    ["Matriz por cargo", "La lista de qué capacitación necesita cada cargo y cada cuánto se repite."],
    ["Brecha", "Una capacitación que el cargo exige y el trabajador no tiene o se le venció."],
    ["Certificado", "La constancia de una persona. Sale de una sesión realizada; no se escribe a mano."],
    ["Plantilla", "El diseño del certificado. Se arma una vez y sirve para todos."],
    ["Verificación pública", "Una página donde cualquiera, con el código o el QR, comprueba que el certificado es verdadero."],
  ],
  API: [
    ["Cliente de API", "Otro sistema que se conecta con EscudoSST, por ejemplo la planilla. No es una persona ni una empresa cliente."],
    ["Permisos", "Lo que ese sistema puede ver o cambiar. Dale solo lo necesario."],
    ["Webhook", "Un aviso automático que EscudoSST envía a otro sistema cuando algo pasa."],
    ["Clave secreta", "La crea EscudoSST y se muestra una sola vez al guardar. Cópiala y entrégala al área de sistemas."],
  ],
  PAS: [PASST], PLA: [PASST, RISST], RIS: [RISST], PTR: [PETAR, SCTR], IPC: [IPERC], EPP: [EPP], SCT: [SCTR], EMO: [EMO],
  CTR: [SCTR, EMO, ["Acreditación", "La revisión de que el contratista tiene todo en regla para entrar."]],
  FOT: [EMO, SCTR, EPP],
};
