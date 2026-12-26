// Asistentes y paneles que crean registros. Cada lista tiene UN solo botón de crear: aquí se dice qué asistente abre y
// si también se ofrece el formulario. El panel puede estar en otra parte de la página, por eso se le avisa con un evento
// (asistentes en ventana) o se le lleva la vista (paneles con id «crear-…»).

import { useEffect, useRef } from "react";

export type CreateFlow = { id: string; title: string; detail: string; icon: string };
type Entry = { flows: CreateFlow[]; /** El formulario general también se ofrece. */ form?: { title: string; detail: string } };

export const CREATE_FLOWS: Record<string, Entry> = {
  baseline_assessments: { flows: [{ id: "lba", title: "Nuevo diagnóstico", detail: "Paso a paso, con la lista de preguntas.", icon: "checklist" }] },
  sst_events: { flows: [{ id: "acc", title: "Registrar evento", detail: "Paso a paso.", icon: "alert" }] },
  work_permits: { flows: [{ id: "ptr", title: "Solicitar PETAR", detail: "Paso a paso.", icon: "hardhat" }] },
  credentials: { flows: [{ id: "fot", title: "Emitir fotocheck", detail: "Revisa los requisitos y lo emite.", icon: "idcard" }] },
  annual_plans: { flows: [{ id: "pla", title: "Armar el plan", detail: "Une diagnóstico, política, objetivos y programas.", icon: "clipboard" }] },
  inspection_dossiers: { flows: [{ id: "sun", title: "Generar expediente", detail: "Paso a paso.", icon: "shield" }] },
  elections: { flows: [{ id: "com", title: "Nueva elección", detail: "Paso a paso.", icon: "people" }] },
  courses: { flows: [{ id: "aul", title: "Nuevo curso", detail: "Datos y configuración del curso.", icon: "graduation" }] },
  behavior_observations: { flows: [{ id: "obs", title: "Registrar observación", detail: "Con la lista de comportamientos.", icon: "eye" }] },
  safety_talks: {
    flows: [{ id: "ch5", title: "Registro rápido", detail: "Trae la lista de trabajadores del área para marcar quién asistió.", icon: "megaphone" }],
    form: { title: "Formulario completo", detail: "Para llenar todos los datos a mano." },
  },
  ppe_deliveries: {
    flows: [{ id: "epp", title: "Entrega rápida", detail: "Busca al trabajador y firma en el momento.", icon: "hardhat" }],
    form: { title: "Formulario completo", detail: "Para llenar todos los datos a mano." },
  },
  legal_requirements: {
    flows: [{ id: "mrl", title: "Elegir del catálogo de normas", detail: "Recomendado: la norma ya viene cargada.", icon: "scale" }],
    form: { title: "Escribirlo a mano", detail: "Si la norma no está en el catálogo." },
  },
  man_hours: {
    flows: [{ id: "est", title: "Usar el cálculo sugerido o Excel", detail: "El sistema propone las horas por sede.", icon: "calculator" }],
    form: { title: "Escribirlas a mano", detail: "Para registrar una sede y un mes." },
  },
  position_training_requirements: {
    flows: [
      { id: "cap-xls", title: "Importar desde Excel", detail: "Para cargar varios cargos de una vez. Se revisa antes de guardar.", icon: "download" },
      { id: "cap-prop", title: "Traer del IPERC y del programa", detail: "El sistema propone lo que ya pide tu IPERC y tu programa anual.", icon: "sparkle" },
    ],
    form: { title: "Llenar el formulario", detail: "Un cargo y una capacitación." },
  },
  ergonomic_assessments: {
    flows: [
      { id: "reba", title: "Método REBA", detail: "Posturas de todo el cuerpo. Calcula el puntaje.", icon: "calculator" },
      { id: "rula", title: "Método RULA", detail: "Brazos, cuello y tronco. Calcula el puntaje.", icon: "calculator" },
      { id: "owas", title: "Método OWAS", detail: "Espalda, brazos, piernas y carga. Calcula el puntaje.", icon: "calculator" },
      { id: "rm375", title: "Lista R.M. 375-2008-TR", detail: "Lista de verificación de la norma peruana.", icon: "checklist" },
      { id: "descanso", title: "Descanso sentado (Ley 32721)", detail: "Asientos y rotación de un puesto que trabaja de pie.", icon: "people" },
      { id: "teletrabajo", title: "Teletrabajo", detail: "El trabajador recibe el formulario oficial y lo devuelve lleno.", icon: "home" },
    ],
    form: { title: "Registrar un resultado", detail: "Si la evaluación ya se hizo fuera del sistema." },
  },
};

/** Abre el asistente o lleva la vista a su panel. Devuelve false si no está en esta página. */
export function startCreate(id: string): boolean {
  if (!window.dispatchEvent(new CustomEvent(`escudo:create:${id}`, { cancelable: true }))) return true;
  const el = document.getElementById(`crear-${id}`);
  if (!el) return false;
  if (el instanceof HTMLDetailsElement) el.open = true;
  el.scrollIntoView({ behavior: "smooth", block: "start" });
  setTimeout(() => el.querySelector<HTMLElement>("input:not([type=file]), select, textarea, [role=combobox]")?.focus({ preventScroll: true }), 350);
  return true;
}

/** El asistente escucha el botón de crear de la lista. */
export function useCreateFlow(id: string, open: () => void, enabled = true) {
  const fn = useRef(open);
  fn.current = open;
  useEffect(() => {
    if (!enabled) return;
    const h = (e: Event) => { e.preventDefault(); fn.current(); };
    window.addEventListener(`escudo:create:${id}`, h);
    return () => window.removeEventListener(`escudo:create:${id}`, h);
  }, [id, enabled]);
}
