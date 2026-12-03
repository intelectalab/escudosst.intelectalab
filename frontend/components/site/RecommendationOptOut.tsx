"use client";

// Confirmación de la baja de las recomendaciones de cursos (sin sesión). El participante externo retira su consentimiento de
// publicidad (lo puede volver a dar en su portal); el trabajador deja de recibir las recomendaciones que no son capacitación
// obligatoria de su puesto.

import { useEffect, useState } from "react";
import { Icon } from "@/components/ui/Icon";

const API = process.env.NEXT_PUBLIC_API_URL ?? "http://localhost:8000";
type Who = { company: string; name: string; kind: "worker" | "external"; done: boolean };

export function RecommendationOptOut({ token }: { token: string }) {
  const [who, setWho] = useState<Who | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [saving, setSaving] = useState(false);
  const url = `${API}/api/v1/public/recommendations/unsubscribe/${encodeURIComponent(token)}`;

  useEffect(() => {
    fetch(url, { headers: { Accept: "application/json" } })
      .then(async (r) => (r.ok ? setWho(((await r.json()) as { data: Who }).data) : setError("El enlace para darte de baja no es válido o ya no está disponible.")))
      .catch(() => setError("No hay conexión. Inténtalo otra vez en unos minutos."));
  }, [url]);

  const confirm = async () => {
    setSaving(true);
    try {
      const r = await fetch(url, { method: "POST", headers: { Accept: "application/json" } });
      if (r.ok) setWho(((await r.json()) as { data: Who }).data);
      else setError(r.status === 429 ? "Hiciste varios intentos seguidos. Espera unos minutos." : "No pudimos registrar tu baja. Inténtalo otra vez.");
    } catch {
      setError("No hay conexión. Inténtalo otra vez en unos minutos.");
    }
    setSaving(false);
  };

  return (
    <div className="site-card mx-auto max-w-lg space-y-4 p-10 text-center">
      <Icon name={who?.done ? "check" : "mail"} size={30} className="mx-auto text-[var(--site-text-2)]" />
      {error ? (
        <p className="text-[var(--site-text-2)]">{error}</p>
      ) : !who ? (
        <p className="text-[var(--site-text-2)]">Cargando…</p>
      ) : who.done ? (
        <>
          <h1 className="font-display text-2xl font-bold text-[var(--site-navy-title)]">Listo, {who.name}</h1>
          <p className="text-[var(--site-text-2)]">
            {who.kind === "external"
              ? `Ya no recibirás recomendaciones de cursos de ${who.company} por correo ni WhatsApp. Si cambias de opinión, puedes volver a aceptarlas en tu portal.`
              : `Ya no recibirás recomendaciones de cursos de ${who.company} por correo ni WhatsApp. Te seguirán llegando los cursos que exige tu puesto y las recapacitaciones.`}
          </p>
        </>
      ) : (
        <>
          <h1 className="font-display text-2xl font-bold text-[var(--site-navy-title)]">¿Dejar de recibir recomendaciones?</h1>
          <p className="text-[var(--site-text-2)]">
            {who.name}, confirma que ya no quieres recibir recomendaciones de cursos de {who.company} por correo ni WhatsApp.
          </p>
          <button type="button" onClick={confirm} disabled={saving} className="rounded-xl bg-[var(--site-action)] px-5 py-2.5 font-semibold text-white disabled:opacity-60">
            {saving ? "Guardando…" : "Sí, darme de baja"}
          </button>
        </>
      )}
    </div>
  );
}
