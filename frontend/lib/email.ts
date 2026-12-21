// Correo entregable, igual que la regla «email» del servidor (App\Core\Validation\StrictValidator):
// sin tildes, ñ ni espacios y con dominio completo. Aquí se dice qué está mal antes de guardar.

const LOCAL = /^[A-Za-z0-9_%+-]+(\.[A-Za-z0-9_%+-]+)*$/;
const DOMAIN = /^([A-Za-z0-9]([A-Za-z0-9-]{0,61}[A-Za-z0-9])?\.)+[A-Za-z]{2,63}$/;

/** Motivo por el que el correo no sirve, o undefined si está bien (o vacío: el campo obligatorio lo valida el formulario). */
export function emailProblem(value: string): string | undefined {
  const v = value.trim();
  if (!v) return undefined;
  if (/\s/.test(v)) return "El correo no puede tener espacios.";
  if (/[^\x00-\x7F]/.test(v)) {
    const odd = Array.from(new Set(v.match(/[^\x00-\x7F]/g) ?? [])).join(" ");
    return `El correo no puede llevar tildes ni ñ (${odd}): escríbelo sin ellas, por ejemplo «jose» en lugar de «josé».`;
  }
  const at = v.split("@");
  if (at.length !== 2 || !at[0]) return "Falta la @ o lo que va antes de ella (por ejemplo, nombre@empresa.com).";
  if (!at[1]) return "Falta el dominio después de la @ (por ejemplo, empresa.com).";
  if (!LOCAL.test(at[0])) return "Antes de la @ solo van letras, números y . _ - + (sin punto al inicio, al final ni dos seguidos).";
  if (!DOMAIN.test(at[1])) return `El dominio «${at[1]}» está incompleto: debe terminar en algo como .com o .pe.`;
  if (v.length > 160) return "El correo es demasiado largo.";
  return undefined;
}
