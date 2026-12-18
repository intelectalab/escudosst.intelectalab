<?php

namespace App\Modules\AUL;

use App\Core\Auth\Permissions;
use App\Core\Contracts\MessagingChannel;
use App\Core\Http\ApiProblem;
use App\Core\Tenancy\CompanyContext;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Campañas de recomendación (M-VTA SCR-VTA-14, RN-VTA-22): una recomendación manual masiva de una oferta a participantes
 * externos, con las reglas de la recomendación de M-AUL:
 *  POST /vta/campaigns {course_offer_id, audience, base_course_id?, channel?, message?, max_sends_per_person?, send_period_days?, send?}
 *   audience: passed_course (aprobaron el curso base), license_buyers (recibieron cupos de empresas para el curso base) o
 *             similar_profile (perfil similar: comparten un curso con quienes ya tomaron el curso de la oferta, RN-AUL-24).
 *   channel:  email o whatsapp (WhatsApp solo si está configurado en Proveedores y claves).
 *  Sin send: vista previa del alcance. Se excluye a quien no tiene consentimiento de publicidad vigente, a quien ya tiene el
 *  curso (matriculado o con certificado vigente) y a quien no tiene correo o celular para el canal. Quien llegó al límite de
 *  envíos (max_sends_per_person por send_period_days, como las reglas: 1 cada 30 días si no se indica; y el límite global
 *  recommendation_max_messages_per_period de la empresa, si lo fija) recibe la recomendación solo en su portal (RN-AUL-28).
 *  Con send: crea las recomendaciones (reason_code «campaign») y las envía en el momento con RecommendationDelivery, con el
 *  enlace para darse de baja (RN-AUL-29). Nunca usa datos médicos.
 */
class VtaCampaignController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        if (! in_array('aul.course_recommendations.create', Permissions::effective(), true)) {
            throw ApiProblem::forbidden('Tu rol no gestiona ventas.');
        }
        $d = $request->validate([
            'course_offer_id' => ['required', 'uuid'],
            'audience' => ['required', 'in:passed_course,license_buyers,similar_profile'],
            'base_course_id' => ['required_unless:audience,similar_profile', 'nullable', 'uuid'],
            'channel' => ['nullable', 'in:email,whatsapp'],
            'message' => ['nullable', 'string', 'max:500'],
            'max_sends_per_person' => ['nullable', 'integer', 'min:1', 'max:50'],
            'send_period_days' => ['nullable', 'integer', 'min:1', 'max:365'],
            'send' => ['boolean'],
        ], ['audience.in' => 'Elige a quién enviar.', 'base_course_id.required_unless' => 'Elige el curso base.']);
        $offer = DB::selectOne("select id, course_id, title from course_offers where id = ? and status = 'published' and deleted_at is null", [$d['course_offer_id']]);
        if (! $offer) {
            $this->fail('course_offer_id', 'La oferta no existe o no está publicada.');
        }
        $channel = $d['channel'] ?? 'email';
        $waReady = app(MessagingChannel::class)->ready();
        $max = (int) ($d['max_sends_per_person'] ?? 1);
        $days = (int) ($d['send_period_days'] ?? 30);

        $base = match ($d['audience']) {
            'passed_course' => ['select e.external_learner_id as id from course_enrollments e where e.course_id = ? and e.passed and e.deleted_at is null and e.external_learner_id is not null', [$d['base_course_id']]],
            'license_buyers' => ['select a.external_learner_id as id from license_assignments a join course_licenses l on l.id = a.course_license_id where l.course_id = ? and a.deleted_at is null', [$d['base_course_id']]],
            // Perfil similar: participantes que comparten un curso con quienes ya tomaron el curso de la oferta (nunca se dice quiénes).
            default => ['select mine.external_learner_id as id from course_enrollments mine
                           join course_enrollments peer on peer.course_id = mine.course_id and peer.external_learner_id <> mine.external_learner_id and peer.deleted_at is null
                           join course_enrollments took on took.external_learner_id = peer.external_learner_id and took.course_id = ? and took.deleted_at is null
                          where mine.deleted_at is null and mine.external_learner_id is not null and mine.course_id <> ?', [$offer->course_id, $offer->course_id]],
        };
        $all = DB::select(
            "select l.id, l.first_name, l.email, l.phone_e164, l.marketing_consent,
                    exists (select 1 from course_enrollments x where x.external_learner_id = l.id and x.course_id = ? and x.deleted_at is null and x.status <> 'cancelled')
                    or exists (select 1 from training_certificates t where t.external_learner_id = l.id and t.course_id = ? and t.deleted_at is null and t.status = 'validated'
                                  and (t.expires_on is null or t.expires_on > current_date)) as has_course,
                    (select count(*) from course_recommendations r where r.external_learner_id = l.id and r.deleted_at is null and r.channel in ('email', 'whatsapp')
                      and r.sent_at > now() - make_interval(days => ?::int)) as sent_recent
               from external_learners l where l.deleted_at is null and l.status = 'active' and l.id in ({$base[0]})",
            [$offer->course_id, $offer->course_id, $days, ...$base[1]]);
        $contact = fn ($l) => $channel === 'email' ? (bool) filter_var($l->email, FILTER_VALIDATE_EMAIL) : (bool) $l->phone_e164;
        $eligible = array_values(array_filter($all, fn ($l) => $l->marketing_consent && ! $l->has_course && $contact($l)));
        // RN-AUL-28: límite global de la empresa en el mismo periodo (solo si lo fija el parámetro).
        $globalMax = $this->optionalParam('recommendation_max_messages_per_period');
        $globalLeft = $globalMax === null ? PHP_INT_MAX : max(0, $globalMax - (int) DB::selectOne(
            "select count(*) as n from course_recommendations where deleted_at is null and channel in ('email', 'whatsapp') and sent_at > now() - make_interval(days => ?::int)", [$days])->n);
        $plan = [];
        foreach ($eligible as $l) {
            $external = (int) $l->sent_recent < $max && $globalLeft > 0;
            $globalLeft -= $external ? 1 : 0;
            $plan[] = [$l, $external ? $channel : 'in_app'];
        }
        $preview = [
            'base' => count($all),
            'without_consent' => count(array_filter($all, fn ($l) => ! $l->marketing_consent)),
            'already_have' => count(array_filter($all, fn ($l) => $l->marketing_consent && $l->has_course)),
            'without_contact' => count(array_filter($all, fn ($l) => $l->marketing_consent && ! $l->has_course && ! $contact($l))),
            'over_limit' => count(array_filter($plan, fn ($p) => $p[1] === 'in_app')),
            'reach' => count(array_filter($plan, fn ($p) => $p[1] !== 'in_app')),
            'channel' => $channel, 'whatsapp_ready' => $waReady,
        ];
        if (empty($d['send'])) {
            return response()->json(['data' => $preview]);
        }
        if ($channel === 'whatsapp' && ! $waReady) {
            $this->fail('channel', 'WhatsApp no está configurado en Proveedores y claves: envía la campaña por correo.');
        }
        $me = (string) auth()->id();
        $company = app(CompanyContext::class)->companyId;
        $msg = trim((string) ($d['message'] ?? '')) ?: "Te puede interesar el curso «{$offer->title}».";
        $created = [];
        DB::transaction(function () use ($plan, $offer, $company, $me, $msg, &$created) {
            foreach ($plan as [$l, $ch]) {
                $rec = DB::selectOne(
                    "insert into course_recommendations (company_id, course_id, course_offer_id, external_learner_id, source, recommended_by, target_scope, reason_code, message, channel, status, sent_at, expires_at, dedupe_key, created_by)
                     values (?, ?, ?, ?, 'manual', ?, 'person', 'campaign', ?, ?, 'sent', now(), now() + interval '60 days', ?, ?)
                     on conflict do nothing returning id", [$company, $offer->course_id, $offer->id, $l->id, $me, $msg, $ch, "vta-campaign:{$offer->id}:{$l->id}", $me]);
                if ($rec) {
                    $created[] = $rec->id;
                }
            }
        });
        // Envío en el momento (el job de cada cinco minutos recoge lo que quede).
        try {
            app(RecommendationDelivery::class)->forCompany(DB::connection(), $company);
        } catch (\Throwable $e) {
            report($e);
        }
        $sent = $created ? (int) DB::selectOne('select count(*) as n from course_recommendations where id = any(?::uuid[]) and channels_sent is not null', ['{'.implode(',', $created).'}'])->n : 0;

        return response()->json(['data' => $preview + ['created' => count($created), 'sent' => $sent]], 201);
    }

    private function optionalParam(string $key): ?int
    {
        $v = DB::selectOne(
            'select value from legal_parameters where key = ? and (company_id is null or company_id = ?) and valid_from <= current_date
                and (valid_to is null or valid_to >= current_date) and deleted_at is null order by company_id nulls last, valid_from desc limit 1',
            [$key, app(CompanyContext::class)->companyId]);

        return is_numeric($v->value ?? null) ? max(0, (int) $v->value) : null;
    }

    private function fail(string $field, string $msg): never
    {
        throw new ApiProblem(422, 'validation_failed', 'Revisa los datos', $msg, ['errors' => [$field => [$msg]]]);
    }
}
