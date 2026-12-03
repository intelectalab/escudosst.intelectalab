<?php

namespace App\Modules\AUL;

use Illuminate\Database\ConnectionInterface;

/**
 * M-VTA RN-VTA-23: recomendación de recompra de cupos a una empresa compradora cuyos asignados tienen el certificado del
 * curso por vencer (o vencido hace poco), para recapacitarlos. La usa RecommendationEngine con una regla de tipo
 * «certificado por vencer» y audiencia «empresas compradoras» (parameters.lead_days, 30 por defecto como las demás reglas).
 * Una recomendación por empresa compradora (RUC) y curso, con la oferta del curso que se vende a empresas; el motivo solo
 * dice cuántas personas y la primera fecha, nunca quiénes (RN-AUL-32) ni datos médicos (RN-AUL-27). El correo o WhatsApp
 * va al representante que gestiona los cupos, solo con su consentimiento de publicidad y dentro del límite de envíos
 * (RN-AUL-28/29); si no, queda en su portal.
 */
final class VtaRepurchase
{
    /** @param array{supported: bool, reached: int, created: int, skipped: int, sent_external: int, portal_only: int, preview: array} $out */
    public static function run(ConnectionInterface $db, string $company, object $rule, bool $dry, array $out): array
    {
        if (! $db->selectOne("select 1 as ok from feature_flags where module_code = 'VTA' and mode = 'enabled' and deleted_at is null")) {
            return $out;
        }
        $params = json_decode($rule->parameters ?? '{}', true) ?: [];
        $lead = max(1, min(365, (int) ($params['lead_days'] ?? 30)));
        $courses = array_values(array_filter(array_map(fn ($x) => trim((string) $x, '" '), is_array($rule->course_ids) ? $rule->course_ids : explode(',', trim((string) $rule->course_ids, '{}'))),
            fn ($x) => preg_match('/^[0-9a-f-]{36}$/i', $x)));
        $channels = array_map(fn ($x) => trim($x, '" '), explode(',', trim((string) $rule->channels, '{}')));
        $preferred = in_array('email', $channels, true) ? 'email' : (in_array('whatsapp', $channels, true) ? 'whatsapp' : 'in_app');
        $approval = ! empty($params['requires_approval']);
        $cooldown = self::param($db, $company, 'recommendation_dismiss_cooldown_days') ?? 90;
        $globalMax = self::param($db, $company, 'recommendation_max_messages_per_period');
        $in = $courses ? ' and tc.course_id in ('.implode(',', array_fill(0, count($courses), '?')).')' : '';

        $rows = $db->select(
            "select l.buyer_ruc, max(l.buyer_legal_name) as buyer_name, tc.course_id, c.title, count(distinct tc.external_learner_id) as people, min(tc.expires_on) as first_on,
                    (select o.id from course_offers o where o.course_id = tc.course_id and o.deleted_at is null and o.status = 'published' and o.allows_company_purchase
                      order by o.created_at desc limit 1) as offer_id
               from training_certificates tc
               join license_assignments a on a.external_learner_id = tc.external_learner_id and a.deleted_at is null and a.status <> 'released'
               join course_licenses l on l.id = a.course_license_id and l.course_id = tc.course_id and l.deleted_at is null
               join courses c on c.id = tc.course_id and c.deleted_at is null and c.status = 'published'
              where tc.deleted_at is null and tc.status = 'validated' and tc.external_learner_id is not null and tc.expires_on is not null
                and tc.expires_on <= current_date + ?::int and tc.expires_on >= current_date - 30 {$in}
                and not exists (select 1 from training_certificates n where n.course_id = tc.course_id and n.external_learner_id = tc.external_learner_id and n.deleted_at is null
                                 and n.status = 'validated' and (n.expires_on is null or n.expires_on > tc.expires_on))
              group by l.buyer_ruc, tc.course_id, c.title", [$lead, ...$courses]);

        foreach ($rows as $r) {
            $out['reached']++;
            $key = "rule:{$rule->id}:buyer:{$r->buyer_ruc}:course:{$r->course_id}:license_repurchase:{$r->first_on}";
            $dup = $db->selectOne("select 1 as ok from course_recommendations where dedupe_key = ? and deleted_at is null
                                    and (status in ('suggested', 'approved', 'sent', 'viewed', 'clicked', 'converted') or (status = 'dismissed' and dismissed_at > now() - make_interval(days => ?::int)))", [$key, $cooldown]);
            if (! $r->offer_id || $dup) {
                $out['skipped']++;   // sin oferta para empresas no hay qué recomprar

                continue;
            }
            $channel = $preferred;
            if ($channel !== 'in_app') {
                $consent = (bool) $db->selectOne('select 1 as ok from course_licenses cl join external_learners xl on xl.user_id = cl.manager_user_id and xl.deleted_at is null
                                                   where cl.buyer_ruc = ? and cl.deleted_at is null and xl.marketing_consent', [$r->buyer_ruc]);
                $sent = (int) $db->selectOne("select count(*) as n from course_recommendations where buyer_company_ruc = ? and deleted_at is null and channel in ('email', 'whatsapp')
                                               and sent_at > now() - make_interval(days => ?::int)", [$r->buyer_ruc, (int) $rule->send_period_days])->n;
                $global = $globalMax !== null && (int) $db->selectOne("select count(*) as n from course_recommendations where deleted_at is null and channel in ('email', 'whatsapp')
                                                                          and sent_at > now() - make_interval(days => ?::int)", [(int) $rule->send_period_days])->n >= $globalMax;
                if (($rule->requires_consent && ! $consent) || $sent >= (int) $rule->max_sends_per_person || $global) {
                    $channel = 'in_app';
                }
            }
            $channel === 'in_app' ? $out['portal_only']++ : $out['sent_external']++;
            $when = date('d/m/Y', strtotime($r->first_on));
            $message = (int) $r->people === 1
                ? "Una persona de tu empresa tiene el certificado de «{$r->title}» por vencer o vencido ({$when}): compra cupos para recapacitarla."
                : "{$r->people} personas de tu empresa tienen el certificado de «{$r->title}» por vencer o vencido (desde el {$when}): compra cupos para recapacitarlas.";
            if ($dry) {
                if (count($out['preview']) < 50) {
                    $out['preview'][] = ['name' => (string) $r->buyer_name, 'course' => $r->title, 'reason' => $message, 'channel' => $channel];
                }
                $out['created']++;

                continue;
            }
            $status = $approval ? 'suggested' : 'sent';
            $db->insert(
                "insert into course_recommendations (company_id, course_id, course_offer_id, buyer_company_ruc, buyer_company_name, rule_id, source, target_scope, reason_code, message, channel,
                    status, sent_at, expires_at, dedupe_key)
                 values (?, ?, ?, ?, ?, ?, 'rule', 'buyer_company', 'license_repurchase', ?, ?, ?, case when ? then now() else null end, now() + interval '60 days', ?)",
                [$company, $r->course_id, $r->offer_id, $r->buyer_ruc, $r->buyer_name, $rule->id, mb_substr($message, 0, 500), $channel, $status, $status === 'sent' ? 'true' : 'false', $key]);
            $out['created']++;
        }
        if (! $dry) {
            $db->update("update recommendation_rules set last_run_at = now(), last_run_status = 'ok', last_run_count = ? where id = ?", [$out['created'], $rule->id]);
        }

        return $out;
    }

    private static function param(ConnectionInterface $db, string $company, string $key): ?int
    {
        $v = $db->selectOne(
            'select value from legal_parameters where key = ? and (company_id is null or company_id = ?) and valid_from <= current_date
                and (valid_to is null or valid_to >= current_date) and deleted_at is null order by company_id nulls last, valid_from desc limit 1',
            [$key, $company]);

        return is_numeric($v->value ?? null) ? max(0, (int) $v->value) : null;
    }
}
