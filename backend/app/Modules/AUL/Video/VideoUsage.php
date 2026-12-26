<?php

namespace App\Modules\AUL\Video;

use App\Modules\AUL\AulAlerts;
use Illuminate\Database\ConnectionInterface;

/**
 * Minutos de video vistos al mes (P-111, DA-70). Los mide el aula: es el tiempo realmente reproducido por los participantes, no la cifra
 * que factura el proveedor. El plan fija los minutos incluidos (plans.video_minutes_month); vacío: no se avisa. Nunca se corta un video.
 */
final class VideoUsage
{
    /** @return array{minutes: int, limit: ?int} mes en curso, hora de Lima */
    public static function month(ConnectionInterface $db, string $company): array
    {
        $s = (int) $db->selectOne(
            "select coalesce(sum(s.video_seconds), 0) as n from learning_activity_sessions s join course_lessons l on l.id = s.lesson_id and l.lesson_type = 'video'
              where s.company_id = ? and s.deleted_at is null and s.started_at >= (date_trunc('month', now() at time zone 'America/Lima') at time zone 'America/Lima')", [$company])->n;
        $limit = $db->selectOne("select p.video_minutes_month as l from subscriptions s join plans p on p.id = s.plan_id where s.company_id = ? and s.deleted_at is null
                                  and s.status not in ('cancelled', 'trial_expired') order by s.started_at desc limit 1", [$company])?->l;

        return ['minutes' => intdiv($s, 60), 'limit' => $limit === null ? null : (int) $limit];
    }

    /**
     * Consumo por mes, curso y video (ESC-AUL-27), con los videos listos que nadie vio en el mes elegido.
     *
     * @param  string  $month  AAAA-MM
     * @return array{month: string, months: list<object>, courses: list<object>, videos: list<object>, storage_mb: float, limit: ?int}
     */
    public static function report(ConnectionInterface $db, string $company, string $month): array
    {
        $from = "{$month}-01";
        $seen = "from learning_activity_sessions s join course_lessons l on l.id = s.lesson_id and l.lesson_type = 'video'
                  where s.company_id = ? and s.deleted_at is null and s.video_seconds > 0
                    and s.started_at >= (?::date::timestamp at time zone 'America/Lima') and s.started_at < ((?::date + interval '1 month') at time zone 'America/Lima')";
        $months = $db->select(
            "select to_char(m, 'YYYY-MM') as month, coalesce((select sum(s.video_seconds) from learning_activity_sessions s join course_lessons l on l.id = s.lesson_id and l.lesson_type = 'video'
                      where s.company_id = ? and s.deleted_at is null and s.started_at >= (m at time zone 'America/Lima') and s.started_at < ((m + interval '1 month') at time zone 'America/Lima')), 0)::int / 60 as minutes,
                    coalesce((select sum(a.size_mb) from media_assets a where a.company_id = ? and a.created_at < ((m + interval '1 month') at time zone 'America/Lima')
                      and (a.deleted_at is null or a.deleted_at >= ((m + interval '1 month') at time zone 'America/Lima'))), 0)::float as storage_mb
               from generate_series(date_trunc('month', now() at time zone 'America/Lima') - interval '11 months', date_trunc('month', now() at time zone 'America/Lima'), interval '1 month') m order by m desc", [$company, $company]);
        $courses = $db->select("select c.id, c.title, x.minutes, x.people from (select l.course_id, sum(s.video_seconds)::int / 60 as minutes, count(distinct s.enrollment_id)::int as people {$seen} group by l.course_id) x
                                  join courses c on c.id = x.course_id order by x.minutes desc, c.title", [$company, $from, $from]);
        $videos = $db->select(
            "select a.id, a.title, a.size_mb::float as size_mb, a.last_played_at, a.created_at, coalesce(x.minutes, 0) as minutes, coalesce(x.people, 0) as people,
                    exists (select 1 from course_lessons cl join courses c on c.id = cl.course_id and c.deleted_at is null where cl.media_asset_id = a.id and cl.deleted_at is null) as in_use,
                    (x.aid is null and a.created_at < (?::date::timestamp at time zone 'America/Lima')) as idle
               from media_assets a left join (select l.media_asset_id as aid, sum(s.video_seconds)::int / 60 as minutes, count(distinct s.enrollment_id)::int as people {$seen} group by l.media_asset_id) x on x.aid = a.id
              where a.company_id = ? and a.deleted_at is null and a.status = 'active' and a.processing_status = 'ready' order by coalesce(x.minutes, 0) desc, a.title", [$from, $company, $from, $from, $company]);
        $now = self::month($db, $company);

        return ['month' => $month, 'months' => $months, 'courses' => $courses, 'videos' => $videos, 'storage_mb' => round(array_sum(array_column($videos, 'size_mb')), 2), 'limit' => $now['limit']];
    }

    /** Aviso al 90 % de los minutos del plan, una vez al mes. */
    public static function alert(ConnectionInterface $db, string $company): int
    {
        ['minutes' => $m, 'limit' => $limit] = self::month($db, $company);
        if (! $limit || $m < $limit * 0.9) {
            return 0;
        }
        $n = 0;
        foreach (AulAlerts::roleUsers($db, ['account_admin']) as $user) {
            $n += AulAlerts::note($db, $company, 'aul.video_minutes_90', $company, $user, null, 'Aula virtual: 90 % de los minutos de video del mes',
                "Este mes se vieron {$m} de los {$limit} minutos de video que incluye tu plan. Los videos se siguen viendo con normalidad.", '/m/aul/videos', 'normal',
                'aul.video_90:'.now('America/Lima')->format('Y-m'));
        }

        return $n;
    }
}
