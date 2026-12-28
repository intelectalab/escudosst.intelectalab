# 11 · Normativa peruana de SST

> **Aviso:** este documento orienta el diseño. No es asesoría legal. Todo valor de la §4 es un **parámetro con vigencia** (`legal_parameters`: `key`, `value`, `unit`, `valid_from`, `valid_to`, `source`, `to_confirm`) y se carga con `to_confirm = true` hasta que un especialista SST/legal lo confirme. Nunca se escribe como constante en el código.

## 1. Normas principales

| Norma | Contenido | Módulos |
|---|---|---|
| Ley 29783, Ley de SST | Principios, SG-SST, obligaciones del empleador, comité, registros, derechos del trabajador | Todos |
| Ley 30222 | Modifica la Ley 29783 (EMO, capacitaciones, sanciones) | EMO, CAP, PCA |
| D.S. 005-2012-TR, Reglamento de la Ley 29783 (y modificatorias, entre ellas D.S. 006-2014-TR, D.S. 016-2016-TR, D.S. 020-2019-TR, D.S. 001-2021-TR) | Detalle operativo: comité y elecciones, registros (art. 33), IPERC, notificaciones, EMO | Todos |
| R.M. 050-2013-TR | Formatos referenciales de los registros obligatorios y guía de línea base | REG, LBA |
| D.S. 014-2013-TR | Registro de auditores y auditorías del SG-SST | AUI |
| R.M. 375-2008-TR | Norma básica de ergonomía y evaluación de riesgo disergonómico | PSI |
| D.S. 015-2005-SA | Valores límite permisibles de agentes químicos | MAG |
| Ley 26790 y D.S. 003-98-SA | Seguro Complementario de Trabajo de Riesgo (SCTR) | SCT, CTR |
| R.M. 312-2011-MINSA | Protocolos de exámenes médico ocupacionales | EMO, VMD |
| Ley 28806 y D.S. 019-2006-TR (y modificatorias) | Inspección del trabajo; tipificación de infracciones (art. 48) y reducción por subsanación | SUN, WEB (calculadora de multas) |
| **D.S. 008-2020-TR** | **Tabla de montos de multa vigente** por tamaño de empresa, gravedad y número de trabajadores afectados. Es la que debe cargarse en P-58 a P-60; el D.S. 019-2006-TR aporta la tipificación, no los montos | WEB (calculadora de multas), SUN |
| Ley 29733 y D.S. 016-2024-JUS | Protección de datos personales | EMO, VMD, DES, VUL, AUD, WEB (leads, boletín, subencargados; ver `10`) |
| Ley 28048 | Protección de la mujer gestante en trabajos de riesgo | VUL |
| **Ley 30102 y D.S. 003-2026-SA** (13/04/2026) | **Exposición prolongada a radiación ultravioleta solar.** Obliga a incluir la gestión de ese riesgo en el SG-SST: IPERC por nivel de exposición, evitar actividades al aire libre en la franja de mayor radiación, rotación de los expuestos de riesgo alto, EPP (bloqueador, sombrero, ropa) con sustento de entrega y reposición, capacitación, y vigilancia de la salud con evaluación dermatológica y oftalmológica a cargo del médico ocupacional. Fiscaliza SUNAFIL; su régimen de sanciones propio está pendiente (P-73) | IPC, EPP, CAP, PAS, EMO, VMD |
| **Ley 32721, «Ley Silla»** (vigente 09/07/2026) | **Derecho al descanso sentado** para quien permanece de pie 3 horas continuas o más. Exige asientos con respaldo y condiciones ergonómicas mínimas; admite un sistema proporcional y rotativo siempre que la rotación sea organizada, razonable y **documentada**; obliga a incorporar las reglas al RISST. El incumplimiento es infracción grave. Reglamento pendiente (P-78) y plazo de adecuación de las empresas en P-77 | PSI, RIS, INS, IPC |
| **Ley 31572, D.S. 002-2023-TR, D.S. 009-2026-TR y R.M. 051-2026-TR** | **Teletrabajo.** El empleador identifica peligros y evalúa riesgos del espacio habilitado (física o digital, a su elección, con el aviso previo de P-79), forma e instruye al trabajador en el llenado del formulario oficial de autoevaluación (P-80) y determina las pausas activas. Atención a los riesgos ergonómicos y psicosociales | PSI, IPC, CAP, TRB |
| **Ley 30947 y D.S. 007-2020-SA, art. 14.2** | **Salud mental y riesgos psicosociales.** Las instituciones privadas que no brindan atenciones de salud mental deben realizar actividades preventivas frente a los riesgos psicosociales en el marco de la Ley 29783: gestión activa y documentada, monitoreo periódico cuantitativo y cualitativo y presentación de resultados al Comité SST. Existe precedente vinculante del Tribunal de Fiscalización Laboral de que la vigilancia de la salud incluye la salud mental, y la omisión puede sancionarse como infracción muy grave. **Por esto PSI pasó al plan Profesional y a la fase 2** | PSI, IPC, COM, VMD |
| Ley 31246 | Modifica la Ley 29783 ante riesgo epidemiológico y sanitario y para modalidades remotas de prestación de servicios; el costo de los EPP es del empleador | EPP, CAP, EMO |
| D.S. 012-2014-TR | Registro Único de Información sobre accidentes de trabajo, incidentes peligrosos y enfermedades ocupacionales; modifica el art. 110 del Reglamento. La notificación se hace por el sistema informático del MTPE (ver P-12 a P-16) | ACC, REG |
| D.S. 006-2022-TR | Modifica el Reglamento de la Ley 29783 y aprueba los formularios de notificación (accidente mortal, incidente peligroso, accidente no mortal, enfermedad ocupacional) y sus 22 tablas de códigos. Publicado el 28/04/2022 | ACC |
| D.S. 004-2024-TR | Obligatoriedad de la notificación por casilla electrónica del MTPE. El documento se considera notificado el día que ingresa al sistema, no cuando se lee | NOT, ACC |
| Ley 29973 | Personas con discapacidad (ajustes razonables) | VUL |
| Código de los Niños y Adolescentes y lista de trabajos peligrosos (D.S. 003-2010-MIMDES) | Trabajo adolescente | VUL |
| Código de Protección y Defensa del Consumidor (Ley 29571), modificado por la Ley 31435 | Libro de Reclamaciones, información al consumidor, publicidad | WEB (Libro de Reclamaciones de EscudoSST); VTA (empresas que venden cursos, ver `13` DA-27) |
| Reglamento del Libro de Reclamaciones, D.S. 011-2011-PCM y modificatorias (entre ellas D.S. 101-2022-PCM) | Contenido de la hoja, constancia, plazo de respuesta y prórroga, conservación, aviso | WEB |

### Sectoriales (paquetes PSE)

| Sector | Norma de referencia | Contenido del paquete |
|---|---|---|
| Construcción | D.S. 011-2019-TR (Reglamento SST en construcción) y Norma G.050 | IPERC de obra, PETAR, ATS, charlas, plan de SST de obra |
| Minería | D.S. 024-2016-EM y modificatoria D.S. 023-2017-EM | PETAR, formatos mineros, índices, capacitación anexos, notificaciones a la autoridad minera |
| Electricidad | R.M. 111-2013-MEM/DM (RESESATE) | Trabajo eléctrico, permisos, EPP dieléctrico |
| Hidrocarburos | D.S. 043-2007-EM | Permisos de trabajo, espacios confinados |
| Agroindustria | Ley 29783 + normas de agroquímicos | Exposición a plaguicidas, campañas, cuadrillas |
| Manufactura | Ley 29783 | Máquinas, ruido, guardas, bloqueo y etiquetado |
| Retail y oficinas | Ley 29783 + R.M. 375-2008-TR | Ergonomía, carga manual, atención al público |
| Clínicas | Ley 29783 + normas de bioseguridad | Riesgo biológico, punzocortantes, vacunación |

## 2. Mapa normativa → módulo

| Obligación | Fuente principal | Módulo(s) |
|---|---|---|
| Diagnóstico de línea base | Reglamento, R.M. 050-2013-TR | LBA |
| Política SST firmada y difundida | Ley art. 22-23 | POL, DOC, FIR |
| Objetivos y plan anual | Ley y reglamento | POL, PLA |
| Programa anual SST | Reglamento | PAS |
| Programa anual de capacitación (aprobado por el comité) | Reglamento | PCA, CAP |
| Capacitaciones mínimas por año en horario de trabajo | Ley art. 35, reglamento art. 27-29 | CAP, PCA |
| Requisitos legales aplicables | Ley (principio de cumplimiento), ISO 45001 | MRL |
| IPERC con participación de trabajadores | Ley art. 57, reglamento art. 77 | IPC |
| Mapa de riesgos | Ley art. 35, reglamento art. 32 | MAP |
| Monitoreo de agentes | Reglamento art. 33 | MAG |
| Ergonomía y psicosociales | R.M. 375-2008-TR, reglamento | PSI |
| Procedimientos de trabajo | Reglamento | PET |
| Comité SST (20+) o Supervisor SST (<20) | Ley art. 29-30, reglamento art. 38-73 | COM |
| Elección de representantes de trabajadores | Reglamento art. 47-50 | COM |
| RISST (20+ trabajadores) | Ley art. 34, reglamento art. 74-75 | RIS, DOC |
| Entrega de RISST a cada trabajador | Reglamento art. 75 | RIS, FIR |
| Recomendaciones SST al trabajador (descripción de riesgos del puesto) | Ley art. 35 | DOC, IPC, CAP |
| EPP adecuado | Ley art. 60-61 | EPP |
| Inspecciones internas | Reglamento art. 33 | INS |
| Equipos de seguridad o emergencia | Reglamento art. 33 | EQE |
| Simulacros y brigadas | Reglamento art. 33, normas de defensa civil | SIM |
| Exámenes médicos ocupacionales | Ley art. 49 (mod. Ley 30222), reglamento art. 101-102 | EMO |
| Vigilancia de la salud | Ley art. 49, R.M. 312-2011-MINSA | VMD |
| Confidencialidad de la información médica | Ley art. 71, Ley 29733 | EMO, VMD, DES, VUL |
| Protección de gestantes, adolescentes, discapacidad | Ley 28048, Código de Niños y Adolescentes, Ley 29973, Ley 29783 art. 64-67 | VUL |
| Notificación de accidentes, incidentes peligrosos y enfermedades | Ley art. 82, reglamento art. 110-111 | ACC |
| Investigación de accidentes e incidentes | Ley art. 58, reglamento art. 88-89 | INV |
| Acciones correctivas | Ley y reglamento | ACR |
| Auditorías del SG-SST | Ley art. 43, D.S. 014-2013-TR | AUI |
| Estadísticas | Reglamento art. 33 | EST |
| Revisión por la dirección | Reglamento art. 87 | RVD |
| 9 registros obligatorios | Reglamento art. 33-35, R.M. 050-2013-TR | REG |
| Coordinación con contratistas | Ley art. 68, reglamento art. 77 | CTR, ING, HOM |
| SCTR en actividades de riesgo | Ley 26790, D.S. 003-98-SA | SCT, CTR |
| Gestión del cambio | Ley art. 57 (evaluación ante cambios), ISO 45001 | MOC |
| Preparación para inspección | Ley 28806, D.S. 019-2006-TR | SUN |

## 3. Los 9 registros obligatorios (módulo REG)

| # | Registro | Fuente de datos |
|---|---|---|
| 1 | Accidentes de trabajo, incidentes peligrosos e incidentes | ACC, INV, ACR |
| 2 | Enfermedades ocupacionales | ACC, EMO (sin diagnóstico en la base principal; ver `10`) |
| 3 | Exámenes médicos ocupacionales | EMO (solo datos no sensibles: trabajador, tipo, fecha, aptitud) |
| 4 | Monitoreo de agentes físicos, químicos, biológicos, psicosociales y disergonómicos | MAG, PSI |
| 5 | Inspecciones internas de SST | INS, ACR |
| 6 | Estadísticas de seguridad y salud | EST |
| 7 | Equipos de seguridad o emergencia | EPP, EQE |
| 8 | Inducción, capacitación, entrenamiento y simulacros de emergencia | CAP, SIM, CH5 |
| 9 | Auditorías | AUI |

Nota: el art. 33 agrupa accidentes, enfermedades e incidentes en un solo literal; los formatos de la R.M. 050-2013-TR los separan. El producto los presenta como 9 registros. La forma final de agruparlos es el parámetro P-01.

Cada exportación: encabezado del empleador (razón social, RUC, domicilio, actividad económica, número de trabajadores), periodo, firma del responsable y, si aplica, del comité.

## 4. Parámetros legales a confirmar por un especialista

Todos con `to_confirm = true` hasta su validación. «Valor propuesto» es el punto de partida para desarrollo y pruebas, no un dato confirmado.

| # | Clave | Parámetro | Valor propuesto | Fuente a revisar | Módulo |
|---|---|---|---|---|---|
| P-01 | `registers.layout` | Número y separación de los registros obligatorios | 9 registros según §3 (accidentes e incidentes; enfermedades; EMO; monitoreo; inspecciones; estadísticas; equipos; capacitación y simulacros; auditorías) | Reglamento art. 33; R.M. 050-2013-TR | REG |
| P-02 | `committee.min_workers` | Número de trabajadores desde el cual se exige comité | 20 | Ley art. 29; reglamento art. 38 | COM, TEN |
| P-03 | `committee.members_min_max` | Mínimo y máximo de miembros del comité | 4 a 12 | Reglamento art. 43 | COM |
| P-04 | `committee.term_years` | Duración del mandato | 1 a 2 años (configurable por empresa dentro del rango) | Reglamento art. 62 | COM |
| P-05 | `committee.ordinary_meeting_frequency` | Frecuencia de reuniones ordinarias | Mensual | Reglamento art. 68 | COM |
| P-06 | `committee.election_call_lead_days` | Anticipación de la convocatoria a elecciones antes del fin del mandato | 15 días hábiles | Reglamento art. 49 | COM |
| P-07 | `committee.quorum_rule` | Quórum de instalación y votación de acuerdos | Mitad más uno de los miembros; acuerdos por mayoría simple | Reglamento art. 69-70 | COM |
| P-08 | `committee.member_leave_days` | Licencia con goce para funciones del comité (representantes de trabajadores) | 30 días naturales por año | Reglamento art. 73 | COM |
| P-09 | `risst.min_workers` | Trabajadores desde los cuales se exige RISST | 20 | Ley art. 34 | RIS |
| P-10 | `training.min_per_year` | Capacitaciones mínimas al año | 4 | Ley art. 35 (mod.); reglamento art. 27 | PCA, CAP |
| P-11 | `training.within_working_hours` | Capacitación dentro de la jornada | Sí | Ley art. 35; reglamento art. 29 | CAP |
| P-12 | `notify.fatal_accident_deadline` | Plazo para notificar accidente mortal | 24 horas desde ocurrido | Ley art. 82; reglamento art. 110 | ACC |
| P-13 | `notify.dangerous_incident_deadline` | Plazo para notificar incidente peligroso | 24 horas desde ocurrido | Reglamento art. 110 | ACC |
| P-14 | `notify.nonfatal_accident_deadline` | Plazo y responsable de notificar accidente no mortal | Último día hábil del mes siguiente; responsable: centro médico asistencial / empleador según caso | Reglamento art. 110; D.S. 012-2014-TR (aplicativo) | ACC |
| P-15 | `notify.occupational_disease_deadline` | Plazo para notificar enfermedad ocupacional | 5 días hábiles desde el diagnóstico (centro médico) | Reglamento art. 110 | ACC |
| P-16 | `notify.channel` | Canal oficial de notificación | Sistema informático de notificación del MTPE | Reglamento; D.S. 012-2014-TR | ACC |
| P-17 | `emo.periodic_frequency_default` | Periodicidad del EMO periódico | Cada 2 años; anual en actividades de alto riesgo | Reglamento art. 101 (mod. D.S. 016-2016-TR) | EMO |
| P-18 | `emo.preemployment_required` | Obligatoriedad y costo del EMO de inicio | Obligatorio, a cargo del empleador | Ley art. 49 (mod. Ley 30222); reglamento art. 101 | EMO |
| P-19 | `emo.exit_exam_rule` | EMO de retiro | A solicitud del trabajador | Ley art. 49 (mod.); reglamento art. 101 | EMO |
| P-20 | `emo.result_delivery_to_worker` | Entrega de resultados al trabajador | Obligatoria, por escrito | Ley art. 71; reglamento art. 102 | EMO |
| P-21 | `retention.accidents_incidents_years` | Conservación de registros de accidentes e incidentes | 10 años | Reglamento art. 35 | REG, ACC, AUD |
| P-22 | `retention.occupational_disease_years` | Conservación de registros de enfermedades ocupacionales | 20 años | Reglamento art. 35 | REG, ACC, EMO |
| P-23 | `retention.other_registers_years` | Conservación de los demás registros | 5 años | Reglamento art. 35 | REG |
| P-24 | `retention.clinical_record_years` | Conservación de la historia clínica ocupacional | 40 años | R.M. 312-2011-MINSA; normas de historia clínica | VMD, EMO |
| P-25 | `audit.frequency` | Periodicidad de auditorías del SG-SST y requisitos del auditor | Periódica, por auditor registrado en el MTPE (frecuencia a confirmar) | Ley art. 43; D.S. 014-2013-TR | AUI |
| P-26 | `stats.frequency_index_factor` | Factor del índice de frecuencia | 1 000 000 horas-hombre (alternativa 200 000) | R.M. 050-2013-TR (formato de estadísticas) | EST |
| P-27 | `stats.severity_index_factor` | Factor del índice de gravedad | 1 000 000 horas-hombre | R.M. 050-2013-TR | EST |
| P-28 | `stats.accident_rate_formula` | Índice de accidentabilidad | IF × IG / 1000 | R.M. 050-2013-TR; D.S. 024-2016-EM (minería) | EST |
| P-29 | `stats.lost_days_rules` | Días perdidos: cómputo (calendario, día del accidente, cargos por incapacidad permanente) | Días calendario desde el día siguiente; tabla de cargos a confirmar | R.M. 050-2013-TR; normas sectoriales | EST, ACC |
| P-30 | `sctr.risk_activities` | Actividades que obligan a contratar SCTR | Anexo 5 del D.S. 009-97-SA (lista CIIU) | Ley 26790; D.S. 003-98-SA | SCT, CTR |
| P-31 | `sctr.coverage_scope` | Coberturas exigidas (salud y pensiones) | Ambas, por trabajador expuesto | D.S. 003-98-SA | SCT |
| P-32 | `iperc.review_frequency` | Periodicidad de revisión del IPERC | Al menos anual y ante cambios o accidentes | Reglamento art. 77 | IPC |
| P-33 | `iperc.risk_matrix` | Matriz de evaluación (probabilidad × severidad) y niveles | Método referencial de la R.M. 050-2013-TR (índices de personas, procedimientos, capacitación, exposición) | R.M. 050-2013-TR; D.S. 024-2016-EM (minería) | IPC |
| P-34 | `inspections.committee_frequency` | Frecuencia de inspecciones del comité | Mensual | Reglamento art. 42 | INS, COM |
| P-35 | `drills.min_per_year` | Simulacros mínimos al año | 1 por tipo de emergencia relevante (a confirmar con normas de defensa civil) | Reglamento art. 33; normas INDECI | SIM |
| P-36 | `investigation.deadline` | Plazo interno para cerrar la investigación de accidentes | Configurable por empresa; propuesto 10 días hábiles | Ley art. 58; reglamento art. 88-89 (no fijan plazo; confirmar) | INV |
| P-37 | `policy.review_frequency` | Revisión de la política SST | Anual | Ley art. 22-23; ISO 45001 | POL |
| P-38 | `ergonomics.manual_load_limits` | Pesos máximos de carga manual por sexo y condición | Según R.M. 375-2008-TR | R.M. 375-2008-TR | PSI, VUL |
| P-39 | `chemical.exposure_limits` | Valores límite permisibles de agentes químicos | Tabla del D.S. 015-2005-SA | D.S. 015-2005-SA | MAG |
| P-40 | `noise.exposure_limit` | Límite de exposición a ruido | 85 dB(A) en 8 horas | R.M. 375-2008-TR; normas sectoriales | MAG |
| P-41 | `pregnant.restrictions` | Tareas restringidas para gestantes | Lista según Ley 28048 y su reglamento | Ley 28048 | VUL |
| P-42 | `minors.hazardous_work_list` | Trabajos peligrosos prohibidos para adolescentes | Lista del D.S. 003-2010-MIMDES | Código de Niños y Adolescentes | VUL |
| P-43 | `sunafil.uit_value` | Valor de la UIT vigente | S/ 5,500 (2026) | Decreto supremo anual del MEF | SUN |
| P-44 | `sunafil.fine_scale` | Escala de multas por gravedad y tamaño de empresa | Tabla del D.S. 019-2006-TR (mod.); muy grave no MYPE hasta 52.53 UIT | D.S. 019-2006-TR y modificatorias | SUN |
| P-45 | `datos.breach_notification_deadline` | Plazo para comunicar brechas de datos a la ANPD | 48 horas | D.S. 016-2024-JUS | AUD (ver `10`) |
| P-46 | `datos.arco_response_days` | Plazo de respuesta a solicitudes ARCO | Según tipo de derecho (a confirmar) | Ley 29733; D.S. 016-2024-JUS | TRB, AUD |
| P-47 | `supervisor.below_workers` | Empresas que designan Supervisor SST | Menos de 20 trabajadores | Ley art. 30 | COM |
| P-48 | `mining.notification_authority` | Autoridad y plazos de notificación en minería | Según D.S. 024-2016-EM (OSINERGMIN/SUNAFIL/MINEM según caso) | D.S. 024-2016-EM | ACC, PSE |
| P-49 | `web.complaint_response_days` | Plazo para responder una hoja de reclamación (días hábiles) | 15 días hábiles desde el registro | Ley 29571 (mod. Ley 31435); D.S. 011-2011-PCM y mod. (D.S. 101-2022-PCM) | WEB |
| P-50 | `web.complaint_extension_days` | Prórroga del plazo de respuesta (una vez, justificada y comunicada al consumidor) | Según el reglamento vigente (a confirmar si existe y cuánto) | D.S. 011-2011-PCM y modificatorias | WEB |
| P-51 | `web.complaint_retention_years` | Conservación de las hojas y su historial | 5 años desde el registro (mínimo); no se eliminan | D.S. 011-2011-PCM y modificatorias | WEB |
| P-52 | `web.complaint_warning_days` | Días hábiles antes del vencimiento para el semáforo amarillo y la alerta | Valor interno (no legal), configurable | — | WEB |
| P-53 | `web.complaint_minor_guardian_required` | Datos del padre, madre o apoderado si el consumidor es menor de edad | Obligatorio | D.S. 011-2011-PCM | WEB |
| P-54 | `web.complaint_report_format` | Formato y periodicidad del reporte de reclamos ante requerimiento de Indecopi | Excel/PDF por periodo con código, fecha, tipo, estado, fecha de respuesta y cumplimiento de plazo | Reglamento del Libro de Reclamaciones; requerimientos de Indecopi | WEB |
| P-55 | `web.business_holidays` | Calendario de feriados nacionales para contar días hábiles | Feriados oficiales del año (actualizables) | Normas que declaran feriados y días no laborables | WEB |
| P-56 | `web.cookie_consent_validity` | Vigencia del consentimiento de cookies antes de volver a pedirlo | A definir con abogado | Ley 29733; D.S. 016-2024-JUS | WEB |
| P-57 | `web.uit_value` | UIT vigente usada por la calculadora de multas del sitio web | Mismo valor que P-43 en cada periodo (a confirmar; se cargan juntos con la misma vigencia) | Decreto supremo anual del MEF | WEB |
| P-58 | `web.fine_table_micro` | Tabla de multas para microempresa: por gravedad (leve, grave, muy grave) y tramo de trabajadores afectados, en UIT (JSON) | Tabla del art. 48 del reglamento para microempresas (a confirmar el texto vigente) | D.S. 019-2006-TR, art. 48 y modificatorias (entre ellas D.S. 015-2017-TR) | WEB |
| P-59 | `web.fine_table_small` | Tabla de multas para pequeña empresa, misma estructura (JSON) | Tabla del art. 48 del reglamento para pequeñas empresas (a confirmar) | D.S. 019-2006-TR, art. 48 y modificatorias | WEB |
| P-60 | `web.fine_table_non_mype` | Tabla de multas para empresas no MYPE, misma estructura (JSON) | Tabla del art. 48 del reglamento para no MYPE; debe coincidir con P-44 (a confirmar) | D.S. 019-2006-TR, art. 48 y modificatorias | WEB |
| P-61 | `web.fine_correction_discount_pct` | Reducción de la multa por subsanación, según la etapa del procedimiento (JSON por etapa) | Porcentajes de reducción del art. 40 de la Ley 28806 y del reglamento (a confirmar etapas y porcentajes vigentes) | Ley 28806, art. 40 (mod. Ley 30222); D.S. 019-2006-TR y modificatorias | WEB |
| P-62 | `web.lead_retention_months` | Conservación de los leads que no se convierten en clientes, antes de anonimizarlos | A definir con abogado de protección de datos (solo el tiempo necesario para la finalidad informada) | Ley 29733 (principios de finalidad y proporcionalidad); D.S. 016-2024-JUS | WEB |
| P-63 | `web.analytics_event_retention_months` | Conservación de los eventos de métricas del sitio (`site_events`) antes de eliminarlos y dejar solo el agregado diario | A definir con abogado de protección de datos (lo mínimo necesario para medir) | Ley 29733 (finalidad y proporcionalidad); D.S. 016-2024-JUS | WEB |
| P-64 | `web.chatbot_retention_months` | Conservación de las conversaciones y mensajes del chatbot | A definir con abogado de protección de datos | Ley 29733; D.S. 016-2024-JUS | WEB |
| P-65 | `web.demo_recording_requires_consent` | Exigir consentimiento expreso del visitante para grabar la reunión de demo | `true` | Ley 29733 (consentimiento para tratar imagen y voz) | WEB |
| P-66 | `web.review_cache_max_hours` | Tope de horas que una copia de reseñas de Google puede mostrarse antes de volver a leerse | Según los términos vigentes del proveedor (a confirmar) | Términos de servicio de la API de Google Business Profile / Places | WEB |
| P-67 | `web.popup_max_per_visit` | Máximo de ventanas emergentes mostradas a un visitante por visita | 1 (a confirmar; ajuste de experiencia, no valor legal) | Ley 29571 (prácticas comerciales no agresivas); buenas prácticas de accesibilidad | WEB |
| P-68 | `ruv.restricted_hours_default` | Franja en la que debe evitarse programar actividades al aire libre con exposición a radiación ultravioleta solar | 10:00 a 16:00 (a confirmar con especialista SST) | Ley 30102; D.S. 003-2026-SA | IPC, PAS, EPP |
| P-69 | `ruv.restricted_hours_highlands` | Franja equivalente a P-68 en la Sierra | 09:00 a 16:00 (a confirmar con especialista SST) | Ley 30102; D.S. 003-2026-SA | IPC, PAS, EPP |
| P-70 | `ruv.rotation_required_high_risk` | Rotación periódica obligatoria de los trabajadores con exposición de riesgo alto | `true` | D.S. 003-2026-SA | IPC, TRB |
| P-71 | `ruv.dermatological_exam_months` | Periodicidad de la evaluación dermatológica de los trabajadores expuestos | Por definir: el reglamento exige la vigilancia sin fijar periodicidad; la define el médico ocupacional | D.S. 003-2026-SA | EMO, VMD |
| P-72 | `ruv.ophthalmological_exam_months` | Periodicidad de la evaluación oftalmológica de los trabajadores expuestos | Mismo criterio que P-71 | D.S. 003-2026-SA | EMO, VMD |
| P-73 | `ruv.sanctions_regime_pending` | El régimen de infracciones y sanciones propio del reglamento de RUV solar aún no se ha aprobado | `true` (se aprueba por decreto supremo refrendado por MINSA, MTPE y MINEDU; plazo máximo de 180 días hábiles desde la vigencia del reglamento) | D.S. 003-2026-SA, disposición complementaria final | WEB, SUN |
| P-74 | `chair.prolonged_standing_hours` | Horas continuas de pie desde las que nace el derecho al descanso sentado | 3 horas (a confirmar con abogado) | Ley 32721 | PSI, IPC |
| P-75 | `chair.rotation_must_be_documented` | El sistema proporcional y rotativo de asientos exige rotación organizada, razonable y documentada | `true` | Ley 32721 | PSI, INS |
| P-76 | `chair.risst_clause_required` | Las reglas de descanso sentado deben incorporarse al RISST | `true` | Ley 32721 | RIS |
| P-77 | `chair.company_adaptation_days` | Plazo de las empresas para adecuar sus reglamentos internos | 360 días desde la vigencia (09/07/2026), a confirmar | Ley 32721, disposición complementaria | RIS, DSH |
| P-78 | `chair.regulation_deadline_days` | Plazo del Ejecutivo para reglamentar la Ley Silla; de ese reglamento saldrán los parámetros técnicos mínimos de los asientos | 180 días, a confirmar | Ley 32721, disposición complementaria | PSI |
| P-79 | `telework.risk_assessment_notice_hours` | Aviso mínimo al teletrabajador antes de evaluar su espacio habilitado, de forma física o digital a elección del empleador | 48 horas (a confirmar con abogado) | Ley 31572; D.S. 002-2023-TR; D.S. 009-2026-TR | PSI, IPC |
| P-80 | `telework.self_assessment_form` | Formulario oficial de autoevaluación de riesgos para la SST en el teletrabajo; el empleador forma e instruye al trabajador en su llenado | R.M. 051-2026-TR (anexo del reglamento) | R.M. 051-2026-TR; D.S. 009-2026-TR | PSI, CAP |
| P-81 | `psychosocial.in_iperc_required` | Los factores de riesgo psicosocial deben figurar en el IPERC y en la vigilancia de la salud | `true`. El Tribunal de Fiscalización Laboral fijó precedente vinculante de que la vigilancia de la salud incluye la salud mental | Ley 29783, art. 56; D.S. 005-2012-TR, art. 103; Ley 30947 y D.S. 007-2020-SA, art. 14.2 | IPC, PSI, VMD |
| P-82 | `psychosocial.monitoring_months` | Periodicidad del monitoreo de factores psicosociales, cuantitativo y cualitativo | Por definir: la norma exige monitoreo periódico sin fijar plazo; lo define el especialista | D.S. 007-2020-SA, art. 14.2 | PSI, PAS |
| P-83 | `psychosocial.report_to_committee` | Los resultados del monitoreo psicosocial se presentan al Comité SST | `true` | D.S. 007-2020-SA, art. 14.2 | PSI, COM |
| P-84 | `dp.breach_notification_hours` | Plazo para notificar una brecha de seguridad de datos personales a la autoridad y, cuando corresponda, a los titulares | 48 horas (a confirmar con abogado de datos personales) | Ley 29733; D.S. 016-2024-JUS | SEC, USR, SUS |
| P-85 | `dp.officer_required` | Si EscudoSST y cada empresa cliente deben designar oficial de datos personales | Por definir con abogado de datos personales | Ley 29733; D.S. 016-2024-JUS | SEC, SUS |

### 4.1 Parámetros de configuración del aula virtual (no son valores legales)

Viven en la misma tabla `legal_parameters` porque es el mecanismo de parámetros con vigencia del kit, igual que `web.popup_max_per_visit` (P-67). No los confirma un especialista legal: los define el dueño del producto y los edita cada empresa, y algunos cada curso. Lo legal que los rodea es el mínimo de capacitaciones al año (P-10) y la capacitación dentro de la jornada (P-11).

| # | Clave | Qué define | Valor inicial | Alcance | Módulos |
|---|---|---|---|---|---|
| P-86 | `aul.passing_score_default` | Nota mínima de aprobación, en la escala del curso | Por definir | Empresa y curso | AUL, CAP |
| P-87 | `aul.quiz_max_attempts` | Intentos máximos por evaluación | 3 | Empresa y curso | AUL |
| P-88 | `aul.quiz_attempt_cooldown_hours` | Espera mínima entre intentos | 24 horas | Empresa y curso | AUL |
| P-89 | `aul.quiz_time_limit_minutes` | Tiempo límite de la evaluación; al agotarse se envía lo guardado | Por definir | Curso | AUL |
| P-90 | `aul.quiz_random_questions_default` | Preguntas que se sortean del banco en cada intento | Por definir | Curso | AUL |
| P-91 | `aul.quiz_answers_disclosure` | Cuándo se muestran las respuestas correctas | `after_pass` (never / after_pass / after_attempts_exhausted) | Curso | AUL |
| P-92 | `aul.activity_idle_timeout_minutes` | Inactividad que corta el conteo de permanencia real. **Es el parámetro que sostiene la acreditación de horas** | 10 minutos | Empresa | AUL, CAP |
| P-93 | `aul.heartbeat_interval_seconds` | Intervalo del latido de actividad | 60 segundos | Plataforma | AUL |
| P-94 | `aul.min_activity_ratio` | Proporción mínima de latidos con interacción para acreditar el tiempo | Por definir | Empresa | AUL |
| P-95 | `aul.video_min_watch_pct` | Porcentaje de video visto para marcar la actividad completada | 90 % | Curso | AUL |
| P-96 | `aul.max_concurrent_devices` | Dispositivos simultáneos por participante | 1 | Plataforma | AUL |
| P-97 | `aul.sequential_progress_default` | Recorrido secuencial por defecto | `false` | Curso | AUL |
| P-98 | `aul.completion_commitment_default` | Compromiso de culminación por defecto | `false` | Curso | AUL |
| P-99 | `aul.enrollment_start_deadline_days` | Plazo para iniciar un curso desde la matrícula | Por definir | Empresa | AUL |
| P-100 | `aul.inactivity_alert_days` | Días sin actividad tras los que se avisa al participante y a su jefatura | 7 días | Empresa | AUL, NOT |
| P-101 | `aul.certificate_min_hours` | Horas de permanencia real mínimas para emitir el certificado | Por definir | Curso | AUL, CAP |
| P-102 | `aul.certificate_validity_months_default` | Vigencia por defecto del certificado. **La vigencia que exige una norma sectorial manda sobre este valor** y es parámetro legal a confirmar | Por definir | Curso | AUL, CAP, FOT |
| P-103 | `aul.recertification_warning_days` | Anticipación del aviso de recapacitación | 60 días | Empresa | CAP, NOT |
| P-104 | `aul.trainer_can_enroll_default` | El capacitador puede matricular por defecto | `false` | Empresa y curso | AUL, USR |
| P-105 | `aul.recommendation_max_per_person_month` | Límite de recomendaciones por persona y mes (DA-28) | Por definir | Empresa | AUL, VTA |
| P-106 | `aul.recommendation_attribution_days` | Periodo de atribución de la conversión (DA-28) | 30 días | Empresa | AUL, VTA |
| P-107 | `aul.recommendation_discard_cooldown_days` | Espera antes de volver a recomendar un curso descartado (DA-28) | 90 días | Empresa | AUL, VTA |
| P-108 | `aul.video_provider_default` | Proveedor de video cuando la empresa no configuró el suyo: `vimeo`, `bunny_stream`, `cloudflare_stream`, `mux` o `s3_compatible` (DA-69) | Por definir | Plataforma | AUL |
| P-109 | `aul.video_signed_token_ttl_seconds` | Vida del token firmado de reproducción; vencido, el enlace deja de servir fuera del aula | 600 segundos | Plataforma y empresa | AUL, SEC |
| P-110 | `aul.video_upload_max_mb` | Tamaño máximo de un video | Por definir | Plataforma, por plan | AUL, SUS |
| P-111 | `aul.video_monthly_minutes_included` | Minutos de video entregados que incluye el plan antes de cobro adicional (DA-70) | Por definir | Plataforma, por plan | AUL, SUS |
| P-112 | `aul.video_download_allowed` | Permitir descargar el video del curso | `false` | Empresa y curso | AUL |
| P-113 | `aul.scorm_package_max_mb` | Tamaño máximo del paquete SCORM, cmi5 o xAPI | Por definir | Plataforma, por plan | AUL, SUS |
| P-114 | `aul.scorm_completion_source_default` | Qué cierra una lección de paquete: `package`, `activity_time` o `both` | `both` | Curso | AUL |
| P-115 | `aul.scorm_time_counts_for_hours` | Si el tiempo que declara el paquete acredita horas. **En falso, las horas salen de los latidos del aula**; el criterio de acreditación lo confirma un especialista SST | `false` | Empresa | AUL, CAP |
| P-116 | `aul.scorm_commit_token_ttl_minutes` | Vida del token con que el paquete guarda su estado | 120 minutos | Plataforma | AUL, SEC |
| P-117 | `aul.scorm_content_domain` | Dominio aislado desde el que se sirve el paquete descomprimido, sin cookies de la aplicación (DA-71) | Por definir | Plataforma | AUL, SEC |
| P-118 | `aul.xapi_statement_retention_months` | Conservación de las declaraciones xAPI tras cerrar la matrícula. **Dato personal de actividad: a confirmar con abogado de datos personales** | Por definir | Plataforma y empresa | AUL, SEC |
| P-119 | `aul.xapi_forward_to_lrs` | Reenviar al LRS del cliente las declaraciones que recibe el aula | `false` | Empresa | AUL |
| P-120 | `aul.forum_default_on_new_course` | Crear un foro de consultas al publicar un curso nuevo | `false` | Empresa | AUL |
| P-121 | `aul.forum_moderation_default` | Moderación de un foro nuevo: `none`, `after` o `before` | `after` | Empresa y foro | AUL |
| P-122 | `aul.forum_answer_sla_hours` | Plazo de respuesta del capacitador en el foro; alimenta el indicador | 48 horas | Empresa y foro | AUL, NOT |
| P-123 | `aul.forum_edit_window_minutes` | Ventana para editar el propio mensaje; después queda fijo | 15 minutos | Empresa | AUL |
| P-124 | `aul.forum_attachment_max_mb` | Tamaño máximo de un adjunto del foro | Por definir | Plataforma, por plan | AUL, DOC |
| P-125 | `aul.forum_reports_to_hide` | Reportes que ocultan un mensaje hasta que lo revise un moderador | 3 reportes | Empresa | AUL |
| P-126 | `aul.forum_retention_months` | Conservación de los mensajes tras archivar el curso. **Datos personales y, a la vez, evidencia: a confirmar con abogado de datos personales** | Por definir | Plataforma y empresa | AUL, SEC |
| P-127 | `aul.forum_daily_digest_hour` | Hora del resumen diario del foro | 8 | Empresa | AUL, NOT |

### 4.2 Indicadores sembrados (catálogo completo)

Se siembran como `kpi_definitions` globales (`company_id` nulo) con `required_feature` del módulo, así que solo aparecen si la empresa tiene el módulo contratado y activado. **89 indicadores en 45 de los 61 módulos.** Los 16 módulos sin indicador son de plataforma (usuarios, bitácora, notificaciones, firma, API, sitio web, suscripciones, modo consultora, app offline, asistente IA, paquetes sectoriales, tablero y la propia gestión de empresas y trabajadores) o comerciales (VTA, con sus propios reportes de venta); el programa de capacitación lo mide CAP.

Lo que cada columna decide:

- **Dirección** y los umbrales verde y ámbar dan el color del semáforo. Los umbrales son **por empresa**: el valor global sembrado es el punto de partida (DA-74).
- **Granularidad** es el periodo natural del indicador; el tablero puede acumular, no desagregar por debajo de ella.
- **Parámetro legal** es el valor con vigencia del que depende el cálculo. Si está `por_definir`, el indicador muestra «Parámetros pendientes» y no se calcula con un valor inventado.
- La **meta** del año no vive en el indicador: vive en el objetivo SST que lo mide (`sst_objectives.kpi_definition_id`), que es donde la Ley 29783 la pide. Los umbrales de color y la meta son cosas distintas.
- Los que dependen de horas-hombre o de personas se calculan además **por población**: toda la fuerza laboral, solo personal propio o solo contratistas (uno o todos), cada una con su propia base de horas (`man_hours.hours_worked` y `man_hours.contractor_hours`).

Los cuatro índices que nombra la R.M. 050-2013-TR son `frequency_index`, `severity_index`, `accident_rate` e `incidence_rate_diseases` (esta última sobre los **trabajadores expuestos al agente**, no sobre el total de la empresa). Los indicadores de resultados de la misma norma son `fatal_accidents_count`, `disabling_accidents_count`, `lost_days_count` y `dangerous_incidents_count`; de los de capacidad y competencia está sembrado `workers_reporting` (trabajadores que reportan actos o condiciones para prevenir accidentes).

| Indicador | Clave | Módulo | Unidad | Dirección | Granularidad | Parámetro legal |
|---|---|---|---|---|---|---|
| Índice de frecuencia | `frequency_index` | EST | índice | Menor es mejor | mensual | `frequency_index_factor` |
| Índice de gravedad | `severity_index` | EST | índice | Menor es mejor | mensual | `severity_index_factor` |
| Índice de accidentabilidad | `accident_rate` | EST | índice | Menor es mejor | mensual | `accident_rate_divisor` |
| Avance del Programa Anual SST | `passt_progress` | PAS | % | Mayor es mejor | mensual | — |
| Cumplimiento del programa de capacitación | `training_compliance` | CAP | % | Mayor es mejor | mensual | `min_trainings_per_year` |
| Inspecciones ejecutadas vs. programadas | `inspection_compliance` | INS | % | Mayor es mejor | mensual | — |
| Acciones correctivas vencidas | `corrective_actions_overdue` | ACR | acciones | Menor es mejor | diaria | — |
| Acciones correctivas cerradas a tiempo | `corrective_actions_closed` | ACR | % | Mayor es mejor | mensual | — |
| Trabajadores con EPP vigente según su puesto | `ppe_compliance` | EPP | % | Mayor es mejor | mensual | — |
| Trabajadores con aptitud médica vigente | `emo_valid` | EMO | % | Mayor es mejor | mensual | `emo_periodic_months` |
| Cumplimiento de requisitos legales | `legal_compliance` | MRL | % | Mayor es mejor | trimestral | — |
| Puntaje de línea base | `baseline_score` | LBA | % | Mayor es mejor | anual | — |
| Fotochecks habilitados | `credentials_enabled` | FOT | % | Mayor es mejor | diaria | — |
| Reportes de actos y condiciones | `substandard_reports` | ACT | reportes | Hacia la meta | mensual | — |
| Eventos notificados en plazo | `events_notified_on_time` | ACC | % | Mayor es mejor | mensual | `fatal_accident_notification_hours` |
| Cobertura de la matriz de capacitación por cargo | `cap_matrix_coverage` | CAP | % | Mayor es mejor | mensual | — |
| Trabajadores con todas sus capacitaciones vigentes | `cap_workers_fully_trained` | CAP | % | Mayor es mejor | mensual | — |
| Certificados por vencer dentro de la anticipación configurada | `cap_certificates_expiring` | CAP | certificados | Menor es mejor | diaria | `aul.recertification_warning_days` |
| Trabajadores con certificación vencida | `cap_certificates_expired` | CAP | trabajadores | Menor es mejor | diaria | — |
| Horas de capacitación por trabajador en el periodo | `cap_training_hours_per_worker` | CAP | horas | Mayor es mejor | mensual | `min_trainings_per_year` |
| Inducciones completadas antes del inicio de labores | `cap_induction_before_start` | CAP | % | Mayor es mejor | mensual | — |
| Avance promedio de los cursos en curso | `aul_course_progress` | AUL | % | Mayor es mejor | mensual | — |
| Tasa de aprobación por curso | `aul_pass_rate` | AUL | % | Mayor es mejor | mensual | `aul.passing_score_default` |
| Permanencia real promedio por curso | `aul_real_time_avg` | AUL | horas | Hacia la meta | mensual | `aul.activity_idle_timeout_minutes` |
| Cursos culminados dentro del compromiso de culminación | `aul_completion_on_commitment` | AUL | % | Mayor es mejor | mensual | — |
| Matrículas sin iniciar o sin actividad reciente | `aul_inactive_enrollments` | AUL | % | Menor es mejor | mensual | — |
| Aprobación en el primer intento | `aul_quiz_first_attempt_pass` | AUL | % | Mayor es mejor | mensual | `aul.quiz_max_attempts` |
| Conversión de recomendaciones a matrícula o compra | `aul_recommendation_conversion` | AUL | % | Mayor es mejor | mensual | `aul.recommendation_attribution_days` |
| Cursos activos por capacitador | `aul_trainer_load` | AUL | cursos | Hacia la meta | mensual | — |
| Consultas del foro respondidas dentro del plazo | `aul_forum_answer_sla` | AUL | % | Mayor es mejor | mensual | `aul.forum_answer_sla_hours` |
| Participación en los foros que cuentan para completar | `aul_forum_participation` | AUL | % | Mayor es mejor | mensual | — |
| Mensajes del foro pendientes de moderación | `aul_forum_moderation_backlog` | AUL | mensajes | Menor es mejor | diaria | `aul.forum_reports_to_hide` |
| Envíos de estado de paquetes SCORM rechazados | `aul_scorm_commit_failures` | AUL | % | Menor es mejor | mensual | `aul.scorm_commit_token_ttl_minutes` |
| Minutos de video entregados por el proveedor de la empresa | `aul_video_delivered_minutes` | AUL | minutos | Hacia la meta | mensual | `aul.video_monthly_minutes_included` |
| Videos que no terminaron de procesarse en el proveedor | `aul_video_processing_errors` | AUL | videos | Menor es mejor | diaria | — |
| Tasa de incidencia de enfermedades ocupacionales | `incidence_rate_diseases` | EST | índice | Menor es mejor | mensual | `frequency_index_factor` |
| Accidentes de trabajo mortales | `fatal_accidents_count` | EST | accidentes | Menor es mejor | mensual | `fatal_accident_notification_hours` |
| Accidentes de trabajo incapacitantes | `disabling_accidents_count` | EST | accidentes | Menor es mejor | mensual | — |
| Días perdidos por accidente de trabajo | `lost_days_count` | EST | días | Menor es mejor | mensual | `severity_index_factor` |
| Incidentes peligrosos | `dangerous_incidents_count` | EST | incidentes | Menor es mejor | mensual | `dangerous_incident_notification_hours` |
| Horas-hombre trabajadas registradas (base de todos los índices) | `man_hours_registered` | EST | horas | Hacia la meta | mensual | — |
| Cierre del registro de estadísticas del mes en plazo | `statistics_closed_on_time` | EST | % | Mayor es mejor | mensual | — |
| Puestos o procesos con IPERC vigente | `iperc_coverage` | IPC | % | Mayor es mejor | mensual | — |
| Riesgos intolerables o críticos sin control implementado | `iperc_critical_uncontrolled` | IPC | riesgos | Menor es mejor | mensual | — |
| IPERC con revisión vencida | `iperc_review_overdue` | IPC | % | Menor es mejor | mensual | — |
| Riesgos que bajaron de nivel tras implementar el control | `iperc_risk_reduction` | IPC | % | Mayor es mejor | trimestral | — |
| Investigaciones de accidentes cerradas dentro del plazo | `investigations_on_time` | INV | % | Mayor es mejor | mensual | `investigation_due_days` |
| Accidentes con acción correctiva derivada de la causa raíz | `investigation_root_cause_actions` | INV | % | Mayor es mejor | mensual | — |
| Auditorías ejecutadas vs. programadas | `audit_program_compliance` | AUI | % | Mayor es mejor | trimestral | `external_audit_frequency_years` |
| Hallazgos de auditoría cerrados en plazo | `audit_findings_closed` | AUI | % | Mayor es mejor | mensual | — |
| Reuniones del comité realizadas vs. exigidas | `committee_meetings_held` | COM | % | Mayor es mejor | mensual | `committee_ordinary_meeting_months` |
| Acuerdos del comité cumplidos | `committee_agreements_done` | COM | % | Mayor es mejor | mensual | — |
| Inspecciones del comité realizadas | `committee_inspections_done` | COM | % | Mayor es mejor | trimestral | `committee_inspection_frequency_months` |
| Registros obligatorios al día | `registers_up_to_date` | REG | % | Mayor es mejor | mensual | — |
| Trabajadores con RISST entregado y acusado | `risst_delivered` | RIS | % | Mayor es mejor | mensual | `risst_threshold_workers` |
| Documentos con acuse de recibo en plazo | `documents_acknowledged` | DOC | % | Mayor es mejor | mensual | — |
| Requerimientos de SUNAFIL atendidos en plazo | `sunafil_requirements_closed` | SUN | % | Mayor es mejor | mensual | — |
| Avance de los objetivos SST del año | `objectives_progress` | POL | % | Mayor es mejor | trimestral | — |
| Avance del Plan Anual de SST | `annual_plan_progress` | PLA | % | Mayor es mejor | mensual | — |
| Revisión por la dirección realizada en el año | `management_review_done` | RVD | % | Mayor es mejor | anual | — |
| Tiempo promedio de cierre de una acción correctiva | `corrective_action_closure_days` | ACR | días | Menor es mejor | mensual | — |
| Tiempo de respuesta a un reporte de acto o condición subestándar | `substandard_response_days` | ACT | días | Menor es mejor | mensual | — |
| Trabajadores que reportan actos o condiciones para prevenir accidentes | `workers_reporting` | ACT | % | Mayor es mejor | mensual | — |
| Índice de conducta segura (observaciones conformes) | `safe_behavior_index` | OBS | % | Mayor es mejor | mensual | — |
| Charlas de cinco minutos ejecutadas vs. programadas | `talks_executed` | CH5 | % | Mayor es mejor | mensual | — |
| Tareas de alto riesgo con ATS antes de iniciar | `ats_before_task` | ATS | % | Mayor es mejor | mensual | — |
| Permisos de alto riesgo cerrados con verificación en campo | `permits_closed_properly` | PTR | % | Mayor es mejor | mensual | — |
| Simulacros ejecutados vs. programados | `drills_executed` | SIM | % | Mayor es mejor | trimestral | — |
| Participación de trabajadores en simulacros | `drill_participation` | SIM | % | Mayor es mejor | trimestral | — |
| Equipos de emergencia y botiquines operativos y vigentes | `emergency_equipment_valid` | EQE | % | Mayor es mejor | mensual | — |
| Monitoreos de agentes ejecutados vs. programados | `monitoring_executed` | MAG | % | Mayor es mejor | trimestral | — |
| Mediciones sobre el límite permisible sin control implementado | `monitoring_above_limit` | MAG | mediciones | Menor es mejor | trimestral | `noise_action_level_dba` |
| Trabajadores evaluados en riesgo psicosocial | `psychosocial_coverage` | PSI | % | Mayor es mejor | anual | `psychosocial.monitoring_months` |
| Puestos en riesgo psicosocial alto con plan de intervención | `psychosocial_high_risk_plan` | PSI | % | Mayor es mejor | trimestral | — |
| Puestos críticos con evaluación ergonómica vigente | `ergonomic_assessments_done` | PSI | % | Mayor es mejor | trimestral | — |
| EMO realizados vs. programados en el año | `emo_program_compliance` | EMO | % | Mayor es mejor | mensual | `emo_periodic_months` |
| Trabajadores en vigilancia médica según su exposición | `surveillance_coverage` | VMD | % | Mayor es mejor | trimestral | — |
| Restricciones vigentes con ajuste de puesto implementado | `work_restrictions_applied` | VUL | % | Mayor es mejor | mensual | — |
| Tasa de ausentismo por descanso médico | `absenteeism_rate` | DES | % | Menor es mejor | mensual | — |
| Trabajadores de actividad de riesgo con SCTR vigente | `sctr_coverage` | SCT | % | Mayor es mejor | mensual | `sctr_required_high_risk` |
| Contratistas con acreditación vigente | `contractors_accredited` | CTR | % | Mayor es mejor | mensual | — |
| Trabajadores de contratista habilitados para ingresar | `contractor_workers_enabled` | ING | % | Mayor es mejor | mensual | — |
| Proveedores homologados vigentes | `suppliers_homologated` | HOM | % | Mayor es mejor | trimestral | — |
| Mapa de riesgos actualizado y publicado por sede | `risk_map_updated` | MAP | % | Mayor es mejor | trimestral | — |
| Tareas críticas con procedimiento (PETS) vigente | `procedures_valid` | PET | % | Mayor es mejor | trimestral | — |
| Cambios con evaluación de riesgo previa a su ejecución | `change_risk_assessed` | MOC | % | Mayor es mejor | trimestral | — |
| Ejecución del presupuesto SST del año | `budget_execution` | PRE | % | Hacia la meta | mensual | — |
| Cumplimiento de los requisitos ISO 45001 | `iso_requirements_compliance` | ISO | % | Mayor es mejor | trimestral | — |
| Compromisos ambientales cumplidos en plazo | `environmental_commitments` | AMB | % | Mayor es mejor | trimestral | — |

Los indicadores de salud ocupacional (`emo_program_compliance`, `surveillance_coverage`, `work_restrictions_applied`, `absenteeism_rate`) son **agregados y sin dato clínico**, y se muestran con el mínimo de personas de `min_group_size` para que no se pueda reidentificar a nadie.

### 4.1 Libro de Reclamaciones de EscudoSST (módulo WEB)

GRUPO DE SOLUCIONES CREATIVAS SAC, como proveedor que ofrece EscudoSST en el Perú, publica un **Libro de Reclamaciones virtual** en su sitio web. Todo lo siguiente es referencia de diseño y **se confirma con abogado** antes de publicar:

- Aviso y enlace visibles en todas las páginas del sitio (pie) y en el inicio de sesión.
- Hoja con contenido mínimo: código correlativo único, fecha y hora; datos del proveedor (razón social, RUC, domicilio legal, tomados de `site_settings`); datos del consumidor (nombre, documento, domicilio, teléfono, correo) y, si es menor de edad, del padre, madre o apoderado; bien contratado (producto o servicio) con descripción y monto si aplica; tipo **reclamo** (disconformidad con el producto o servicio) o **queja** (malestar respecto de la atención); detalle y pedido del consumidor.
- Constancia inmediata en pantalla, en PDF y por correo al consumidor, con copia al responsable.
- Respuesta escrita dentro de P-49, con prórroga justificada según P-50 comunicada al consumidor; seguimiento público por código.
- Conservación según P-51; las hojas no se eliminan ni se editan (correcciones como eventos).
- Reporte exportable para requerimientos de Indecopi (P-54).
- Es **distinto** del Libro de Reclamaciones que pueda necesitar una empresa cliente que vende cursos a consumidores en su catálogo ([VTA](modulos/M-VTA.md)); esa decisión sigue abierta en `13` (DA-27).

### 4.2 Herramientas de captación del sitio web (módulo WEB)

Todo lo siguiente es referencia de diseño, **a confirmar** por un especialista SST y un abogado antes de publicar:

- **Calculadora de multas SUNAFIL** (`/herramientas/calculadora-multas`): usa P-57 a P-61 vigentes a la fecha del cálculo. Las tablas de multas del D.S. 019-2006-TR (art. 48) y sus modificatorias distinguen microempresa, pequeña empresa y no MYPE, la gravedad de la infracción (leve, grave, muy grave; arts. 23 a 28 para SST) y el número de trabajadores afectados. La reducción por subsanación (P-61) depende de la etapa del procedimiento. El resultado es **referencial**, no es asesoría legal ni una liquidación de SUNAFIL, y se rotula «valores a confirmar» mientras algún parámetro tenga `to_confirm = true`. P-57 y P-60 deben coincidir con P-43 y P-44 (mismo valor y vigencia); la decisión de unificarlos está en `13` (DA-40).
- **Autodiagnóstico Ley 29783** (`/herramientas/autodiagnostico`): las preguntas iniciales se basan en las obligaciones de la Ley 29783 y del D.S. 005-2012-TR (política, IPERC, comité o supervisor, RISST, capacitaciones, registros del art. 33, EMO, investigación de accidentes) y en la guía de línea base de la R.M. 050-2013-TR. Se publican marcadas «a validar por especialista SST» (`to_validate = true`) hasta su revisión (DA-38). Los pesos y los cortes de nivel son ajustes internos, no valores legales.
- **Boletín normativo SST**: resume normas y criterios publicados; no interpreta casos concretos (ver §5).
- **Leads**: su conservación sigue P-62 y lo descrito en `10` §1.7 y §9.

### 4.3 Sitio web v1.5 y v1.5-b (módulo WEB)

Referencia de diseño, **a confirmar** con abogado antes de publicar:
- **Métricas y chatbot:** los eventos de métricas se conservan según P-63 y las conversaciones del chatbot según P-64; ambos con `to_confirm = true` (ver `10` §1.8 y §9).
- **Grabación de demos:** P-65 (`true`) exige consentimiento expreso; sin él no se graba.
- **Reseñas de Google:** P-66 limita la caché según los términos del proveedor.
- **Ventanas emergentes:** P-67 limita cuántas ve un visitante por visita; no se muestran en el Libro de Reclamaciones ni en las políticas.
- **Veracidad (Ley 29571):** sellos, integraciones («disponible», «beta», «planificada»), reseñas, cifras y la calculadora de ahorro deben ser veraces y comprobables; las normas sectoriales del sitio solo se citan si figuran en este documento y con la marca «a validar».

## 5. Fuera del alcance normativo de V1

- Normativa de otros países.
- Trámites ante la autoridad (el producto prepara información; no presenta).
- Interpretación jurídica de casos concretos.
