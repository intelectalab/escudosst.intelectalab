// SCR-VTA-17 · Resultado del pago de un pedido del catálogo público: pagado (acceso al curso), pendiente de confirmación o
// rechazado con opción de reintentar. Se abre con la clave del pedido (?clave=) que guardó el navegador al crearlo.

import type { Metadata } from "next";
import { notFound } from "next/navigation";
import { CatalogUnavailable } from "@/components/site/CourseCatalog";
import { OrderPayment } from "@/components/site/OrderPayment";
import { getCatalog } from "@/lib/courseCatalog";

type Props = { params: Promise<{ empresa: string; numero: string }>; searchParams: Promise<{ clave?: string }> };

export const metadata: Metadata = { title: "Tu pedido", robots: { index: false } };

export default async function OrderResultPage({ params, searchParams }: Props) {
  const { empresa, numero } = await params;
  const clave = (await searchParams).clave ?? "";
  const r = await getCatalog(empresa);
  if (!r.ok) {
    if (r.reason === "not_found") notFound();
    return <CatalogUnavailable reason={r.reason} />;
  }
  return (
    <section className="bg-gradient-to-b from-[var(--site-surface)] to-white px-4 py-12 lg:px-8"><div className="mx-auto max-w-2xl space-y-4">
      <h1 className="text-2xl font-bold text-[var(--site-navy-title)]">Tu pedido en {r.data.company.name}</h1>
      {clave ? <OrderPayment catalog={empresa} number={numero} paymentKey={clave} company={r.data.company.name} />
        : <p className="site-card p-6">Abre esta página desde el enlace que recibiste al hacer tu pedido.</p>}
    </div></section>
  );
}
