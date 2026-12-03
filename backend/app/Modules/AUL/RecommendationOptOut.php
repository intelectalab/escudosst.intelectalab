<?php

namespace App\Modules\AUL;

use App\Core\Http\ApiProblem;
use App\Core\Tenancy\DbContext;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Baja de las recomendaciones de cursos desde el enlace del correo o del WhatsApp (M-AUL RN-AUL-29/30, M-VTA RN-VTA-19/22),
 * sin sesión y con límite de uso por IP:
 *  GET  /public/recommendations/unsubscribe/{token}   a quién y de qué empresa es (para confirmar)
 *  POST /public/recommendations/unsubscribe/{token}   da de baja: el participante externo o el representante de la empresa
 *                                                     compradora retira su consentimiento de publicidad (lo puede volver a
 *                                                     dar en su portal); el trabajador deja de recibir las recomendaciones que
 *                                                     no son capacitación obligatoria de su puesto (RN-AUL-30).
 * El enlace lleva la empresa y la recomendación firmadas con la clave de la aplicación; no vence (la ley pide que la baja
 * sea siempre posible) y repetirlo no cambia nada.
 */
class RecommendationOptOut extends Controller
{
    public static function token(string $company, string $recommendationId): string
    {
        $payload = rtrim(strtr(base64_encode("{$company}.{$recommendationId}"), '+/', '-_'), '=');

        return $payload.'.'.substr(hash_hmac('sha256', "rec-optout:{$payload}", (string) config('app.key')), 0, 32);
    }

    /** @return array{0: string, 1: string} empresa y recomendación */
    public static function parse(string $token): array
    {
        if (! preg_match('/^([A-Za-z0-9_-]{40,120})\.([0-9a-f]{32})$/', $token, $m)
            || ! hash_equals(substr(hash_hmac('sha256', "rec-optout:{$m[1]}", (string) config('app.key')), 0, 32), $m[2])) {
            throw ApiProblem::notFound('El enlace para darte de baja no es válido.');
        }
        $parts = explode('.', (string) base64_decode(strtr($m[1], '-_', '+/')));
        if (count($parts) !== 2 || ! Str::isUuid($parts[0]) || ! Str::isUuid($parts[1])) {
            throw ApiProblem::notFound('El enlace para darte de baja no es válido.');
        }

        return [$parts[0], $parts[1]];
    }

    public function show(string $token): JsonResponse
    {
        return $this->inCompany($token, fn (object $who) => response()->json(['data' => ['company' => $who->company, 'name' => $who->name, 'kind' => $who->kind, 'done' => $who->done]]));
    }

    public function store(Request $request, string $token): JsonResponse
    {
        return $this->inCompany($token, function (object $who) {
            if (! $who->done) {
                if ($who->kind === 'worker') {
                    DB::update('update workers set recommendation_opt_out_at = now(), updated_at = now() where id = ? and recommendation_opt_out_at is null', [$who->id]);
                } else {
                    DB::update('update external_learners set marketing_consent = false, marketing_consent_at = null, updated_at = now() where id = ?', [$who->id]);
                }
                DB::insert("insert into audit_logs (company_id, actor_type, action, module_code, entity_type, entity_id, changes) values (?, 'public', 'update', 'AUL', ?, ?, ?::jsonb)",
                    [$who->company_id, $who->kind === 'worker' ? 'workers' : 'external_learners', $who->id,
                        json_encode($who->kind === 'worker' ? ['recommendation_opt_out' => true, 'via' => 'enlace de baja'] : ['marketing_consent' => ['from' => true, 'to' => false], 'via' => 'enlace de baja'])]);
            }

            return response()->json(['data' => ['company' => $who->company, 'name' => $who->name, 'kind' => $who->kind, 'done' => true]]);
        });
    }

    private function inCompany(string $token, callable $fn): JsonResponse
    {
        [$company, $rec] = self::parse($token);
        $c = DB::connection('platform')->selectOne('select id, coalesce(trade_name, legal_name) as name from companies where id = ?::uuid and deleted_at is null', [$company]);
        if (! $c) {
            throw ApiProblem::notFound('El enlace para darte de baja no es válido.');
        }

        return DB::transaction(function () use ($c, $rec, $fn) {
            DbContext::setCompany($c->id);
            $r = DB::selectOne('select worker_id, external_learner_id, buyer_company_ruc from course_recommendations where id = ?', [$rec]);
            $who = null;
            if ($r?->worker_id) {
                $w = DB::selectOne('select id, full_name, recommendation_opt_out_at from workers where id = ?', [$r->worker_id]);
                $who = $w ? (object) ['kind' => 'worker', 'id' => $w->id, 'name' => explode(' ', (string) $w->full_name)[0], 'done' => (bool) $w->recommendation_opt_out_at] : null;
            } elseif ($r) {
                $l = $r->external_learner_id
                    ? DB::selectOne('select id, first_name, marketing_consent from external_learners where id = ?', [$r->external_learner_id])
                    : DB::selectOne('select xl.id, xl.first_name, xl.marketing_consent from course_licenses cl join external_learners xl on xl.user_id = cl.manager_user_id and xl.deleted_at is null
                                      where cl.buyer_ruc = ? and cl.deleted_at is null order by xl.marketing_consent desc, cl.created_at desc limit 1', [$r->buyer_company_ruc]);
                $who = $l ? (object) ['kind' => 'external', 'id' => $l->id, 'name' => (string) $l->first_name, 'done' => ! $l->marketing_consent] : null;
            }
            if (! $who) {
                throw ApiProblem::notFound('El enlace para darte de baja ya no está disponible.');
            }
            $who->company = $c->name;
            $who->company_id = $c->id;

            return $fn($who);
        });
    }
}
