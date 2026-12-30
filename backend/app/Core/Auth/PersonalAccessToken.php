<?php

namespace App\Core\Auth;

use App\Core\Tenancy\DbContext;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Support\Carbon;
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
 *
 * Lo que la página pide sola (la campana, un tablero que se refresca) llega con X-Background: 1 y no cuenta como uso; si
 * contara, una pestaña olvidada abierta nunca se cerraría.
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

        // Inactividad (IdlePolicy): valor del servidor o el que fijó cada empresa, el más estricto; los roles médicos
        // tienen el suyo (docs/10 §5). Solo se calcula cuando el token lleva al menos el mínimo permitido sin usarse.
        $lastUse = $found?->last_used_at ?? $found?->created_at;
        if ($found !== null && $lastUse !== null && $lastUse->lt(now()->subMinutes(IdlePolicy::MIN))) {
            $idle = IdlePolicy::minutesFor($found->tokenable_id);
            if ($idle > 0 && $lastUse->lt(now()->subMinutes($idle))) {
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
        if ($this->exists && in_array('last_used_at', $dirty, true) && array_diff($dirty, ['last_used_at', 'updated_at']) === []
            && (request()->headers->get('X-Background') === '1' || ($prev !== null && Carbon::parse($prev)->gt(now()->subMinute())))) {
            $this->syncOriginal();

            return true;
        }

        return parent::save($options);
    }
}
