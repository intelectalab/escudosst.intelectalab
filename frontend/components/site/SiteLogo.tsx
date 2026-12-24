// Marca del sitio: el logo que subió el dueño en Sitio web › Marca; si no hay, el de EscudoSST.
// El nombre comercial se escribe al lado solo si el logo no lo trae (ver BrandLogo).
// `light` = sobre fondo oscuro (pie): usa el «logo para fondo oscuro»; si no lo subieron, el normal sobre una placa blanca.

import { Brand } from "@/components/Brand";
import { BrandLogo } from "@/components/BrandLogo";

export function SiteLogo({ src, darkSrc = null, alt, light = false }: { src: string | null; darkSrc?: string | null; alt: string; light?: boolean }) {
  const file = light ? (darkSrc ?? src) : src;
  const textClass = light ? "text-white" : "text-[var(--site-navy-title)]";
  if (!file) return <Brand light={light} name={alt} textClass={textClass} />;
  return <BrandLogo src={file} name={alt} plate={light && !darkSrc} textClass={textClass} height={36} />;
}
