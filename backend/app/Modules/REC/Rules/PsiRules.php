<?php

namespace App\Modules\REC\Rules;

use App\Core\Support\LegalParams;
use App\Modules\PSI\PsychosocialSurvey;
use Illuminate\Support\Facades\DB;

/**
 * Encuestas psicosociales (M-PSI): borrador → abierta → cerrada (calcula resultados) → informada.
 * Las respuestas solo llegan por el enlace anónimo; nunca se crean ni editan desde el panel (RN-PSI-01).
 */
class PsiRules extends RecordRules
{
    private const FLOW = ['draft' => ['open'], 'open' => ['closed'], 'closed' => ['reported', 'open'], 'reported' => []];

    public function prepare(string $op, array $res, array &$values, ?object $current, array &$extra): void
    {
        if ($res['table'] === 'psychosocial_responses') {
            $this->conflict('Las respuestas son anónimas: solo llegan por el enlace de la encuesta y no se pueden crear ni cambiar desde aquí.');
        }
        if ($op === 'create') {
            $values['status'] = 'draft';
            $values['is_anonymous'] = true;
            if (($values['instrument'] ?? 'custom') !== 'custom') {
                $this->fail('instrument', 'Por ahora se usa el cuestionario base de EscudoSST; ISTAS21 y CoPsoQ requieren una licencia que aún no está contratada.');
            }
            // RN-PSI-04: la encuesta copia las preguntas y el baremo de la versión vigente del cuestionario de la empresa (o el base).
            $inst = DB::selectOne("select id, version_number, title, questions, cutoffs from psychosocial_instruments where status = 'current' and deleted_at is null limit 1");
            if ($inst) {
                $q = json_decode((string) $inst->questions, true) + ['cutoffs' => json_decode((string) $inst->cutoffs, true)];
                $values['instrument_version'] = mb_substr("{$inst->title} v{$inst->version_number}", 0, 100);
                $extra['instrument_id'] = ['?', [$inst->id]];
            } else {
                $q = PsychosocialSurvey::defaultQuestions() + ['cutoffs' => PsychosocialSurvey::CUTOFFS];
                $values['instrument_version'] ??= 'EscudoSST base v1';
            }
            $extra['questions'] = ['?::jsonb', [json_encode($q, JSON_UNESCAPED_UNICODE)]];

            return;
        }
        if (array_key_exists('is_anonymous', $values) && ! $values['is_anonymous']) {
            $this->fail('is_anonymous', 'La encuesta psicosocial siempre es anónima.');
        }
        $to = $values['status'] ?? null;
        if (! $to || $to === $current->status) {
            if ($current->status !== 'draft' && array_intersect(array_keys($values), ['instrument', 'instrument_version'])) {
                $this->fail('instrument', 'El cuestionario no se cambia después de abrir la encuesta.');
            }

            return;
        }
        if (! in_array($to, self::FLOW[$current->status] ?? [], true)) {
            $this->fail('status', 'Ese cambio de estado no está permitido.');
        }
        $ends = $this->value($values, $current, 'ends_on');
        if ($to === 'open') {
            $values['starts_on'] = $this->value($values, $current, 'starts_on') ?: now('America/Lima')->toDateString();
            if ($ends && $ends < now('America/Lima')->toDateString()) {
                $this->fail('ends_on', 'La fecha de cierre ya pasó: cámbiala antes de abrir la encuesta.');
            }
            $extra['results'] = ['null', []];
        }
        if ($to === 'closed') {
            $values['ends_on'] = $ends && $ends < now('America/Lima')->toDateString() ? $ends : now('America/Lima')->toDateString();
            $extra['results'] = ['?::jsonb', [json_encode(PsychosocialSurvey::results($current), JSON_UNESCAPED_UNICODE)]];
        }
        if ($to === 'reported' && ! $current->results) {
            $this->fail('status', 'Primero cierra la encuesta para calcular los resultados.');
        }
        if ($to === 'reported') {
            // RN-PSI-06 (P-83): con comité, los resultados se presentan en una sesión realizada cuya acta sigue abierta.
            $model = DB::selectOne('select sst_model from companies where id = ?', [$current->company_id])?->sst_model;
            if ($model === 'committee' && LegalParams::flag('psychosocial.report_to_committee', true)) {
                $meeting = $this->value($values, $current, 'committee_meeting_id');
                if (! $meeting) {
                    $this->fail('committee_meeting_id', 'Indica la sesión del Comité SST donde se presentaron los resultados.');
                }
                $m = DB::selectOne('select status, quorum_reached from committee_meetings where id = ? and deleted_at is null', [$meeting]);
                if (! in_array($m?->status, ['held', 'minutes_draft'], true) || ! $m->quorum_reached) {
                    $this->fail('committee_meeting_id', 'Elige una sesión realizada, con quórum y con el acta aún sin firmar: ahí queda anotada la presentación.');
                }
            }
            $extra['reported_on'] = ['?', [now('America/Lima')->toDateString()]];
        }
    }

    /** La presentación de los resultados queda como punto del acta de la sesión. */
    public function after(string $op, array $res, string $id, array $values, ?object $current): void
    {
        if ($res['table'] !== 'psychosocial_surveys' || ($values['status'] ?? null) !== 'reported' || $current?->status === 'reported') {
            return;
        }
        $s = DB::selectOne('select company_id, title, committee_meeting_id, results from psychosocial_surveys where id = ?', [$id]);
        if (! $s->committee_meeting_id) {
            return;
        }
        $n = (int) (json_decode((string) $s->results, true)['responses'] ?? 0);
        $user = (string) auth()->id();
        $this->lockSeries('meeting_agreements:'.$s->committee_meeting_id);
        DB::insert("insert into meeting_agreements (company_id, meeting_id, number, description, status, fulfilled_at, created_by, updated_by)
                    select ?, ?, coalesce(max(number), 0) + 1, ?, 'fulfilled', now(), ?, ? from meeting_agreements where meeting_id = ?",
            [$s->company_id, $s->committee_meeting_id, "Se presentaron al comité los resultados del monitoreo psicosocial «{$s->title}» ({$n} respuestas anónimas).", $user, $user, $s->committee_meeting_id]);
    }

    public function prepareDelete(array $res, object $current): void
    {
        if ($res['table'] === 'psychosocial_surveys' && $current->status !== 'draft') {
            $this->invalidTransition('Solo se archiva una encuesta en borrador; las que ya recibieron respuestas se conservan.');
        }
    }
}
