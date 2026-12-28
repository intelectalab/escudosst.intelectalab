// Explicación de cada módulo en palabras simples (botón «¿Cómo funciona?» de la cabecera). Mismo contenido que el guion de
// presentación del sistema.

export type ModuleGuide = { what: string; fill: string; example: string; connects: string };

export const MODULE_GUIDE: Record<string, ModuleGuide> = {
  "DSH": {
    "what": "Es la portada. En una sola pantalla te dice cómo va la seguridad de la empresa: cuánto del programa del año se cumplió, qué está por vencer y qué indicadores están en rojo, ámbar o verde.",
    "fill": "Nada a mano: los números salen solos de los demás módulos. Solo eliges sede, área y año, y qué indicadores quieres ver.",
    "example": "Es lunes. El Jefe SST abre Inicio, ve «3 acciones correctivas vencidas» y con un clic llega a esas tres.",
    "connects": "Con todos los módulos: los lee, no los cambia."
  },
  "LBA": {
    "what": "Es la foto inicial. Son 63 preguntas de la lista oficial de la R.M. 050 para saber cuánto cumple hoy la empresa. Lo que no se cumple se vuelve una «brecha», es decir, algo por corregir.",
    "fill": "Una respuesta por pregunta: Cumple, Parcial, No cumple o No aplica. «Cumple» pide adjuntar la prueba; «No aplica» pide explicar por qué.",
    "example": "«¿Se entregó el reglamento a todos?» Respuesta: Parcial. Se abre la brecha «entregar RISST a 12 trabajadores».",
    "connects": "Cada brecha pasa a Acciones correctivas. Es la base del Plan Anual."
  },
  "POL": {
    "what": "Es la promesa escrita de la gerencia («nos comprometemos a cuidar a nuestra gente») y las metas del año que la hacen medible.",
    "fill": "El texto de la política (hay una plantilla para empezar), los comentarios del comité, la aprobación de gerencia y los objetivos con su meta y responsable.",
    "example": "Objetivo: «bajar los accidentes de 6 a 3 este año». Responsable: Jefe SST.",
    "connects": "Los objetivos van al Plan Anual; los trabajadores firman que la recibieron."
  },
  "MRL": {
    "what": "Es la lista de leyes de seguridad que le tocan a tu empresa, con la respuesta a «¿la cumplimos?» y la prueba.",
    "fill": "Las normas que aplican, el resultado de cada revisión (cumple, parcial, no cumple) y la evidencia.",
    "example": "Sale una norma nueva: el sistema la muestra en «Novedades normativas» y tú revisas si te toca.",
    "connects": "Gestión documental (evidencias) y Auditorías."
  },
  "PLA": {
    "what": "Es el documento grande del año: junta en uno solo el diagnóstico, la política, los objetivos, el programa, las capacitaciones y el presupuesto.",
    "fill": "Casi todo se arma solo con el asistente a partir de lo que ya cargaste. Tú revisas, completas y lo mandas a aprobar.",
    "example": "En enero pulsas «Armar el plan con el asistente», lo revisas y lo apruebas con el comité.",
    "connects": "Toma datos de LBA, POL, PASST, PCA y Presupuesto."
  },
  "PAS": {
    "what": "Es el calendario del año: qué actividad se hace, en qué mes y quién responde. El Plan dice «qué queremos»; el PASST dice «cuándo lo hacemos».",
    "fill": "Actividades, meses, responsable y, cuando se hace, la fecha con su evidencia. Si no se pudo, se reprograma con el motivo.",
    "example": "«Inspección de extintores: marzo, junio, septiembre». Al cerrar la inspección de marzo, la celda se marca sola.",
    "connects": "Inspecciones, Capacitaciones, Simulacros y Comité lo van llenando."
  },
  "PCA": {
    "what": "Es el calendario de los cursos del año. La ley pide al menos 4 capacitaciones al año, dentro del horario de trabajo.",
    "fill": "Tema, mes, a quiénes va dirigido y si es presencial o virtual.",
    "example": "«Trabajo en altura: abril, para los 20 operarios». Aquí se planifica; en Capacitaciones se dicta.",
    "connects": "Capacitaciones (lo dictado) y Plan Anual."
  },
  "RIS": {
    "what": "Es el Reglamento Interno de Seguridad y Salud: las reglas de la casa. Hay que darle una copia a cada trabajador y poder probarlo.",
    "fill": "El archivo del reglamento, su versión y la firma de quien lo recibió.",
    "example": "Pulsas «Entregar a todos por la app» y ves quién firmó, quién está en plazo y quién se pasó.",
    "connects": "App del trabajador, Firma electrónica y Modo SUNAFIL."
  },
  "COM": {
    "what": "Es el grupo que vigila la seguridad: mitad trabajadores, mitad empresa. Con menos de 20 trabajadores basta un Supervisor.",
    "fill": "Los miembros, la elección (los trabajadores votan en secreto desde el celular), las reuniones, las actas y los acuerdos con fecha.",
    "example": "El comité acuerda «cambiar las barandas antes del 30». Ese acuerdo queda pendiente hasta cumplirse.",
    "connects": "Aprueba el IPERC, el Plan y el PASST. Sus acuerdos van a Acciones correctivas."
  },
  "PRE": {
    "what": "Es la plata de la seguridad: cuánto se aprobó y cuánto se lleva gastado.",
    "fill": "Partidas (EPP, exámenes médicos, cursos, monitoreos), el monto aprobado y cada gasto con su sustento.",
    "example": "Hay S/ 10 000 para EPP y ya se gastaron S/ 8 500: el avance sale en 85 %.",
    "connects": "Plan Anual y actividades del PASST."
  },
  "IPC": {
    "what": "Es el corazón del sistema. IPERC significa Identificar Peligros, Evaluar Riesgos y poner Controles. Se hace por puesto y tarea, y es de lo primero que se revisa en una inspección.",
    "fill": "La tarea, el peligro, qué daño puede causar, qué tan probable y grave es, y qué control se pone. El nivel de riesgo lo calcula el sistema.",
    "example": "Tarea: pintar fachada. Peligro: altura. Riesgo: caída. Control: arnés y línea de vida. El riesgo baja de «intolerable» a «moderado».",
    "connects": "De aquí salen los EPP por puesto, las capacitaciones, el Mapa de riesgos y las acciones."
  },
  "MAP": {
    "what": "Es el plano de tu local con dibujitos (pictogramas) que muestran dónde hay peligro, extintores y salidas. Es el IPERC, pero visual.",
    "fill": "El plano de la sede y los íconos puestos encima.",
    "example": "Una persona nueva mira el afiche y sabe que junto a la caldera hay riesgo de quemadura.",
    "connects": "IPERC y Equipos de emergencia."
  },
  "MAG": {
    "what": "Guarda las mediciones del ambiente: ruido, polvo, luz, vibración. Compara lo medido con el límite permitido.",
    "fill": "Dónde se midió, qué se midió, el valor del laboratorio y su informe.",
    "example": "En la prensa salió 88 dB y el límite cargado es 85: el punto se pinta de rojo y se actúa.",
    "connects": "Vigilancia médica (personas expuestas), IPERC y Acciones correctivas."
  },
  "PSI": {
    "what": "Ve dos cosas que no se notan a simple vista: las malas posturas y el estrés.",
    "fill": "La evaluación de la postura (métodos REBA, RULA u OWAS; el puntaje se calcula solo) y encuestas anónimas de estrés.",
    "example": "La cajera trabaja encorvada: la evaluación recomienda cambiar la silla.",
    "connects": "Acciones correctivas. Las encuestas se responden en la app del trabajador."
  },
  "PET": {
    "what": "PETS es Procedimiento Escrito de Trabajo Seguro: la receta paso a paso de una tarea peligrosa.",
    "fill": "Los pasos, los EPP que se necesitan, la versión y quién la aprobó.",
    "example": "«Cómo cambiar una cuchilla: 1) apagar, 2) bloquear, 3) usar guantes…»",
    "connects": "IPERC, Gestión documental y Capacitaciones."
  },
  "MOC": {
    "what": "Obliga a pensar antes de cambiar algo: una máquina nueva también trae peligros nuevos.",
    "fill": "Qué se quiere cambiar, qué riesgos trae, quién lo revisó y quién lo aprobó.",
    "example": "Llega un montacargas. Antes de usarlo se revisa el riesgo de atropello y se actualiza el IPERC.",
    "connects": "IPERC (lo marca para revisar)."
  },
  "INS": {
    "what": "Es salir a revisar con una lista en la mano para encontrar lo que está mal antes de que alguien se lastime.",
    "fill": "La lista (plantilla), quién inspecciona, la respuesta a cada punto y fotos de lo que falla.",
    "example": "«¿Los extintores están cargados?» No. Foto, y el sistema crea la acción para recargarlo.",
    "connects": "Cada falla (hallazgo) pasa a Acciones correctivas; marca el PASST."
  },
  "ACT": {
    "what": "Es el buzón de avisos. «Acto» es algo que alguien hace mal (no usar casco); «condición» es algo que está mal (un cable pelado). Avisa cualquiera, hasta sin usuario y sin dar su nombre.",
    "fill": "Qué vio, dónde y una foto. SST lo clasifica y le pone responsable.",
    "example": "Un operario escanea el QR de la pared, toma foto del cable pelado y lo envía en un minuto.",
    "connects": "Acciones correctivas; si es grave, pasa a Accidentes."
  },
  "CH5": {
    "what": "Es la charla corta antes de empezar la jornada, con la prueba de quiénes estuvieron.",
    "fill": "Tema, fecha, quién la dio y las firmas de asistencia.",
    "example": "«Hoy hace mucho calor: hidratación». Firman 14 personas en la tablet.",
    "connects": "Firma electrónica y Modo SUNAFIL."
  },
  "ATS": {
    "what": "Análisis de Trabajo Seguro. Antes de la tarea, el equipo se sienta y acuerda: qué haremos, qué puede pasar y cómo nos cuidamos. Vale para esa tarea y ese día.",
    "fill": "Los pasos, los peligros de cada paso, los controles y la firma de cada persona. Nadie firma por otro: cada uno firma, o lo hace en tu pantalla contigo de testigo (también los contratistas).",
    "example": "Van a soldar una reja: anotan «chispas», ponen un extintor al lado y firman los 3.",
    "connects": "Capacitaciones (avisa si a alguien le falta un curso) y PETAR."
  },
  "PTR": {
    "what": "Es el permiso para trabajos donde un error puede matar: altura, soldadura, espacio cerrado, electricidad, izaje, excavación. Sin permiso no se empieza.",
    "fill": "Tipo de trabajo, quiénes lo harán, horario, controles y las aprobaciones en orden.",
    "example": "Pides permiso para trabajar en altura. Pedro no tiene el curso vigente: el sistema lo bloquea y dice por qué.",
    "connects": "Revisa EMO, SCTR, Capacitaciones y EPP."
  },
  "OBS": {
    "what": "Mira cómo trabaja la gente para felicitar o corregir conversando. No es para castigar: por defecto no se guarda el nombre del observado.",
    "fill": "Qué conducta se vio (segura o en riesgo), el área y qué se conversó.",
    "example": "De 10 observados, 8 usan bien el arnés: 80 % seguro. El mes pasado era 60 %.",
    "connects": "Indicadores del Inicio y Acciones correctivas."
  },
  "EPP": {
    "what": "Equipos de Protección Personal: casco, guantes, botas, arnés. Controla qué necesita cada puesto, cuánto queda en almacén y a quién se le entregó.",
    "fill": "El catálogo, el stock, los EPP de cada puesto y cada entrega con la firma de quien recibe.",
    "example": "María firma con su PIN que recibió botas talla 38. El stock baja en 1 y se calcula cuándo le toca otro par.",
    "connects": "Los EPP por puesto vienen del IPERC; cuenta para el Fotocheck."
  },
  "EQE": {
    "what": "Es el inventario de lo que salva vidas: extintores, luces, camillas, botiquines, con sus fechas.",
    "fill": "Cada equipo con su QR, su ubicación, sus revisiones y su vencimiento.",
    "example": "El extintor del piso 2 vence en 15 días: te llega el aviso antes, no después.",
    "connects": "Mapa de riesgos e Inspecciones."
  },
  "SIM": {
    "what": "Prepara a la gente para sismo o incendio: quiénes son brigadistas y qué tan rápido evacúan.",
    "fill": "Los brigadistas, la fecha y tipo de simulacro, cuánto demoraron y qué mejorar.",
    "example": "Simulacro de sismo: evacuaron en 4 minutos y la meta era 3. Mejora: señalizar la escalera.",
    "connects": "PASST, Capacitaciones y Acciones correctivas."
  },
  "CAP": {
    "what": "Donde se dictan y prueban los cursos: quién fue, qué nota sacó y su certificado. La matriz por cargo dice qué curso necesita cada puesto.",
    "fill": "El curso, la fecha, los asistentes con su firma, las notas y la plantilla del certificado.",
    "example": "Ana aprueba «trabajo en altura». Sale su certificado con QR y su casilla de la matriz pasa a verde.",
    "connects": "Fotocheck, PETAR, ATS, PCA y Aula virtual."
  },
  "AUL": {
    "what": "Es el salón de clases por internet: videos, lecturas y examen, cada uno a su ritmo.",
    "fill": "El curso, sus lecciones, las preguntas y a quiénes se matricula.",
    "example": "Un trabajador nuevo hace su inducción desde el celular y rinde el examen el mismo día.",
    "connects": "Al aprobar, se registra solo en Capacitaciones con su certificado."
  },
  "FOT": {
    "what": "Es el carnet inteligente. El QR no cambia, pero su estado sí: si algo vence, el carnet deja de estar habilitado solo.",
    "fill": "Qué se exige en cada puesto (inducción, EMO, SCTR, EPP) y a quién se le emite.",
    "example": "A Luis se le vence el examen médico: su fotocheck pasa a NO HABILITADO. Lo renueva y vuelve a verde sin reimprimir.",
    "connects": "Portería lo lee; EMO, SCTR, CAP y EPP deciden su estado."
  },
  "EMO": {
    "what": "EMO es Examen Médico Ocupacional. Controla quién lo tiene al día y si está Apto, Apto con restricciones o No apto. Nada más: la enfermedad no se muestra.",
    "fill": "Qué examen pide cada puesto, la cita, la clínica y la vigencia. El resultado médico lo pone el médico.",
    "example": "Marcas a 5 trabajadores con el EMO por vencer y programas la cita de todos de una vez.",
    "connects": "Fotocheck, PETAR y Vigilancia médica."
  },
  "VMD": {
    "what": "Es el seguimiento del médico a quienes están expuestos a algo dañino (ruido, polvo). Si no eres el médico, no verás los casos: es a propósito, por ley.",
    "fill": "Programas de vigilancia, casos y notas. Una nota médica no se borra ni se cambia: se corrige con otra nota.",
    "example": "El médico sigue cada 6 meses la audición de los operarios de la prensa ruidosa.",
    "connects": "Monitoreo de agentes y EMO. El médico confirma su clave cada vez."
  },
  "DES": {
    "what": "Cuenta los días que la gente falta por salud y dónde pasa más.",
    "fill": "Trabajador, desde cuándo, hasta cuándo y tipo. El diagnóstico lo ve solo el personal de salud.",
    "example": "Almacén tiene el doble de faltas que las demás áreas: algo pasa ahí.",
    "connects": "Estadísticas (índice de gravedad) y Accidentes."
  },
  "VUL": {
    "what": "Cuida a quien necesita un trato especial: gestantes, menores de edad, personas con discapacidad.",
    "fill": "Qué se le adapta en el puesto y hasta cuándo. No se muestra la condición de salud.",
    "example": "Una trabajadora gestante deja de cargar cajas: se registra «sin levantar peso» con su fecha de fin.",
    "connects": "IPERC (avisa si el puesto tiene un peligro incompatible)."
  },
  "VTA": {
    "what": "Convierte tu aula virtual en una tienda. Sirve a institutos o consultoras que venden cursos; una empresa común no la necesita.",
    "fill": "Precio del curso, cupones, pedidos, pagos y cupos para otras empresas.",
    "example": "Una constructora te compra 30 cupos de «primeros auxilios» y matricula a su gente.",
    "connects": "Aula virtual (da el acceso al confirmarse el pago)."
  },
  "ACC": {
    "what": "Registra lo que pasó. «Accidente» es cuando alguien se lastimó; «incidente» es cuando casi pasa. También vigila el plazo para avisar al Ministerio de Trabajo.",
    "fill": "Qué pasó, cuándo, dónde, a quién, fotos, testigos y la constancia de la notificación. Si la notificación se registra con fecha pasada, pide explicar por qué. El botón «Ficha para el Ministerio» ordena los datos como en el formulario oficial y dice cuáles faltan.",
    "example": "Rosa se corta la mano. Se registra desde el celular y el sistema dice hasta cuándo hay que notificar.",
    "connects": "Investigación, Acciones, Estadísticas, Descansos e IPERC."
  },
  "INV": {
    "what": "Pregunta «¿por qué pasó?» hasta llegar a la causa de fondo, no a la primera excusa.",
    "fill": "El equipo, entrevistas, fotos, el método (árbol de causas, 5 porqués, SCAT o Ishikawa) y las causas.",
    "example": "¿Por qué se cortó? No tenía guantes. ¿Por qué? No había stock. La causa real es la compra, no Rosa.",
    "connects": "Por cada causa básica nace una Acción correctiva."
  },
  "ACR": {
    "what": "Es la lista única de pendientes. Todo lo que está mal en cualquier módulo termina aquí, con un responsable y una fecha.",
    "fill": "Qué hay que hacer, quién, para cuándo, la prueba de que se hizo y si de verdad funcionó.",
    "example": "«Comprar 50 guantes, logística, viernes». Suben la factura; SST verifica y recién ahí se cierra.",
    "connects": "Recibe de casi todos los módulos. Es la más usada."
  },
  "AUI": {
    "what": "Es un examen al sistema completo, hecho por alguien que no es juez y parte.",
    "fill": "La fecha, el auditor, lo que se revisó y lo que se encontró (no conformidad = algo que no cumple).",
    "example": "El auditor encuentra 2 cargos de EPP sin firma: no conformidad menor, se corrige en 10 días.",
    "connects": "Acciones correctivas y Registros obligatorios."
  },
  "EST": {
    "what": "Convierte los accidentes en números: qué tan seguido pasan (índice de frecuencia), qué tan graves son (gravedad) y los dos juntos (accidentabilidad).",
    "fill": "Solo las horas trabajadas de cada mes. Lo demás se calcula.",
    "example": "Si dos empresas tienen 3 accidentes, pero una tiene 10 personas y la otra 1000, el índice muestra cuál está peor.",
    "connects": "Accidentes, Descansos, Inicio y Revisión por la dirección."
  },
  "RVD": {
    "what": "Es la reunión anual donde la gerencia mira los resultados y decide qué mejorar.",
    "fill": "La fecha, los resultados del año (se juntan solos), las decisiones y la firma de gerencia.",
    "example": "La gerencia decide comprar barandas nuevas: esa decisión nace como acción con fecha.",
    "connects": "Junta EST, AUI, ACC y objetivos; genera Acciones."
  },
  "REG": {
    "what": "Son los formatos oficiales que pide la ley. No se llenan: se arman con lo que ya registraste.",
    "fill": "Solo eliges cuál registro y de qué fechas. Sale en PDF o Excel.",
    "example": "Te piden el registro de capacitaciones del año: lo eliges, lo revisas y lo descargas.",
    "connects": "ACC, EMO, MAG, INS, EST, EQE, CAP y AUI."
  },
  "CTR": {
    "what": "Revisa que las empresas que trabajan para ti tengan sus papeles en regla antes de entrar. Ellas suben sus documentos en su propio portal.",
    "fill": "La empresa contratista, qué documentos le pides y la respuesta: aprobado u observado con motivo. El consultor y el supervisor revisan y observan; aprueba el Jefe SST o el administrador.",
    "example": "La contratista sube un seguro vencido. Lo observas con «renovar póliza» y ella lo corrige.",
    "connects": "SCTR, Portería, Fotocheck y Homologación."
  },
  "SCT": {
    "what": "SCTR es el Seguro Complementario de Trabajo de Riesgo: paga si alguien se accidenta. Aquí ves quién está cubierto y hasta cuándo.",
    "fill": "La póliza, su vigencia y la lista de asegurados.",
    "example": "Comparas la lista de la aseguradora con tu planilla y ves que faltaron 2 personas.",
    "connects": "Fotocheck, PETAR y Portería."
  },
  "ING": {
    "what": "Es la parte administrativa de la Portería: qué puertas hay y el historial de quién entró, salió o fue rechazado.",
    "fill": "Las puertas o garitas. El historial se llena solo y no se puede cambiar.",
    "example": "Hay un sismo: miras «quiénes están dentro» y sabes a cuántos debes contar.",
    "connects": "Portería, Fotocheck y Contratistas."
  },
  "HOM": {
    "what": "Le pone nota a tus proveedores en seguridad: A (aprobado), B (con condiciones) o C (no aprobado).",
    "fill": "Las preguntas con su peso, las respuestas y sus pruebas.",
    "example": "De 3 proveedores de andamios, solo uno saca A. Ya sabes a quién contratar.",
    "connects": "Acreditación de contratistas."
  },
  "SUN": {
    "what": "Hace dos cosas. Antes: te da una nota de 0 a 100 y te dice qué arreglar primero. Cuando llega el inspector: arma el expediente con todas las pruebas, sin datos médicos.",
    "fill": "El número de la orden, el periodo, los trabajadores que piden y qué obligaciones revisan.",
    "example": "Llega un inspector y pide todo de 5 trabajadores. En minutos tienes un PDF ordenado y con índice.",
    "connects": "Lee la evidencia de todos los módulos; las brechas van a Acciones."
  },
  "IAA": {
    "what": "Una inteligencia artificial que propone, nunca decide. Tú aceptas o descartas.",
    "fill": "El puesto o la tarea que quieres analizar, o un documento para que lo lea.",
    "example": "Escribes «soldador» y te propone peligros y controles; aceptas 6 y descartas 2.",
    "connects": "IPERC, Investigación y Capacitaciones. No usa datos médicos."
  },
  "PSE": {
    "what": "Contenido listo según tu rubro, para no empezar de cero.",
    "fill": "Eliges tu sector y qué quieres copiar a tu empresa.",
    "example": "Eres constructora: instalas el paquete y ya tienes peligros, listas de revisión y temas de curso.",
    "connects": "IPERC, Inspecciones y Capacitaciones."
  },
  "ISO": {
    "what": "ISO son normas internacionales voluntarias. Aquí ves qué parte ya cumples con lo que tienes en el sistema (45001, 9001 y 14001).",
    "fill": "Qué normas sigues y qué evidencia va con cada punto.",
    "example": "Tu IPERC aprobado sirve también como prueba para ISO 45001: no lo haces dos veces.",
    "connects": "Lee evidencias de los demás módulos."
  },
  "AMB": {
    "what": "Suma el cuidado del ambiente: qué contamina la empresa y a dónde van sus residuos.",
    "fill": "Aspectos e impactos ambientales y cada salida de residuos.",
    "example": "Salieron 40 kg de aceite usado con una empresa autorizada: queda registrado.",
    "connects": "Acciones correctivas."
  },
  "OFF": {
    "what": "Sirve para trabajar donde no hay señal. Se guarda en el celular y se envía solo al volver internet.",
    "fill": "Qué celulares están autorizados. Si uno se pierde, se bloquea a distancia.",
    "example": "En un sótano sin señal haces la inspección; al subir, se sincroniza sola.",
    "connects": "Las pantallas de Operación en campo."
  },
  "TEN": {
    "what": "Es el esqueleto: qué empresa eres, dónde trabajas y qué puestos tienes.",
    "fill": "RUC, razón social, el logo (sale en tus PDF), sedes, áreas, puestos y turnos.",
    "example": "Sede Lima › área Almacén › puesto Montacarguista. Ese puesto ya se puede usar en todos los módulos.",
    "connects": "Todos los módulos usan estos puestos y sedes."
  },
  "USR": {
    "what": "Decide quién entra y qué puede ver. «Rol» es el papel de cada uno: Jefe SST, Gerencia, Médico…",
    "fill": "El correo de la persona, su rol y si ve toda la empresa o solo una sede.",
    "example": "Invitas a la jefa de almacén: solo verá su área.",
    "connects": "Todos los módulos respetan estos permisos."
  },
  "TRB": {
    "what": "La ficha de cada trabajador reúne sus datos, su puesto, sus cursos, EPP, aptitud, SCTR y eventos, cada uno en su pestaña. La pestaña «Legajo» es la carpeta de sus documentos.",
    "fill": "Sus datos y su puesto, uno por uno o todos de golpe con un Excel. En «Legajo», los archivos: contrato, copia del DNI, constancias.",
    "example": "Subes un Excel con 80 personas; el sistema avisa que la fila 12 tiene el DNI repetido.",
    "connects": "Todos los módulos toman a la gente de aquí."
  },
  "DOC": {
    "what": "La biblioteca oficial: guarda cada documento con su versión para que nadie use uno viejo.",
    "fill": "El archivo, su versión, quién lo aprueba y quién debe firmar que lo leyó. Si anotas el cargo de otra persona, debes subir la hoja firmada escaneada.",
    "example": "Sube la versión 3 del procedimiento: la 2 pasa sola a «Obsoleto».",
    "connects": "POL, RISST, PETS e IPERC guardan aquí sus documentos."
  },
  "NOT": {
    "what": "Es la memoria del sistema: avisa antes de que algo venza.",
    "fill": "A quién avisar, con cuántos días y por dónde (campana, correo o WhatsApp).",
    "example": "30 días antes de vencer un EMO avisa al Jefe SST.",
    "connects": "Todos los módulos con fechas."
  },
  "FIR": {
    "what": "Reemplaza la firma en papel y guarda la prueba: quién firmó, cuándo y que nadie cambió el documento.",
    "fill": "Casi nada: las firmas llegan de los otros módulos. Aquí ves las que faltan y verificas una con su código.",
    "example": "Un trabajador dice «yo no firmé eso»: buscas el código y ves fecha, hora y equipo.",
    "connects": "EPP, ATS, Charlas, RISST y Comité."
  },
  "AUD": {
    "what": "La caja negra: anota todo lo que hace cada usuario y nadie puede borrarla.",
    "fill": "Nada. Solo se consulta y se filtra.",
    "example": "Alguien cambió la fecha de un accidente: ves quién, cuándo y qué decía antes.",
    "connects": "Registra lo que pasa en todos los módulos."
  },
  "API": {
    "what": "Un enchufe para conectar EscudoSST con otro sistema, por ejemplo la planilla. Lo usa el área de sistemas.",
    "fill": "Una llave de acceso y qué datos puede leer o escribir.",
    "example": "Entra alguien nuevo en la planilla y aparece solo en Trabajadores.",
    "connects": "Trabajadores, Capacitaciones y otros. Nunca datos médicos."
  },
  "SUS": {
    "what": "Tu contrato con EscudoSST: qué plan tienes, qué usas y tus comprobantes.",
    "fill": "Se consulta. Desde aquí se pide mejorar el plan y se encienden módulos opcionales.",
    "example": "Un módulo sale con candado: aquí ves en qué plan viene.",
    "connects": "Decide qué módulos aparecen en el menú."
  }
};
