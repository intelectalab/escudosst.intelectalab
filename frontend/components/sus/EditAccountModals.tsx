"use client";

// Corrección de datos desde el panel del Dueño (ten.accounts.update, M-TEN §3):
//  - EditAccountModal: nombre, correo y teléfono de facturación y notas de la cuenta.
//  - EditCompanyModal: RUC, razón social, nombre comercial, sector y trabajadores declarados de una empresa.
//  - CorrectAdminModal: nombre o correo del administrador que aún no crea su contraseña; se le reenvía la invitación.
//  - ResetMfaModal: reinicia los dos pasos de una persona de la empresa que perdió el celular.
// Cada cambio queda en la línea de tiempo de la cuenta con el valor anterior y el nuevo.

import { FormEvent, useState } from "react";
import { Button } from "@/components/ui/Button";
import { FormField } from "@/components/ui/Form";
import { Modal } from "@/components/ui/Modal";
import { api, ApiError } from "@/lib/api";
import { type AccountDetail, type CompanyDetail, isValidRuc, SECTORS } from "@/lib/accounts";
import { emailProblem } from "@/lib/email";

type Errors = Record<string, string[]>;

/** Envía solo lo que cambió; devuelve la cuenta actualizada o los errores del servidor. */
function useSave(onDone: (a: AccountDetail, text: string) => void) {
  const [errors, setErrors] = useState<Errors>({});
  const [error, setError] = useState<string | null>(null);
  const [saving, setSaving] = useState(false);

  async function save(url: string, body: Record<string, unknown>, text: string, local: Errors = {}) {
    setErrors(local);
    setError(null);
    if (Object.keys(local).length) {
      setError("Revisa los campos marcados.");
      return;
    }
    if (Object.keys(body).length === 0) {
      setError("No hay cambios que guardar.");
      return;
    }
    setSaving(true);
    try {
      const r = await api<{ data: AccountDetail }>(url, { method: "PATCH", body });
      onDone(r.data, text);
    } catch (e) {
      if (e instanceof ApiError) {
        setErrors(e.errors ?? {});
        setError(e.type === "validation_failed" ? "Revisa los campos marcados." : (e.detail ?? e.message));
      } else setError("No se pudo guardar.");
    } finally {
      setSaving(false);
    }
  }

  return { errors, error, saving, save, err: (k: string) => errors[k]?.[0] };
}

function changed<T extends Record<string, unknown>>(before: T, after: T): Partial<T> {
  const out: Partial<T> = {};
  for (const k of Object.keys(after) as (keyof T)[]) {
    if ((before[k] ?? null) !== (after[k] ?? null)) out[k] = after[k];
  }
  return out;
}

function Footer({ form, saving, onClose, label }: { form: string; saving: boolean; onClose: () => void; label: string }) {
  return (
    <>
      <Button variant="secondary" onClick={onClose}>Cancelar</Button>
      <Button type="submit" form={form} variant="primary" icon="check" loading={saving}>{label}</Button>
    </>
  );
}

function ErrorBox({ text }: { text: string | null }) {
  return text ? <p role="alert" className="rounded-lg border border-bad/30 bg-bad-soft px-4 py-3 text-sm text-bad">{text}</p> : null;
}

const nullIfEmpty = (v: string) => (v.trim() === "" ? null : v.trim());

export function EditAccountModal({ account, onClose, onDone }: { account: AccountDetail; onClose: () => void; onDone: (a: AccountDetail, text: string) => void }) {
  const [f, setF] = useState({ name: account.name, billing_email: account.billing_email ?? "", billing_phone: account.billing_phone ?? "", notes: account.notes ?? "" });
  const { error, saving, save, err } = useSave(onDone);
  const emailError = err("billing_email") ?? emailProblem(f.billing_email);

  function submit(e: FormEvent) {
    e.preventDefault();
    const after = { name: f.name.trim(), billing_email: nullIfEmpty(f.billing_email)?.toLowerCase() ?? null, billing_phone: nullIfEmpty(f.billing_phone), notes: nullIfEmpty(f.notes) };
    const before = { name: account.name, billing_email: account.billing_email, billing_phone: account.billing_phone, notes: account.notes };
    const local: Errors = emailProblem(f.billing_email) ? { billing_email: [emailProblem(f.billing_email)!] } : {};
    if (after.name.length < 3) local.name = ["Escribe el nombre de la cuenta."];
    save(`/internal/accounts/${account.id}`, changed(before, after), "Datos de la cuenta guardados.", local);
  }

  return (
    <Modal title="Editar datos de la cuenta" subtitle={account.name} icon="pen" onClose={onClose}
      footer={<Footer form="edit-account" saving={saving} onClose={onClose} label="Guardar cambios" />}>
      <form id="edit-account" onSubmit={submit} className="space-y-4" noValidate>
        <ErrorBox text={error} />
        <FormField label="Nombre de la cuenta" error={err("name")}>
          <input className="input" maxLength={120} value={f.name} aria-invalid={!!err("name") || undefined} onChange={(e) => setF({ ...f, name: e.target.value })} autoFocus />
        </FormField>
        <div className="grid gap-4 sm:grid-cols-2">
          <FormField label="Correo de facturación" hint="Sin tildes ni ñ: pagos@empresa.com" error={emailError}>
            <input className="input" type="email" maxLength={160} value={f.billing_email} aria-invalid={!!emailError || undefined} onChange={(e) => setF({ ...f, billing_email: e.target.value })} />
          </FormField>
          <FormField label="Teléfono" hint="Opcional." error={err("billing_phone")}>
            <input className="input" inputMode="tel" maxLength={30} value={f.billing_phone} aria-invalid={!!err("billing_phone") || undefined} onChange={(e) => setF({ ...f, billing_phone: e.target.value })} />
          </FormField>
        </div>
        <FormField label="Notas" hint="Solo las ve el equipo de la plataforma." error={err("notes")}>
          <textarea className="input min-h-20" maxLength={500} value={f.notes} onChange={(e) => setF({ ...f, notes: e.target.value })} />
        </FormField>
      </form>
    </Modal>
  );
}

export function EditCompanyModal({ accountId, company: c, onClose, onDone }: { accountId: string; company: CompanyDetail; onClose: () => void; onDone: (a: AccountDetail, text: string) => void }) {
  const [f, setF] = useState({
    ruc: c.ruc,
    legal_name: c.legal_name,
    trade_name: c.trade_name ?? "",
    economic_sector: c.economic_sector ?? "",
    headcount_declared: c.headcount_declared === null ? "" : String(c.headcount_declared),
  });
  const { error, saving, save, err } = useSave(onDone);
  const rucError = err("ruc") ?? (f.ruc.length === 11 && !isValidRuc(f.ruc) ? "El dígito verificador no coincide: revisa el RUC." : f.ruc.length > 0 && f.ruc.length < 11 ? "El RUC tiene 11 dígitos." : undefined);
  const hasInvoices = c.payments.some((p) => !["pending", "draft"].includes(p.sunat_status));

  function submit(e: FormEvent) {
    e.preventDefault();
    const after = {
      ruc: f.ruc,
      legal_name: f.legal_name.trim(),
      trade_name: nullIfEmpty(f.trade_name),
      economic_sector: f.economic_sector || null,
      headcount_declared: f.headcount_declared === "" ? null : Number(f.headcount_declared),
    };
    const before = { ruc: c.ruc, legal_name: c.legal_name, trade_name: c.trade_name, economic_sector: c.economic_sector ?? null, headcount_declared: c.headcount_declared };
    const local: Errors = {};
    if (rucError) local.ruc = [rucError];
    if (after.legal_name.length < 3) local.legal_name = ["Escribe la razón social."];
    if (!after.headcount_declared || after.headcount_declared < 1) local.headcount_declared = ["Debe tener al menos 1 trabajador."];
    save(`/internal/accounts/${accountId}/companies/${c.id}`, changed(before, after), "Datos de la empresa guardados.", local);
  }

  return (
    <Modal title="Editar datos de la empresa" subtitle={c.trade_name || c.legal_name} icon="building" onClose={onClose} size="lg"
      footer={<Footer form="edit-company" saving={saving} onClose={onClose} label="Guardar cambios" />}>
      <form id="edit-company" onSubmit={submit} className="space-y-4" noValidate>
        <ErrorBox text={error} />
        <div className="grid gap-4 sm:grid-cols-[12rem_minmax(0,1fr)]">
          <FormField label="RUC" hint={hasInvoices ? "Con comprobantes emitidos a SUNAT no cambia." : "11 dígitos."} error={rucError}>
            <input className="input tabular-nums" inputMode="numeric" maxLength={11} value={f.ruc} aria-invalid={!!rucError || undefined}
              onChange={(e) => setF({ ...f, ruc: e.target.value.replace(/\D/g, "") })} autoFocus />
          </FormField>
          <FormField label="Razón social" error={err("legal_name")}>
            <input className="input" maxLength={160} value={f.legal_name} aria-invalid={!!err("legal_name") || undefined} onChange={(e) => setF({ ...f, legal_name: e.target.value })} />
          </FormField>
        </div>
        <div className="grid gap-4 sm:grid-cols-3">
          <FormField label="Nombre comercial" hint="Opcional." error={err("trade_name")}>
            <input className="input" maxLength={120} value={f.trade_name} onChange={(e) => setF({ ...f, trade_name: e.target.value })} />
          </FormField>
          <FormField label="Sector" hint="Opcional." error={err("economic_sector")}>
            <select className="input" value={f.economic_sector} onChange={(e) => setF({ ...f, economic_sector: e.target.value })}>
              <option value="">Sin indicar</option>
              {SECTORS.map(([v, l]) => <option key={v} value={v}>{l}</option>)}
            </select>
          </FormField>
          <FormField label="Trabajadores" error={err("headcount_declared")}>
            <input className="input tabular-nums" inputMode="numeric" value={f.headcount_declared} aria-invalid={!!err("headcount_declared") || undefined}
              onChange={(e) => setF({ ...f, headcount_declared: e.target.value.replace(/\D/g, "").slice(0, 7) })} />
          </FormField>
        </div>
        <p className="text-xs text-muted">
          Si la cuenta lleva el RUC o la razón social de esta empresa, se corrigen también en la cuenta. El modelo SST (comité o supervisor) no cambia aquí: lo ajusta la empresa en su configuración.
        </p>
      </form>
    </Modal>
  );
}

export function CorrectAdminModal({ accountId, company, admin, onClose, onDone }: {
  accountId: string;
  company: CompanyDetail;
  admin: CompanyDetail["admins"][number];
  onClose: () => void;
  onDone: (a: AccountDetail, text: string) => void;
}) {
  const [f, setF] = useState({ full_name: admin.full_name, email: admin.email });
  const { error, saving, save, err } = useSave(onDone);
  const emailError = err("email") ?? emailProblem(f.email);

  function submit(e: FormEvent) {
    e.preventDefault();
    const after = { full_name: f.full_name.trim(), email: f.email.trim().toLowerCase() };
    const local: Errors = emailProblem(f.email) ? { email: [emailProblem(f.email)!] } : {};
    if (!after.email) local.email = ["Escribe el correo del administrador."];
    if (after.full_name.length < 3) local.full_name = ["Escribe el nombre del administrador."];
    const body = changed({ full_name: admin.full_name, email: admin.email }, after);
    save(`/internal/accounts/${accountId}/companies/${company.id}/admins/${admin.user_id}`, body,
      `Datos corregidos. Enviamos una nueva invitación a ${after.email}; el enlace anterior ya no sirve.`, local);
  }

  return (
    <Modal title="Corregir administrador invitado" subtitle={company.trade_name || company.legal_name} icon="mail" onClose={onClose}
      footer={<Footer form="correct-admin" saving={saving} onClose={onClose} label="Guardar y reenviar invitación" />}>
      <form id="correct-admin" onSubmit={submit} className="space-y-4" noValidate>
        <ErrorBox text={error} />
        <p className="rounded-lg bg-bg px-3 py-2 text-sm text-muted">
          Esta persona aún no crea su contraseña. Al guardar le llega una invitación nueva al correo corregido y el enlace enviado antes deja de servir.
        </p>
        <FormField label="Nombre completo" error={err("full_name")}>
          <input className="input" maxLength={120} value={f.full_name} aria-invalid={!!err("full_name") || undefined} onChange={(e) => setF({ ...f, full_name: e.target.value })} />
        </FormField>
        <FormField label="Correo" hint="Sin tildes ni ñ: nombre@empresa.com" error={emailError}>
          <input className="input" type="email" maxLength={160} value={f.email} aria-invalid={!!emailError || undefined} onChange={(e) => setF({ ...f, email: e.target.value })} autoFocus />
        </FormField>
      </form>
    </Modal>
  );
}

export function ResetMfaModal({ accountId, company, email: initial, onClose, onDone }: {
  accountId: string;
  company: CompanyDetail;
  /** Correo ya escrito si se abre desde un administrador; vacío para otra persona de la empresa. */
  email: string;
  onClose: () => void;
  onDone: (text: string) => void;
}) {
  const [f, setF] = useState({ email: initial, reason: "" });
  const [errors, setErrors] = useState<Errors>({});
  const [saving, setSaving] = useState(false);

  async function submit(e: FormEvent) {
    e.preventDefault();
    setErrors({});
    setSaving(true);
    try {
      await api(`/internal/accounts/${accountId}/companies/${company.id}/mfa-reset`, { method: "POST", body: { email: f.email.trim(), reason: f.reason } });
      onDone(`Verificación en dos pasos reiniciada. Avisamos a ${f.email.trim()}.`);
    } catch (x) {
      setErrors(x instanceof ApiError ? (x.errors ?? { action: [x.detail ?? x.message] }) : { action: ["No se pudo reiniciar."] });
      setSaving(false);
    }
  }

  return (
    <Modal title="Reiniciar verificación en dos pasos" subtitle={company.trade_name || company.legal_name} icon="shield" onClose={onClose}
      footer={<Footer form="reset-mfa" saving={saving} onClose={onClose} label="Reiniciar" />}>
      <form id="reset-mfa" onSubmit={submit} className="space-y-4" noValidate>
        <ErrorBox text={errors.action?.[0] ?? null} />
        <p className="rounded-lg bg-amber-soft px-3 py-2 text-sm text-amber-ink">
          Úsalo solo si la persona perdió el celular y ya comprobaste que es ella, por ejemplo llamándola a un número que conozcas. Se cierran sus sesiones y dejan de servir su app y sus códigos de recuperación. Si su rol exige los dos pasos, los activará otra vez al ingresar, con un código que llega a su correo.
        </p>
        <FormField label="Correo con el que ingresa" error={errors.email?.[0]}>
          <input className="input" type="email" maxLength={160} value={f.email} readOnly={!!initial} onChange={(e) => setF({ ...f, email: e.target.value })} autoFocus={!initial} />
        </FormField>
        <FormField label="Motivo" hint="Queda en la bitácora." error={errors.reason?.[0]}>
          <input className="input" maxLength={300} value={f.reason} onChange={(e) => setF({ ...f, reason: e.target.value })} autoFocus={!!initial} />
        </FormField>
      </form>
    </Modal>
  );
}
