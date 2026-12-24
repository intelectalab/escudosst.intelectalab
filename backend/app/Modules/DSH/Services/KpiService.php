<?php

namespace App\Modules\DSH\Services;

use App\Core\Support\LegalParams;
use App\Modules\EST\StatsPopulation;
use Illuminate\Support\Facades\DB;

/**
 * Indicadores SST (docs/modulos/M-DSH.md). Cada KPI es un dato (kpi_definitions) con su formula_key;
 * aquí está el cálculo de cada fórmula sobre los registros reales de los módulos.
 *
 * - RN-DSH-02: si el módulo del KPI no está en el plan, se devuelve bloqueado (sin valor).
 * - RN-DSH-03: todo valor trae numerador y denominador, y el módulo donde están sus registros.
 * - RN-DSH-05: los KPI de salud no se muestran con grupos menores a min_group_size.
 * - RN-DSH-08: denominador cero → «No aplica» (sin color), nunca 0 % ni 100 %.
 */
final class KpiService
{
    private const PLAN_NAMES = ['E' => 'Esencial', 'P' => 'Profesional', 'C' => 'Corporativo', 'K' => 'Consultora', '+' => 'complemento'];

    /** Umbrales por defecto cuando el KPI no trae los suyos: % a favor (verde ≥ 90, ámbar ≥ 70). */
    private const DEFAULT_PCT = [90, 70];

    private string $from;
    private string $to;
    private string $today;
    private ?string $site = null;

    /** @param string|null $asOf  fecha de corte (por defecto hoy); la usa la historia de indicadores (KpiSnapshots). */
    public function overview(int $year, ?string $site, ?string $asOf = null): array
    {
        $this->today = $asOf ?? DB::selectOne("select (now() at time zone 'America/Lima')::date as d")->d;
        $this->from = "{$year}-01-01";
        $this->to = min("{$year}-12-31", $this->today);
        $this->site = $site;

        $defs = DB::select(
            "select k.code, k.name, k.description, k.module_code, k.formula_key, k.unit, k.direction, k.green_threshold, k.amber_threshold,
                    coalesce(k.required_feature, k.module_code) as feature, f.mode, m.plan_code, m.name as module_name
               from kpi_definitions k
               left join modules m on m.code = coalesce(k.required_feature, k.module_code)
               left join feature_flags f on f.module_code = m.code and f.deleted_at is null
              where k.deleted_at is null and k.is_active
                and (k.company_id is not null or not exists (select 1 from kpi_definitions o where o.company_id is not null and o.code = k.code and o.deleted_at is null))
              order by array_position(array['passt_progress','training_compliance','inspection_compliance','corrective_actions_overdue','corrective_actions_closed',
                'legal_compliance','baseline_score','ppe_compliance','emo_valid','events_notified_on_time','frequency_index','severity_index','accident_rate',
                'substandard_reports','credentials_enabled'], k.code), k.name"
        );

        $out = [];
        foreach ($defs as $d) {
            $kpi = [
                'code' => $d->code, 'name' => $d->name, 'description' => $d->description, 'module' => $d->feature, 'module_name' => $d->module_name,
                'unit' => $d->unit, 'direction' => $d->direction,
            ];
            if (! in_array($d->mode, ['enabled', 'read_only'], true)) {
                $out[] = $kpi + ['locked' => true, 'required_plan' => self::PLAN_NAMES[$d->plan_code] ?? $d->plan_code,
                    'link' => ['module' => $d->feature, 'table' => null, 'filters' => []]];

                continue;
            }
            $r = $this->compute($d->formula_key);
            $out[] = $kpi + ['locked' => false] + $r + ['color' => $this->color($d, $r), 'link' => $this->link($d->code)];
        }

        return $out;
    }

    /** Alertas para actuar hoy, con el módulo donde se resuelven. Solo de módulos habilitados. */
    public function alerts(): array
    {
        // También se piden sin haber calculado antes los indicadores (inicio de la consultora).
        $this->today ??= DB::selectOne("select (now() at time zone 'America/Lima')::date as d")->d;
        $enabled = array_column(DB::select("select module_code from feature_flags where mode in ('enabled', 'read_only') and deleted_at is null"), 'module_code');
        $soon = DB::selectOne("select (?::date + 30) as d", [$this->today])->d;
        $site = fn (string $col, ?string $area = null) => $this->siteSql($col).($area ? $this->areaSql($area) : '');
        $f = fn (array $x) => $this->site ? $x + ['site_id' => $this->site] : $x;
        $checks = [
            ['ACR', 'bad', 'acciones correctivas vencidas', "select count(*) as n from corrective_actions where deleted_at is null and status in ('open','in_progress','overdue') and due_on < ?".$site('site_id', 'area_id'), [$this->today],
                ['corrective_actions', $f(['status' => 'open,in_progress,overdue', 'due_on__lt' => 'today'])]],
            ['IPC', 'bad', 'matrices IPERC con revisión vencida', 'select count(*) as n from iperc_matrices where deleted_at is null and status in (\'active\', \'review_required\', \'review_overdue\') and next_review_on < ?'.$site('site_id', 'area_id'), [$this->today],
                ['iperc_matrices', $f(['status' => 'active,review_required,review_overdue', 'next_review_on__lt' => 'today'])]],
            ['IPC', 'amber', 'matrices IPERC sin versión aprobada', "select count(*) as n from iperc_matrices where deleted_at is null and status in ('active', 'review_required', 'review_overdue') and current_version_id is null".$site('site_id', 'area_id'), [],
                ['iperc_matrices', $f(['status' => 'active,review_required,review_overdue', 'current_version_id__null' => '1'])]],
            ['ACC', 'bad', 'notificaciones de accidentes fuera de plazo', "select count(*) as n from event_notifications n join sst_events e on e.id = n.event_id where n.deleted_at is null and n.status = 'pending' and n.deadline_at < now()".$site('e.site_id', 'e.area_id'), [],
                ['event_notifications', ['status' => 'pending', 'deadline_at__lt' => 'today']]],
            ['INS', 'amber', 'inspecciones programadas sin ejecutar', "select count(*) as n from inspections where deleted_at is null and status in ('scheduled', 'overdue') and scheduled_on < ?".$site('site_id', 'area_id'), [$this->today],
                ['inspections', $f(['status' => 'overdue', 'scheduled_on__lt' => 'today'])]],
            ['EMO', 'amber', 'aptitudes médicas que vencen en 30 días', "select count(*) as n from fitness_status f join workers w on w.id = f.worker_id where f.deleted_at is null and f.is_current and f.valid_until between ? and ? and w.status = 'active'".$site('w.current_site_id', 'w.current_area_id'), [$this->today, $soon],
                ['fitness_status', ['is_current' => 'true', 'valid_until__gte' => 'today', 'valid_until__lte' => $soon]]],
            ['EPP', 'amber', 'EPP entregados que vencen en 30 días', "select count(*) as n from ppe_deliveries where deleted_at is null and status = 'delivered' and expires_on between ? and ?".$site('site_id'), [$this->today, $soon],
                ['ppe_deliveries', $f(['status' => 'delivered', 'expires_on__gte' => 'today', 'expires_on__lte' => $soon])]],
            ['FOT', 'amber', 'fotochecks que vencen en 30 días', "select count(*) as n from credentials where deleted_at is null and status in ('enabled', 'expiring') and expires_on between ? and ?", [$this->today, $soon],
                ['credentials', ['status' => 'enabled,expiring', 'expires_on__gte' => 'today', 'expires_on__lte' => $soon]]],
            ['ACT', 'amber', 'reportes de actos o condiciones sin revisar', "select count(*) as n from substandard_reports where deleted_at is null and status = 'received'".$site('site_id', 'area_id'), [],
                ['substandard_reports', $f(['status' => 'received'])]],
            ['SCT', 'bad', 'pólizas SCTR vencidas', "select count(*) as n from sctr_policies where deleted_at is null and status = 'active' and ends_on < ?", [$this->today],
                ['sctr_policies', ['status' => 'active', 'ends_on__lt' => 'today']]],
        ];
        $out = [];
        foreach ($checks as [$module, $tone, $text, $sql, $bind, [$table, $filters]]) {
            if (! in_array($module, $enabled, true)) {
                continue;
            }
            $n = (int) DB::selectOne($sql, $bind)->n;
            if ($n > 0) {
                $out[] = ['module' => $module, 'tone' => $tone, 'count' => $n, 'text' => $text, 'link' => ['module' => $module, 'table' => $table, 'filters' => $filters]];
            }
        }

        return $out;
    }

    /** Conteos de base de la empresa (para la cabecera del inicio). */
    public function counts(): array
    {
        $s = $this->site;

        return [
            'workers' => (int) DB::selectOne("select count(*) as n from workers where deleted_at is null and status in ('active','on_leave')".($s ? ' and current_site_id = ?' : '')
                .$this->scopeSites('current_site_id').$this->areaSql('current_area_id'), $s ? [$s] : [])->n,
            'sites' => (int) DB::selectOne("select count(*) as n from sites where deleted_at is null and status = 'active'".$this->scopeSites('id'))->n,
            'positions' => (int) DB::selectOne("select count(*) as n from positions where deleted_at is null and status = 'active'")->n,
        ];
    }

    /** RN-DSH-03: la lista de registros que compone cada KPI, ya filtrada por periodo y sede. */
    private function link(string $code): array
    {
        $site = $this->site ? ['site_id' => $this->site] : [];
        $period = fn (string $field) => [$field.'__gte' => $this->from, $field.'__lte' => $this->to];
        [$module, $table, $filters] = match ($code) {
            'passt_progress' => ['PAS', 'program_activities', []],
            'training_compliance' => ['PCA', 'training_program_items', []],
            'inspection_compliance' => ['INS', 'inspections', $period('scheduled_on') + $site],
            'corrective_actions_overdue' => ['ACR', 'corrective_actions', ['status' => 'open,in_progress,overdue', 'due_on__lt' => 'today'] + $site],
            'corrective_actions_closed' => ['ACR', 'corrective_actions', $period('due_on') + $site],
            'legal_compliance' => ['MRL', 'legal_requirements', ['status' => 'active']],
            'baseline_score' => ['LBA', 'baseline_assessments', ['status' => 'completed,approved']],
            'ppe_compliance' => ['EPP', 'ppe_deliveries', ['status' => 'delivered'] + $site],
            'talk_coverage' => ['CH5', 'safety_talks', []],
            'ats_signed_before_start' => ['ATS', 'ats_forms', ['status' => 'signed_by_team,active,closed,not_closed'] + $period('performed_on') + $site],
            'ats_late_signatures' => ['ATS', 'ats_participants', ['late_signature' => 'true']],
            'emo_valid' => ['EMO', 'fitness_status', ['is_current' => 'true']],
            'events_notified_on_time' => ['ACC', 'event_notifications', $period('deadline_at')],
            'frequency_index', 'severity_index', 'accident_rate' => ['ACC', 'sst_events', ['event_type' => 'disabling_accident,fatal_accident'] + $period('occurred_at') + $site],
            'substandard_reports' => ['ACT', 'substandard_reports', $period('reported_at') + $site],
            'credentials_enabled' => ['FOT', 'credentials', ['status' => 'enabled,expiring']],
            'risst_delivered' => ['RIS', 'risst_deliveries', ['status' => 'delivered']],
            'safe_behavior' => ['OBS', 'behavior_observation_items', ['result' => 'safe,at_risk']],
            default => [null, null, []],
        };

        return ['module' => $module, 'table' => $table, 'filters' => $filters];
    }

    // ── Fórmulas ──────────────────────────────────────────────────────────────

    private function compute(string $key): array
    {
        if ($this->areas && ! in_array($key, self::AREA_KPIS, true)) {
            return ['value' => null, 'numerator' => null, 'denominator' => null, 'label' => 'No aplica', 'basis' => 'Este indicador es de toda la empresa: no se calcula por área.'];
        }

        return match ($key) {
            'passt_progress_pct' => $this->programProgress((int) substr($this->from, 0, 4)),
            'training_compliance_pct' => $this->ratio(
                "select count(*) filter (where i.status = 'done') as num, count(*) as den from training_program_items i join training_programs p on p.id = i.training_program_id
                  where i.deleted_at is null and p.deleted_at is null and i.status <> 'cancelled' and p.year = ?", [(int) substr($this->from, 0, 4)],
                'capacitaciones del programa realizadas'),
            'inspection_compliance_pct' => $this->ratio(
                "select count(*) filter (where status in ('completed','closed')) as num, count(*) as den from inspections
                  where deleted_at is null and status <> 'cancelled' and scheduled_on between ? and ?".$this->siteSql('site_id').$this->areaSql('area_id'), [$this->from, $this->to],
                'inspecciones ejecutadas de las programadas a la fecha'),
            'corrective_actions_overdue_count' => $this->count(
                "select count(*) filter (where due_on < ?) as num, count(*) as den from corrective_actions
                  where deleted_at is null and status in ('open','in_progress','overdue')".$this->siteSql('site_id').$this->areaSql('area_id'), [$this->today],
                'acciones abiertas con la fecha límite pasada'),
            'corrective_actions_on_time_pct' => $this->ratio(
                "select count(*) filter (where status in ('pending_verification','verified') and completed_at::date <= due_on) as num, count(*) as den
                   from corrective_actions where deleted_at is null and status <> 'cancelled' and due_on between ? and ?".$this->siteSql('site_id').$this->areaSql('area_id'), [$this->from, $this->to],
                'acciones cerradas dentro de su plazo'),
            'legal_compliance_pct' => $this->ratio(
                // RN-MRL-06: cumplidos en su última evaluación / aplicables evaluados (los aún sin evaluar no entran, igual que en SUN).
                // RN-MRL-05: un requisito «requiere revisión» por cambio normativo no cuenta como cumplido hasta revisarse.
                "select count(*) filter (where e.result = 'compliant' and not r.needs_review) as num, count(*) as den from legal_requirements r
                   left join lateral (select result from requirement_evaluations v where v.legal_requirement_id = r.id and v.deleted_at is null
                                       order by v.evaluated_on desc limit 1) e on true
                  where r.deleted_at is null and r.status = 'active' and r.applies and e.result is not null and e.result <> 'not_applicable'".$this->siteSql('r.site_id', true), [],
                'requisitos legales evaluados cumplidos en su última evaluación'),
            'baseline_score_pct' => $this->ratio(
                "select coalesce(compliant_items, 0) as num, coalesce(total_items, 0) as den from baseline_assessments
                  where deleted_at is null and status in ('completed','approved')".$this->siteSql('site_id', true).' order by assessment_on desc limit 1', [],
                'ítems cumplidos en la última línea base'),
            // M-CH5 RN-CH5-05: cobertura del día = trabajadores activos con asistencia firmada a una charla hoy / trabajadores activos.
            'talk_coverage_pct' => $this->ratio(
                "select count(*) filter (where exists (select 1 from talk_attendances t join safety_talks k on k.id = t.safety_talk_id
                                                        where t.worker_id = w.id and t.deleted_at is null and k.deleted_at is null and k.status <> 'cancelled'
                                                          and k.talk_on = ?::date and (t.signature_id is not null or t.method = 'qr_scan'))) as num, count(*) as den
                   from workers w where w.deleted_at is null and w.status = 'active'".$this->siteSql('w.current_site_id').$this->areaSql('w.current_area_id'), [$this->today],
                'trabajadores activos con charla firmada hoy'),
            // M-ATS RN-ATS-02 / §11: ATS firmados del periodo en que ningún participante firmó tarde (después de iniciar o de firmado el ATS).
            'ats_signed_before_start_pct' => $this->ratio(
                "select count(*) filter (where not exists (select 1 from ats_participants p where p.ats_form_id = a.id and p.deleted_at is null and p.late_signature)) as num,
                        count(*) as den
                   from ats_forms a where a.deleted_at is null and a.status in ('signed_by_team','active','closed','not_closed') and a.performed_on between ? and ?"
                   .$this->siteSql('a.site_id').$this->areaSql('a.area_id'), [$this->from, $this->to],
                'ATS firmados por todos antes de iniciar el trabajo'),
            'ats_late_signatures_count' => $this->count(
                "select count(*) filter (where p.late_signature) as num, count(*) as den from ats_participants p join ats_forms a on a.id = p.ats_form_id
                  where p.deleted_at is null and a.deleted_at is null and p.signed_at is not null and a.performed_on between ? and ?"
                  .$this->siteSql('a.site_id').$this->areaSql('a.area_id'), [$this->from, $this->to],
                'firmas de ATS registradas tarde'),
            'ppe_compliance_pct' => $this->ratio(
                "with req as (select w.id as worker_id, r.ppe_item_id from workers w join ppe_position_requirements r on r.position_id = w.current_position_id and r.deleted_at is null and r.is_mandatory
                               where w.deleted_at is null and w.status = 'active'".$this->siteSql('w.current_site_id').$this->areaSql('w.current_area_id').")
                 select count(*) filter (where ok) as num, count(*) as den from (
                   select q.worker_id, bool_and(exists (select 1 from ppe_deliveries d where d.worker_id = q.worker_id and d.ppe_item_id = q.ppe_item_id
                            and d.deleted_at is null and d.status = 'delivered' and (d.expires_on is null or d.expires_on >= ?))) as ok
                     from req q group by q.worker_id) t", [$this->today],
                'trabajadores con todo el EPP obligatorio de su puesto vigente'),
            'emo_valid_pct' => $this->health(fn () => $this->ratio(
                "select count(*) filter (where f.status in ('fit','fit_with_restrictions') and (f.valid_until is null or f.valid_until >= ?)) as num, count(*) as den
                   from workers w left join fitness_status f on f.worker_id = w.id and f.is_current and f.deleted_at is null
                  where w.deleted_at is null and w.status = 'active'".$this->siteSql('w.current_site_id').$this->areaSql('w.current_area_id'), [$this->today],
                'trabajadores activos con aptitud médica vigente')),
            'events_notified_on_time_pct' => $this->ratio(
                "select count(*) filter (where n.status in ('sent','acknowledged') and n.notified_at <= n.deadline_at) as num, count(*) as den
                   from event_notifications n join sst_events e on e.id = n.event_id
                  where n.deleted_at is null and n.status <> 'not_required' and n.deadline_at::date between ? and ?".$this->siteSql('e.site_id').$this->areaSql('e.area_id'), [$this->from, $this->to],
                'notificaciones obligatorias hechas dentro del plazo'),
            'frequency_index', 'severity_index', 'accident_rate' => $this->index($key),
            'substandard_reports_count' => $this->count(
                "select count(*) as num, null as den from substandard_reports where deleted_at is null and reported_at::date between ? and ?".$this->siteSql('site_id').$this->areaSql('area_id'), [$this->from, $this->to],
                'reportes de actos y condiciones subestándar en el año'),
            // M-RIS §12: entregas firmadas de la versión vigente del RISST / trabajadores activos (la ficha no da meta).
            // M-OBS RN-OBS-02: % seguro = comportamientos seguros / comportamientos observados (seguros + en riesgo) del año.
            'bbs_safe_pct' => $this->ratio(
                "select count(*) filter (where i.result = 'safe') as num, count(*) as den from behavior_observation_items i
                   join behavior_observations o on o.id = i.observation_id and o.deleted_at is null and o.status <> 'draft'
                  where i.deleted_at is null and i.result in ('safe', 'at_risk') and o.observed_on between ? and ?".$this->siteSql('o.site_id').$this->areaSql('o.area_id'), [$this->from, $this->to],
                'comportamientos seguros de los observados en el año'),
            'risst_delivered_pct' => DB::selectOne("select 1 as ok from risst_versions where status = 'effective' and deleted_at is null limit 1")
                ? $this->ratio(
                    "select count(*) filter (where exists (select 1 from risst_deliveries d join risst_versions v on v.id = d.risst_version_id and v.status = 'effective' and v.deleted_at is null
                                                            where d.worker_id = w.id and d.deleted_at is null and d.status = 'delivered')) as num, count(*) as den
                       from workers w where w.deleted_at is null and w.status = 'active'".$this->siteSql('w.current_site_id').$this->areaSql('w.current_area_id'), [],
                    'trabajadores activos con la entrega del RISST vigente firmada')
                : ['value' => null, 'numerator' => null, 'denominator' => null, 'label' => 'No aplica', 'basis' => 'No hay un RISST vigente.'],
            'credentials_enabled_pct' => $this->ratio(
                "select count(*) filter (where status in ('enabled', 'expiring') and (expires_on is null or expires_on >= ?)) as num, count(*) as den from credentials
                  where deleted_at is null and status in ('issued', 'enabled', 'expiring', 'not_enabled')", [$this->today],
                'fotochecks habilitados para ingresar'),
            default => ['value' => null, 'numerator' => null, 'denominator' => null, 'label' => 'No aplica', 'basis' => 'Fórmula aún no disponible.'],
        };
    }

    /** Índices de frecuencia, gravedad y accidentabilidad del año con los factores de legal_parameters. */
    private function index(string $key): array
    {
        // RN-EST-07: accidentes y horas de la misma población (solo propios, o propios y contratistas según el parámetro).
        $with = StatsPopulation::includesContractors();
        $ev = DB::selectOne(
            "select count(*) filter (where event_type in ('disabling_accident','fatal_accident')) as accidents, coalesce(sum(lost_days), 0) as days
               from sst_events where deleted_at is null and status <> 'discarded' and occurred_at::date between ? and ?".StatsPopulation::eventsSql($with).$this->siteSql('site_id'),
            [$this->from, $this->to]
        );
        $hours = (float) DB::selectOne(
            'select coalesce('.StatsPopulation::hoursSql($with).', 0) as h from man_hours where deleted_at is null and make_date(period_year, period_month, 1) between ? and ?'.$this->siteSql('site_id'),
            [substr($this->from, 0, 8).'01', $this->to]
        )->h;
        $ff = LegalParams::number('frequency_index_factor', 1000000);
        $sf = LegalParams::number('severity_index_factor', 1000000);
        $div = LegalParams::number('accident_rate_divisor', 1000);
        if ($hours <= 0) {
            return ['value' => null, 'numerator' => (int) $ev->accidents, 'denominator' => 0, 'label' => 'No aplica',
                'basis' => 'Registra las horas-hombre trabajadas del año (Estadísticas) para calcular el índice.'];
        }
        $fi = $ev->accidents * $ff / $hours;
        $si = $ev->days * $sf / $hours;
        $who = $with ? 'propias y de contratistas' : 'del personal propio';
        [$value, $num, $basis] = match ($key) {
            'frequency_index' => [$fi, (int) $ev->accidents, "accidentes incapacitantes × {$this->fmt($ff)} / horas-hombre {$who}"],
            'severity_index' => [$si, (int) $ev->days, "días perdidos × {$this->fmt($sf)} / horas-hombre {$who}"],
            default => [$fi * $si / $div, null, "IF × IG / {$this->fmt($div)}"],
        };

        return ['value' => round($value, 2), 'numerator' => $num, 'denominator' => round($hours), 'label' => $this->fmt(round($value, 2)), 'basis' => $basis];
    }

    /** RN-PAS-01: actividades-mes ejecutadas (validadas, «parcial» con su peso) de las programadas hasta el mes de corte. */
    private function programProgress(int $year): array
    {
        $p = \App\Modules\PAS\ProgramProgress::programFor($year);
        $t = $p ? \App\Modules\PAS\ProgramProgress::total($p->id, $year) : ['planned' => 0, 'executed' => 0.0, 'pct' => null];
        if (! $t['planned']) {
            return ['value' => null, 'numerator' => 0, 'denominator' => 0, 'label' => 'No aplica', 'basis' => 'Aún no hay registros para medir: actividades-mes del programa anual programadas a la fecha.'];
        }
        $pct = round((float) $t['pct'], 1);

        return ['value' => $pct, 'numerator' => $t['executed'], 'denominator' => $t['planned'], 'label' => $this->fmt($pct).' %',
            'basis' => $this->fmt($t['executed'])." de {$t['planned']} actividades-mes del programa anual ejecutadas a la fecha."];
    }

    private function ratio(string $sql, array $bind, string $basis): array
    {
        $r = DB::selectOne($sql, $bind);
        $num = (int) ($r->num ?? 0);
        $den = (int) ($r->den ?? 0);
        if ($den === 0) {
            return ['value' => null, 'numerator' => 0, 'denominator' => 0, 'label' => 'No aplica', 'basis' => "Aún no hay registros para medir: {$basis}."];
        }
        $pct = round($num * 100 / $den, 1);

        return ['value' => $pct, 'numerator' => $num, 'denominator' => $den, 'label' => $this->fmt($pct).' %', 'basis' => "{$num} de {$den} {$basis}."];
    }

    private function count(string $sql, array $bind, string $basis): array
    {
        $r = DB::selectOne($sql, $bind);
        $num = (int) $r->num;

        return ['value' => $num, 'numerator' => $num, 'denominator' => $r->den === null ? null : (int) $r->den, 'label' => (string) $num,
            'basis' => $r->den === null ? "{$num} {$basis}." : "{$num} de {$r->den} {$basis}."];
    }

    /**
     * RN-DSH-05 y criterio 5: un KPI de salud no se muestra con un grupo menor a min_group_size (evita reidentificar). Calculado por
     * área, se agrega al nivel superior: la sede del área y, si aún es pequeño, toda la empresa; si ni así alcanza, «No aplica».
     */
    private function health(callable $calc): array
    {
        $min = (int) LegalParams::number('min_group_size', 5);
        $small = fn (array $r) => $r['denominator'] > 0 && $r['denominator'] < $min;
        $r = $calc();
        if (! $small($r)) {
            return $r;
        }
        [$areas, $site] = [$this->areas, $this->site];
        try {
            $levels = [];
            if ($areas) {
                $sites = array_column(DB::select("select distinct site_id from areas where id = any(?::uuid[]) and site_id is not null", ['{'.implode(',', $areas).'}']), 'site_id');
                if (count($sites) === 1 || $site) {
                    $levels[] = [$site ?? $sites[0], 'de la sede '.(DB::selectOne('select name from sites where id = ?', [$site ?? $sites[0]])?->name ?? '')];
                }
            }
            if ($site || $areas) {
                $levels[] = [null, 'de toda la empresa'];
            }
            foreach ($levels as [$lvSite, $label]) {
                $this->areas = [];
                $this->site = $lvSite;
                $up = $calc();
                if (! $small($up) && $up['value'] !== null) {
                    return array_merge($up, ['aggregated' => true, 'basis' => trim($up['basis'].' Valor '.trim($label).": el grupo es menor a {$min} personas y se suma al nivel superior para proteger los datos de salud.")]);
                }
            }
        } finally {
            [$this->areas, $this->site] = [$areas, $site];
        }

        return ['value' => null, 'numerator' => null, 'denominator' => null, 'label' => 'No aplica',
            'basis' => "Grupo menor a {$min} personas: no se muestra para proteger datos de salud."];
    }

    private function color(object $d, array $r): ?string
    {
        if ($r['value'] === null || $d->direction === 'target') {
            return null;
        }
        $green = $d->green_threshold !== null ? (float) $d->green_threshold : null;
        $amber = $d->amber_threshold !== null ? (float) $d->amber_threshold : null;
        // Indicadores sin meta en su ficha: sin umbrales propios de la empresa no se colorean (no se inventa una meta).
        if ($green === null && in_array($d->code, self::NO_DEFAULT_TARGET, true)) {
            return null;
        }
        if ($green === null && $d->unit === '%' && $d->direction === 'higher_better') {
            [$green, $amber] = self::DEFAULT_PCT;
        }
        if ($green === null && $d->code === 'corrective_actions_overdue') {
            [$green, $amber] = [0, 3];
        }
        if ($green === null) {
            return null;
        }
        $v = (float) $r['value'];

        return $d->direction === 'higher_better'
            ? ($v >= $green ? 'green' : ($v >= $amber ? 'amber' : 'red'))
            : ($v <= $green ? 'green' : ($v <= $amber ? 'amber' : 'red'));
    }

    /** Indicadores cuya meta no da la ficha: la fija la empresa en su definición del indicador (umbral verde y ámbar). */
    private const NO_DEFAULT_TARGET = ['risst_delivered', 'safe_behavior'];

    /** Áreas del jefe de área (con sus subáreas): sus indicadores se calculan solo con los registros de esas áreas. @var list<string> */
    private array $areas = [];

    /** Indicadores que se pueden acotar a un área (tienen el área en sus registros); los demás no aplican para el área. */
    private const AREA_KPIS = ['talk_coverage_pct', 'ats_signed_before_start_pct', 'ats_late_signatures_count', 'inspection_compliance_pct', 'corrective_actions_overdue_count', 'corrective_actions_on_time_pct', 'ppe_compliance_pct', 'emo_valid_pct',
        'events_notified_on_time_pct', 'substandard_reports_count', 'risst_delivered_pct', 'bbs_safe_pct'];

    /** @param list<string> $areas */
    public function forAreas(array $areas): self
    {
        $this->areas = array_values(array_filter($areas, fn ($a) => \Illuminate\Support\Str::isUuid($a)));

        return $this;
    }

    private function areaSql(string $col): string
    {
        if (! $this->areas) {
            return '';
        }

        return " and {$col} = any('{".implode(',', $this->areas)."}'::uuid[])";
    }

    /** Sedes del alcance de la membresía (App\Core\Auth\Scope): todo indicador por sede se limita a ellas. @var list<string> */
    private array $scopeSites = [];

    /** @param list<string> $sites  sedes del alcance (vacío = toda la empresa) */
    public function forSites(array $sites): self
    {
        $this->scopeSites = array_values(array_filter($sites, fn ($a) => \Illuminate\Support\Str::isUuid($a)));

        return $this;
    }

    private function scopeSites(string $col, bool $orNull = false): string
    {
        if (! $this->scopeSites) {
            return '';
        }
        $in = "{$col} = any('{".implode(',', $this->scopeSites)."}'::uuid[])";

        return $orNull ? " and ({$in} or {$col} is null)" : " and {$in}";
    }

    private function siteSql(string $col, bool $orNull = false): string
    {
        if (! $this->site) {
            return $this->scopeSites($col, $orNull);
        }
        $s = "'".str_replace("'", "''", $this->site)."'::uuid";

        return ($orNull ? " and ({$col} = {$s} or {$col} is null)" : " and {$col} = {$s}").$this->scopeSites($col, $orNull);
    }

    private function fmt(float $n): string
    {
        return rtrim(rtrim(number_format($n, 2, ',', '.'), '0'), ',');
    }
}
