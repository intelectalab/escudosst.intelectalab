<?php

namespace App\Modules\USR\Services;

use App\Core\Contracts\MailChannel;
use App\Core\Http\ApiProblem;
use App\Core\Tenancy\DbContext;
use App\Modules\USR\AccountNoticeMail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Intentos fallidos y bloqueo temporal (RN-USR-06). Cuentan tanto la contraseña
 * como el código del segundo factor.
 */
class LoginAttempts
{
    public function assertNotLocked(?string $lockedUntil): void
    {
        if ($lockedUntil !== null && now()->lt($lockedUntil)) {
            throw new ApiProblem(401, 'account_locked', 'Cuenta bloqueada temporalmente',
                'Hubo demasiados intentos fallidos. Vuelve a intentarlo en unos minutos.');
        }
    }

    public function registerFailure(string $userId): void
    {
        DbContext::setUser($userId);

        $max = max(1, (int) config('escudo.auth.max_failed_logins'));
        // docs/10 §5 (espera creciente): el contador no vuelve a cero al vencer el bloqueo, solo al ingresar bien. Cada
        // tanda de $max fallos bloquea de nuevo y por el doble de tiempo (15, 30, 60… minutos, con tope).
        $u = DB::selectOne(
            // M-USR §9: active ↔ locked por intentos fallidos (vuelve a active al pasar el bloqueo o al ingresar bien).
            "update users
                set failed_login_count = failed_login_count + 1,
                    locked_until = case when failed_login_count + 1 >= ? and (failed_login_count + 1) % ? = 0
                        then now() + make_interval(mins => least(?, ? * power(2, (failed_login_count + 1) / ? - 1))::int) else locked_until end,
                    status = case when failed_login_count + 1 >= ? and (failed_login_count + 1) % ? = 0 and status = 'active' then 'locked' else status end
              where id = ? returning failed_login_count, full_name, email",
            [$max, $max, max(1, (int) config('escudo.auth.lock_max_minutes')), (int) config('escudo.auth.lock_minutes'), $max, $max, $max, $userId]
        );
        // M-USR §10: al quedar bloqueada, se avisa al usuario por correo (una vez por bloqueo).
        if ($u && (int) $u->failed_login_count === $max && $u->email) {
            try {
                app(MailChannel::class)->send($u->email, new AccountNoticeMail(explode(' ', (string) $u->full_name)[0], 'Tu cuenta se bloqueó por unos minutos',
                    'Hubo '.$max.' intentos fallidos de iniciar sesión con tu cuenta. Por seguridad la bloqueamos '.(int) config('escudo.auth.lock_minutes').' minutos.'));
            } catch (\Throwable $e) {
                Log::warning('No se pudo avisar del bloqueo de la cuenta', ['user_id' => $userId, 'error' => $e->getMessage()]);
            }
        }
    }

    /** Bloqueo vencido: la cuenta en «locked» vuelve a «active» (M-USR §9). Devuelve el estado con que sigue el ingreso. */
    public function releaseExpired(object $found): string
    {
        if ($found->status !== 'locked' || ($found->locked_until !== null && now()->lt($found->locked_until))) {
            return (string) $found->status;
        }
        DbContext::setUser($found->id);
        DB::update("update users set status = 'active', locked_until = null where id = ? and status = 'locked'", [$found->id]);

        return 'active';
    }

    /** Fecha de bloqueo actual del usuario (el usuario ya debe estar en el contexto). */
    public function lockedUntil(string $userId): ?string
    {
        DbContext::setUser($userId);

        return DB::selectOne('select locked_until from users where id = ?', [$userId])?->locked_until;
    }
}
