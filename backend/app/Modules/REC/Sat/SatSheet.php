<?php

namespace App\Modules\REC\Sat;

use App\Core\Http\ApiProblem;
use App\Core\Support\FieldCipher;
use App\Core\Support\Sectors;
use App\Modules\IAA\Sensitive;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Ficha de notificación de un evento en el orden del SAT-MTPE (ESC-ACC-05, RN-ACC-12 a 15).
 *
 * - Cada dato sale del sistema (empresa, sede, evento, persona, turno, cobertura SCTR). Lo que el sistema no guarda se completa en la ficha.
 * - Origen de cada valor: system (se corrige donde vive), suggested (deducido o tomado de una ficha anterior: se puede cambiar), saved (escrito
 *   en la ficha) y empty. Un valor guardado gana a una sugerencia, nunca a un dato del sistema.
 * - Lo escrito se guarda cifrado (trae documento, teléfono y domicilio de personas).
 * - RN-ACC-10: el diagnóstico y los datos del médico no se guardan ni se muestran: van en blanco para que los llene el centro médico.
 */
final class SatSheet
{
    /** Datos de la empresa que se recuerdan de una ficha a la siguiente (los del sistema no se guardan). */
    private const REMEMBER = ['address', 'department', 'province', 'district', 'phone', 'size', 'type', 'ciiu', 'activity', 'risk'];

    /** @var array<string, array{v: mixed, hard: bool}> */
    private array $known = [];

    /** @var array<string, array{label: string, href: string}> dónde se completa cada dato que vive en otra pantalla */
    private array $homes = [];

    /** @var array<string, mixed> */
    private array $saved = [];

    public ?object $person = null;

    /** @var list<object> */
    public array $people = [];

    public readonly int $form;

    public ?object $notification = null;

    /** Versión del formulario: la que regía al notificar; sin notificar, la vigente (RN-ACC-16). */
    private readonly SatFormSet $set;

    public ?string $employerRuc = null;

    public function __construct(public readonly object $event, ?string $personId = null)
    {
        $form = SatForms::BY_EVENT[$event->event_type] ?? null;
        if (! $form) {
            throw ApiProblem::notFound('Este tipo de evento no se notifica al Ministerio de Trabajo: no tiene ficha.');
        }
        $this->form = $form;
        if ($form !== 2) {
            $this->people = DB::select(
                "select p.*, coalesce(w.full_name, concat_ws(' ', c.first_name, c.paternal_last_name, c.maternal_last_name), p.external_person_name, 'Persona sin nombre') as name
                   from event_people p left join workers w on w.id = p.worker_id left join contractor_workers c on c.id = p.contractor_worker_id
                  where p.event_id = ? and p.deleted_at is null and p.person_role in ('injured', 'affected', 'ill')
                  order by coalesce(p.is_fatal, false) desc, p.created_at, p.id", [$event->id]);
            $this->person = $personId === null ? ($this->people[0] ?? null) : collect($this->people)->firstWhere('id', $personId);
            if ($personId !== null && ! $this->person) {
                throw ApiProblem::notFound('Esa persona no está entre los accidentados o enfermos del evento.');
            }
        }
        $this->notification = DB::selectOne(
            "select n.id, n.status, n.deadline_at, n.notified_at, n.notification_number, n.channel, n.notification_overdue, n.receipt_file_id is not null as has_receipt, u.full_name as notified_by
               from event_notifications n left join users u on u.id = n.notified_by
              where n.event_id = ? and n.authority = 'mtpe_sat' and n.deleted_at is null
              order by (n.notification_type = 'initial') desc, n.created_at limit 1", [$event->id]);
        $this->set = SatFormSet::at($this->sent() ? $this->notification->notified_at : null);
        $this->resolve();
        $row = $this->row();
        $this->saved = $row ? self::open($row->data_enc) : [];
    }

    private function sent(): bool
    {
        return in_array($this->notification?->status, ['sent', 'acknowledged'], true) && $this->notification->notified_at;
    }

    public function editable(): bool
    {
        return ! in_array($this->event->status, ['closed', 'discarded'], true);
    }

    private function row(): ?object
    {
        return DB::selectOne('select id, data_enc from event_sat_sheets where event_id = ? and event_person_id is not distinct from ?::uuid and deleted_at is null', [$this->event->id, $this->person?->id]);
    }

    /** @return array<string, mixed> */
    private static function open(string $enc): array
    {
        try {
            return json_decode(FieldCipher::decrypt($enc), true) ?: [];
        } catch (\Throwable $e) {
            report($e);

            return [];
        }
    }

    // ─────────────── Datos del sistema ───────────────

    /** Dato que ya está en el sistema: no se cambia en la ficha. */
    private function put(string $key, mixed $v): void
    {
        if ($v !== null && $v !== '') {
            $this->known[$key] = ['v' => $v, 'hard' => true];
        }
    }

    /** Dato deducido: sirve de propuesta y se puede cambiar. */
    private function suggest(string $key, mixed $v): void
    {
        if ($v !== null && $v !== '' && ! isset($this->known[$key])) {
            $this->known[$key] = ['v' => $v, 'hard' => false];
        }
    }

    /** @param list<string> $keys */
    private function home(array $keys, string $label, string $href): void
    {
        foreach ($keys as $k) {
            $this->homes[$k] = ['label' => $label, 'href' => $href];
        }
    }

    private static function plain(?string $v): ?string
    {
        if ($v === null || trim($v) === '') {
            return null;
        }
        try {
            return trim(str_starts_with($v, FieldCipher::PREFIX) ? FieldCipher::decrypt($v) : $v);
        } catch (\Throwable) {
            return null;
        }
    }

    private static function phone(?string $v): ?string
    {
        return ($p = self::plain($v)) === null ? null : preg_replace('/^\+51\s*/', '', $p);
    }

    private function resolve(): void
    {
        $e = $this->event;
        $eventHref = '/m/acc?t=sst_events&open='.$e->id;
        $at = Carbon::parse($e->occurred_at)->timezone('America/Lima');
        $sent = $this->sent();
        $this->put('presented_on', ($sent ? Carbon::parse($this->notification->notified_at)->timezone('America/Lima') : now('America/Lima'))->toDateString());
        $this->put('occurred_on', $at->toDateString());
        $this->put('occurred_time', $at->format('H:i'));
        $this->put('description', trim((string) $e->description));
        // En un incidente peligroso puede no haber afectados (0); en un accidente siempre hay al menos uno.
        $this->put('injured_count', $this->form === 2 ? (int) $e->injured_count : ((int) $e->injured_count ?: null));
        $this->put('material_damage', $e->material_damage);
        $this->home(['occurred_on', 'occurred_time', 'description', 'material_damage', 'place_detail', 'shift', 'hours_before', 'diagnosed_on'], 'Datos del evento', $eventHref);
        $this->home(['injured_count'], 'Personas del evento', '/m/acc?t=event_people&f[event_id]='.$e->id);

        $company = DB::selectOne('select * from companies where id = ?', [$e->company_id]);
        $worker = $this->person?->worker_id ? DB::selectOne('select * from workers where id = ?', [$this->person->worker_id]) : null;
        $contractorWorker = $this->person?->contractor_worker_id ? DB::selectOne('select * from contractor_workers where id = ?', [$this->person->contractor_worker_id]) : null;

        // Empleador: el de la persona. Un trabajador de contratista estaba destacado en las instalaciones de esta empresa.
        $contractor = $contractorWorker ? DB::selectOne('select * from contractors where id = ?', [$contractorWorker->contractor_id]) : null;
        if ($contractor) {
            $this->contractorBlock('emp', $contractor);
            $this->companyBlock('loc', $company);
            $this->suggest('elsewhere', true);
        } else {
            // Una persona sin ficha en el sistema puede ser de otro empleador: ahí los datos de la empresa solo se proponen.
            $this->companyBlock('emp', $company, $this->form === 2 || $worker !== null);
            $other = $this->form === 2 && $e->contractor_id ? DB::selectOne('select * from contractors where id = ?', [$e->contractor_id]) : null;
            if ($other) {
                $this->contractorBlock('loc', $other);
            } elseif ($this->form === 4) {
                $this->companyBlock('loc', $company, false);
            }
            $this->suggest('elsewhere', $other !== null);
        }

        $site = $e->site_id ? DB::selectOne('select * from sites where id = ?', [$e->site_id]) : null;
        if ($site) {
            // Se proponen (no se bloquean): el accidente pudo ocurrir fuera de la sede.
            foreach (['address' => $site->address, ...$this->geo($site)] as $k => $v) {
                $this->suggest("place_{$k}", $v);
            }
            $this->home(['place_address', 'place_department', 'place_province', 'place_district'], 'Datos de la sede', '/m/ten?t=sites&open='.$site->id);
        }
        $area = $e->area_id ? DB::selectOne('select name from areas where id = ?', [$e->area_id])?->name : null;
        $this->suggest('place_detail', implode(' · ', array_filter([$site?->name, $area, $e->exact_location])));

        if ($this->person) {
            $this->personBlock($worker, $contractorWorker, $at);
        }
        $this->put('diagnosed_on', $e->diagnosed_on);
        $this->recall();
    }

    /** @return array{department: ?string, province: ?string, district: ?string} */
    private function geo(object $r): array
    {
        $code = trim((string) ($r->ubigeo ?? ''));
        $u = $code !== '' ? DB::selectOne('select department, province, district from ubigeo_districts where code = ?', [$code]) : null;

        return ['department' => ($r->department ?? null) ?: $u?->department, 'province' => ($r->province ?? null) ?: $u?->province, 'district' => ($r->district ?? null) ?: $u?->district];
    }

    private function companyBlock(string $p, object $c, bool $hard = true): void
    {
        $set = fn (string $k, mixed $v) => $hard ? $this->put("{$p}_{$k}", $v) : $this->suggest("{$p}_{$k}", $v);
        $set('ruc', trim((string) $c->ruc));
        $set('name', $c->legal_name);
        $set('address', self::plain($c->fiscal_address));
        foreach ($this->geo($c) as $k => $v) {
            $set($k, $v);
        }
        $set('phone', self::phone($c->phone));
        $set('ciiu', $c->ciiu_code);
        $set('headcount', ((int) $c->headcount_active ?: (int) $c->headcount_declared) ?: null);
        $this->suggest("{$p}_activity", Sectors::label($c->economic_sector));
        $this->home(array_map(fn ($k) => "{$p}_{$k}", ['ruc', 'name', 'address', 'department', 'province', 'district', 'phone', 'ciiu', 'headcount']), 'Datos de la empresa', '/m/ten');
        if ($p === 'emp') {
            $this->employerRuc = trim((string) $c->ruc);
        }
    }

    private function contractorBlock(string $p, object $c): void
    {
        $this->put("{$p}_ruc", trim((string) $c->ruc));
        $this->put("{$p}_name", $c->legal_name);
        $this->suggest("{$p}_phone", self::phone($c->contact_phone));
        $this->home(["{$p}_ruc", "{$p}_name"], 'Ficha del contratista', '/m/ctr?t=contractors&open='.$c->id);
        if ($p === 'emp') {
            $this->employerRuc = trim((string) $c->ruc);
        }
    }

    private function personBlock(?object $w, ?object $cw, Carbon $at): void
    {
        $p = $this->person;
        $who = $w ?? $cw;
        if ($who) {
            $this->put('doc_type', ['DNI' => '1', 'CE' => '2', 'PASSPORT' => '3'][$who->document_type] ?? null);
            $this->put('doc_number', self::plain($who->document_number));
            $this->put('first_name', $who->first_name);
            $this->put('last_name1', $who->paternal_last_name);
            $this->put('last_name2', $who->maternal_last_name);
            $this->put('person_phone', self::phone($who->phone_e164));
        }
        $assignment = null;
        if ($w) {
            $this->put('sex', ['F' => '1', 'M' => '2'][$w->sex] ?? null);
            $this->put('nationality', $w->nationality ? (class_exists(\Locale::class) ? (\Locale::getDisplayRegion('-'.trim($w->nationality), 'es') ?: $w->nationality) : $w->nationality) : null);
            $this->put('age', $w->birth_on ? (int) Carbon::parse($w->birth_on)->diffInYears($at->copy()->startOfDay()) : null);
            $this->put('home_address', self::plain($w->address));
            foreach ($this->geo((object) ['ubigeo' => $w->ubigeo]) as $k => $v) {
                $this->put("home_{$k}", $v);
            }
            $this->put('hired_on', $w->hire_on);
            $this->put('ended_on', $w->termination_on);
            $assignment = DB::selectOne(
                'select a.*, ar.name as area_name, po.name as position_name from worker_assignments a left join areas ar on ar.id = a.area_id left join positions po on po.id = a.position_id
                  where a.worker_id = ? and a.deleted_at is null and a.starts_on <= ?::date and (a.ends_on is null or a.ends_on >= ?::date) order by a.is_primary desc, a.starts_on desc limit 1',
                [$w->id, $at->toDateString(), $at->toDateString()]);
            $this->suggest('area', $assignment->area_name ?? ($w->current_area_id ? DB::selectOne('select name from areas where id = ?', [$w->current_area_id])?->name : null));
            $this->home(['doc_type', 'doc_number', 'first_name', 'last_name1', 'last_name2', 'sex', 'nationality', 'age', 'home_address', 'home_department', 'home_province', 'home_district',
                'area', 'position', 'person_phone', 'hired_on', 'ended_on'], 'Ficha del trabajador', '/m/trb/'.$w->id);
        }
        if ($cw) {
            $this->home(['doc_type', 'doc_number', 'first_name', 'last_name1', 'last_name2', 'position', 'person_phone'], 'Trabajador del contratista', '/m/ctr?t=contractor_workers&open='.$cw->id);
        }
        $this->suggest('age', $p->age_at_event);
        $this->suggest('position', $p->position_text ?: ($assignment->position_name ?? $cw?->position_text ?? ($w?->current_position_id ? DB::selectOne('select name from positions where id = ?', [$w->current_position_id])?->name : null)));
        $this->suggest('seniority', $this->seniority($w, $assignment, $at));

        // Turno: el del evento o el asignado; de noche si el turno está marcado así, y por la hora de inicio, de día o de tarde.
        $shiftId = $this->event->work_shift_id ?? $assignment?->work_shift_id;
        $shift = $shiftId ? DB::selectOne('select start_time, is_night from work_shifts where id = ?', [$shiftId]) : null;
        $this->suggest('shift', ! $shift ? null : ($shift->is_night ? '3' : ((string) $shift->start_time < '12:00' ? '1' : '2')));
        $this->put('hours_before', $this->event->hours_worked_before !== null ? rtrim(rtrim((string) $this->event->hours_worked_before, '0'), '.') : null);

        if ($who) {
            $this->sctr($w?->id, $cw?->id, $at->toDateString());
        }

        // Parte médica del Formulario 3: solo lo que el evento ya guarda; el centro médico lo confirma.
        $this->put('is_minor', $this->event->severity ? $this->event->severity === 'minor' : null);
        $this->put('disability', ['total_temporary' => '1', 'partial_temporary' => '2', 'partial_permanent' => '3', 'total_permanent' => '4'][$p->disability_type ?: $this->event->disability_type] ?? null);
        $this->suggest('rest_days', $p->citt_days ?? $p->lost_days);
        $this->suggest('became_fatal', $p->is_fatal);
        $this->suggest('center_name', $p->medical_attention_place);
    }

    /** «2 años, 3 meses, 10 días» en el puesto; sin historial de puestos, los meses anotados en el evento o el tiempo en la empresa. */
    private function seniority(?object $w, ?object $assignment, Carbon $at): ?string
    {
        $from = null;
        if ($w && $assignment?->position_id) {
            $from = DB::selectOne('select min(starts_on) as d from worker_assignments where worker_id = ? and position_id = ? and deleted_at is null', [$w->id, $assignment->position_id])?->d;
        }
        if (! $from && $this->person?->seniority_months !== null) {
            return sprintf('%d años, %d meses, 0 días', intdiv((int) $this->person->seniority_months, 12), (int) $this->person->seniority_months % 12);
        }
        $from ??= $w?->hire_on;
        if (! $from || Carbon::parse($from)->gt($at)) {
            return null;
        }
        $d = Carbon::parse($from)->startOfDay()->diff($at->copy()->shiftTimezone('UTC')->startOfDay());

        return "{$d->y} años, {$d->m} meses, {$d->d} días";
    }

    private function sctr(?string $worker, ?string $contractorWorker, string $day): void
    {
        $rows = DB::select(
            "select p.coverage_kind, p.insurer_type, p.insurer_name from sctr_coverages c join sctr_policies p on p.id = c.sctr_policy_id
              where c.deleted_at is null and p.deleted_at is null and (c.worker_id = ?::uuid or c.contractor_worker_id = ?::uuid)
                and p.status <> 'cancelled' and c.status <> 'not_covered' and coalesce(c.covered_from, p.starts_on) <= ?::date and coalesce(c.covered_until, p.ends_on) >= ?::date", [$worker, $contractorWorker, $day, $day]);
        if ($rows === []) {
            return;
        }
        $this->suggest('has_sctr', true);
        foreach ($rows as $r) {
            if ($r->coverage_kind === 'health') {
                $this->suggest('sctr_health', $r->insurer_type === 'essalud' ? '116' : SatTables::guess('12S', $r->insurer_name));
            } else {
                $this->suggest('sctr_pension', $r->insurer_type === 'onp' ? '125' : SatTables::guess('12P', $r->insurer_name));
            }
        }
    }

    /** Lo que ya se completó de la misma empresa (mismo RUC) en otra ficha se propone otra vez. */
    private function recall(): void
    {
        $rucs = array_filter(['emp' => $this->employerRuc, 'loc' => $this->known['loc_ruc']['v'] ?? null]);
        foreach ($rucs as $p => $ruc) {
            foreach (DB::select('select data_enc from event_sat_sheets where employer_ruc = ? and deleted_at is null and event_id <> ? order by updated_at desc limit 5', [$ruc, $this->event->id]) as $r) {
                $old = self::open($r->data_enc);
                foreach (self::REMEMBER as $k) {
                    // Lo confirmado antes en una ficha vale más que lo deducido del rubro.
                    if (isset($old["emp_{$k}"]) && ! ($this->known["{$p}_{$k}"]['hard'] ?? false) && ! isset($this->known["{$p}_{$k}"]['again'])) {
                        $this->known["{$p}_{$k}"] = ['v' => $old["emp_{$k}"], 'hard' => false, 'again' => true];
                    }
                }
            }
        }
    }

    // ─────────────── Lectura ───────────────

    /** El código que da el sistema ya no está en la lista de esta versión: se elige a mano. */
    private function stale(string $key, ?array $f = null): bool
    {
        $f ??= $this->set->fields($this->form)[$key] ?? null;

        return ($f['type'] ?? null) === 'code' && isset($this->known[$key]) && ! $this->set->find($f['table'], (string) $this->known[$key]['v']);
    }

    /** Valor vigente del campo y de dónde sale. @return array{0: mixed, 1: string} */
    private function value(string $key): array
    {
        $k = $this->known[$key] ?? null;
        if ($k && $k['hard'] && ! $this->stale($key)) {
            return [$k['v'], 'system'];
        }
        if (array_key_exists($key, $this->saved)) {
            return [$this->saved[$key], 'saved'];
        }

        return $k ? [$k['v'], 'suggested'] : [null, 'empty'];
    }

    private function applies(array $f): bool
    {
        if (isset($f['parent'])) {
            return $this->set->hasChildren($f['table'], $this->code($f['parent']));
        }

        return match ($f['only'] ?? null) {
            'elsewhere' => $this->value('elsewhere')[0] === true,
            'foreign' => ! in_array($this->code('doc_type'), [null, '1'], true),
            'eps' => $this->code('health_insurance') === '2',
            'sctr' => $this->value('has_sctr')[0] === true,
            'ended' => $this->value('ended_on')[0] !== null,
            default => true,
        };
    }

    private function code(string $key): ?string
    {
        $v = $this->value($key)[0];

        return $v === null ? null : (string) $v;
    }

    private function text(array $f, mixed $v): ?string
    {
        return match (true) {
            $v === null => null,
            $f['type'] === 'code' => $this->set->label($f['table'], (string) $v),
            $f['type'] === 'bool' => $v ? 'Sí' : 'No',
            $f['type'] === 'date' => Carbon::parse($v)->format('d/m/Y'),
            $f['type'] === 'money' => 'S/ '.number_format((float) $v, 2),
            default => (string) $v,
        };
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $missing = [];
        $sections = [];
        $tables = [];
        if ($this->form !== 2 && ! $this->person) {
            $missing[] = ['n' => null, 'key' => null, 'label' => $this->form === 4 ? 'La persona enferma' : 'La persona accidentada', 'section' => 'Personas del evento',
                'home' => ['label' => 'Personas del evento', 'href' => '/m/acc?t=event_people&f[event_id]='.$this->event->id]];
        }
        foreach ($this->set->sections($this->form) as $s) {
            $fields = [];
            foreach ($s['fields'] as $f) {
                $private = $f['private'] ?? false;
                $center = $f['center'] ?? false;
                $applies = $this->applies($f);
                [$v, $origin] = $private || ! $applies ? [null, 'empty'] : $this->value($f['key']);
                // Una opción que esta versión ya no tiene se vuelve a elegir.
                if ($f['type'] === 'code' && $v !== null && ! $this->set->find($f['table'], (string) $v)) {
                    [$v, $origin] = [null, 'empty'];
                }
                $required = ! ($f['optional'] ?? false) && ! $center;
                if (isset($f['table'])) {
                    $tables[$f['table']] = $this->set->options($f['table']);
                }
                $fields[] = ['n' => $f['n'], 'key' => $f['key'], 'label' => $f['label'], 'type' => $f['type'], 'table' => $f['table'] ?? null, 'parent' => $f['parent'] ?? null, 'max' => $f['max'] ?? null,
                    'value' => $v, 'text' => $this->text($f, $v), 'origin' => $origin, 'applies' => $applies, 'required' => $required, 'center' => $center, 'private' => $private,
                    'home' => $this->homes[$f['key']] ?? null];
                if ($required && $applies && $v === null) {
                    $missing[] = ['n' => $f['n'] ?: null, 'key' => $f['key'], 'label' => $f['label'], 'section' => $s['title'], 'home' => $this->homes[$f['key']] ?? null];
                }
            }
            $sections[] = ['title' => $s['title'], 'fields' => $fields];
        }

        return [
            'event' => ['id' => $this->event->id, 'code' => $this->event->code, 'event_type' => $this->event->event_type, 'status' => $this->event->status],
            'form' => ['number' => $this->form, 'title' => $this->set->title($this->form), 'presented_by' => $this->set->presentedBy($this->form), 'norm' => $this->set->norm, 'version' => $this->set->number],
            'editable' => $this->editable(),
            'people' => array_map(fn ($p) => ['id' => $p->id, 'name' => $p->name, 'is_fatal' => (bool) $p->is_fatal], $this->people),
            'person_id' => $this->person?->id,
            'sections' => $sections,
            'missing' => $missing,
            'tables' => $tables,
            'notification' => $this->notification,
        ];
    }

    // ─────────────── Guardado ───────────────

    /**
     * Guarda lo completado en la ficha; null borra lo escrito y vuelve a la propuesta del sistema.
     *
     * @param array<string, mixed> $values
     * @return list<string> campos que cambiaron
     */
    public function save(array $values, string $userId): array
    {
        if (! $this->editable()) {
            throw ApiProblem::invalidTransition('El evento está cerrado o descartado: su ficha no se cambia.');
        }
        if ($this->form !== 2 && ! $this->person) {
            $this->fail('person', 'Primero registra a la persona en el evento.');
        }
        $fields = $this->set->fields($this->form);
        $new = $this->saved;
        foreach ($values as $key => $v) {
            $f = $fields[$key] ?? null;
            if (! $f) {
                $this->fail((string) $key, 'Ese campo no es de este formulario.');
            }
            if ($f['private'] ?? false) {
                $this->fail($key, 'Este dato lo llena el centro médico: el sistema no guarda diagnósticos en el evento.');
            }
            if (($this->known[$key]['hard'] ?? false) && ! $this->stale($key, $f)) {
                $this->fail($key, 'Este dato ya está en el sistema: corrígelo en «'.($this->homes[$key]['label'] ?? 'Datos del evento').'».');
            }
            if ($v === null || (is_string($v) && trim($v) === '')) {
                unset($new[$key]);

                continue;
            }
            $new[$key] = $this->clean($f, $v);
        }
        $before = $this->saved;
        $this->saved = $new;
        // Un subgrupo solo vale dentro de su grupo: al cambiar el grupo se quita el que ya no corresponde.
        foreach ($fields as $key => $f) {
            if (isset($f['parent'], $this->saved[$key]) && ($this->set->find($f['table'], (string) $this->saved[$key])['p'] ?? null) !== $this->code($f['parent'])) {
                if (array_key_exists($key, $values) && $values[$key] !== null && ($before[$key] ?? null) !== $values[$key]) {
                    $this->fail($key, 'Elige un subgrupo del grupo indicado.');
                }
                unset($this->saved[$key]);
            }
        }
        $changed = array_values(array_filter(array_unique([...array_keys($before), ...array_keys($this->saved)]), fn ($k) => ($before[$k] ?? null) !== ($this->saved[$k] ?? null)));
        if ($changed === []) {
            return [];
        }
        $ruc = isset($this->known['emp_ruc']) && $this->known['emp_ruc']['hard'] ? $this->employerRuc : ($this->saved['emp_ruc'] ?? $this->employerRuc);
        $enc = FieldCipher::encrypt((string) json_encode($this->saved, JSON_UNESCAPED_UNICODE));
        DB::insert(
            "insert into event_sat_sheets (company_id, event_id, event_person_id, form_number, employer_ruc, data_enc, created_by, updated_by) values (?, ?, ?, ?, ?, ?, ?, ?)
             on conflict (company_id, event_id, coalesce(event_person_id, '00000000-0000-0000-0000-000000000000'::uuid)) where deleted_at is null
             do update set form_number = excluded.form_number, employer_ruc = excluded.employer_ruc, data_enc = excluded.data_enc, updated_by = excluded.updated_by, updated_at = now()",
            [$this->event->company_id, $this->event->id, $this->person?->id, $this->form, $ruc, $enc, $userId, $userId]);

        return $changed;
    }

    private function clean(array $f, mixed $v): mixed
    {
        $key = $f['key'];
        if (! is_scalar($v)) {
            $this->fail($key, 'Revisa este dato.');
        }
        if ($f['type'] === 'bool') {
            return is_bool($v) ? $v : $this->fail($key, 'Responde sí o no.');
        }
        $s = trim((string) $v);
        switch ($f['type']) {
            case 'code':
                return $this->set->find($f['table'], $s) ? $s : $this->fail($key, 'Elige una opción de la lista.');
            case 'int':
                return ctype_digit($s) && strlen($s) <= 6 ? (int) $s : $this->fail($key, 'Escribe un número entero.');
            case 'money':
                return is_numeric($s) && (float) $s >= 0 && (float) $s < 1e12 ? round((float) $s, 2) : $this->fail($key, 'Escribe un monto en soles, desde 0.');
            case 'date':
                $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $s);

                return $d && $d->format('Y-m-d') === $s ? $s : $this->fail($key, 'Escribe una fecha válida.');
            case 'time':
                return preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $s) ? $s : $this->fail($key, 'Escribe una hora válida.');
        }
        $max = $f['max'] ?? ($f['type'] === 'area' ? 2000 : 300);
        if (mb_strlen($s) > $max) {
            $this->fail($key, "Usa hasta {$max} caracteres.");
        }
        if (str_ends_with($key, '_ruc') && ! preg_match('/^(10|15|17|20)\d{9}$/', $s)) {
            $this->fail($key, 'El RUC tiene 11 números y empieza en 10, 15, 17 o 20.');
        }
        if (Sensitive::has($s)) {
            $this->fail($key, 'No escribas diagnósticos ni datos de salud: esa parte la llena el centro médico.');
        }

        return $s;
    }

    private function fail(string $field, string $message): never
    {
        throw new ApiProblem(422, 'validation_failed', 'Revisa la ficha', $message, ['errors' => [$field => [$message]]]);
    }
}
