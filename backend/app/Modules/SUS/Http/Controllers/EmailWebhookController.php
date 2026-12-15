<?php

namespace App\Modules\SUS\Http\Controllers;

use App\Core\Http\ApiProblem;
use App\Core\Support\EmailSuppressions;
use App\Modules\SUS\Services\AccountsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Webhook del proveedor de correo (Elastic Email y sus marcas, por GET o POST): rebote, queja y baja. La dirección lleva
 * una clave propia (EmailSuppressions::token); con otra clave responde 404. Siempre contesta rápido y no repite datos.
 * Panel › Proveedores y claves › Correo saliente muestra la dirección y la lista de correos con aviso.
 */
class EmailWebhookController extends Controller
{
    public function receive(Request $request, string $token): JsonResponse
    {
        if (! hash_equals(EmailSuppressions::token(), $token)) {
            throw ApiProblem::notFound();
        }
        // Elastic Email manda los nombres en minúsculas (to, status, category, messageid o transaction); se aceptan variantes.
        $in = array_change_key_case($request->all(), CASE_LOWER);
        $email = (string) ($in['to'] ?? $in['email'] ?? $in['recipient'] ?? '');
        $status = (string) ($in['status'] ?? $in['event'] ?? $in['eventtype'] ?? '');
        $category = isset($in['category']) ? (string) $in['category'] : null;
        $messageId = (string) ($in['messageid'] ?? $in['transaction'] ?? $in['transactionid'] ?? '') ?: null;

        $reason = $email !== '' ? EmailSuppressions::reasonFor($status, $category) : null;
        if ($reason !== null) {
            try {
                EmailSuppressions::record($email, $reason, $category, $messageId);
            } catch (\Throwable $e) {
                Log::warning('No se pudo guardar el aviso del proveedor de correo', ['reason' => $reason, 'error' => $e->getMessage()]);
            }
        }

        return response()->json(['data' => ['ok' => true]]);
    }

    /** Lista para el panel: correos con aviso vigente, con el nombre del usuario si es de una cuenta. */
    public function index(): JsonResponse
    {
        $rows = DB::connection('platform')->select(
            'select s.id, s.email, s.reason, s.category, s.events, s.first_at, s.last_at,
                    (select u.full_name from users u where lower(u.email) = s.email and u.deleted_at is null limit 1) as user_name
               from email_suppressions s where s.cleared_at is null order by s.last_at desc limit 500');

        return response()->json(['data' => ['url' => EmailSuppressions::url(), 'items' => $rows]]);
    }

    public function clear(Request $request, string $id, AccountsService $accounts): JsonResponse
    {
        $row = DB::connection('platform')->selectOne('update email_suppressions set cleared_at = now(), cleared_by = ? where id = ? and cleared_at is null returning email, reason',
            [$request->user()->id, $id]) ?? throw ApiProblem::notFound();
        $accounts->audit($request->user()->id, 'email_suppression_cleared', 'email_suppressions', $id, ['email' => $row->email, 'reason' => $row->reason]);

        return response()->json(['data' => ['ok' => true]]);
    }
}
