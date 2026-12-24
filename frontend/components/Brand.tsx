import { BrandLogo } from "@/components/BrandLogo";

const OWN = "EscudoSST";

/**
 * Marca de fábrica: se usa cuando el dueño no subió un logo en Sitio web › Marca.
 * Si cambió el nombre comercial, se muestra el escudo con ese nombre; si no, el logo completo de EscudoSST.
 * `textClass`: color del nombre (el sitio público usa su azul propio, que no cambia con el modo oscuro del sistema).
 */
export function Brand({ light = false, name = OWN, compact = false, textClass }: { light?: boolean; name?: string; compact?: boolean; textClass?: string }) {
  const own = name === OWN && !compact;
  return (
    <BrandLogo
      src={own ? "/marca/logo-escudosst.png" : "/marca/escudo.png"}
      name={name}
      plate={light}
      compact={compact}
      height={own && light ? 30 : 34}
      textClass={light ? "text-white" : (textClass ?? "text-fg")}
    />
  );
}
