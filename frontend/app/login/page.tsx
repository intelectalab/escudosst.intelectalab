"use client";

// SCR-USR-01 · Inicio de sesión con segundo factor (docs/modulos/M-USR.md §6, docs/08-api.md §2).
// Pasos: correo y contraseña → (primera vez) configurar la app de autenticación → código → códigos de recuperación.
// Orden de verificación: 1) código de la app, 2) código por correo, 3) código de recuperación (se usa una sola vez).

import Link from "next/link";
import { useRouter } from "next/navigation";
import { FormEvent, useEffect, useState } from "react";
import { AppBrand } from "@/components/AppBrand";
import { useI18n } from "@/components/I18nProvider";
import { CodeInput } from "@/components/mfa/CodeInput";
import { QrCode } from "@/components/mfa/QrCode";
import { RecoveryCodes } from "@/components/mfa/RecoveryCodes";
import { Icon } from "@/components/ui/Icon";
import { api, ApiError } from "@/lib/api";
import { session } from "@/lib/session";
import type { LoginResponse, MfaSetup, SessionResponse } from "@/lib/types";

type Step = "password" | "setup" | "verify" | "codes";

export default function LoginPage() {
  const router = useRouter();
  const { t } = useI18n();
  const [step, setStep] = useState<Step>("password");
  const [email, setEmail] = useState("");
  const [password, setPassword] = useState("");
  const [challengeId, setChallengeId] = useState("");
  const [setup, setSetup] = useState<MfaSetup | null>(null);
  const [code, setCode] = useState("");
  const [setupEmailCode, setSetupEmailCode] = useState("");
  const [recovery, setRecovery] = useState("");
  // Cómo se verifica: código de la app, código por correo o código de recuperación.
  const [method, setMethod] = useState<"app" | "email" | "recovery">("app");
  const [emailSentTo, setEmailSentTo] = useState<string | null>(null);
  const [mfaEnabled, setMfaEnabled] = useState(true);
  const [emailAllowed, setEmailAllowed] = useState(true);
  const [recoveryCodes, setRecoveryCodes] = useState<string[]>([]);
  const [showPass, setShowPass] = useState(false);

  // La sesión anterior se cerró sola (inactividad o vencimiento): se avisa.
  const [expired, setExpired] = useState(false);
  useEffect(() => setExpired(session.wasExpired()), []);

  // Llega desde la invitación con el correo ya escrito (?email=).
  useEffect(() => {
    const e = new URLSearchParams(window.location.search).get("email");
    if (e) setEmail(e);
  }, []);
  const [error, setError] = useState<string | null>(null);
  const [fieldErrors, setFieldErrors] = useState<Record<string, string[]>>({});
  const [loading, setLoading] = useState(false);

  const [nextPath, setNextPath] = useState("/select-company");

  /** El equipo de la plataforma va a su panel; los demás eligen empresa. */
  const homeFor = (res: SessionResponse) => (res.user.is_platform_staff ? "/plataforma" : "/select-company");

  function enter(res: SessionResponse) {
    session.clear();
    session.setToken(res.token);
    router.push(homeFor(res));
  }

  async function run(fn: () => Promise<void>) {
    setError(null);
    setFieldErrors({});
    setLoading(true);
    try {
      await fn();
    } catch (err) {
      if (err instanceof ApiError) {
        if (err.type === "mfa_challenge_expired" || err.type === "account_locked") {
          resetToPassword();
        }
        setError(err.type === "validation_failed" ? null : err.message);
        setFieldErrors(err.errors ?? {});
      } else {
        setError("Ocurrió un error inesperado.");
      }
    } finally {
      setLoading(false);
    }
  }

  function resetToPassword() {
    setStep("password");
    setChallengeId("");
    setSetup(null);
    setCode("");
    setRecovery("");
    setMethod("app");
    setEmailSentTo(null);
  }

  function changeMethod(m: "app" | "email" | "recovery") {
    setMethod(m);
    setCode("");
    setError(null);
    setFieldErrors({});
  }

  /** Envía (o reenvía) el código por correo y pasa al paso de verificación. */
  const sendEmailCode = () =>
    run(async () => {
      const res = await api<{ sent_to: string }>("/auth/mfa/email", { method: "POST", body: { mfa_challenge_id: challengeId } });
      setEmailSentTo(res.sent_to);
      changeMethod("email");
      setStep("verify");
    });

  const onPassword = (e: FormEvent) => {
    e.preventDefault();
    run(async () => {
      const res = await api<LoginResponse>("/auth/login", { method: "POST", body: { email, password } });
      if (!res.mfa_required) return enter(res);
      setChallengeId(res.mfa_challenge_id);
      setPassword("");
      setMfaEnabled(!res.mfa_setup_required);
      setEmailAllowed(res.mfa_email_allowed !== false);
      if (res.mfa_setup_required) {
        // Para activar el 2FA también se confirma el correo de la cuenta (código de 6 dígitos).
        const sent = await api<{ sent_to: string }>("/auth/mfa/email", { method: "POST", body: { mfa_challenge_id: res.mfa_challenge_id } });
        setEmailSentTo(sent.sent_to);
        setSetupEmailCode("");
        const s = await api<MfaSetup>("/auth/mfa/setup", { method: "POST", body: { mfa_challenge_id: res.mfa_challenge_id } });
        setSetup(s);
        setStep("setup");
      } else {
        // Primero se pide el código de la app; si no la tiene a la mano, pide el código por correo y, como último
        // recurso, usa uno de sus códigos de recuperación (cada uno sirve una sola vez).
        setMethod("app");
        setStep("verify");
      }
    });
  };

  const onConfirmSetup = (e: FormEvent) => {
    e.preventDefault();
    run(async () => {
      const res = await api<SessionResponse>("/auth/mfa/confirm", { method: "POST", body: { mfa_challenge_id: challengeId, code, email_code: setupEmailCode } });
      session.clear();
      session.setToken(res.token);
      setRecoveryCodes(res.recovery_codes ?? []);
      setNextPath(homeFor(res));
      setStep("codes");
    });
  };

  const onVerify = (e: FormEvent) => {
    e.preventDefault();
    run(async () => {
      const body =
        method === "recovery"
          ? { mfa_challenge_id: challengeId, recovery_code: recovery }
          : method === "email"
            ? { mfa_challenge_id: challengeId, email_code: code }
            : { mfa_challenge_id: challengeId, code };
      const res = await api<SessionResponse>("/auth/mfa/verify", { method: "POST", body });
      enter(res);
    });
  };

  return (
    <main className="flex min-h-screen bg-surface">
      <section className="flex min-w-0 flex-1 flex-col justify-between gap-10 px-6 py-8 sm:px-12 lg:px-[72px] lg:py-12">
        <Link href="/" aria-label={t("login.back_portal")} className="self-start">
          <AppBrand />
        </Link>
        <div className="w-full max-w-[420px] space-y-6">
          {expired && !error && step === "password" && (
            <div role="status" className="rounded-lg bg-amber-soft px-4 py-3 text-sm text-amber-ink">
              {t("login.expired")}
            </div>
          )}
          {error && (
            <div role="alert" className="rounded-lg bg-bad-soft px-4 py-3 text-sm text-bad">
              {error}
            </div>
          )}

          {step === "password" && (
            <form onSubmit={onPassword} noValidate className="space-y-5">
              <div>
                <h1 className="font-display text-[34px] font-semibold leading-tight tracking-[-0.02em] sm:text-[38px]">{t("login.title")}</h1>
                <p className="mt-2 text-[17px] text-muted">{t("login.subtitle")}</p>
              </div>
              <Field label={t("login.identifier")} error={fieldErrors.email?.[0]}>
                <input type="text" autoComplete="username" autoCapitalize="none" spellCheck={false} value={email} onChange={(e) => setEmail(e.target.value.trim())} className="input min-h-[52px] !text-[17px]" placeholder={t("login.identifier_placeholder")} required />
              </Field>
              <Field label={t("login.password")} error={fieldErrors.password?.[0]}>
                <span className="relative block">
                  <input type={showPass ? "text" : "password"} autoComplete="current-password" value={password} onChange={(e) => setPassword(e.target.value)} className="input min-h-[52px] pr-14 !text-[17px]" required />
                  <button type="button" onClick={() => setShowPass(!showPass)} className="absolute right-1 top-1/2 grid h-11 w-11 -translate-y-1/2 place-items-center rounded-lg text-muted hover:bg-bg hover:text-fg" aria-label={showPass ? t("login.hide_password") : t("login.show_password")}>
                    <Icon name="eye" size={17} />
                  </button>
                </span>
              </Field>
              <Submit loading={loading} label={t("login.submit")} busy={t("login.submitting")} />
              <p className="text-[15px]">
                <Link href="/recuperar" className="font-semibold text-brand hover:underline">
                  {t("login.forgot")}
                </Link>
              </p>
              <p className="border-t border-line pt-6 text-muted">
                <b className="block text-fg">{t("login.worker_prompt")}</b>
                <Link href="/mi/ingresar" className="inline-block py-1 font-semibold text-brand underline underline-offset-4">{t("login.worker_link")}</Link>
              </p>
            </form>
          )}

          {step === "setup" && setup && (
            <form onSubmit={onConfirmSetup} noValidate className="space-y-4">
              <div>
                <h2 className="text-xl font-semibold">Activa la verificación en dos pasos</h2>
                <p className="mt-1 text-sm text-muted">Por seguridad, tu rol la exige. Solo se hace una vez.</p>
              </div>
              <ol className="list-decimal space-y-1 pl-5 text-sm">
                <li>
                  Instala una app de autenticación en tu celular, por ejemplo <b>Google Authenticator</b> o <b>Microsoft Authenticator</b>.
                </li>
                <li>En la app, elige «Agregar cuenta» y escanea este código.</li>
              </ol>
              <div className="flex justify-center">
                <QrCode value={setup.otpauth_uri} />
              </div>
              <details className="text-sm">
                <summary className="cursor-pointer text-brand">¿No puedes escanear? Escribe la clave</summary>
                <p className="mt-2 break-all rounded bg-bg p-2 font-mono text-xs">{setup.secret.match(/.{1,4}/g)?.join(" ")}</p>
                <p className="mt-1 text-xs text-muted">Cuenta: {setup.account} · Tipo: basada en tiempo</p>
              </details>
              <Field label="3. Escribe el código de 6 dígitos que muestra la app" error={fieldErrors.code?.[0]}>
                <CodeInput value={code} onChange={setCode} />
              </Field>
              <Field label={`4. Escribe el código de 6 dígitos que te enviamos a ${emailSentTo ?? "tu correo"}`} error={fieldErrors.email_code?.[0]}>
                <CodeInput value={setupEmailCode} onChange={setSetupEmailCode} />
              </Field>
              <Submit loading={loading} label="Activar y continuar" busy="Verificando…" />
              <p className="text-xs text-muted">¿No te llega el correo? Revisa también la carpeta de spam.</p>
              <button type="button" onClick={() => (changeMethod("email"), setStep("verify"))} disabled={loading} className="w-full text-sm text-brand hover:underline">
                ¿No tienes el celular a la mano? Usa solo el código que te llegó por correo esta vez
              </button>
              <Back onClick={resetToPassword} />
            </form>
          )}

          {step === "verify" && (
            <form onSubmit={onVerify} noValidate className="space-y-4">
              <div>
                <h2 className="text-xl font-semibold">Verificación en dos pasos</h2>
                <p className="mt-1 text-sm text-muted">
                  {method === "recovery"
                    ? "Escribe uno de tus códigos de recuperación."
                    : method === "email"
                      ? `Te enviamos un código de 6 dígitos a ${emailSentTo ?? "tu correo"}. Revisa también la carpeta de spam.`
                      : "Abre tu app de autenticación y escribe el código de EscudoSST."}
                </p>
              </div>
              {method === "recovery" ? (
                <Field label="Código de recuperación" error={fieldErrors.recovery_code?.[0]}>
                  <input value={recovery} onChange={(e) => setRecovery(e.target.value.toUpperCase())} placeholder="XXXX-XXXX" autoFocus className="input text-center font-mono text-xl tracking-widest" />
                </Field>
              ) : (
                <Field label="Código de 6 dígitos" error={fieldErrors.code?.[0]}>
                  <CodeInput value={code} onChange={setCode} />
                </Field>
              )}
              <Submit loading={loading} label="Verificar" busy="Verificando…" />
              {method === "email" && (
                <button type="button" onClick={sendEmailCode} disabled={loading} className="block w-full text-center text-sm font-semibold text-brand hover:underline">
                  Reenviar el código
                </button>
              )}
              <div className="space-y-2 border-t border-line pt-4">
                <p className="text-xs font-bold uppercase tracking-wide text-muted">¿No puedes con este método?</p>
                {([
                  ["app", "1", "Código de la app", "Google o Microsoft Authenticator en tu celular.", () => changeMethod("app")],
                  ["email", "2", "Código por correo", "Te enviamos 6 dígitos a tu correo.", sendEmailCode],
                  ["recovery", "3", "Código de recuperación", "Los que guardaste al activar la verificación. Cada uno sirve una sola vez.", () => changeMethod("recovery")],
                ] as const)
                  .filter(([k]) => k !== method && (mfaEnabled || k === "email") && (k !== "email" || emailAllowed))
                  .map(([k, n, label, hint, go]) => (
                    <button key={k} type="button" onClick={go} disabled={loading}
                      className="flex w-full items-center gap-3 rounded-xl border border-line px-3 py-2.5 text-left transition hover:border-brand/50 hover:bg-brand-soft/40 disabled:opacity-60">
                      <span className="grid h-7 w-7 shrink-0 place-items-center rounded-full bg-brand-soft text-xs font-bold text-brand-strong">{n}</span>
                      <span className="min-w-0">
                        <b className="block text-sm">{label}</b>
                        <span className="block text-xs text-muted">{hint}</span>
                      </span>
                    </button>
                  ))}
              </div>
              <Back onClick={resetToPassword} />
            </form>
          )}

          {step === "codes" && (
            <div className="space-y-4">
              <div>
                <h2 className="text-xl font-semibold">¡Listo! Verificación activada</h2>
                <p className="mt-1 text-sm text-muted">Estos son tus códigos de recuperación.</p>
              </div>
              <RecoveryCodes codes={recoveryCodes} onDone={() => router.push(nextPath)} />
            </div>
          )}
        </div>
        <p className="flex flex-wrap gap-x-6 gap-y-2 text-[15px]">
          <Link href="/" className="text-brand underline underline-offset-4">{t("login.back_portal")}</Link>
          {/* RN-WEB-20: el Libro de Reclamaciones también se enlaza desde el inicio de sesión. */}
          <Link href="/libro-de-reclamaciones" className="text-brand underline underline-offset-4">{t("login.complaints")}</Link>
        </p>
      </section>
      <div className="relative hidden flex-[1.15] bg-side lg:block">
        {/* eslint-disable-next-line @next/next/no-img-element */}
        <img src="/sitio/mina.jpg" alt="" className="absolute inset-0 h-full w-full object-cover object-[78%_50%]" />
      </div>
    </main>
  );
}

function Field({ label, error, children }: { label: string; error?: string; children: React.ReactNode }) {
  return (
    <label className="block space-y-1.5">
      <span className="text-sm font-bold">{label}</span>
      {children}
      {error && <span className="block text-sm text-bad">{error}</span>}
    </label>
  );
}

function Submit({ loading, label, busy }: { loading: boolean; label: string; busy: string }) {
  return (
    <button type="submit" disabled={loading} className="min-h-[54px] w-full rounded bg-brand py-3 text-[17px] font-bold text-white hover:bg-brand-strong disabled:opacity-60">
      {loading ? busy : label}
    </button>
  );
}

function Back({ onClick }: { onClick: () => void }) {
  return (
    <button type="button" onClick={onClick} className="w-full text-sm text-muted hover:underline">
      Volver a ingresar con otro correo
    </button>
  );
}
