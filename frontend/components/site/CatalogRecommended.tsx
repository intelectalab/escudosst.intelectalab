"use client";

// SCR-VTA-13 · «Recomendados para ti» en el catálogo público: si quien mira inició sesión como participante (o representante
// de una empresa compradora) de esta empresa, se muestran los cursos que se le recomendaron. Sin sesión no se muestra nada.

import { useEffect, useState } from "react";
import { OfferCard } from "@/components/site/CourseCatalog";
import { API_URL } from "@/lib/api";
import type { CatalogOffer } from "@/lib/courseCatalog";
import { session } from "@/lib/session";

type Recommended = CatalogOffer & { recommendation_id: string; reason: string | null };

export function CatalogRecommended({ catalog }: { catalog: string }) {
  const [offers, setOffers] = useState<Recommended[]>([]);

  useEffect(() => {
    const token = session.getToken();
    const company = session.getCompanyId();
    if (!token || !company) return;
    // fetch directo (no api()): una sesión vencida no debe sacar al visitante del catálogo.
    fetch(`${API_URL}/api/v1/vta/catalog/recommended`, { headers: { Accept: "application/json", Authorization: `Bearer ${token}`, "X-Company-Id": company } })
      .then((r) => (r.ok ? r.json() : null))
      .then((j: { data: { catalog: string; offers: Recommended[] } } | null) => {
        if (j && j.data.catalog.toLowerCase() === catalog.toLowerCase()) setOffers(j.data.offers);
      })
      .catch(() => undefined);
  }, [catalog]);

  if (!offers.length) return null;
  const click = (id: string) => {
    const token = session.getToken();
    const company = session.getCompanyId();
    if (!token || !company) return;
    void fetch(`${API_URL}/api/v1/vta/portal/recommendations/${id}`, {
      method: "POST",
      headers: { Accept: "application/json", "Content-Type": "application/json", Authorization: `Bearer ${token}`, "X-Company-Id": company },
      body: JSON.stringify({ action: "click" }),
    }).catch(() => undefined);
  };

  return (
    <div className="space-y-4">
      <h2 className="font-display text-2xl font-bold text-[var(--site-navy-title)]">Recomendados para ti</h2>
      <div className="grid grid-cols-1 gap-5 sm:grid-cols-2 lg:grid-cols-3">
        {offers.map((o) => (
          <div key={o.slug} className="flex flex-col gap-2">
            <OfferCard catalog={catalog} o={o} onOpen={() => click(o.recommendation_id)} />
            {o.reason && <p className="px-1 text-sm text-[var(--site-text-2)]">{o.reason}</p>}
          </div>
        ))}
      </div>
    </div>
  );
}
