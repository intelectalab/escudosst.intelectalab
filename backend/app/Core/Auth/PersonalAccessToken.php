<?php

namespace App\Core\Auth;

use App\Core\Tenancy\DbContext;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken as SanctumToken;

/**
 * Token de Sanctum con id UUID v7.
 *
 * La tabla users tiene RLS: solo deja ver al propio usuario (app.user_id).
 * Al encontrar un token válido fijamos app.user_id con su dueño para que
 * Sanctum pueda cargar el usuario.
 *
 * Inactividad: si el token no se usó en los últimos escudo.auth.idle_minutes, se borra y la sesión se cierra (la
 * persona vuelve a ingresar con contraseña y verificación). Así un navegador olvidado abierto no deja el panel abierto.
 *
 * Rapidez: Sanctum anota last_used_at en cada petición (una escritura por cada llamada del panel). Se anota como mucho
 * una vez por minuto; para la inactividad (minutos) esa precisión basta.
 */
class PersonalAccessToken extends SanctumToken
{
    use HasUuids;

    public static function findToken($token)
    {
        // El id es un UUID: un token con otro formato (por ejemplo «1|abc» inventado) es inválido sin consultar la
        // base; si no, PostgreSQL rechaza el valor y la respuesta sería un error 500 en lugar de 401.
        if (str_contains((string) $token, '|') && ! Str::isUuid(explode('|', (string) $token, 2)[0])) {
            return null;
        }
        $found = parent::findToken($token);

        $idle = (int) config('escudo.auth.idle_minutes');
        $lastUse = $found?->last_used_at ?? $found?->created_at;
        if ($found !== null && $idle > 0 && $lastUse !== null && $lastUse->lt(now()->subMinutes($idle))) {
            $found->delete();

            return null;
        }
        // docs/10 §5: los roles médicos se cierran antes por inactividad. Solo se consulta el rol cuando ya pasó ese tiempo.
        $medIdle = (int) config('escudo.auth.idle_minutes_medical');
        if ($found !== null && $medIdle > 0 && ($idle <= 0 || $medIdle < $idle) && $lastUse !== null && $lastUse->lt(now()->subMinutes($medIdle))) {
            DbContext::setUser($found->tokenable_id);
            if (DB::selectOne(
                // app_my_memberships ve las empresas de la persona sin contexto de empresa (las membresías tienen RLS por empresa).
                "select 1 as ok from app_my_memberships() m
                  where m.role_code in ('occupational_doctor', 'health_staff')
                     or m.role_code in (select code from roles where base_role_code in ('occupational_doctor', 'health_staff')) limit 1")) {
                $found->delete();

                return null;
            }
        }

        if ($found !== null) {
            DbContext::setUser($found->tokenable_id);
        }

        return $found;
    }

    public function save(array $options = [])
    {
        $dirty = array_keys($this->getDirty());
        $prev = $this->getOriginal('last_used_at');
        if ($this->exists && $prev !== null && array_diff($dirty, ['last_used_at', 'updated_at']) === []
            && Carbon::parse($prev)->gt(now()->subMinute())) {
            $this->syncOriginal();

            return true;
        }

        return parent::save($options);
    }
}
