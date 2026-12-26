"use client";

// Menú lateral de la app del trabajador: el mismo lugar y color que en el resto del sistema, con nombres sencillos.
// Fijo en computadora y tablet; en el celular se abre con el botón «Menú».

import Link from "next/link";
import { usePathname } from "next/navigation";
import { CompanyBrand } from "@/components/addons/WhiteLabel";
import { Icon } from "@/components/ui/Icon";
import type { WorkerHome } from "@/lib/workerApp";

export function WorkerMenu({ home, companyId, onClose, onLogout }: { home: WorkerHome; companyId: string; onClose?: () => void; onLogout: () => void }) {
  const pathname = usePathname();
  const { modules: m, summary: s } = home;
  const links: [string, string, boolean, number?][] = [
    ["/mi", "Inicio", true],
    ["/mi/pendientes", "Lo que me toca hacer", true, s.pending],
    ["/mi/reportar", "Avisar de un peligro", !!(m.ACT || m.ACC)],
    ["/mi/fotocheck", "Mi fotocheck", !!m.FOT],
    ["/mi/capacitaciones", "Mis cursos", !!(m.CAP || m.AUL)],
    ["/mi/foros", "Mis foros", !!m.AUL],
    ["/mi/epp", "Mis equipos de protección", !!m.EPP],
    ["/mi/salud", "Mi salud", !!m.EMO],
    ["/mi/avisos", "Mis avisos", true, s.notices],
    ["/mi/iperc", "Los peligros de mi puesto", !!m.IPC],
    ["/mi/mapa", "Mapa de riesgos", !!m.MAP],
    ["/mi/risst", "Reglamento de seguridad", !!m.RIS],
    ["/mi/petar", "Mis permisos de trabajo", !!m.PTR],
    ["/mi/acciones", "Lo que debo corregir", !!m.ACR],
    ["/mi/simulacros", "Simulacros y mi brigada", !!m.SIM],
    ["/mi/comite", "Votar por el Comité", !!(m.COM && s.election?.on_roll)],
    ["/mi/ficha", "Mis datos", true],
    ["/mi/legajo", "Mis documentos", true],
    ["/mi/privacidad", "Privacidad de mis datos", true],
    ["/mi/accesos", "Quién vio mis datos", true],
  ];
  return (
    <div className="flex h-full flex-col">
      <div className="flex h-16 shrink-0 items-center justify-between gap-2 border-b border-white/10 px-4">
        <Link href="/mi" onClick={onClose} className="min-w-0"><CompanyBrand companyId={companyId} /></Link>
        {onClose && (
          <button type="button" onClick={onClose} aria-label="Cerrar menú" className="grid h-11 w-11 shrink-0 place-items-center rounded-lg text-white/80 hover:bg-white/10">
            <Icon name="close" size={20} />
          </button>
        )}
      </div>
      <nav aria-label="Menú" className="side-scroll flex-1 space-y-0.5 overflow-y-auto px-3 py-3">
        {links.filter(([, , show]) => show).map(([href, label, , count]) => {
          const active = href === "/mi" ? pathname === "/mi" : pathname.startsWith(href);
          return (
            <Link key={href} href={href} onClick={onClose} aria-current={active ? "page" : undefined}
              className={`flex min-h-11 items-center justify-between gap-2 rounded-lg px-3 py-2 text-[16px] font-semibold leading-snug ${active ? "bg-white text-side" : "text-white/90 hover:bg-white/10"}`}>
              {label}
              {!!count && <span className="shrink-0 rounded-full bg-[#f4b90f] px-2 text-sm font-bold text-[#00254d]">{count}</span>}
            </Link>
          );
        })}
      </nav>
      <div className="border-t border-white/10 p-3">
        <button type="button" onClick={onLogout} className="flex min-h-11 w-full items-center gap-2 rounded-lg px-3 font-semibold text-white/90 hover:bg-white/10">
          <Icon name="logout" size={18} /> Salir
        </button>
      </div>
    </div>
  );
}
