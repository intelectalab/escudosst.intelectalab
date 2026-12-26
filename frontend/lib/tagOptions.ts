// Campos de lista cuyos valores son códigos internos: se eligen marcando casillas con su explicación, no escribiéndolos.

export type TagOption = { value: string; title: string; detail?: string; /** Permiso muy amplio: va plegado aparte. */ wide?: boolean };

export const TAG_OPTIONS: Record<string, TagOption[]> = {
  "api_clients.scopes": [
    { value: "read", title: "Ver todo lo permitido", detail: "Lee todas las listas de abajo. No incluye la aptitud médica.", wide: true },
    { value: "workers.read", title: "Ver trabajadores" },
    { value: "workers.write", title: "Crear y actualizar trabajadores", detail: "Por ejemplo, desde la planilla." },
    { value: "areas.read", title: "Ver sedes y áreas" },
    { value: "areas.write", title: "Crear y actualizar áreas" },
    { value: "positions.read", title: "Ver puestos" },
    { value: "positions.write", title: "Crear y actualizar puestos" },
    { value: "trainings.read", title: "Ver capacitaciones" },
    { value: "trainings.write", title: "Registrar capacitaciones y asistencias" },
    { value: "events.read", title: "Ver accidentes e incidentes" },
    { value: "actions.read", title: "Ver acciones correctivas" },
    { value: "inspections.read", title: "Ver inspecciones" },
    { value: "credentials.read", title: "Ver fotochecks" },
    { value: "access_events.read", title: "Ver ingresos y salidas" },
    { value: "fitness.read", title: "Ver si está apto o no", detail: "Dato de salud: el médico ocupacional debe aprobarlo aparte. Nunca muestra diagnósticos." },
    { value: "write", title: "Crear y actualizar todo lo permitido", detail: "Solo si el otro sistema lo necesita.", wide: true },
    { value: "*", title: "Ver y cambiar todo lo permitido", detail: "Es el permiso más amplio. Evítalo si puedes.", wide: true },
  ],
  "webhooks.event_codes": [
    { value: "worker.created", title: "Se registró un trabajador" },
    { value: "worker.terminated", title: "Se cesó a un trabajador" },
    { value: "worker.position_changed", title: "Un trabajador cambió de puesto" },
    { value: "event.created", title: "Se registró un accidente o incidente" },
    { value: "report.received", title: "Llegó un reporte de acto o condición insegura" },
    { value: "action.created", title: "Se creó una acción correctiva" },
    { value: "action.verified", title: "Se verificó una acción correctiva" },
    { value: "inspection.completed", title: "Se terminó una inspección" },
    { value: "training.certificate_issued", title: "Se emitió un certificado" },
    { value: "credential.status_changed", title: "Cambió el estado de un fotocheck" },
  ],
};
