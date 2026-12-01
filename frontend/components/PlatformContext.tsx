"use client";

import { createContext, useContext } from "react";
import type { User } from "@/lib/types";

export const PlatformUserContext = createContext<User | null>(null);

export function usePlatformUser(): User {
  const user = useContext(PlatformUserContext);
  if (!user) throw new Error("usePlatformUser debe usarse dentro del panel de la plataforma");
  return user;
}

/** Secciones del panel con permisos (las mismas que el servidor, App\Core\Auth\PlatformAccess). */
export type PlatformSection = "accounts" | "billing" | "metrics" | "tickets" | "support_access" | "plans" | "catalogs" | "providers" | "assistant" | "site" | "audit" | "health" | "team";

/** ¿Puede ver la sección? Dueño y Soporte, todo (salvo el equipo para Soporte); un rol propio, lo que marcó el Dueño. */
export function canView(user: User, section: PlatformSection): boolean {
  return !!user.platform_permissions?.[section];
}

/**
 * ¿Puede cambiar, publicar o exportar en la sección? Lo reservado al Dueño: el Dueño sí, Soporte no y un rol propio
 * solo si tiene «Ver y cambiar» en esa sección.
 */
export function canManage(user: User, section: PlatformSection): boolean {
  if (user.platform_role === "owner") return true;
  if (user.platform_role === "support") return false;
  return user.platform_permissions?.[section] === "edit";
}

/** Nombre del rol para mostrar (los roles propios traen su nombre desde el servidor). */
export function roleLabel(user: User): string {
  if (user.platform_role_name) return user.platform_role_name;
  return user.platform_role === "support" ? "Soporte de la plataforma" : "Dueño de la plataforma";
}
