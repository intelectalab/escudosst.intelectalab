<?php

namespace App\Modules\USR\Services;

use App\Core\Auth\PlatformAccess;
use App\Core\Contracts\MailChannel;
use App\Core\Http\ApiProblem;
use App\Modules\SUS\Services\AccountsService;
use App\Modules\WEB\Mail\SiteRequestMail;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Datos y acceso de la persona (cualquier usuario) y equipo de la plataforma.
 *
 * Enlaces por correo con token aleatorio: en caché solo se guarda su sha256 y vence. Un enlace nuevo del mismo tipo
 * invalida el anterior. Tipos:
 *  - reset:  «Olvidé mi contraseña» (60 min). Al usarlo se cierran todas las sesiones.
 *  - team:   invitación al equipo de la plataforma: crea su contraseña (72 h).
 * El correo nuevo se confirma con un código de 6 dígitos que llega a ese correo y se escribe en «Mi cuenta» (10 min,
 * una vez, 5 intentos). Hasta confirmarlo se sigue usando el anterior; al anterior le llega un aviso del cambio.
 * Al cambiar la contraseña o el correo se anulan los pedidos pendientes de la cuenta: un enlace o código pedido por
 * otra persona ya no sirve.
 * El MFA sigue igual: el personal de la plataforma lo configura en su primer ingreso.
 */
class AccountSecurityService
{
    private const PREFIX = 'acctlink:';

    private const TTL_MINUTES = ['reset' => 60, 'team' => 72 * 60, 'learner' => 72 * 60];

    private const EMAIL_CHANGE = 'email-change:';

    private const EMAIL_CODE_MINUTES = 10;

    private const EMAIL_CODE_ATTEMPTS = 5;

    public const ROLES = ['owner' => 'Dueño de la plataforma', 'support' => 'Soporte de la plataforma'];

    private function db(): ConnectionInterface
    {
        // users con RLS: la plataforma ve a todos; aquí solo se toca la fila de quien corresponde.
        return DB::connection('platform');
    }

    /**
     * Cambios en la fila de la propia persona: con la conexión de la aplicación y app.user_id (la política de users
     * permite que cada quien edite su fila). Así no choca con el resto de la sesión, que usa esa misma conexión.
     */
    private function updateOwn(string $userId, string $sql, array $bindings): void
    {
        $db = DB::connection('pgsql');
        $db->transaction(function () use ($db, $userId, $sql, $bindings) {
            $db->select("select set_config('app.user_id', ?, true)", [$userId]);
            $done = $db->update($sql, $bindings);
            // Fila que esta conexión aún no ve (p. ej. una persona recién invitada en la misma transacción): se hace con
            // la conexión de la plataforma, que ve todas las filas de users.
            if ($done === 0 && $this->db()->update($sql, $bindings) === 0) {
                throw $this->invalid();
            }
        });
    }

    // ------------------------------------------------------------ Mi cuenta

    /** Idiomas disponibles de la interfaz (users.locale, docs/02 §7). */
    public const LOCALES = [
        'es-PE' => 'Español (Perú)',
        'es' => 'Español',
        'en' => 'English',
    ];

    public function updateLocale(string $userId, string $locale): void
    {
        $this->updateOwn($userId, 'update users set locale = ?, updated_at = now(), updated_by = ? where id = ?', [$locale, $userId, $userId]);
        $this->audit($userId, 'profile_updated', $userId, ['field' => 'locale', 'locale' => $locale]);
    }

    public function updateName(string $userId, string $name): void
    {
        $this->updateOwn($userId, 'update users set full_name = ?, updated_at = now(), updated_by = ? where id = ?', [trim($name), $userId, $userId]);
        $this->audit($userId, 'profile_updated', $userId, ['field' => 'full_name']);
    }

    public function changePassword(object $user, string $current, string $new, ?string $keepTokenId): void
    {
        $row = $this->user($user->id);
        if (! $row->password_hash || ! Hash::check($current, $row->password_hash)) {
            throw $this->field('current_password', 'La contraseña actual no es correcta.');
        }
        if (Hash::check($new, $row->password_hash)) {
            throw $this->field('password', 'Usa una contraseña distinta a la actual.');
        }
        $this->updateOwn($user->id, 'update users set password_hash = ?, password_changed_at = now(), updated_at = now() where id = ?', [Hash::make($new), $user->id]);
        $this->revokeTokens($user->id, $keepTokenId);   // las demás sesiones se cierran
        $this->cancelPending($user->id);
        $this->audit($user->id, 'password_changed', $user->id, []);
        $this->mail($row->email, $row->full_name, 'Cambiaste tu contraseña', 'Tu contraseña de EscudoSST se cambió y cerramos tus otras sesiones. Si no fuiste tú, usa «¿Olvidaste tu contraseña?» en la pantalla de ingreso y avísanos.');
    }

    public function requestEmailChange(object $user, string $newEmail, string $current): void
    {
        $row = $this->user($user->id);
        if (! $row->password_hash || ! Hash::check($current, $row->password_hash)) {
            throw $this->field('current_password', 'La contraseña actual no es correcta.');
        }
        $email = Str::lower(trim($newEmail));
        if ($email === Str::lower($row->email)) {
            throw $this->field('email', 'Es el mismo correo que ya tienes.');
        }
        if ($this->db()->selectOne('select 1 from users where lower(email) = ? and id <> ?', [$email, $user->id])) {
            throw $this->field('email', 'Ese correo ya está en uso por otra cuenta.');
        }
        $key = self::EMAIL_CHANGE.$user->id;
        $previous = Cache::get($key);
        if ($previous && now()->timestamp - $previous['sent_at'] < MfaService::EMAIL_RESEND_SECONDS) {
            throw $this->field('email', 'Ya te enviamos un código. Puedes pedir otro en un minuto.');
        }
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $id = Str::random(20);
        $this->mail($email, $row->full_name, 'Confirma tu correo nuevo',
            "Pediste usar este correo para ingresar a EscudoSST en lugar de {$row->email}. Escribe este código en «Mi cuenta»: vence en ".self::EMAIL_CODE_MINUTES.' minutos y sirve una sola vez. Si no fuiste tú, ignora este mensaje.',
            rows: [['Código', $code]], required: true);
        Cache::put($key, ['id' => $id, 'new_email' => $email, 'code_hash' => hash('sha256', $id.'|'.$code), 'sent_at' => now()->timestamp],
            now()->addMinutes(self::EMAIL_CODE_MINUTES));
        $this->audit($user->id, 'email_change_requested', $user->id, ['new_email' => $email]);
    }

    /** Confirma el correo nuevo con el código que llegó a ese correo. Devuelve el correo con que se ingresa desde ahora. */
    public function confirmEmail(object $user, string $code): string
    {
        $key = self::EMAIL_CHANGE.$user->id;
        $data = Cache::get($key) ?? throw $this->field('code', 'El código venció o ya se usó. Pide el cambio de nuevo.');
        // Contador atómico: varios intentos a la vez también cuentan.
        Cache::add($key.':tries:'.$data['id'], 0, now()->addMinutes(self::EMAIL_CODE_MINUTES + 1));
        if (Cache::increment($key.':tries:'.$data['id']) > self::EMAIL_CODE_ATTEMPTS) {
            Cache::forget($key);
            throw $this->field('code', 'Hubo demasiados intentos. Pide el cambio de nuevo.');
        }
        if (! hash_equals($data['code_hash'], hash('sha256', $data['id'].'|'.$code))) {
            throw $this->field('code', 'El código no es correcto.');
        }
        if (! Cache::add($key.':used:'.$data['id'], 1, now()->addDay())) {
            throw $this->field('code', 'El código venció o ya se usó. Pide el cambio de nuevo.');
        }
        Cache::forget($key);
        $row = $this->user($user->id);
        if ($this->db()->selectOne('select 1 from users where lower(email) = ? and id <> ?', [$data['new_email'], $row->id])) {
            throw new ApiProblem(409, 'email_taken', 'Correo en uso', 'Ese correo ya lo usa otra cuenta.');
        }
        $this->updateOwn($row->id, 'update users set email = ?, email_verified_at = now(), updated_at = now() where id = ?', [$data['new_email'], $row->id]);
        $this->cancelPending($row->id);
        $this->audit($row->id, 'email_changed', $row->id, ['from' => $row->email, 'to' => $data['new_email']]);
        $this->mail($row->email, $row->full_name, 'Tu correo de ingreso cambió',
            "Desde ahora ingresas a EscudoSST con {$data['new_email']}. Si no fuiste tú, escríbenos de inmediato.");

        return $data['new_email'];
    }

    // ------------------------------------------------------------ Olvidé mi contraseña

    /** Siempre responde igual (no revela si el correo existe). */
    public function requestReset(string $email): void
    {
        $row = $this->db()->selectOne(
            "select id, email, full_name from users where lower(email) = ? and status in ('active', 'locked') and deleted_at is null",
            [Str::lower(trim($email))]
        );
        if (! $row) {
            return;
        }
        $token = $this->issue('reset', $row->id, []);
        $this->audit($row->id, 'password_reset_requested', $row->id, [], 'public');
        // Ethical hacking (enumeración por tiempo o por error): el correo sale después de responder, así un correo que
        // existe tarda y responde igual que uno que no existe, y una falla del correo no se nota en la respuesta.
        $url = $this->url("/restablecer/{$token}");
        app()->terminating(function () use ($row, $url) {
            try {
                $this->mail($row->email, $row->full_name, 'Crea una contraseña nueva',
                    'Pediste cambiar tu contraseña de EscudoSST. El enlace sirve una vez y vence en 60 minutos. Si no fuiste tú, ignora este correo: tu contraseña sigue igual.',
                    'Crear contraseña nueva', $url);
            } catch (\Throwable) {
                // Ya quedó en el registro (mail()); la respuesta fue la misma para todos.
            }
        });
    }

    /** Para la pantalla del enlace: qué tipo es y para quién. */
    public function preview(string $token): array
    {
        $data = $this->find($token);
        $row = $this->user($data['user_id']);

        return ['purpose' => $data['purpose'], 'email' => $row->email, 'full_name' => $row->full_name, 'role' => $this->roleName($row->platform_role)];
    }

    /** Crea la contraseña desde un enlace de restablecer o de invitación al equipo. Devuelve el correo. */
    public function setPassword(string $token, string $password): string
    {
        $data = $this->find($token);
        if (! in_array($data['purpose'], ['reset', 'team', 'learner'], true)) {
            throw $this->invalid();
        }
        $this->consume($token, $data['purpose']);
        $row = $this->user($data['user_id']);
        if ($row->status === 'disabled') {
            throw $this->invalid();
        }
        $this->updateOwn(
            $row->id,
            "update users set password_hash = ?, status = 'active', email_verified_at = coalesce(email_verified_at, now()),
                    password_changed_at = now(), failed_login_count = 0, locked_until = null, updated_at = now() where id = ?",
            [Hash::make($password), $row->id]
        );
        $this->revokeTokens($row->id, null);
        $this->cancelPending($row->id);
        $this->audit($row->id, $data['purpose'] === 'team' ? 'team_invitation_accepted' : 'password_reset', $row->id, [], 'public');
        if ($data['purpose'] === 'reset') {
            // docs/10 §5: la recuperación avisa a la persona por correo.
            $this->mail($row->email, $row->full_name, 'Cambiaste tu contraseña', 'Creaste una contraseña nueva de EscudoSST con el enlace de recuperación y cerramos todas tus sesiones. Si no fuiste tú, usa «¿Olvidaste tu contraseña?» en la pantalla de ingreso y avísanos.');
        }

        return $row->email;
    }

    /**
     * M-VTA SCR-VTA-18: invita a un participante externo (o al representante de una empresa compradora) a su portal:
     * enlace de 72 horas para crear su contraseña. Nunca interrumpe la venta: si el correo no sale, queda en el registro.
     */
    public function inviteLearner(string $userId, string $companyName): void
    {
        $row = $this->user($userId);
        if ($row->password_hash) {
            return;
        }
        $token = $this->issue('learner', $row->id, []);
        try {
            app(MailChannel::class)->send($row->email, new SiteRequestMail($row->full_name ?: 'Hola', 'Tu acceso a los cursos de '.$companyName,
                "{$companyName} te dio acceso a su portal de cursos: ahí ves tus cursos, certificados, pedidos y tus datos. Crea tu contraseña con el botón (el enlace vence en 72 horas).",
                [], null, 'Crear mi contraseña', $this->url("/restablecer/{$token}")));
        } catch (\Throwable $e) {
            Log::warning('No se pudo enviar el acceso al portal de cursos', ['error' => $e->getMessage()]);
        }
        $this->audit(null, 'learner_invited', $row->id, [], 'system');
    }

    // ------------------------------------------------------------ Equipo de la plataforma

    public function team(): array
    {
        return array_map(function ($r) {
            $r->invite_pending = $r->status === 'invited' && Cache::has(self::PREFIX.'user:team:'.$r->id);

            return $r;
        }, $this->db()->select(
            "select id, full_name, email, platform_role, status, mfa_enabled, last_login_at, created_at
               from users where is_platform_staff and deleted_at is null
              order by (status = 'disabled'), platform_role, full_name"
        ));
    }

    /** $actor null = desde la consola del servidor (primer Dueño de la plataforma en producción). */
    public function invite(?string $actor, string $name, string $email, string $role): string
    {
        $email = Str::lower(trim($email));
        $existing = $this->db()->selectOne('select id, is_platform_staff from users where lower(email) = ?', [$email]);
        if ($existing) {
            throw $this->field('email', $existing->is_platform_staff
                ? 'Esa persona ya está en el equipo.'
                : 'Ese correo ya tiene una cuenta de empresa. Usa un correo de trabajo de EscudoSST distinto.');
        }
        $id = $this->db()->selectOne(
            "insert into users (email, full_name, status, is_platform_staff, platform_role, created_by) values (?, ?, 'invited', true, ?, ?) returning id",
            [$email, trim($name), $role, $actor]
        )->id;
        $this->audit($actor, 'team_member_invited', $id, ['email' => $email, 'role' => $role], $actor ? 'user' : 'system');
        $this->sendTeamInvite($id);

        return $id;
    }

    public function resendInvite(string $actor, string $id): void
    {
        $row = $this->member($id);
        if ($row->status !== 'invited') {
            throw $this->field('action', 'Esta persona ya creó su contraseña.');
        }
        $this->sendTeamInvite($id);
        $this->audit($actor, 'team_invitation_resent', $id, []);
    }

    public function setRole(string $actor, string $id, string $role): void
    {
        $row = $this->member($id);
        if ($row->platform_role === 'owner' && $role !== 'owner') {
            $this->guardLastOwner($id, 'No puedes quitar el último Dueño de la plataforma.');
        }
        $this->db()->update('update users set platform_role = ?, updated_at = now(), updated_by = ? where id = ?', [$role, $actor, $id]);
        $this->audit($actor, 'team_member_role_changed', $id, ['from' => $row->platform_role, 'to' => $role]);
    }

    public function setActive(string $actor, string $id, bool $active): void
    {
        $row = $this->member($id);
        if ($id === $actor) {
            throw $this->field('action', 'No puedes desactivarte a ti mismo.');
        }
        if (! $active && $row->platform_role === 'owner') {
            $this->guardLastOwner($id, 'No puedes desactivar al último Dueño de la plataforma.');
        }
        $status = $active ? ($row->password_hash ? 'active' : 'invited') : 'disabled';
        $this->db()->update('update users set status = ?, updated_at = now(), updated_by = ? where id = ?', [$status, $actor, $id]);
        if (! $active) {
            $this->revokeTokens($id, null);   // sale de inmediato
            Cache::forget(self::PREFIX.'user:team:'.$id);
        }
        $this->audit($actor, $active ? 'team_member_enabled' : 'team_member_disabled', $id, []);
    }

    // ------------------------------------------------------------ Verificación en dos pasos de quien perdió el celular

    /** Reinicia los dos pasos de alguien del equipo (solo el Dueño, nunca los suyos). */
    public function resetTeamMfa(string $actor, string $id, string $reason): void
    {
        $this->resetMfa($actor, $this->member($id), $reason, []);
    }

    /** Reinicia los dos pasos de una persona con acceso a esa empresa, indicada por su correo exacto (solo el Dueño). */
    public function resetCompanyMfa(string $actor, string $accountId, string $companyId, string $email, string $reason): void
    {
        if (! $this->db()->selectOne('select 1 from companies where id = ? and account_id = ? and deleted_at is null', [$companyId, $accountId])) {
            throw ApiProblem::notFound('La empresa no pertenece a esta cuenta.');
        }
        // Los accesos de una empresa solo se leen con esa empresa activa (la conexión del panel no los ve).
        $found = app(AccountsService::class)->withCompany($companyId, fn (ConnectionInterface $db) => $db->selectOne(
            'select u.id from memberships m join users u on u.id = m.user_id
              where m.company_id = ? and lower(u.email) = ? and m.deleted_at is null and u.deleted_at is null and not u.is_platform_staff limit 1',
            [$companyId, Str::lower(trim($email))]
        )) ?? throw $this->field('email', 'Nadie de esta empresa usa ese correo.');
        $row = $this->user($found->id);
        $this->resetMfa($actor, $row, $reason, ['account_id' => $accountId, 'company_id' => $companyId, 'admin' => $row->email]);
    }

    private function resetMfa(string $actor, object $row, string $reason, array $changes): void
    {
        if ($row->id === $actor) {
            throw $this->field('action', 'No puedes reiniciar tu propia verificación: usa un código de recuperación o pídelo a otro Dueño.');
        }
        if ($row->status === 'disabled') {
            throw $this->field('action', 'Esta cuenta está desactivada.');
        }
        if (! $row->mfa_enabled) {
            throw $this->field('action', 'Esta persona no tiene activa la verificación en dos pasos.');
        }
        $this->updateOwn($row->id, "update users set mfa_secret = null, mfa_recovery_codes = null, mfa_enabled = false, failed_login_count = 0,
            locked_until = null, status = case when status = 'locked' then 'active' else status end, updated_at = now(), updated_by = ? where id = ?", [$actor, $row->id]);
        $this->revokeTokens($row->id, null);
        $this->audit($actor, 'mfa_reset', $row->id, $changes + ['email' => $row->email], 'user', $reason);
        $this->mail($row->email, $row->full_name, 'Reiniciamos tu verificación en dos pasos',
            'El equipo de EscudoSST quitó la app de autenticación y los códigos de recuperación de tu cuenta y cerró tus sesiones. Ingresa con tu correo y contraseña y vuelve a activarla en tu celular nuevo. Si no lo pediste, cambia tu contraseña y avísanos de inmediato.');
    }

    // ------------------------------------------------------------ Apoyo

    /** Anula lo que quedó pedido y sin usar: el cambio de correo y el enlace de «Olvidé mi contraseña». */
    private function cancelPending(string $userId): void
    {
        Cache::forget(self::EMAIL_CHANGE.$userId);
        if ($hash = Cache::pull(self::PREFIX.'user:reset:'.$userId)) {
            Cache::forget(self::PREFIX.$hash);
        }
    }

    /** Enlace para crear la contraseña de alguien del equipo, sin enviar correo (cuentas de prueba desde la consola). */
    public function teamInviteLink(string $id): string
    {
        return $this->url('/restablecer/'.$this->issue('team', $id, []));
    }

    private function sendTeamInvite(string $id): void
    {
        $row = $this->member($id);
        $token = $this->issue('team', $id, []);
        $role = $this->roleName($row->platform_role) ?? 'equipo';
        $this->mail($row->email, $row->full_name, 'Te invitaron al panel de EscudoSST',
            "Te sumaron al equipo de la plataforma EscudoSST como {$role}. Crea tu contraseña con el botón (el enlace vence en 72 horas). "
            .'Al ingresar por primera vez configurarás la verificación en dos pasos con una app de autenticación.',
            'Crear mi contraseña', $this->url("/restablecer/{$token}"));
    }

    private function guardLastOwner(string $exceptId, string $msg): void
    {
        $others = $this->db()->selectOne(
            "select count(*) as n from users where is_platform_staff and platform_role = 'owner' and status = 'active' and deleted_at is null and id <> ?",
            [$exceptId]
        )->n;
        if ((int) $others === 0) {
            throw $this->field('action', $msg);
        }
    }

    private function issue(string $purpose, string $userId, array $extra): string
    {
        $userKey = self::PREFIX."user:{$purpose}:{$userId}";
        if ($previous = Cache::pull($userKey)) {
            Cache::forget(self::PREFIX.$previous);
        }
        $token = Str::random(48);
        $hash = hash('sha256', $token);
        $ttl = now()->addMinutes(self::TTL_MINUTES[$purpose]);
        Cache::put(self::PREFIX.$hash, ['purpose' => $purpose, 'user_id' => $userId] + $extra, $ttl);
        Cache::put($userKey, $hash, $ttl);

        return $token;
    }

    private function find(string $token): array
    {
        $data = strlen($token) === 48 ? Cache::get(self::PREFIX.hash('sha256', $token)) : null;

        return $data ?? throw $this->invalid();
    }

    private function consume(string $token, string $purpose): array
    {
        $data = $this->find($token);
        if ($data['purpose'] !== $purpose) {
            throw $this->invalid();
        }
        // add es atómico (SET NX): si llegan dos pedidos a la vez con el mismo enlace, solo uno lo usa.
        if (! Cache::add(self::PREFIX.'used:'.hash('sha256', $token), 1, now()->addDay())) {
            throw $this->invalid();
        }
        Cache::forget(self::PREFIX.hash('sha256', $token));
        Cache::forget(self::PREFIX."user:{$purpose}:{$data['user_id']}");

        return $data;
    }

    private function revokeTokens(string $userId, ?string $keepTokenId): void
    {
        DB::table('personal_access_tokens')
            ->where('tokenable_id', $userId)
            ->when($keepTokenId, fn ($q) => $q->where('id', '<>', $keepTokenId))
            ->delete();
    }

    private function user(string $id): object
    {
        return $this->db()->selectOne('select * from users where id = ? and deleted_at is null', [$id]) ?? throw $this->invalid();
    }

    // ------------------------------------------------------------ Roles del equipo (solo Dueño)

    public function roleName(?string $code): ?string
    {
        return $code ? ($this->db()->selectOne('select name from platform_roles where code = ?', [$code])?->name ?? self::ROLES[$code] ?? null) : null;
    }

    public function roles(): array
    {
        return array_map(function ($r) {
            $r->permissions = (object) json_decode($r->permissions, true);
            $r->members = (int) $r->members;

            return $r;
        }, $this->db()->select(
            "select r.code, r.name, r.description, r.permissions, r.is_system,
                    (select count(*) from users u where u.is_platform_staff and u.deleted_at is null and u.platform_role = r.code) as members
               from platform_roles r order by r.is_system desc, (r.code = 'owner') desc, r.name"
        ));
    }

    public function roleExists(string $code): bool
    {
        return (bool) $this->db()->selectOne('select 1 as ok from platform_roles where code = ?', [$code]);
    }

    /** Crea ($code null) o cambia un rol propio. $permissions: [sección => view|edit|none]. */
    public function saveRole(string $actor, ?string $code, string $name, ?string $description, array $permissions): string
    {
        $name = trim($name);
        $perms = [];
        foreach ($permissions as $section => $level) {
            if (! isset(PlatformAccess::SECTIONS[$section])) {
                throw $this->field('permissions', 'Esa sección del panel no existe.');
            }
            if (in_array($level, ['view', 'edit'], true) && in_array($section, PlatformAccess::OWNER_ONLY, true)) {
                throw $this->field('permissions', 'Las claves y los ajustes del sitio web son solo del Dueño: no se dan a otro rol.');
            }
            if (in_array($level, ['view', 'edit'], true)) {
                $perms[$section] = $level;
            }
        }
        if (! $perms) {
            throw $this->field('permissions', 'Marca al menos una sección que el rol pueda ver.');
        }
        $dup = $this->db()->selectOne('select code from platform_roles where lower(name) = lower(?)', [$name]);
        if ($dup && $dup->code !== $code) {
            throw $this->field('name', 'Ya hay un rol con ese nombre.');
        }
        if ($code === null) {
            $base = substr(trim((string) preg_replace('~[^a-z0-9]+~', '_', Str::lower(Str::ascii($name))), '_'), 0, 30) ?: 'rol';
            $base = preg_match('~^[a-z]~', $base) ? $base : 'rol_'.$base;
            $code = $base;
            for ($i = 2; $this->roleExists($code) || PlatformAccess::isBase($code); $i++) {
                $code = $base.'_'.$i;
            }
            $this->db()->insert('insert into platform_roles (code, name, description, permissions, created_by, updated_by) values (?, ?, ?, ?::jsonb, ?, ?)',
                [$code, $name, $description, json_encode($perms), $actor, $actor]);
            $this->roleAudit($actor, 'platform_role_created', $code, ['name' => $name, 'permissions' => $perms]);
        } else {
            $row = $this->db()->selectOne('select * from platform_roles where code = ?', [$code]) ?? throw ApiProblem::notFound('Ese rol no existe.');
            if ($row->is_system) {
                throw $this->field('code', 'Dueño y Soporte son los roles base: no se cambian.');
            }
            $this->db()->update('update platform_roles set name = ?, description = ?, permissions = ?::jsonb, updated_at = now(), updated_by = ? where code = ?',
                [$name, $description, json_encode($perms), $actor, $code]);
            $this->roleAudit($actor, 'platform_role_updated', $code, ['from' => json_decode($row->permissions, true), 'to' => $perms, 'name' => $name]);
        }
        PlatformAccess::flush();

        return $code;
    }

    public function deleteRole(string $actor, string $code): void
    {
        $row = $this->db()->selectOne('select * from platform_roles where code = ?', [$code]) ?? throw ApiProblem::notFound('Ese rol no existe.');
        if ($row->is_system) {
            throw $this->field('code', 'Dueño y Soporte son los roles base: no se borran.');
        }
        $n = (int) $this->db()->selectOne('select count(*) as n from users where is_platform_staff and deleted_at is null and platform_role = ?', [$code])->n;
        if ($n > 0) {
            throw $this->field('code', "Hay {$n} ".($n === 1 ? 'persona' : 'personas').' con este rol: cámbiales el rol antes de borrarlo.');
        }
        $this->db()->delete('delete from platform_roles where code = ?', [$code]);
        $this->roleAudit($actor, 'platform_role_deleted', $code, ['name' => $row->name]);
        PlatformAccess::flush();
    }

    private function roleAudit(string $actor, string $action, string $code, array $changes): void
    {
        $role = $this->db()->selectOne('select platform_role from users where id = ?', [$actor])?->platform_role;
        $this->db()->insert(
            "insert into audit_logs (company_id, actor_user_id, actor_role, actor_type, action, module_code, entity_type, entity_id, changes)
             values (null, ?, ?, 'user', ?, 'USR', 'platform_roles', null, ?::jsonb)",
            [$actor, $role ? "platform_{$role}" : null, $action, json_encode(['code' => $code] + $changes, JSON_UNESCAPED_UNICODE)]
        );
    }

    private function member(string $id): object
    {
        return $this->db()->selectOne('select * from users where id = ? and is_platform_staff and deleted_at is null', [$id])
            ?? throw ApiProblem::notFound('Esa persona no está en el equipo.');
    }

    private function url(string $path): string
    {
        return rtrim((string) config('escudo.frontend_url'), '/').$path;
    }

    private function mail(string $to, string $name, string $title, string $intro, ?string $button = null, ?string $url = null, array $rows = [], bool $required = false): void
    {
        try {
            app(MailChannel::class)->send($to, new SiteRequestMail($name, $title, $intro, $rows, null, $button, $url));
        } catch (\Throwable $e) {
            Log::warning('No se pudo enviar un correo de la cuenta', ['title' => $title, 'error' => $e->getMessage()]);
            if ($button || $required) {
                throw new ApiProblem(502, 'mail_failed', 'No se pudo enviar el correo', 'El correo no salió. Prueba de nuevo en unos minutos.');
            }
        }
    }

    private function audit(?string $actor, string $action, string $userId, array $changes, string $type = 'user', ?string $reason = null): void
    {
        $role = $actor ? $this->db()->selectOne('select platform_role from users where id = ?', [$actor])?->platform_role : null;
        $this->db()->insert(
            "insert into audit_logs (company_id, actor_user_id, actor_role, actor_type, action, module_code, entity_type, entity_id, changes, reason)
             values (null, ?, ?, ?, ?, 'USR', 'users', ?, ?::jsonb, ?)",
            [$type === 'public' ? null : $actor, $role ? "platform_{$role}" : null, $type, $action, $userId, json_encode($changes, JSON_UNESCAPED_UNICODE), $reason]
        );
    }

    private function field(string $field, string $msg): ApiProblem
    {
        return new ApiProblem(422, 'validation_failed', 'Revisa los datos', $msg, ['errors' => [$field => [$msg]]]);
    }

    private function invalid(): ApiProblem
    {
        return new ApiProblem(410, 'link_invalid', 'Enlace no válido', 'El enlace venció o ya se usó. Pide uno nuevo.');
    }
}
