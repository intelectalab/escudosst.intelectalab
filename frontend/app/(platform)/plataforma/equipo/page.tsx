"use client";

// Equipo de la plataforma (docs/05 §4): quién entra al panel y con qué rol. Solo el Dueño invita, cambia roles y
// desactiva. La persona invitada recibe un correo para crear su contraseña y luego configura su verificación en dos pasos.
// Roles: Dueño y Soporte son los roles base (fijos); el Dueño puede crear roles propios eligiendo, por cada sección del
// panel, «Sin acceso», «Ver» o «Ver y cambiar». El servidor aplica esos permisos en cada sección.

import { confirmDialog, promptDialog } from "@/components/ui/Dialogs";
import { FormEvent, useCallback, useEffect, useState } from "react";
import { usePlatformUser } from "@/components/PlatformContext";
import { Button } from "@/components/ui/Button";
import { Chip, PageHeader } from "@/components/ui/Display";
import { FormField } from "@/components/ui/Form";
import { Icon } from "@/components/ui/Icon";
import { Modal } from "@/components/ui/Modal";
import { Toast } from "@/components/ui/Toast";
import { api, ApiError } from "@/lib/api";
import { useHashScroll } from "@/lib/useHashScroll";

type Member = { id: string; full_name: string; email: string; platform_role: string; status: "invited" | "active" | "locked" | "disabled"; mfa_enabled: boolean; last_login_at: string | null; invite_pending: boolean };
type Level = "view" | "edit";
type Role = { code: string; name: string; description: string | null; permissions: Partial<Record<string, Level>>; is_system: boolean; members: number };
type Section = { code: string; name: string };

const BASE_INFO: Record<string, { label: string; tone: string; can: string[] }> = {
  owner: { label: "Dueño", tone: "bg-side text-white", can: ["Ve y cambia todo el panel", "Aprueba, publica y exporta", "Solo el Dueño: el equipo, las claves, los textos legales, el logo y los ajustes del sitio"] },
  support: { label: "Soporte", tone: "bg-brand-soft text-brand-strong", can: ["Responde las consultas de las empresas y pide accesos de soporte", "Atiende las solicitudes, demos e interesados que le asignan, y anota reclamos", "Prepara casos, testimonios, ayuda y novedades para que el Dueño los apruebe", "Ve las cuentas y la salud del sistema", "No ve facturación, planes ni métricas; no publica ni exporta"] },
};

const LEVELS: [Level | "none", string][] = [
  ["none", "Sin acceso"],
  ["view", "Ver"],
  ["edit", "Ver y cambiar"],
];

const initials = (n: string) =>
  n
    .split(" ")
    .filter(Boolean)
    .slice(0, 2)
    .map((w) => w[0])
    .join("")
    .toUpperCase();

const errorText = (e: unknown) => (e instanceof ApiError ? (Object.values(e.errors ?? {})[0]?.[0] ?? e.detail ?? e.message) : "No se pudo.");

export default function EquipoPage() {
  const me = usePlatformUser();
  const [rows, setRows] = useState<Member[] | null>(null);
  const [roles, setRoles] = useState<Role[]>([]);
  const [sections, setSections] = useState<Section[]>([]);
  const [forbidden, setForbidden] = useState(false);
  const [inviting, setInviting] = useState(false);
  const [editing, setEditing] = useState<Role | "new" | null>(null);
  const [busy, setBusy] = useState<string | null>(null);
  const [toast, setToast] = useState<{ text: string; tone: "ok" | "bad" } | null>(null);

  const load = useCallback(() => {
    api<{ data: Member[] }>("/internal/team")
      .then((r) => setRows(r.data))
      .catch((e) => {
        if (e instanceof ApiError && e.status === 403) setForbidden(true);
        setRows([]);
      });
    api<{ data: Role[]; sections: Section[] }>("/internal/platform-roles")
      .then((r) => {
        setRoles(r.data);
        setSections(r.sections);
      })
      .catch(() => undefined);
  }, []);
  useEffect(load, [load]);
  useHashScroll(rows !== null);
  // «Primeros pasos» abre directo la invitación.
  useEffect(() => {
    if (new URLSearchParams(window.location.search).has("invitar")) setInviting(true);
  }, []);

  async function run(key: string, fn: () => Promise<unknown>, ok: string) {
    setBusy(key);
    try {
      await fn();
      setToast({ text: ok, tone: "ok" });
      load();
    } catch (e) {
      setToast({ text: errorText(e), tone: "bad" });
    } finally {
      setBusy(null);
    }
  }

  const status = (m: Member) =>
    m.status === "disabled" ? <Chip tone="na">Desactivado</Chip> : m.status === "invited" ? <Chip tone="amber">{m.invite_pending ? "Invitación enviada" : "Invitación vencida"}</Chip> : m.status === "locked" ? <Chip tone="bad">Bloqueado</Chip> : <Chip tone="ok" dot>Activo</Chip>;

  const custom = roles.filter((r) => !r.is_system);

  return (
    <div className="mx-auto w-full max-w-[1600px] space-y-5">
      <PageHeader
        crumbs={[["Equipo de la plataforma"]]}
        icon="people"
        title="Equipo de la plataforma"
        description="Personas de EscudoSST que entran a este panel y qué puede hacer cada rol. Ninguna ve datos de negocio de las empresas."
        aside={
          !forbidden && (
            <Button variant="primary" icon="plus" onClick={() => setInviting(true)}>
              Invitar a alguien
            </Button>
          )
        }
      />

      <div className="grid grid-cols-1 gap-3 md:grid-cols-2">
        {Object.entries(BASE_INFO).map(([k, info]) => (
          <section key={k} className="rounded-2xl border border-line bg-surface p-4 shadow-sm">
            <p className="flex items-center gap-2">
              <span className={`rounded-md px-2 py-0.5 text-xs font-bold ${info.tone}`}>{info.label}</span>
              <span className="text-sm text-muted">rol base · puede…</span>
            </p>
            <ul className="mt-2 grid gap-1 text-sm">
              {info.can.map((c) => (
                <li key={c} className="flex items-start gap-2">
                  <Icon name={c.startsWith("No ") ? "close" : "check"} size={14} className={`mt-0.5 shrink-0 ${c.startsWith("No ") ? "text-bad" : "text-ok"}`} />
                  {c}
                </li>
              ))}
            </ul>
          </section>
        ))}
      </div>

      <p className="flex items-start gap-2 rounded-xl border border-amber-ink/20 bg-amber-soft/60 px-4 py-3 text-sm text-amber-ink">
        <Icon name="mail" size={16} className="mt-0.5 shrink-0" />
        Invita con correos reales de trabajo, revisados a diario y con espacio: ahí llegan la invitación, los códigos de verificación, la recuperación de contraseña y los avisos.
      </p>

      {forbidden ? (
        <div className="rounded-2xl border border-line bg-surface p-8 text-center shadow-sm">
          <Icon name="lock" size={24} className="mx-auto text-muted" />
          <p className="mt-2 font-semibold">Solo un Dueño de la plataforma administra el equipo.</p>
        </div>
      ) : rows === null ? (
        <p className="text-sm text-muted">Cargando…</p>
      ) : (
        <>
          <h2 id="personas" className="scroll-mt-24 font-display text-lg font-semibold">Personas</h2>
          <div className="overflow-hidden rounded-2xl border border-line bg-surface shadow-sm">
            <ul className="divide-y divide-line">
              {rows.map((m) => (
                <li key={m.id} className={`flex flex-wrap items-center gap-3 px-4 py-3 ${m.status === "disabled" ? "opacity-60" : ""}`}>
                  <span className={`grid h-10 w-10 shrink-0 place-items-center rounded-full font-bold ${m.platform_role === "owner" ? "bg-side text-white" : "bg-brand-soft text-brand-strong"}`}>{initials(m.full_name)}</span>
                  <span className="min-w-[12rem] flex-1">
                    <b className="block text-sm">
                      {m.full_name} {m.id === me.id && <span className="font-normal text-muted">(tú)</span>}
                    </b>
                    <span className="block text-xs text-muted">{m.email}</span>
                  </span>
                  <span className="flex flex-wrap items-center gap-1.5">
                    {status(m)}
                    {m.status === "active" && !m.mfa_enabled && <Chip tone="amber">Sin verificación en dos pasos</Chip>}
                  </span>
                  <span className="w-36 text-xs text-muted">{m.last_login_at ? `Último ingreso ${new Date(m.last_login_at).toLocaleDateString("es-PE")}` : "Nunca ingresó"}</span>
                  <select
                    className="input !h-9 w-44 !py-1 text-sm"
                    aria-label={`Rol de ${m.full_name}`}
                    value={m.platform_role}
                    disabled={m.status === "disabled" || busy !== null}
                    onChange={(e) => run(m.id + "role", () => api(`/internal/team/${m.id}`, { method: "PATCH", body: { platform_role: e.target.value } }), "Rol actualizado.")}
                  >
                    {roles.map((r) => (
                      <option key={r.code} value={r.code}>
                        {r.code === "owner" ? "Dueño" : r.code === "support" ? "Soporte" : r.name}
                      </option>
                    ))}
                  </select>
                  <span className="flex gap-1">
                    {m.status === "invited" && (
                      <Button size="sm" variant="ghost" loading={busy === m.id + "resend"} onClick={() => run(m.id + "resend", () => api(`/internal/team/${m.id}/resend`, { method: "POST" }), "Invitación reenviada.")}>
                        Reenviar
                      </Button>
                    )}
                    {m.id !== me.id && m.mfa_enabled && m.status !== "disabled" && (
                      <Button
                        size="sm"
                        variant="ghost"
                        icon="shield"
                        loading={busy === m.id + "mfa"}
                        onClick={async () => {
                          const reason = await promptDialog(`¿Reiniciar los dos pasos de ${m.full_name}? Motivo:`, {
                            detail: "Úsalo solo si perdió el celular y ya comprobaste que es esa persona, por ejemplo llamándola. Se cierran sus sesiones y tendrá que activar los dos pasos otra vez al ingresar, con un código que llega a su correo.",
                            minLength: 5,
                            confirmLabel: "Reiniciar",
                          });
                          if (reason) await run(m.id + "mfa", () => api(`/internal/team/${m.id}/mfa-reset`, { method: "POST", body: { reason } }), "Verificación reiniciada. Le avisamos por correo.");
                        }}
                      >
                        Reiniciar dos pasos
                      </Button>
                    )}
                    {m.id !== me.id &&
                      (m.status === "disabled" ? (
                        <Button size="sm" variant="ghost" loading={busy === m.id + "on"} onClick={() => run(m.id + "on", () => api(`/internal/team/${m.id}/enable`, { method: "POST" }), "Acceso reactivado.")}>
                          Reactivar
                        </Button>
                      ) : (
                        <Button
                          size="sm"
                          variant="danger-ghost"
                          loading={busy === m.id + "off"}
                          onClick={async () => await confirmDialog(`¿Quitarle el acceso a ${m.full_name}? Sus sesiones se cierran al momento.`) && run(m.id + "off", () => api(`/internal/team/${m.id}/disable`, { method: "POST" }), "Acceso desactivado.")}
                        >
                          Desactivar
                        </Button>
                      ))}
                  </span>
                </li>
              ))}
            </ul>
          </div>

          <div className="flex flex-wrap items-end justify-between gap-3 pt-2">
            <div>
              <h2 className="font-display text-lg font-semibold">Roles propios</h2>
              <p className="text-sm text-muted">Crea un rol, elige qué secciones del panel ve y en cuáles puede hacer cambios, y asígnalo a una persona. «Ver y cambiar» incluye publicar y exportar en esa sección.</p>
            </div>
            <Button icon="plus" onClick={() => setEditing("new")}>
              Nuevo rol
            </Button>
          </div>
          {custom.length === 0 ? (
            <p className="rounded-2xl border border-dashed border-line p-6 text-center text-sm text-muted">Aún no hay roles propios. Usa «Nuevo rol» para crear el primero.</p>
          ) : (
            <div className="grid grid-cols-1 gap-3 md:grid-cols-2 xl:grid-cols-3">
              {custom.map((r) => (
                <section key={r.code} className="flex flex-col rounded-2xl border border-line bg-surface p-4 shadow-sm">
                  <div className="flex items-start justify-between gap-2">
                    <div>
                      <b className="block">{r.name}</b>
                      <span className="text-xs text-muted">
                        {r.members} {r.members === 1 ? "persona" : "personas"}
                      </span>
                    </div>
                    <span className="flex gap-1">
                      <Button size="sm" variant="ghost" icon="pen" onClick={() => setEditing(r)}>
                        Editar
                      </Button>
                      <Button
                        size="sm"
                        variant="danger-ghost"
                        loading={busy === "del" + r.code}
                        onClick={async () => await confirmDialog(`¿Borrar el rol «${r.name}»?`) && run("del" + r.code, () => api(`/internal/platform-roles/${r.code}`, { method: "DELETE" }), "Rol borrado.")}
                      >
                        Borrar
                      </Button>
                    </span>
                  </div>
                  {r.description && <p className="mt-1 text-sm text-muted">{r.description}</p>}
                  <ul className="mt-3 flex flex-wrap gap-1.5">
                    {sections
                      .filter((s) => r.permissions[s.code])
                      .map((s) => (
                        <li key={s.code}>
                          <Chip tone={r.permissions[s.code] === "edit" ? "brand" : "na"}>
                            {s.name.replace(/ \(.*\)$/, "")} · {r.permissions[s.code] === "edit" ? "ver y cambiar" : "ver"}
                          </Chip>
                        </li>
                      ))}
                  </ul>
                </section>
              ))}
            </div>
          )}
        </>
      )}

      {inviting && (
        <InviteMember
          roles={roles}
          onClose={() => setInviting(false)}
          onDone={(email) => {
            setInviting(false);
            setToast({ text: `Invitación enviada a ${email}.`, tone: "ok" });
            load();
          }}
        />
      )}
      {editing && (
        <RoleEditor
          role={editing === "new" ? null : editing}
          sections={sections}
          onClose={() => setEditing(null)}
          onDone={(text) => {
            setEditing(null);
            setToast({ text, tone: "ok" });
            load();
          }}
        />
      )}
      {toast && <Toast message={toast.text} tone={toast.tone} onClose={() => setToast(null)} />}
    </div>
  );
}

function InviteMember({ roles, onClose, onDone }: { roles: Role[]; onClose: () => void; onDone: (email: string) => void }) {
  const [f, setF] = useState({ full_name: "", email: "", platform_role: "support" });
  const [errors, setErrors] = useState<Record<string, string[]>>({});
  const [saving, setSaving] = useState(false);

  async function submit(e: FormEvent) {
    e.preventDefault();
    setSaving(true);
    setErrors({});
    try {
      await api("/internal/team", { method: "POST", body: f });
      onDone(f.email);
    } catch (x) {
      setErrors(x instanceof ApiError ? (x.errors ?? { email: [x.detail ?? x.message] }) : { email: ["No se pudo enviar."] });
      setSaving(false);
    }
  }

  const options = roles.length ? roles : [{ code: "support", name: "Soporte", description: null, permissions: {}, is_system: true, members: 0 }];

  return (
    <Modal
      title="Invitar al equipo"
      icon="people"
      onClose={onClose}
      footer={
        <>
          <Button onClick={onClose}>Cancelar</Button>
          <Button variant="primary" type="submit" form="invite-member" icon="mail" loading={saving}>
            Enviar invitación
          </Button>
        </>
      }
    >
      <form id="invite-member" onSubmit={submit} className="space-y-4" noValidate>
        <FormField label="Nombre completo" error={errors.full_name?.[0]}>
          <input className="input" maxLength={120} value={f.full_name} onChange={(e) => setF({ ...f, full_name: e.target.value })} autoFocus />
        </FormField>
        <FormField label="Correo de trabajo" error={errors.email?.[0]} hint="Debe ser un correo real: ahí llega el enlace para crear su contraseña (vence en 72 horas).">
          <input className="input" type="email" maxLength={160} value={f.email} onChange={(e) => setF({ ...f, email: e.target.value })} />
        </FormField>
        <div>
          <p className="mb-1.5 text-sm font-semibold">Rol</p>
          <div className="grid grid-cols-1 gap-2 sm:grid-cols-2">
            {options.map((r) => (
              <button
                key={r.code}
                type="button"
                onClick={() => setF({ ...f, platform_role: r.code })}
                aria-pressed={f.platform_role === r.code}
                className={`rounded-xl border p-3 text-left text-sm transition-colors ${f.platform_role === r.code ? "border-brand bg-brand-soft/60 ring-1 ring-brand" : "border-line hover:border-brand/50"}`}
              >
                <b className="block">{BASE_INFO[r.code]?.label ?? r.name}</b>
                <span className="text-xs text-muted">{BASE_INFO[r.code] ? BASE_INFO[r.code].can[0] : (r.description ?? "Rol propio")}</span>
              </button>
            ))}
          </div>
          {errors.platform_role && <p className="mt-1 text-sm text-bad">{errors.platform_role[0]}</p>}
        </div>
      </form>
    </Modal>
  );
}

function RoleEditor({ role, sections, onClose, onDone }: { role: Role | null; sections: Section[]; onClose: () => void; onDone: (text: string) => void }) {
  const [name, setName] = useState(role?.name ?? "");
  const [description, setDescription] = useState(role?.description ?? "");
  const [perms, setPerms] = useState<Partial<Record<string, Level>>>(role?.permissions ?? {});
  const [errors, setErrors] = useState<Record<string, string[]>>({});
  const [saving, setSaving] = useState(false);

  async function submit(e: FormEvent) {
    e.preventDefault();
    setSaving(true);
    setErrors({});
    const permissions = Object.fromEntries(sections.map((s) => [s.code, perms[s.code] ?? "none"]));
    try {
      await api(role ? `/internal/platform-roles/${role.code}` : "/internal/platform-roles", { method: role ? "PATCH" : "POST", body: { name, description: description || null, permissions } });
      onDone(role ? "Rol actualizado. Los cambios se aplican al momento." : "Rol creado. Ya puedes asignarlo a una persona.");
    } catch (x) {
      setErrors(x instanceof ApiError ? (x.errors ?? { name: [x.detail ?? x.message] }) : { name: ["No se pudo guardar."] });
      setSaving(false);
    }
  }

  return (
    <Modal
      title={role ? `Editar rol: ${role.name}` : "Nuevo rol"}
      icon="shield"
      size="lg"
      onClose={onClose}
      footer={
        <>
          <Button onClick={onClose}>Cancelar</Button>
          <Button variant="primary" type="submit" form="role-editor" icon="check" loading={saving}>
            Guardar rol
          </Button>
        </>
      }
    >
      <form id="role-editor" onSubmit={submit} className="space-y-4" noValidate>
        <div className="grid gap-4 sm:grid-cols-2">
          <FormField label="Nombre del rol" error={errors.name?.[0]}>
            <input className="input" maxLength={60} placeholder="Ej.: Cobranzas" value={name} onChange={(e) => setName(e.target.value)} autoFocus />
          </FormField>
          <FormField label="Para qué sirve (opcional)" error={errors.description?.[0]}>
            <input className="input" maxLength={300} placeholder="Ej.: Registra pagos y revisa la facturación" value={description} onChange={(e) => setDescription(e.target.value)} />
          </FormField>
        </div>
        <div>
          <p className="text-sm font-semibold">Qué puede hacer en cada sección del panel</p>
          <p className="mb-2 text-xs text-muted">«Ver» deja consultar. «Ver y cambiar» deja además crear, editar, publicar y exportar en esa sección. El equipo, las claves y los ajustes del sitio (contacto, logo, textos legales, SEO y CRM) son solo del Dueño.</p>
          {errors.permissions && <p className="mb-2 text-sm text-bad">{errors.permissions[0]}</p>}
          <ul className="divide-y divide-line rounded-xl border border-line">
            {sections.map((s) => (
              <li key={s.code} className="flex flex-wrap items-center justify-between gap-2 px-3 py-2">
                <span className="text-sm font-medium">{s.name}</span>
                <span className="inline-flex overflow-hidden rounded-lg border border-line" role="radiogroup" aria-label={s.name}>
                  {LEVELS.map(([lv, label]) => {
                    const on = (perms[s.code] ?? "none") === lv;
                    return (
                      <button
                        key={lv}
                        type="button"
                        role="radio"
                        aria-checked={on}
                        onClick={() => setPerms((p) => ({ ...p, [s.code]: lv === "none" ? undefined : lv }))}
                        className={`px-3 py-1.5 text-xs font-semibold transition-colors ${on ? (lv === "edit" ? "bg-brand text-white" : lv === "view" ? "bg-brand-soft text-brand-strong" : "bg-bg text-fg") : "text-muted hover:bg-bg"}`}
                      >
                        {label}
                      </button>
                    );
                  })}
                </span>
              </li>
            ))}
          </ul>
        </div>
      </form>
    </Modal>
  );
}
