# M-PSI · 3.4 Riesgos ergonómicos y psicosociales

## 1. Encabezado

| Campo | Valor |
|---|---|
| Código | `PSI` |
| Número | 3.4 |
| Nombre | Riesgos ergonómicos y psicosociales |
| Grupo | 3. Gestión de riesgos |
| Plan | P · Profesional |
| Fase | 2 · Plan Profesional |
| Origen | Ley |
| Resuelve | Evaluaciones, encuestas y monitoreo periódico de factores psicosociales con reporte al Comité SST |
| Tablas del catálogo | `ergonomic_assessments`, `psychosocial_surveys`, `psychosocial_responses` |
| Dependencias | [TRB](M-TRB.md) (Trabajadores y legajo), [IPC](M-IPC.md) (Matriz IPERC), [ACR](M-ACR.md) (Acciones correctivas), [COM](M-COM.md) (Comité o Supervisor SST), [INS](M-INS.md) (Inspecciones), [RIS](M-RIS.md) (RISST) |
| Prefijo de permisos | `psi.<tabla>.<acción>` |

## 2. Objetivo y problema que resuelve

**Objetivo.** Evaluar riesgos disergonómicos por puesto (métodos configurables) y aplicar encuestas psicosociales anónimas, con resultados agregados y planes de acción.

**Problema que resuelve.** La norma de ergonomía y los factores psicosociales se cumplen poco; las encuestas en papel no garantizan anonimato y nadie analiza los resultados.

## 3. Base normativa

- R.M. 375-2008-TR: norma básica de ergonomía y procedimiento de evaluación de riesgo disergonómico (lista de verificación).
- Ley 29783, art. 56 y D.S. 005-2012-TR, art. 103: factores de riesgo psicosocial.
- Ley 29733: respuestas de encuestas como datos sensibles si permiten identificar; anonimato.
- Ley 30947 y D.S. 007-2020-SA, art. 14.2: las instituciones privadas que no brindan atenciones de salud mental realizan actividades preventivas frente a los riesgos psicosociales, con monitoreo periódico cuantitativo y cualitativo y presentación de resultados al Comité SST. Existe precedente vinculante del Tribunal de Fiscalización Laboral de que la vigilancia de la salud incluye la salud mental; la omisión puede sancionarse como infracción muy grave. Por esto el módulo pasó al plan Profesional y a la fase 2 el 14/11/2026.
- Ley 32721 («Ley Silla», vigente 09/07/2026): derecho al descanso sentado desde 3 horas continuas de pie; asientos con respaldo y condiciones ergonómicas mínimas; el sistema proporcional y rotativo solo cumple si la rotación es organizada, razonable y documentada. Parámetros P-74 a P-78.
- Ley 31572, D.S. 002-2023-TR, D.S. 009-2026-TR y R.M. 051-2026-TR: evaluación de riesgos del espacio de teletrabajo (física o digital, con aviso previo de P-79) y formulario oficial de autoevaluación (P-80), con instrucción previa al trabajador.

> Todo valor legal citado (plazos, periodicidades, umbrales, factores) se implementa como parámetro con vigencia y queda «a confirmar por especialista SST/legal»; nunca como constante en código.

## 4. Roles y permisos

| Rol | Qué hace en el módulo | Permisos |
|---|---|---|
| Jefe SST / Responsable del SG-SST (`sst_manager`) | Programa evaluaciones y encuestas; analiza resultados | `psi.ergonomic_assessments.create`, `psi.psychosocial_surveys.create`, `psi.psychosocial_surveys.view` |
| Jefe de área / línea (`area_lead`) | Facilita evaluaciones ergonómicas de su área | `psi.ergonomic_assessments.create` |
| Trabajador (`worker`) | Responde encuestas de forma anónima | `psi.psychosocial_responses.create` |
| Médico ocupacional (`occupational_doctor`) | Consulta resultados para vigilancia | `psi.ergonomic_assessments.view` |

Roles no listados no tienen acceso al módulo. Los permisos se acotan además por `membership_scopes` (sede/área) y por el plan contratado (feature flag del módulo).

## 5. Tablas

| Tabla | Base | Propósito | Campos (del modelo de datos) |
|---|---|---|---|
| `ergonomic_assessments` | principal | Evaluación por puesto | `position_id` → `positions`, `worker_id` → `workers`, `area_id` → `areas`, `method` (REBA, RULA, OWAS, NIOSH, OCRA, checklist_rm375, …), `assessed_on`, `assessor_user_id` → `users`, `score`, `risk_level` (low, medium, high, very_high), `findings`, `recommendations`, `file_id` → `files`, `corrective_action_id` → `corrective_actions`, `status` (draft, completed, reviewed) |
| `psychosocial_surveys` | principal | Encuesta | `title`, `instrument` (istas21, copsoq, custom), `instrument_version`, `starts_on`, `ends_on`, `is_anonymous`, `min_responses_param`, `target_scope`, `questions`, `results`, `report_file_id` → `files`, `status` (draft, open, closed, reported) |
| `psychosocial_responses` | principal | Respuesta anónima | `survey_id` → `psychosocial_surveys`, `respondent_token_hash`, `worker_id` → `workers`, `site_id` → `sites`, `area_id` → `areas`, `answers`, `demographics`, `submitted_at` |

Todas las tablas de empresa llevan las columnas estándar (`id` UUID v7, `company_id`, `created_at`, `updated_at`, `created_by`, `updated_by`, `deleted_at`) salvo las inalterables, y quedan bajo RLS por `app.company_id`.

Los nombres de columna de esta sección se generan desde `tools/db/modelo_main.txt` y `tools/db/modelo_medical.txt`: son los del esquema, no una redacción aparte. Tipos, valores por defecto, índices y restricciones completos en [`docs/04-modelo-de-datos.md`](../04-modelo-de-datos.md) y en `database/schema_main.sql`.

## 6. Pantallas

| ID | Pantalla | Propósito | Elementos principales |
|---|---|---|---|
| SCR-PSI-01 | Evaluaciones ergonómicas | Lista por puesto | Método, puntaje, nivel, recomendaciones |
| SCR-PSI-02 | Formulario ergonómico | Captura | Lista de verificación del método elegido; fotos; cálculo |
| SCR-PSI-03 | Encuestas | Programación | Instrumento, segmentos, fechas, participación |
| SCR-PSI-04 | Responder encuesta (app del trabajador) | Anónimo | Preguntas en tarjetas; aviso de anonimato |
| SCR-PSI-05 | Resultados psicosociales | Agregados | Dimensiones por segmento con semáforo; segmentos bajo `min_group_size` ocultos |

## 7. Flujos principales

1. Ergonomía: se evalúa cada puesto con el método elegido; niveles altos generan acciones y revisión del IPERC.
2. Psicosocial: se abre la encuesta; cada trabajador recibe token único; responde de forma anónima; al cerrar se calculan dimensiones por segmento.

## 8. Reglas de negocio

- **RN-PSI-01.** Las respuestas psicosociales no guardan `worker_id`; el token solo impide responder dos veces.
- **RN-PSI-02.** No se muestran resultados de segmentos con menos de `min_group_size` respuestas.
- **RN-PSI-03.** Un nivel ergonómico alto exige acción correctiva y marca el IPERC del puesto para revisión.
- **RN-PSI-04.** El instrumento y su baremo son configurables y versionados.
- **RN-PSI-05.** Los resultados solo se calculan tras el cierre de la encuesta.
- **RN-PSI-06.** El monitoreo de factores psicosociales se programa con la periodicidad del parámetro `psychosocial.monitoring_months` (`to_confirm`) y su cierre exige registrar la presentación de resultados al Comité SST; sin esa constancia la encuesta no pasa a `reported`.
- **RN-PSI-07.** La autoevaluación de riesgos del puesto de teletrabajo se guarda como evaluación ergonómica de método `self_assessment_telework` y no se puede responder antes de registrar la instrucción previa al trabajador; la evaluación del espacio por el empleador exige el aviso mínimo de `telework.risk_assessment_notice_hours`.
- **RN-PSI-08.** Un puesto marcado con bipedestación prolongada (umbral `chair.prolonged_standing_hours`) exige declarar su esquema de asientos: individual, o proporcional y rotativo con su cantidad y su regla de rotación. Un puesto exceptuado por postura inherente o riesgo objetivo exige registrar en su lugar las pausas activas, la rotación de tareas o los descansos equivalentes.
- **RN-PSI-09.** La verificación del descanso sentado se ejecuta como inspección de tipo `standing_rest`: toda respuesta «no cumple» exige describir el hallazgo, y el hallazgo abierto mantiene el puesto en incumplimiento en el tablero.

## 9. Estados y transiciones

| Entidad | Estados | Transiciones |
|---|---|---|
| psychosocial_surveys | draft → open → closed → analyzed | |

## 10. Notificaciones y alertas

| Evento | Destinatario | Canal | Anticipación / momento (parámetro) |
|---|---|---|---|
| Encuesta abierta | Trabajadores del alcance | App, WhatsApp | Al abrir; recordatorio antes del cierre |
| Evaluación ergonómica con nivel alto | Jefe SST | App | Inmediato |

Los envíos se hacen mediante el módulo [NOT](M-NOT.md); cada regla es configurable por empresa y respeta las preferencias del usuario.

## 11. Reportes y exportaciones

- Informe ergonómico por puesto; resultados psicosociales agregados (insumo del registro de monitoreo de factores disergonómicos y psicosociales en [REG](M-REG.md)).

## 12. Integración con otros módulos

**Consume:**

- [TRB](M-TRB.md), [IPC](M-IPC.md).

**Produce:**

- Acciones en [ACR](M-ACR.md); revisión de [IPC](M-IPC.md).

## 13. Criterios de aceptación clave

1. **Dado** una encuesta con un área de 3 respuestas y `min_group_size` 5, **cuando** se ven resultados, **entonces** esa área no aparece desagregada.
2. **Dado** un trabajador que ya respondió, **cuando** intenta otra vez, **entonces** se rechaza.
3. **Dado** una evaluación REBA con nivel alto, **cuando** se guarda, **entonces** se crea la acción correctiva.
4. **Dado** la tabla de respuestas, **cuando** se inspecciona, **entonces** no contiene identificador del trabajador.
5. **Dado** una encuesta abierta, **cuando** se piden resultados, **entonces** no están disponibles.

## 14. Fuera de alcance y preguntas abiertas

**Fuera de alcance:**

- Intervención psicológica individual.

**Preguntas abiertas:**

- ¿Qué instrumento psicosocial validado se licenciará (p. ej. ISTAS21/CoPsoQ)?
