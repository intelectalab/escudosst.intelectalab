<?php

namespace App\Modules\DSH\Services;

use App\Core\Support\LegalParams;
use App\Modules\EST\StatsPopulation;
use App\Modules\NOT\Mailboxes;
use App\Modules\PAS\ProgramProgress;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Indicadores SST (docs/modulos/M-DSH.md). Cada KPI es un dato (kpi_definitions) con su formula_key;
 * aquí está el cálculo de cada fórmula sobre los registros reales de los módulos.
 *
 * - RN-DSH-02: si el módulo del KPI no está en el plan, se devuelve bloqueado (sin valor).
 * - RN-DSH-03: todo valor trae numerador y denominador, y el módulo donde están sus registros.
 * - RN-DSH-05: los KPI de salud no se muestran con grupos menores a min_group_size.
 * - RN-DSH-09: se puede pedir solo personal propio o solo contratistas; lo que no distingue población se calcula completo y lo dice.
 * - RN-DSH-10: si falta un parámetro legal («por definir») se dice cuál y no se calcula.
 * - RN-DSH-13: lo que aún no tiene cálculo no sale en los tableros (se ve como «pendiente» en el catálogo).
 * - RN-DSH-08: denominador cero → «No aplica» (sin color), nunca 0 % ni 100 %.
 */
final class KpiService
{
    use Formulas\MandatoryFormulas;
    use Formulas\PeopleFormulas;
    use Formulas\ProactiveFormulas;

    private const PLAN_NAMES = ['E' => 'Esencial', 'P' => 'Profesional', 'C' => 'Corporativo', 'K' => 'Consultora', '+' => 'complemento'];

    /** Umbrales por defecto cuando el KPI no trae los suyos: % a favor (verde ≥ 90, ámbar ≥ 70). */
    private const DEFAULT_PCT = [90, 70];

    private string $from;

    private string $to;

    private string $today;

    private ?string $site = null;

    /** De quién se pide el valor: null = como lo muestra la empresa; all, own o contractor (y uno en particular). */
    private ?string $population = null;

    private ?string $contractor = null;

    public function forPopulation(?string $population, ?string $contractor = null): self
    {
        $this->population = in_array($population, ['all', 'own', 'contractor'], true) ? $population : null;
        $this->contractor = $this->population === 'contractor' && $contractor && Str::isUuid($contractor) ? $contractor : null;

        return $this;
    }

    /** Definición que vale para la empresa: la suya si la tiene (aunque esté desactivada), si no la global. */
    public const EFFECTIVE = '(k.company_id is not null or not exists (select 1 from kpi_definitions o where o.company_id is not null and o.code = k.code and o.deleted_at is null))';

    /**
     * @param  string|null  $asOf  fecha de corte (por defecto hoy); la usa la historia de indicadores (KpiSnapshots).
     * @param  'main'|'all'|list<string>  $set  los del tablero principal, todos, o solo estos códigos
     */
    public function overview(int $year, ?string $site, ?string $asOf = null, string|array $set = 'main'): array
    {
        $this->today = $asOf ?? DB::selectOne("select (now() at time zone 'America/Lima')::date as d")->d;
        $this->from = "{$year}-01-01";
        $this->to = min("{$year}-12-31", $this->today);
        $this->site = $site;

        $defs = DB::select(
            'select k.code, k.name, k.description, k.module_code, k.formula_key, k.unit, k.direction, k.green_threshold, k.amber_threshold, k.legal_parameter_key, k.granularity,
                    coalesce(k.required_feature, k.module_code) as feature, f.mode, m.plan_code, m.name as module_name
               from kpi_definitions k
               left join modules m on m.code = coalesce(k.required_feature, k.module_code)
               left join feature_flags f on f.module_code = m.code and f.deleted_at is null
              where k.deleted_at is null and k.is_active
                and '.self::EFFECTIVE."
              order by array_position(array['passt_progress','training_compliance','inspection_compliance','corrective_actions_overdue','corrective_actions_closed',
                'legal_compliance','baseline_score','ppe_compliance','emo_valid','events_notified_on_time','frequency_index','severity_index','accident_rate',
                'substandard_reports','credentials_enabled'], k.code), k.name"
        );

        $out = [];
        foreach ($defs as $d) {
            if (KpiCatalog::pending($d->formula_key) !== null || (is_array($set) ? ! in_array($d->code, $set, true) : $set === 'main' && KpiCatalog::isMore($d->formula_key))) {
                continue;
            }
            $kpi = [
                'code' => $d->code, 'name' => $d->name, 'description' => $d->description, 'module' => $d->feature, 'module_name' => $d->module_name,
                'unit' => $d->unit, 'direction' => $d->direction, 'granularity' => $d->granularity, 'by_population' => KpiCatalog::byPopulation($d->formula_key), 'main' => ! KpiCatalog::isMore($d->formula_key),
            ];
            if (! in_array($d->mode, ['enabled', 'read_only'], true)) {
                $out[] = $kpi + ['locked' => true, 'required_plan' => self::PLAN_NAMES[$d->plan_code] ?? $d->plan_code,
                    'link' => ['module' => $d->feature, 'table' => null, 'filters' => []]];

                continue;
            }
            $missing = self::missingParameter($d->legal_parameter_key);
            $r = $missing
                ? $this->none("Parámetros pendientes: falta definir «{$missing}». No se calcula con un valor supuesto.") + ['missing_parameter' => $missing]
                : $this->compute($d->formula_key);
            unset($r['group']);
            $out[] = $kpi + ['locked' => false] + $r + ['color' => $this->color($d, $r), 'link' => $this->link($d->code, $d->formula_key)];
        }

        return $out;
    }

    /** Alertas para actuar hoy, con el módulo donde se resuelven. Solo de módulos habilitados. */
    public function alerts(): array
    {
        // También se piden sin haber calculado antes los indicadores (inicio de la consultora).
        $this->today ??= DB::selectOne("select (now() at time zone 'America/Lima')::date as d")->d;
        $enabled = array_column(DB::select("select module_code from feature_flags where mode in ('enabled', 'read_only') and deleted_at is null"), 'module_code');
        $soon = DB::selectOne('select (?::date + 30) as d', [$this->today])->d;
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
        // ESC-NOT-03: el último día hábil cerró sin revisar las casillas y hoy tampoco se revisaron.
        $company = DB::selectOne("select nullif(current_setting('app.company_id', true), '') as c")->c;
        if ($company && in_array('NOT', $enabled, true) && Mailboxes::missed($company, $this->today) && ! Mailboxes::reviewOf($company, $this->today)) {
            $out[] = ['module' => 'NOT', 'tone' => 'bad', 'count' => 1, 'text' => 'día hábil sin revisar las casillas electrónicas', 'link' => ['module' => 'NOT', 'table' => null, 'filters' => []]];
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
    private function link(string $code, string $formula): array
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
            default => [...KpiCatalog::records($formula), []],
        };

        return ['module' => $module, 'table' => $table, 'filters' => $filters];
    }

    // ── Fórmulas ──────────────────────────────────────────────────────────────

    private function compute(string $key): array
    {
        if ($this->contractor && in_array($key, ['frequency_index', 'severity_index', 'accident_rate'], true)) {
            return $this->none('Las horas-hombre de los contratistas se registran en un solo total por sede y mes: el índice de un contratista no se puede calcular sin sus horas.');
        }
        if ($this->areas && ! KpiCatalog::byArea($key)) {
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
                  where deleted_at is null and status in ('open','in_progress','overdue')".$this->pop('contractor_id').$this->siteSql('site_id').$this->areaSql('area_id'), [$this->today],
                'acciones abiertas con la fecha límite pasada'),
            'corrective_actions_on_time_pct' => $this->ratio(
                "select count(*) filter (where status in ('pending_verification','verified') and completed_at::date <= due_on) as num, count(*) as den
                   from corrective_actions where deleted_at is null and status <> 'cancelled' and due_on between ? and ?".$this->pop('contractor_id').$this->siteSql('site_id').$this->areaSql('area_id'), [$this->from, $this->to],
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
                   .$this->pop('a.contractor_id').$this->siteSql('a.site_id').$this->areaSql('a.area_id'), [$this->from, $this->to],
                'ATS firmados por todos antes de iniciar el trabajo'),
            'ats_late_signatures_count' => $this->count(
                'select count(*) filter (where p.late_signature) as num, count(*) as den from ats_participants p join ats_forms a on a.id = p.ats_form_id
                  where p.deleted_at is null and a.deleted_at is null and p.signed_at is not null and a.performed_on between ? and ?'
                  .$this->pop('a.contractor_id').$this->siteSql('a.site_id').$this->areaSql('a.area_id'), [$this->from, $this->to],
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
                  where n.deleted_at is null and n.status <> 'not_required' and n.deadline_at::date between ? and ?".$this->eventsPop('e.', false).$this->siteSql('e.site_id').$this->areaSql('e.area_id'), [$this->from, $this->to],
                'notificaciones obligatorias hechas dentro del plazo'),
            'frequency_index', 'severity_index', 'accident_rate' => $this->index($key),
            'substandard_reports_count' => $this->count(
                'select count(*) as num, null as den from substandard_reports where deleted_at is null and reported_at::date between ? and ?'.$this->pop('contractor_id').$this->siteSql('site_id').$this->areaSql('area_id'), [$this->from, $this->to],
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
            default => $this->mandatory($key) ?? $this->proactive($key) ?? $this->people($key) ?? $this->none('Fórmula aún no disponible.'),
        };
    }

    // ── Población ─────────────────────────────────────────────────────────────

    /** Población que rige cuando no se elige una: en accidentes, lo que la empresa fijó en Estadísticas (RN-EST-07); en lo demás, toda. */
    public static function defaultPopulation(string $formula): string
    {
        return KpiCatalog::isStatistic($formula) && ! StatsPopulation::includesContractors() ? 'own' : 'all';
    }

    private function statPopulation(): string
    {
        return $this->population ?? (StatsPopulation::includesContractors() ? 'all' : 'own');
    }

    /** Condición por contratista sobre los registros que lo llevan (acciones, reportes, ATS, permisos). */
    private function pop(string $col): string
    {
        return match ($this->population) {
            'own' => " and {$col} is null",
            'contractor' => $this->contractor ? " and {$col} = '{$this->contractor}'::uuid" : " and {$col} is not null",
            default => '',
        };
    }

    /** Condición sobre sst_events. $statistics: sin población elegida sigue el parámetro de Estadísticas. */
    private function eventsPop(string $a = '', bool $statistics = true): string
    {
        return match ($statistics ? $this->statPopulation() : $this->population) {
            'own' => " and not ({$a}is_contractor_event or {$a}contractor_id is not null)",
            'contractor' => $this->contractor ? " and {$a}contractor_id = '{$this->contractor}'::uuid" : " and ({$a}is_contractor_event or {$a}contractor_id is not null)",
            default => '',
        };
    }

    /** Horas-hombre del periodo de la misma población; las de un contratista en particular no se registran por separado. */
    private function hours(): float
    {
        if ($this->contractor) {
            return 0.0;
        }
        $sum = match ($this->statPopulation()) {
            'own' => 'sum(hours_worked)', 'contractor' => 'sum(contractor_hours)', default => 'sum(coalesce(hours_worked, 0) + coalesce(contractor_hours, 0))',
        };

        return (float) DB::selectOne("select coalesce({$sum}, 0) as h from man_hours where deleted_at is null and make_date(period_year, period_month, 1) between ? and ?".$this->siteSql('site_id'),
            [substr($this->from, 0, 8).'01', $this->to])->h;
    }

    private function noHours(): string
    {
        return match (true) {
            $this->contractor !== null => 'Las horas-hombre de los contratistas se registran en un solo total: no hay horas de este contratista por separado.',
            $this->statPopulation() === 'contractor' => 'No hay horas-hombre de contratistas registradas en el periodo (Estadísticas).',
            default => 'Registra las horas-hombre trabajadas del año (Estadísticas) para calcular el índice.',
        };
    }

    private function who(): string
    {
        return ['own' => 'del personal propio', 'contractor' => 'de contratistas', 'all' => 'propias y de contratistas'][$this->statPopulation()];
    }

    /**
     * Filtro de kpi_snapshots «s» con su definición «k»: la población pedida en lo que la distingue; sin pedir una, la que rige por
     * defecto en cada indicador.
     *
     * @return array{0: string, 1: list<string>}
     */
    public static function snapshotPopulation(?string $population): array
    {
        $keys = $population ? array_values(array_filter(KpiCatalog::keys(), KpiCatalog::byPopulation(...))) : KpiCatalog::statistics();

        return [' and s.contractor_id is null and s.population = case when k.formula_key = any(?::text[]) then ? else \'all\' end',
            ['{'.implode(',', $keys).'}', $population ?? self::defaultPopulation('frequency_index')]];
    }

    /** Indicadores que la empresa puede poner en un tablero: en su plan, activos y con cálculo (RN-DSH-13). @return list<object> */
    public static function available(): array
    {
        return array_values(array_filter(DB::select(
            // El id es el global: la copia de la empresa se retira cuando vuelve a los valores del catálogo, y lo enlazado debe seguir.
            "select coalesce((select g.id from kpi_definitions g where g.company_id is null and g.code = k.code), k.id) as id, k.code, k.name, k.formula_key from kpi_definitions k join feature_flags f on f.module_code = coalesce(k.required_feature, k.module_code) and f.deleted_at is null and f.mode in ('enabled', 'read_only')
              where k.deleted_at is null and k.is_active and ".self::EFFECTIVE.' order by k.name'), fn ($k) => KpiCatalog::pending($k->formula_key) === null));
    }

    /** RN-DSH-11: la meta del año de cada indicador es la del objetivo SST que lo enlaza. @return array<string, array{objective: string, value: float, unit: string|null}> */
    public static function goals(int $year): array
    {
        $out = [];
        foreach (DB::select(
            "select k.code, o.title, t.target_value, t.unit from sst_objectives o join kpi_definitions k on k.id = o.indicator_kpi_id
               join objective_targets t on t.objective_id = o.id and t.deleted_at is null and t.target_value is not null and t.status <> 'cancelled'
              where o.deleted_at is null and o.year = ? and o.status not in ('draft', 'cancelled') order by t.target_on nulls last, t.created_at", [$year]) as $g) {
            $out[$g->code] = ['objective' => $g->title, 'value' => (float) $g->target_value, 'unit' => $g->unit];
        }

        return $out;
    }

    public static function planName(?string $code): ?string
    {
        return self::PLAN_NAMES[$code] ?? $code;
    }

    /** RN-DSH-10: parámetro legal del que depende y que todavía está «por definir». */
    public static function missingParameter(?string $key): ?string
    {
        return $key && LegalParams::text($key, '') === 'por_definir' ? $key : null;
    }

    // ── Piezas de cálculo ─────────────────────────────────────────────────────

    private function day(string $col): string
    {
        return "({$col} at time zone 'America/Lima')::date";
    }

    private function none(string $why, int|float|null $num = null): array
    {
        return ['value' => null, 'numerator' => $num, 'denominator' => $num === null ? null : 0, 'label' => 'No aplica', 'basis' => $why];
    }

    /** @return array{0: float, 1: float, 2: string} */
    private function pair(string $sql, array $bind, string $basis): array
    {
        $r = DB::selectOne($sql, $bind);

        return [(float) $r->num, (float) $r->den, $basis];
    }

    /** Porcentaje de dos cantidades que pueden tener decimales. */
    private function share(float $num, float $den, string $basis): array
    {
        if ($den <= 0) {
            return $this->none("Aún no hay registros para medir: {$basis}.", 0);
        }
        $pct = round($num * 100 / $den, 1);

        return ['value' => $pct, 'numerator' => round($num, 2), 'denominator' => round($den, 2), 'label' => $this->fmt($pct).' %', 'basis' => "{$this->fmt($num)} de {$this->fmt($den)} {$basis}."];
    }

    private function average(string $sql, array $bind, string $basis, string $of): array
    {
        [$num, $den] = $this->pair($sql, $bind, '');
        if ($den <= 0) {
            return $this->none("Aún no hay registros para medir: {$of}.", 0);
        }
        $v = round($num / $den, 1);

        return ['value' => $v, 'numerator' => round($num, 2), 'denominator' => $den, 'label' => $this->fmt($v), 'basis' => "{$this->fmt($v)} {$basis} ({$this->fmt(round($num, 1))} entre {$this->fmt($den)} {$of})."];
    }

    /** Índices de frecuencia, gravedad y accidentabilidad del año con los factores de legal_parameters. */
    private function index(string $key): array
    {
        // RN-EST-07: accidentes y horas de la misma población (solo propios, o propios y contratistas según el parámetro).
        $ev = DB::selectOne(
            "select count(*) filter (where event_type in ('disabling_accident','fatal_accident')) as accidents, coalesce(sum(lost_days), 0) as days,
                    count(*) filter (where is_contractor_event or contractor_id is not null) as outside
               from sst_events where deleted_at is null and status <> 'discarded' and occurred_at::date between ? and ?".$this->eventsPop().$this->siteSql('site_id'),
            [$this->from, $this->to]
        );
        $hours = $this->hours();
        // RN-DSH-10: pedir «toda la fuerza laboral» con accidentes de contratistas y sin sus horas daría un índice con la base equivocada.
        if ($this->population === 'all' && $ev->outside > 0 && (clone $this)->forPopulation('contractor')->hours() <= 0) {
            return $this->none('Hay accidentes de contratistas pero faltan sus horas-hombre en Estadísticas: el índice de toda la fuerza laboral saldría con la base incompleta.', (int) $ev->accidents);
        }
        $ff = LegalParams::number('frequency_index_factor', 1000000);
        $sf = LegalParams::number('severity_index_factor', 1000000);
        $div = LegalParams::number('accident_rate_divisor', 1000);
        if ($hours <= 0) {
            return ['value' => null, 'numerator' => (int) $ev->accidents, 'denominator' => 0, 'label' => 'No aplica',
                'basis' => $this->noHours()];
        }
        $fi = $ev->accidents * $ff / $hours;
        $si = $ev->days * $sf / $hours;
        $who = $this->who();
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
        $p = ProgramProgress::programFor($year);
        $t = $p ? ProgramProgress::total($p->id, $year) : ['planned' => 0, 'executed' => 0.0, 'pct' => null];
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
        $small = fn (array $r) => ($r['group'] ?? $r['denominator']) > 0 && ($r['group'] ?? $r['denominator']) < $min;
        $r = $calc();
        if (! $small($r)) {
            return $r;
        }
        [$areas, $site] = [$this->areas, $this->site];
        try {
            $levels = [];
            if ($areas) {
                $sites = array_column(DB::select('select distinct site_id from areas where id = any(?::uuid[]) and site_id is not null', ['{'.implode(',', $areas).'}']), 'site_id');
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
        if ($green === null && (KpiCatalog::isMore($d->formula_key) || in_array($d->code, self::NO_DEFAULT_TARGET, true))) {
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

    /** @param list<string> $areas */
    public function forAreas(array $areas): self
    {
        $this->areas = array_values(array_filter($areas, fn ($a) => Str::isUuid($a)));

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
        $this->scopeSites = array_values(array_filter($sites, fn ($a) => Str::isUuid($a)));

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
