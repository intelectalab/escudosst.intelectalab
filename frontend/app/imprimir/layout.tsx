import { PrintWatermark } from "@/components/PrintWatermark";

// Documentos imprimibles: con marca de agua cuando quien los abre es auditor externo (docs/05 §4.5).
export default function ImprimirLayout({ children }: { children: React.ReactNode }) {
  return (
    <>
      {children}
      <PrintWatermark />
    </>
  );
}
