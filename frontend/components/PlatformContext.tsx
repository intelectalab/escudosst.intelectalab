"use client";

import { createContext, useContext, type ReactNode } from "react";
import type { User } from "@/lib/types";

export const PlatformUserContext = createContext<User | null>(null);

export function usePlatformUser(): User {
  const user = useContext(PlatformUserContext);
  if (!user) throw new Error("usePlatformUser debe usarse dentro del panel de la plataforma");
  return user;
}

/** Secciones del panel con permisos (las mismas que el servidor, App\Core\Auth\PlatformAccess). */
export type PlatformSection = "accounts" | "billing" | "metrics" | "tickets" | "support_access" | "plans" | "catalogs" | "providers" | "assistant" | "site_sales" | "site_content" | "site_care" | "site_settings" | "audit" | "health" | "team";

/** ¿Puede ver la sección (o alguna de ellas)? Los permisos vienen del servidor, según el rol. */
export function canView(user: User, section: PlatformSection | PlatformSection[]): boolean {
  return [section].flat().some((s) => !!user.platform_permissions?.[s]);
}

/**
 * ¿Puede cambiar, publicar o exportar en la sección? Lo reservado al Dueño: el Dueño sí, Soporte no y un rol propio
 * solo si tiene «Ver y cambiar» en esa sección.
 */
export function canManage(user: User, section: PlatformSection | PlatformSection[]): boolean {
  if (user.platform_role === "owner") return true;
  if (user.platform_role === "support") return false;
  return [section].flat().some((s) => user.platform_permissions?.[s] === "edit");
}

/** Muestra un botón solo a quien puede usarlo. Con «support», también a Soporte: lo que prepara para que el Dueño lo apruebe. */
export function Can({ section, support = false, children }: { section: PlatformSection | PlatformSection[]; support?: boolean; children: ReactNode }) {
  const user = usePlatformUser();
  return canManage(user, section) || (support && user.platform_role === "support") ? <>{children}</> : null;
}

/** Nombre del rol para mostrar (los roles propios traen su nombre desde el servidor). */
export function roleLabel(user: User): string {
  if (user.platform_role_name) return user.platform_role_name;
  return user.platform_role === "support" ? "Soporte de la plataforma" : "Dueño de la plataforma";
}
