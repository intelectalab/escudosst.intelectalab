"use client";

// Logo de la marca, propio o subido en Sitio web › Marca. Un logo ancho ya trae el nombre dibujado: en ese caso no se
// repite el texto al lado. Un logo cuadrado (solo el símbolo) sí va acompañado del nombre comercial.

import { useEffect, useRef, useState } from "react";

const WIDE = 2; // ancho ÷ alto desde el que se entiende que el logo incluye el nombre

export function BrandLogo({ src, name, plate = false, compact = false, textClass = "text-fg", height = 34 }: {
  src: string;
  name: string;
  /** Placa blanca: para un logo de fondo claro sobre azul. */
  plate?: boolean;
  compact?: boolean;
  textClass?: string;
  height?: number;
}) {
  const ref = useRef<HTMLImageElement>(null);
  const [wide, setWide] = useState<boolean | null>(null);
  const measure = () => {
    const i = ref.current;
    if (i?.naturalWidth && i.naturalHeight) setWide(i.naturalWidth / i.naturalHeight >= WIDE);
  };
  // La imagen puede haber cargado antes de que React tome la página.
  useEffect(measure, [src]);

  return (
    <span className="flex min-w-0 items-center gap-2.5">
      <span className={`flex shrink-0 items-center ${plate ? "rounded bg-white px-2 py-1" : "brand-adapt"}`}>
        {/* eslint-disable-next-line @next/next/no-img-element -- archivo de marca de tamaño variable */}
        <img
          ref={ref}
          src={src}
          alt={wide === false && !compact ? "" : name}
          onLoad={measure}
          style={{ height: compact ? Math.min(height, 28) : height }}
          className={`w-auto object-contain ${compact ? "max-w-[34px]" : "max-w-[200px]"}`}
        />
      </span>
      {wide === false && !compact && <span className={`truncate font-display text-xl font-semibold ${textClass}`}>{name}</span>}
    </span>
  );
}
