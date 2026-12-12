// VTA-05 · SCR-VTA-16 «Carrito y pago»: los cursos elegidos en el catálogo de una empresa y un solo pedido para todos.

import type { Metadata } from "next";
import Link from "next/link";
import { notFound } from "next/navigation";
import { CatalogUnavailable, CourseCart } from "@/components/site/CourseCatalog";
import { Icon } from "@/components/ui/Icon";
import { getCatalog } from "@/lib/courseCatalog";

type Props = { params: Promise<{ empresa: string }> };

export const metadata: Metadata = { title: "Carrito de cursos", robots: { index: false } };

export default async function CourseCartPage({ params }: Props) {
  const r = await getCatalog((await params).empresa);
  if (!r.ok) {
    if (r.reason === "not_found") notFound();
    return <CatalogUnavailable reason={r.reason} />;
  }
  const { company } = r.data;
  return (
    <section className="bg-gradient-to-b from-[var(--site-surface)] to-white px-4 py-12 lg:px-8">
      <div className="mx-auto max-w-[760px] space-y-6">
        <Link href={`/cursos/${company.catalog}`} className="flex w-fit items-center gap-1 text-sm font-semibold text-[var(--site-action)]">
          <Icon name="back" size={14} /> Cursos de {company.name}
        </Link>
        <h1 className="font-display text-[28px] font-bold leading-tight text-[var(--site-navy-title)]">Tu carrito</h1>
        <p className="text-[var(--site-text-2)]">Compra varios cursos de {company.name} en un solo pedido. Los precios incluyen lo que indica cada curso.</p>
        <CourseCart catalog={company.catalog} company={company.name} />
      </div>
    </section>
  );
}
