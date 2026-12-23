"use client";

// API y webhooks explicados para quien administra la empresa: qué es cada uno, quién hace cada paso y qué se entrega al
// área de sistemas. Los botones de crear están en las pestañas «Clientes de API» y «Webhooks».

import { useState } from "react";
import { Icon } from "@/components/ui/Icon";
import { API_URL } from "@/lib/api";

type Step = [title: string, detail: string, who: "Tú" | "Sistemas"];
const FLOWS: { key: string; icon: string; title: string; when: string; steps: Step[] }[] = [
  {
    key: "api", icon: "key", title: "Que otro sistema lea o envíe datos (API)",
    when: "Por ejemplo, para que la planilla registre sola a los trabajadores nuevos.",
    steps: [
      ["Crea la llave", "En «Clientes de API», pulsa «Nuevo». Escribe el nombre del otro sistema y marca qué puede ver o cambiar. Lo demás es opcional.", "Tú"],
      ["Copia los datos", "EscudoSST crea la clave y el secreto. El secreto se muestra una sola vez: usa «Copiar todo».", "Tú"],
      ["Entrégalos a sistemas", "Dáselos a quien maneja el otro sistema, por un medio seguro. No los publiques ni los mandes a un grupo.", "Tú"],
      ["Se conecta el otro sistema", "Pone los datos en su configuración. Cuando funcione, verás la fecha en la columna «Último uso».", "Sistemas"],
    ],
  },
  {
    key: "webhook", icon: "bell", title: "Que EscudoSST avise a otro sistema (webhook)",
    when: "Por ejemplo, para que otro sistema se entere al momento de un accidente.",
    steps: [
      ["Pide la dirección", "El otro sistema debe tener una dirección que reciba avisos. Empieza con https:// y te la da su área de sistemas.", "Sistemas"],
      ["Crea el webhook", "En «Webhooks», pulsa «Nuevo». Escribe un nombre, pega la dirección y marca de qué quieres avisar.", "Tú"],
      ["Copia el secreto", "Sirve para que el otro sistema compruebe que el aviso viene de EscudoSST. Se muestra una sola vez: entrégalo a sistemas.", "Tú"],
      ["Envía una prueba", "Abre el webhook y pulsa «Enviar prueba». El resultado aparece ahí y en «Entregas».", "Tú"],
    ],
  },
];

export function ApiGuide() {
  const [open, setOpen] = useState<string | null>(null);
  return (
    <section className="space-y-3 rounded-xl border border-line bg-surface p-4 text-sm">
      <div>
        <h2 className="font-semibold">¿Qué quieres conectar?</h2>
        <p className="text-muted">Es opcional: solo se usa si tu empresa tiene otro sistema. Elige uno para ver los pasos.</p>
      </div>
      <div className="grid gap-3 md:grid-cols-2">
        {FLOWS.map((f) => (
          <button key={f.key} type="button" aria-expanded={open === f.key} onClick={() => setOpen(open === f.key ? null : f.key)}
            className={`flex items-start gap-3 rounded-xl border p-3 text-left transition-colors ${open === f.key ? "border-brand bg-brand-soft/40" : "border-line hover:border-brand/60"}`}>
            <span className="grid h-9 w-9 shrink-0 place-items-center rounded-lg bg-brand-soft text-brand-strong" aria-hidden="true"><Icon name={f.icon} size={18} /></span>
            <span><span className="block font-semibold">{f.title}</span><span className="block text-xs text-muted">{f.when}</span></span>
          </button>
        ))}
      </div>
      {FLOWS.filter((f) => f.key === open).map((f) => (
        <ol key={f.key} className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
          {f.steps.map(([t, d, who], i) => (
            <li key={t} className="rounded-xl bg-bg p-3">
              <span className="flex items-center justify-between gap-2">
                <span className="grid h-6 w-6 place-items-center rounded-full bg-brand text-xs font-bold text-white">{i + 1}</span>
                <span className="text-xs text-muted">Lo hace: <b>{who === "Tú" ? "tú" : "sistemas"}</b></span>
              </span>
              <b className="mt-2 block">{t}</b>
              <span className="block text-xs leading-relaxed text-muted">{d}</span>
            </li>
          ))}
        </ol>
      ))}
      <details className="text-xs text-muted">
        <summary className="cursor-pointer font-semibold text-brand">Datos técnicos (para el área de sistemas)</summary>
        <p className="mt-1">Dirección: <code>{API_URL}/api/v1/ext/v1</code>, con las cabeceras X-Company-Id, X-Api-Key y X-Api-Secret. También está en <code>/api/public/v1</code> con token OAuth2 (POST /api/public/v1/oauth/token, client_credentials). Las altas aceptan Idempotency-Key.</p>
      </details>
    </section>
  );
}
