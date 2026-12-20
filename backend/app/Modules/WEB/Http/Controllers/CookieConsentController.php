<?php

namespace App\Modules\WEB\Http\Controllers;

use App\Core\Support\LegalParams;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Preferencias de cookies (SCR-WEB-16). Cada elección del visitante queda como una fila nueva (prueba del
 * consentimiento, con la versión vigente de la Política de cookies). El visitante es anónimo: un id aleatorio del navegador.
 *  GET  /public/cookie-consent/policy  versión vigente de la Política de cookies y vigencia del consentimiento (RN-WEB-19)
 *  POST /public/cookie-consent
 */
class CookieConsentController extends Controller
{
    /** RN-WEB-19: el sitio vuelve a pedir el consentimiento si cambió la versión de la política o venció su vigencia. */
    public function policy(): JsonResponse
    {
        $v = DB::connection('platform')->selectOne(
            "select x.version_label from legal_documents d join legal_document_versions x on x.id = d.current_version_id and x.status = 'published'
              where d.doc_type = 'cookies' and d.deleted_at is null"
        );
        // Vigencia en meses (parámetro legal); mientras no esté definida, el consentimiento no vence por tiempo.
        $months = LegalParams::text('web.cookie_consent_validity', '');

        return response()->json(['data' => [
            'policy_version' => $v?->version_label ?? 'sin publicar',
            'validity_months' => ctype_digit(trim((string) $months)) && (int) $months > 0 ? (int) $months : null,
        ]])->header('Cache-Control', 'public, max-age=300');
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'visitor_id' => ['required', 'uuid'],
            'action' => ['required', 'in:accept_all,reject_all,custom,withdraw'],
            'categories' => ['present', 'array'],
            'categories.preferences' => ['boolean'],
            'categories.analytics' => ['boolean'],
            'categories.marketing' => ['boolean'],
        ]);
        $r = json_decode(DB::selectOne(
            "select public_record_cookie_consent(?::uuid, ?::jsonb, ?, null, decode(?, 'hex'), ?) as r",
            [
                $data['visitor_id'], json_encode((object) ($data['categories'] ?? [])), $data['action'],
                hash_hmac('sha256', (string) $request->ip(), (string) config('app.key')), mb_substr((string) $request->userAgent(), 0, 300),
            ]
        )->r, true);

        return response()->json(['data' => $r], 201);
    }
}
