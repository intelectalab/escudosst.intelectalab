// Roles del panel: qué pantallas del sitio abre cada uno, a dónde entra y qué botones ve.
import { render, screen } from "@testing-library/react";
import { describe, expect, it } from "vitest";
import { Can, canManage, canView, PlatformUserContext } from "@/components/PlatformContext";
import { canOpenScreen, SITE_GROUPS, siteEntry, siteScreenOf, visibleSiteGroups } from "@/lib/siteScreens";
import type { User } from "@/lib/types";

const user = (platform_role: string, platform_permissions: Record<string, string>) => ({ id: "1", platform_role, platform_permissions }) as unknown as User;
const all = SITE_GROUPS.flatMap((g) => g.items);
const owner = user("owner", Object.fromEntries(["accounts", "billing", "site_sales", "site_content", "site_care", "site_settings", "team"].map((s) => [s, "edit"])));
const support = user("support", { accounts: "view", tickets: "edit", support_access: "edit", site_sales: "view", site_content: "view", site_care: "view", health: "view" });
const billing = user("billing", { accounts: "edit", billing: "edit", metrics: "view", plans: "view" });
const sales = user("sales", { accounts: "view", plans: "view", site_sales: "edit" });
const content = user("web_content", { site_content: "edit" });
const paths = (u: User) => visibleSiteGroups(u).flatMap((g) => g.items.map((s) => s.href.split("/").pop()));

describe("roles del panel", () => {
  it("cada rol ve solo sus pantallas del sitio web", () => {
    expect(paths(owner)).toHaveLength(all.length);
    expect(paths(billing)).toEqual(["cotizaciones"]);
    expect(paths(sales)).toEqual(["solicitudes", "cotizaciones", "agenda", "interesados", "partners"]);
    expect(paths(support)).toEqual(["solicitudes", "agenda", "interesados", "reclamos", "ayuda", "chatbot", "estado", "contenido", "casos", "novedades", "medios", "webinars"]);
    expect(paths(content)).toEqual(expect.arrayContaining(["portada", "paginas", "casos", "boletin", "campanas", "ayuda", "medios"]));
    for (const p of ["sitio", "marca", "politicas", "crm", "solicitudes", "cotizaciones", "reclamos"]) expect(paths(content)).not.toContain(p);
  });

  it("«Sitio web» lleva a su primera pantalla; con una sola, toma su nombre", () => {
    expect(siteEntry(owner)).toMatchObject({ href: "/plataforma/sitio", only: false });
    expect(siteEntry(billing)).toMatchObject({ label: "Cotizaciones", only: true });
    expect(siteEntry(sales)?.href).toBe("/plataforma/sitio/solicitudes");
    expect(siteEntry(user("x", { metrics: "view" }))).toBeNull();
  });

  it("escribir la dirección de una subpágina también se reconoce", () => {
    const s = siteScreenOf("/plataforma/sitio/calculadora-ahorro")!;
    expect(s.label).toBe("Calculadora de ahorro");
    expect(canOpenScreen(sales, siteScreenOf("/plataforma/sitio/casos/nuevo")!)).toBe(false);
    expect(canOpenScreen(billing, siteScreenOf("/plataforma/sitio/cotizaciones/123")!)).toBe(true);
    expect(siteScreenOf("/plataforma/cuentas")).toBeNull();
  });

  it("los botones aparecen solo a quien puede usarlos", () => {
    const show = (u: User) => {
      const { unmount } = render(
        <PlatformUserContext.Provider value={u}>
          <Can section="site_content"><button>Publicar</button></Can>
          <Can section="site_content" support><button>Preparar</button></Can>
          <Can section="billing"><button>Confirmar pago</button></Can>
        </PlatformUserContext.Provider>,
      );
      const seen = screen.queryAllByRole("button").map((b) => b.textContent);
      unmount();
      return seen;
    };
    expect(show(owner)).toEqual(["Publicar", "Preparar", "Confirmar pago"]);
    expect(show(content)).toEqual(["Publicar", "Preparar"]);
    expect(show(support)).toEqual(["Preparar"]);
    expect(show(billing)).toEqual(["Confirmar pago"]);
    expect(show(user("x", { site_content: "view" }))).toEqual([]);
    expect(canView(sales, ["accounts", "billing"])).toBe(true);
    expect(canManage(sales, "accounts")).toBe(false);
  });
});
