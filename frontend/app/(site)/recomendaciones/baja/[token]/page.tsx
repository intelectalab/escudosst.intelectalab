// Baja de las recomendaciones de cursos desde el enlace del correo o WhatsApp (M-AUL RN-AUL-29/30, M-VTA RN-VTA-22).

import type { Metadata } from "next";
import { RecommendationOptOut } from "@/components/site/RecommendationOptOut";

export const metadata: Metadata = { title: "Dejar de recibir recomendaciones de cursos", robots: { index: false } };

export default async function RecommendationOptOutPage({ params }: { params: Promise<{ token: string }> }) {
  const { token } = await params;
  return (
    <section className="px-4 py-16 lg:px-8">
      <RecommendationOptOut token={token} />
    </section>
  );
}
