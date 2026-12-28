<?php

namespace App\Modules\USR\Http\Controllers;

use App\Core\Auth\PlatformAccess;
use App\Http\Controllers\Controller;
use App\Modules\USR\Services\AccountSecurityService;
use App\Modules\USR\Support\PasswordPolicy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rules\Password;

/**
 * Mi cuenta (cualquier usuario), «Olvidé mi contraseña» y equipo de la plataforma.
 *  Con sesión:  PATCH /me/profile, POST /me/password, POST /me/email, POST /me/email/confirm
 *  Sin sesión:  POST /auth/password/forgot, GET /auth/links/{token}, POST /auth/links/{token}/password
 *  Dueño:       GET/POST /internal/team, PATCH /internal/team/{id}, POST /internal/team/{id}/{resend|disable|enable|mfa-reset}
 */
class AccountSecurityController extends Controller
{
    private const MESSAGES = [
        'required' => 'Completa este campo.',
        'email' => 'Escribe un correo válido.',
        'max' => 'Es muy largo.',
        'min' => 'Es muy corto.',
        'in' => 'Elige una opción de la lista.',
        'password.confirmed' => 'Las contraseñas no coinciden.',
        'password.min' => 'Usa al menos 12 caracteres.',
        'password.uncompromised' => 'Esa contraseña aparece en filtraciones conocidas: elige otra.',
    ];

    public function __construct(private AccountSecurityService $svc) {}

    private function passwordRule(): array
    {
        return ['required', 'string', 'confirmed', 'max:128', PasswordPolicy::rule()];
    }

    // ---------------------------------------------------------------- Mi cuenta

    public function profile(Request $request): Response
    {
        // SCR-USR-05: nombre e idioma de la interfaz (es-PE, es, en; docs/02 §7).
        $d = $request->validate([
            'full_name' => ['required_without:locale', 'string', 'min:3', 'max:120'],
            'locale' => ['sometimes', 'string', 'in:'.implode(',', array_keys(AccountSecurityService::LOCALES))],
        ], self::MESSAGES + ['full_name.required_without' => 'Completa este campo.', 'locale.in' => 'Ese idioma no está disponible.']);
        if (isset($d['full_name'])) {
            $this->svc->updateName($request->user()->id, $d['full_name']);
        }
        if (isset($d['locale'])) {
            $this->svc->updateLocale($request->user()->id, $d['locale']);
        }

        return response()->noContent();
    }

    public function password(Request $request): Response
    {
        $d = $request->validate(['current_password' => ['required', 'string'], 'password' => $this->passwordRule()], self::MESSAGES);
        $this->svc->changePassword($request->user(), $d['current_password'], $d['password'], (string) $request->user()->currentAccessToken()?->id ?: null);

        return response()->noContent();
    }

    public function email(Request $request): Response
    {
        $d = $request->validate(['email' => ['required', 'email', 'max:160'], 'current_password' => ['required', 'string']], self::MESSAGES);
        $this->svc->requestEmailChange($request->user(), $d['email'], $d['current_password']);

        return response()->noContent();
    }

    public function confirmEmail(Request $request): JsonResponse
    {
        $d = $request->validate(['code' => ['required', 'string', 'regex:/^\s*\d{3}\s?\d{3}\s*$/']], self::MESSAGES + ['code.regex' => 'Escribe el código de 6 dígitos.']);

        return response()->json(['data' => ['email' => $this->svc->confirmEmail($request->user(), preg_replace('/\D/', '', $d['code']))]]);
    }

    // ---------------------------------------------------------------- Sin sesión

    public function forgot(Request $request): JsonResponse
    {
        $d = $request->validate(['email' => ['required', 'email:existing', 'max:160']], self::MESSAGES);
        $this->svc->requestReset($d['email']);

        // Misma respuesta exista o no el correo.
        return response()->json(['data' => ['ok' => true]], 202);
    }

    public function link(string $token): JsonResponse
    {
        return response()->json(['data' => $this->svc->preview($token)]);
    }

    public function setPassword(Request $request, string $token): JsonResponse
    {
        $d = $request->validate(['password' => $this->passwordRule()], self::MESSAGES);

        return response()->json(['data' => ['email' => $this->svc->setPassword($token, $d['password'])]]);
    }

    // ---------------------------------------------------------------- Equipo (solo Dueño)

    public function team(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->svc->team(), 'me' => $request->user()->id,
            'roles' => collect($this->svc->roles())->mapWithKeys(fn ($r) => [$r->code => $r->name])->all()]);
    }

    public function invite(Request $request): JsonResponse
    {
        $d = $request->validate([
            'full_name' => ['required', 'string', 'min:3', 'max:120'],
            'email' => ['required', 'email', 'max:160'],
            'platform_role' => ['required', 'string', fn ($a, $v, $fail) => $this->svc->roleExists((string) $v) || $fail('Elige un rol de la lista.')],
        ], self::MESSAGES);

        return response()->json(['data' => ['id' => $this->svc->invite($request->user()->id, $d['full_name'], $d['email'], $d['platform_role'])]], 201);
    }

    public function update(Request $request, string $id): Response
    {
        $d = $request->validate(['platform_role' => ['required', 'string', fn ($a, $v, $fail) => $this->svc->roleExists((string) $v) || $fail('Elige un rol de la lista.')]], self::MESSAGES);
        $this->svc->setRole($request->user()->id, $id, $d['platform_role']);

        return response()->noContent();
    }

    // ---------------------------------------------------------------- Roles del equipo (solo Dueño)

    public function roles(): JsonResponse
    {
        $sections = collect(PlatformAccess::SECTIONS)->except(PlatformAccess::OWNER_ONLY)->map(fn ($s, $code) => ['code' => $code, 'name' => $s[0]])->values();

        return response()->json(['data' => $this->svc->roles(), 'sections' => $sections]);
    }

    public function saveRole(Request $request, ?string $code = null): JsonResponse
    {
        $d = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:60'],
            'description' => ['nullable', 'string', 'max:300'],
            'permissions' => ['required', 'array'],
            'permissions.*' => ['nullable', 'in:none,view,edit'],
        ], self::MESSAGES + ['permissions.required' => 'Marca al menos una sección que el rol pueda ver.']);
        $code = $this->svc->saveRole($request->user()->id, $code, $d['name'], $d['description'] ?? null, $d['permissions']);

        return response()->json(['data' => ['code' => $code]], $request->isMethod('post') ? 201 : 200);
    }

    public function deleteRole(Request $request, string $code): Response
    {
        $this->svc->deleteRole($request->user()->id, $code);

        return response()->noContent();
    }

    private const REASON = [
        'reason.required' => 'Escribe el motivo.',
        'reason.min' => 'Cuenta un poco más el motivo (mínimo 5 caracteres).',
    ];

    public function resetTeamMfa(Request $request, string $id): Response
    {
        $d = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:300']], self::REASON + self::MESSAGES);
        $this->svc->resetTeamMfa($request->user()->id, $id, trim($d['reason']));

        return response()->noContent();
    }

    /** POST /internal/accounts/{account}/companies/{company}/mfa-reset · persona de una empresa que perdió el celular. */
    public function resetCompanyMfa(Request $request, string $account, string $company): Response
    {
        $d = $request->validate(['email' => ['required', 'email:existing', 'max:160'], 'reason' => ['required', 'string', 'min:5', 'max:300']], self::REASON + self::MESSAGES);
        $this->svc->resetCompanyMfa($request->user()->id, $account, $company, $d['email'], trim($d['reason']));

        return response()->noContent();
    }

    public function action(Request $request, string $id, string $action): Response
    {
        match ($action) {
            'resend' => $this->svc->resendInvite($request->user()->id, $id),
            'disable' => $this->svc->setActive($request->user()->id, $id, false),
            'enable' => $this->svc->setActive($request->user()->id, $id, true),
        };

        return response()->noContent();
    }
}
