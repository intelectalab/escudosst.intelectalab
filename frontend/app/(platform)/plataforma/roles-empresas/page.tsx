"use client";

// Roles de las empresas (M-USR: el Dueño «define roles base y el catálogo de permisos»). Aquí se eligen los permisos
// predeterminados de cada rol base para TODAS las empresas. Cada empresa los ajusta luego con sus roles personalizados
// (Usuarios y roles › Roles), que nunca exceden su rol base. Soporte solo ve; cambiar es del Dueño, con motivo en la bitácora.

import { useCallback, useEffect, useMemo, useState } from "react";
import { Button } from "@/components/ui/Button";
import { Chip, EmptyState, PageHeader } from "@/components/ui/Display";
import { SearchInput } from "@/components/ui/FilterBar";
import { FormField } from "@/components/ui/Form";
import { Modal } from "@/components/ui/Modal";
import { Toast } from "@/components/ui/Toast";
import { ModuleBlock, SCOPES, type Mod, type RoleRow } from "@/components/usr/CustomRoles";
import { api, ApiError } from "@/lib/api";

type Data = { roles: RoleRow[]; modules: Mod[]; can_edit: boolean };

export default function RolesEmpresasPage() {
  const [data, setData] = useState<Data | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [editing, setEditing] = useState<RoleRow | null>(null);
  const [toast, setToast] = useState<string | null>(null);

  const load = useCallback(() => {
    api<{ data: Data }>("/internal/catalogs/company-roles")
      .then((r) => setData(r.data))
      .catch((e: ApiError) => setError(e.detail ?? e.title));
  }, []);
  useEffect(load, [load]);

  return (
    <div className="mx-auto w-full max-w-[1600px] space-y-5">
      <PageHeader
        crumbs={[["Roles de las empresas"]]}
        icon="shield"
        title="Roles de las empresas"
        description="Permisos predeterminados de cada rol para todas las empresas. Cada empresa puede luego crear roles propios a partir de estos y quitarles permisos, pero nunca darles más que el rol base."
      />
      {error && <p role="alert" className="rounded-lg bg-bad-soft px-3 py-2 text-sm text-bad">{error}</p>}
      {!data && !error && <p className="text-sm text-muted">Cargando…</p>}
      {data && (
        <div className="overflow-x-auto rounded-2xl border border-line bg-surface">
          <table className="w-full text-left text-sm">
            <thead className="text-xs text-muted">
              <tr>
                <th className="px-4 py-2 font-semibold">Rol</th>
                <th className="px-4 py-2 font-semibold">Alcance</th>
                <th className="px-4 py-2 font-semibold">Permisos</th>
                <th className="px-4 py-2" />
              </tr>
            </thead>
            <tbody>
              {data.roles.map((r) => (
                <tr key={r.code} className="border-t border-line">
                  <td className="px-4 py-2">
                    <p className="font-semibold">{r.name}</p>
                    {r.description && <p className="text-xs text-muted">{r.description}</p>}
                  </td>
                  <td className="px-4 py-2">{SCOPES[r.scope_level] ?? r.scope_level}{r.is_medical && <Chip tone="amber">Médico</Chip>}</td>
                  <td className="px-4 py-2">{r.permissions.length}{(r.optional_permissions?.length ?? 0) > 0 && <span className="text-xs text-muted"> (+{r.optional_permissions?.length} opcional(es))</span>}</td>
                  <td className="px-4 py-2 text-right">
                    <Button onClick={() => setEditing(r)}>{data.can_edit ? "Editar permisos" : "Ver permisos"}</Button>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
      {editing && data && (
        <BaseRoleEditor role={editing} modules={data.modules} canSave={data.can_edit} onClose={() => setEditing(null)}
          onDone={(msg) => { setEditing(null); setToast(msg); load(); }} />
      )}
      {toast && <Toast message={toast} onClose={() => setToast(null)} />}
    </div>
  );
}

function BaseRoleEditor({ role, modules, canSave, onClose, onDone }: { role: RoleRow; modules: Mod[]; canSave: boolean; onClose: () => void; onDone: (msg: string) => void }) {
  const [selected, setSelected] = useState<Set<string>>(() => new Set(role.permissions));
  const [q, setQ] = useState("");
  const [onlyOn, setOnlyOn] = useState(false);
  const [reason, setReason] = useState("");
  const [detail, setDetail] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const optional = useMemo(() => new Set(role.optional_permissions ?? []), [role]);
  const added = [...selected].filter((c) => !role.permissions.includes(c)).length;
  const removed = role.permissions.filter((c) => !selected.has(c)).length;

  const shown = useMemo(() => {
    const term = q.trim().toLowerCase();
    return modules
      .map((m) => ({
        ...m,
        permissions: m.permissions.filter((p) => (!onlyOn || selected.has(p.code))
          && (!term || `${m.name} ${m.code} ${p.resource_label} ${p.action_label} ${p.code}`.toLowerCase().includes(term))),
      }))
      .filter((m) => m.permissions.length > 0);
  }, [modules, q, onlyOn, selected]);

  const toggle = (codes: string[], on: boolean) => {
    if (!canSave) return;
    setSelected((prev) => {
      const next = new Set(prev);
      codes.forEach((c) => (on ? next.add(c) : next.delete(c)));
      return next;
    });
  };

  const save = async () => {
    setBusy(true);
    setDetail(null);
    try {
      const r = await api<{ data: { added: number; removed: number; custom_roles_trimmed: number } }>(`/internal/catalogs/company-roles/${role.code}`,
        { method: "PUT", body: { permissions: [...selected], reason } });
      const d = r.data;
      onDone(`«${role.name}» actualizado para todas las empresas: +${d.added} / −${d.removed}.`
        + (d.custom_roles_trimmed ? ` Se quitaron ${d.custom_roles_trimmed} permiso(s) de roles propios de empresas que derivan de este rol.` : ""));
    } catch (e) {
      const err = e as ApiError;
      setDetail(Object.values(err.errors ?? {})[0]?.[0] ?? err.detail ?? err.title);
    } finally {
      setBusy(false);
    }
  };

  return (
    <Modal title={canSave ? "Permisos predeterminados" : "Permisos del rol"} subtitle={`${role.name} · ${SCOPES[role.scope_level] ?? role.scope_level} · para todas las empresas`}
      icon="shield" size="lg" onClose={onClose}
      footer={
        <div className="flex w-full flex-wrap items-center justify-between gap-2">
          <p className="text-sm text-muted">{selected.size} permiso(s){added || removed ? ` · cambios: +${added} / −${removed}` : ""}</p>
          <div className="flex gap-2">
            <Button onClick={onClose}>{canSave ? "Cancelar" : "Cerrar"}</Button>
            {canSave && (
              <Button variant="primary" loading={busy} disabled={(!added && !removed) || reason.trim().length < 5} onClick={save}>Guardar para todas las empresas</Button>
            )}
          </div>
        </div>
      }
    >
      <div className="space-y-4">
        {detail && <p role="alert" className="rounded-lg bg-bad-soft px-3 py-2 text-sm text-bad">{detail}</p>}
        <p className="rounded-lg bg-amber-soft px-3 py-2 text-sm text-amber-ink">
          El cambio se aplica a todas las empresas que usan este rol. Si quitas un permiso, también se quita de los roles propios que las empresas crearon a partir de él.
          {!role.is_medical && " Este rol no es médico: no puede tener permisos con datos de salud."}
          {role.code === "external_auditor" && " El auditor externo solo ve y exporta; lo demás va como permiso opcional en un rol propio."}
        </p>
        {canSave && (
          <FormField label="Motivo del cambio * (queda en la bitácora)">
            <input className="input" value={reason} maxLength={500} onChange={(e) => setReason(e.target.value)} placeholder="Ej.: pedido de los clientes para que RR. HH. vea las inspecciones" />
          </FormField>
        )}
        <div className="flex flex-wrap items-end gap-3">
          <SearchInput label="Buscar permiso" value={q} onChange={setQ} placeholder="Módulo, registro o acción" />
          <label className="flex items-center gap-2 text-sm">
            <input type="checkbox" checked={onlyOn} onChange={(e) => setOnlyOn(e.target.checked)} />
            Solo los que tiene
          </label>
        </div>
        {shown.length === 0 && <EmptyState icon="search" text="No hay permisos con ese filtro." />}
        {shown.map((m) => (
          <ModuleBlock key={m.code} mod={m} selected={selected} optional={optional} editable={canSave} medicalBase={role.is_medical || role.scope_level === "own"} onToggle={toggle} hideMode />
        ))}
      </div>
    </Modal>
  );
}
