<?php

namespace App\Modules\USR\Http\Controllers;

use App\Core\Auth\IdlePolicy;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Actividad de la sesión (docs/10 §5): la página avisa que la persona sigue trabajando («active») o solo pregunta cuánto
 * falta para el cierre por inactividad. La pregunta llega con X-Background: 1 y no cuenta como uso.
 */
class ActivityController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $active = $request->validate(['active' => ['required', 'boolean']])['active'];
        $token = $request->user()->currentAccessToken();
        if ($active) {
            // Sin la espera de un minuto de PersonalAccessToken::save(): la página cuenta desde este momento.
            DB::update('update personal_access_tokens set last_used_at = now() where id = ?', [$token->id]);
        }
        $idle = IdlePolicy::minutesFor((string) $request->user()->getKey());
        $last = DB::table('personal_access_tokens')->where('id', $token->id)->selectRaw('extract(epoch from now() - coalesce(last_used_at, created_at)) as s')->value('s');

        return response()->json(['data' => ['idle_minutes' => $idle, 'remaining_seconds' => $idle > 0 ? max(0, $idle * 60 - (int) ceil((float) $last)) : null]]);
    }
}
