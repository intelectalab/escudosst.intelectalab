// Separa un aviso en título, detalle y texto del botón: «¿Archivar 3 registros? Salen de las listas.» →
// título «¿Archivar 3 registros?», detalle «Salen de las listas.» y botón «Sí, archivar».

const DANGER = new Set(["archivar", "eliminar", "borrar", "quitar", "quitarle", "anular", "revocar", "descartar", "desvincular", "desconectar", "desinstalar", "cancelar", "retirar"]);

export function splitMessage(message: string): { title: string; body: string; confirmLabel: string; danger: boolean } {
  const text = message.trim();
  const lead = text.startsWith("¿") ? text.match(/^¿[^?]*\?/)?.[0] : undefined;
  const tail = lead ? undefined : text.match(/¿[^¿?]*\?$/)?.[0];
  const question = lead ?? tail;
  const verb = question?.slice(1).match(/^([\p{L}]+)/u)?.[1].toLowerCase() ?? "";
  const named = /(ar|er|ir)$/.test(verb) && verb !== "continuar";
  return {
    title: lead ?? (tail && named ? tail : tail ? "Antes de continuar" : text),
    body: lead ? text.slice(lead.length).trim() : tail ? text.slice(0, -tail.length).trim() : "",
    confirmLabel: named ? `Sí, ${verb}` : "Sí, continuar",
    danger: DANGER.has(verb),
  };
}
