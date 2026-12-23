<?php

namespace App\Modules\REC\Rules;

use App\Core\Support\LegalParams;
use App\Modules\FIR\SignatureService;
use App\Modules\NOT\Notify;
use Illuminate\Support\Facades\DB;

/**
 * EPP (docs/modulos/M-EPP.md §8) y COM · Comité SST (M-COM.md §8).
 * EPP:
 * - RN-EPP-01: vence (reponer) = fecha de entrega + vida útil del ítem.
 * - RN-EPP-03: la entrega descuenta stock de la sede; no se permite stock negativo.
 * - RN-EPP-07: una entrega no se edita; la devolución se registra como movimiento nuevo.
 * - RN-EPP-05: el EPP no tiene costo para el trabajador (no se registran descuentos).
 * COM:
 * - RN-COM-01: para activar el comité, titulares en número par y mitad por cada lado.
 * - RN-COM-08: sin quórum la sesión no adopta acuerdos.
 * - RN-COM-09: el acta firmada no se modifica; las sesiones se numeran correlativamente.
 */
class PpeCommitteeRules extends RecordRules
{
    public function prepare(string $op, array $res, array &$values, ?object $current, array &$extra): void
    {
        match ($res['table']) {
            'ppe_deliveries' => $this->delivery($op, $values, $current, $extra),
            'ppe_stock_movements' => $this->movement($op, $values, $current),
            'committees' => $this->committee($values, $current),
            'committee_meetings' => $this->meeting($op, $values, $current),
            'meeting_agreements' => $this->agreement($op, $values, $current),
            default => null,
        };
    }

    public function after(string $op, array $res, string $id, array $values, ?object $current): void
    {
        // M-EPP RN-EPP-08 / §10: el aviso «Stock bajo el mínimo» sale al ocurrir (una salida, baja o traslado que deja el
        // stock de la sede por debajo de min_stock), además de la revisión diaria.
        if ($res['table'] === 'ppe_stock_movements' && $op === 'create') {
            $m = DB::selectOne('select ppe_item_id, site_id, movement_type, quantity from ppe_stock_movements where id = ?', [$id]);
            if ($m && ! in_array($m->movement_type, ['in', 'return', 'adjustment'], true)) {
                self::lowStockAlert($m->ppe_item_id, $m->site_id, (float) $m->quantity, $id);
            }
        }
        if ($res['table'] !== 'ppe_deliveries') {
            return;
        }
        $d = DB::selectOne('select * from ppe_deliveries where id = ?', [$id]);
        if ($op === 'create') {
            // La entrega nueva repone las anteriores del mismo EPP que estaban «para reponer».
            DB::update("update ppe_deliveries set status = 'replaced', updated_at = now() where worker_id = ? and ppe_item_id = ? and id <> ? and status = 'due_for_replacement' and deleted_at is null",
                [$d->worker_id, $d->ppe_item_id, $id]);
            DB::update("update ppe_replacement_requests set status = 'attended', resolved_at = now(), resolved_by = ?, new_delivery_id = ? where worker_id = ? and ppe_item_id = ? and status = 'pending'",
                [(string) auth()->id(), $id, $d->worker_id, $d->ppe_item_id]);
            DB::insert(
                "insert into ppe_stock_movements (company_id, ppe_item_id, site_id, movement_type, quantity, size, moved_at, reference, ppe_delivery_id, created_by, updated_by)
                 values (?, ?, ?, 'out', ?, ?, coalesce(?, now()), 'Entrega al trabajador', ?, ?, ?)",
                [$d->company_id, $d->ppe_item_id, $d->site_id, $d->quantity, $d->size, $d->delivered_at, $id, (string) auth()->id(), (string) auth()->id()]
            );
            self::lowStockAlert($d->ppe_item_id, $d->site_id, (float) $d->quantity, $id);
        } elseif (($values['status'] ?? null) === 'returned' && $current->status !== 'returned') {
            DB::insert(
                "insert into ppe_stock_movements (company_id, ppe_item_id, site_id, movement_type, quantity, size, moved_at, reference, ppe_delivery_id, notes, created_by, updated_by)
                 values (?, ?, ?, 'return', ?, ?, now(), 'Devolución del trabajador', ?, ?, ?, ?)",
                [$d->company_id, $d->ppe_item_id, $d->site_id, $d->quantity, $d->size, $id, $d->return_condition, (string) auth()->id(), (string) auth()->id()]
            );
        }
    }

    /**
     * Avisa al Jefe SST que ve la sede cuando una salida deja el stock por debajo del mínimo. Solo en el momento en que
     * cruza el mínimo (antes estaba en el mínimo o más): las salidas siguientes no repiten el aviso.
     */
    private static function lowStockAlert(string $item, ?string $site, float $qty, string $ref): void
    {
        $i = DB::selectOne('select name, min_stock from ppe_items where id = ? and is_active and deleted_at is null', [$item]);
        if (! $i || $i->min_stock === null) {
            return;
        }
        $after = self::stock($item, $site);
        $min = (float) $i->min_stock;
        if ($after >= $min || $after + $qty < $min) {
            return;
        }
        $sede = $site ? (DB::selectOne('select name from sites where id = ?', [$site])?->name ?? 'la sede') : 'sin sede';
        Notify::users(Notify::roles(['sst_manager'], 'sites', $site), 'epp.low_stock', 'EPP', $item, 'Stock de EPP bajo',
            "El stock de «{$i->name}» quedó en ".rtrim(rtrim(number_format($after, 2, '.', ''), '0'), '.')." en {$sede}, por debajo del mínimo (".rtrim(rtrim(number_format($min, 2, '.', ''), '0'), '.').'). Repón.',
            '/m/epp?t=ppe_items&open='.$item, 'normal', 'epp.low_stock.now:'.$ref, null, true);
    }

    /** Stock de un ítem en una sede: entradas, devoluciones y ajustes menos salidas, bajas y traslados. */
    public static function stock(string $item, ?string $site): float
    {
        return (float) DB::selectOne(
            "select coalesce(sum(case when movement_type in ('in','return','adjustment') then quantity else -quantity end), 0) as s
               from ppe_stock_movements where ppe_item_id = ? and deleted_at is null and site_id is not distinct from ?",
            [$item, $site]
        )->s;
    }

    private function delivery(string $op, array &$values, ?object $current, array &$extra): void
    {
        if ($op === 'update') {
            $allowed = ['status', 'returned_at', 'return_condition'];
            if (array_diff(array_keys($values), $allowed) !== []) {
                $this->conflict('Una entrega de EPP no se edita. Si hubo un error, regístrala como devuelta y haz una nueva entrega.');
            }
            if (($values['status'] ?? null) === 'returned') {
                $values['returned_at'] ??= now()->toIso8601String();
            }

            return;
        }
        $item = DB::selectOne('select name, useful_life_days, is_active, requires_training, training_id from ppe_items where id = ?', [$values['ppe_item_id']]);
        if (! $item->is_active) {
            $this->fail('ppe_item_id', 'El EPP elegido está inactivo.');
        }
        $worker = DB::selectOne('select status, current_site_id from workers where id = ?', [$values['worker_id']]);
        if ($worker && $worker->status === 'terminated') {
            $this->fail('worker_id', 'El trabajador está cesado.');
        }
        $values['site_id'] ??= $worker?->current_site_id;
        $values['delivered_at'] ??= now()->toIso8601String();
        $values['quantity'] ??= 1;
        if (! isset($values['expires_on']) && $item->useful_life_days) {
            $values['expires_on'] = date('Y-m-d', strtotime(substr($values['delivered_at'], 0, 10).' +'.(int) $item->useful_life_days.' days'));
        }
        // RN-EPP-02: sin la firma del trabajador la entrega queda «pendiente de firma» y no cuenta como entregada.
        $values['status'] = ! empty($values['signature_id']) ? 'delivered' : 'pending_signature';
        $extra['delivered_by'] = ['?', [(string) auth()->id()]];
        // RN-EPP-06: el EPP que exige capacitación de uso se entrega a quien la tiene vigente.
        if ($item->requires_training && $item->training_id && ! DB::selectOne(
            "select 1 as ok from training_certificates where worker_id = ? and training_id = ? and status = 'validated' and deleted_at is null and (expires_on is null or expires_on >= current_date)",
            [$values['worker_id'], $item->training_id])) {
            $t = DB::selectOne('select title from trainings where id = ?', [$item->training_id])?->title ?? 'de uso';
            $this->fail('worker_id', "«{$item->name}» exige la capacitación «{$t}» vigente y el trabajador no la tiene.");
        }
        // RN-EPP-03: no hay stock negativo salvo que allow_negative_stock esté activo (entonces se alerta). Dos entregas a la vez
        // del mismo EPP en la sede esperan su turno: la segunda ya cuenta la salida de la primera.
        $this->lockSeries('ppe_stock:'.$values['ppe_item_id'].':'.($values['site_id'] ?? ''));
        $stock = self::stock($values['ppe_item_id'], $values['site_id']);
        if ($stock < (float) $values['quantity']) {
            if (! LegalParams::flag('allow_negative_stock', false)) {
                $this->fail('quantity', "No hay stock suficiente de «{$item->name}» en la sede (quedan {$stock}). Registra primero el ingreso en «Stock».");
            }
            Notify::users(Notify::roles(['sst_manager', 'sst_supervisor'], 'sites', $values['site_id'] ?? null), 'epp.negative_stock', 'EPP', $values['ppe_item_id'], 'Stock de EPP en negativo',
                "Se entregó «{$item->name}» sin stock suficiente en la sede (quedaban {$stock}).", '/m/epp?t=ppe_stock_movements', 'high', 'epp.negative:'.$values['ppe_item_id'].':'.date('Y-m-d'));
        }
    }

    private function movement(string $op, array &$values, ?object $current): void
    {
        if ($op === 'update') {
            $this->conflict('Los movimientos de stock no se editan: registra un ajuste.');
        }
        if (($values['quantity'] ?? 0) <= 0) {
            $this->fail('quantity', 'La cantidad debe ser mayor que cero.');
        }
        $values['moved_at'] ??= now()->toIso8601String();
        $this->lockSeries('ppe_stock:'.($values['ppe_item_id'] ?? '').':'.($values['site_id'] ?? ''));
        if (in_array($values['movement_type'] ?? '', ['out', 'disposal', 'transfer'], true)
            && self::stock($values['ppe_item_id'], $values['site_id'] ?? null) < (float) $values['quantity']) {
            $this->fail('quantity', 'No hay stock suficiente para esa salida.');
        }
        unset($values['unit_cost_charged']);
    }

    private function committee(array &$values, ?object $current): void
    {
        // M-COM §9: en conformación → instalado (con la composición completa) → activo → vencido (automático al terminar el mandato).
        $to = $values['status'] ?? null;
        if (! $current || ! $to || $to === $current->status) {
            return;
        }
        if ($to === 'active' && $current->status !== 'installed') {
            $this->fail('status', 'El comité se activa después de instalarse (con su acta de instalación).');
        }
        if ($to === 'installed' && $current->status !== 'forming') {
            $this->fail('status', 'Solo se instala un comité en conformación.');
        }
        if ($to !== 'installed') {
            return;
        }
        $rows = DB::select("select representation, count(*) as n from committee_members where committee_id = ? and member_type = 'titular' and status = 'active' and deleted_at is null group by representation", [$current->id]);
        $by = array_column(array_map(fn ($r) => (array) $r, $rows), 'n', 'representation');
        $type = $this->value($values, $current, 'committee_type');
        if ($type === 'supervisor') {
            if (($by['supervisor'] ?? 0) + ($by['workers'] ?? 0) < 1) {
                $this->fail('status', 'Registra al Supervisor SST elegido antes de instalarlo.');
            }

            return;
        }
        $emp = (int) ($by['employer'] ?? 0);
        $wrk = (int) ($by['workers'] ?? 0);
        if ($emp + $wrk === 0 || ($emp + $wrk) % 2 !== 0 || $emp !== $wrk) {
            $this->fail('status', "Para instalar el comité, los titulares deben ser pares y mitad por cada lado (hoy: {$emp} del empleador y {$wrk} de los trabajadores).");
        }
        // RN-COM-01: entre el mínimo y el máximo de titulares (D.S. 005-2012-TR art. 43; parámetros a confirmar).
        [$min, $max] = [(int) LegalParams::number('committee_min_members', 4), (int) LegalParams::number('committee_max_members', 12)];
        if ($emp + $wrk < $min || $emp + $wrk > $max) {
            $this->fail('status', "El comité tiene entre {$min} y {$max} miembros titulares (hoy: ".($emp + $wrk).').');
        }
        // RN-COM-01: «según trabajadores activos». Si la plataforma cargó la escala (committee_members_scale, a confirmar), el
        // tramo de trabajadores activos fija el número de titulares; sin escala, solo rige el mínimo y el máximo.
        if (($need = self::scaleMembers()) && $need[0] !== $emp + $wrk) {
            $this->fail('status', "Con {$need[1]} trabajadores activos, la escala pide {$need[0]} miembros titulares (hoy: ".($emp + $wrk).').');
        }
        $values['installation_on'] ??= date('Y-m-d');
    }

    /**
     * Tramo de la escala committee_members_scale (JSON [{"desde": n, "hasta": n|null, "miembros": n}], parámetro de la plataforma)
     * que corresponde a los trabajadores activos. @return array{0: int, 1: int}|null [miembros, trabajadores]
     */
    public static function scaleMembers(): ?array
    {
        $scale = json_decode(LegalParams::text('committee_members_scale', ''), true);
        if (! is_array($scale) || ! array_is_list($scale)) {
            return null;
        }
        $workers = (int) DB::selectOne("select count(*) as n from workers where deleted_at is null and status = 'active'")->n;
        foreach ($scale as $r) {
            $from = $r['desde'] ?? null;
            $to = $r['hasta'] ?? null;
            $members = $r['miembros'] ?? null;
            if (is_numeric($from) && is_numeric($members) && $workers >= (int) $from && ($to === null || $to === '' || (is_numeric($to) && $workers <= (int) $to))) {
                return [(int) $members, $workers];
            }
        }

        return null;
    }

    private function meeting(string $op, array &$values, ?object $current): void
    {
        if ($op === 'create' && ! isset($values['number'])) {
            $this->lockSeries('committee_meetings:'.$values['committee_id']);
            $values['number'] = (int) DB::selectOne('select coalesce(max(number), 0) + 1 as n from committee_meetings where committee_id = ?', [$values['committee_id']])->n;
        }
        if ($current && $current->status === 'minutes_signed' && $values !== []) {
            $this->invalidTransition('El acta está firmada: la sesión no se modifica.');
        }
        $to = $values['status'] ?? null;
        if ($current && $to && $to !== $current->status) {
            $flow = ['scheduled' => ['held', 'cancelled'], 'held' => ['minutes_draft', 'minutes_signed'], 'minutes_draft' => ['minutes_signed', 'held'], 'cancelled' => []];
            if (! in_array($to, $flow[$current->status] ?? [], true)) {
                $this->fail('status', $current->status === 'scheduled' ? 'Primero marca la sesión como realizada.' : 'Ese cambio de estado no está permitido.');
            }
            if ($to === 'minutes_signed' && ! $this->value($values, $current, 'minutes_html') && ! $this->value($values, $current, 'minutes_file_id')) {
                $this->fail('minutes_html', 'Escribe el acta o adjunta el acta firmada antes de marcarla como firmada.');
            }
            // M-COM §8.2 paso 4: los asistentes firman el acta. Vale la firma en el sistema (sin pedidos pendientes) o el acta escaneada.
            if ($to === 'minutes_signed' && ! $this->value($values, $current, 'minutes_file_id')) {
                $s = DB::selectOne("select (select count(*) from signatures where subject_type = 'committee_meetings' and subject_id = ? and ".SignatureService::valid('signatures').") as done,
                    (select count(*) from signature_requests where subject_type = 'committee_meetings' and subject_id = ? and status = 'pending' and deleted_at is null) as pending", [$current->id, $current->id]);
                if ((int) $s->done === 0) {
                    $this->fail('minutes_file_id', 'El acta todavía no tiene firmas. Pide la firma a los asistentes o adjunta el acta firmada y escaneada.');
                }
                if ((int) $s->pending > 0) {
                    $this->fail('minutes_file_id', "Faltan {$s->pending} firma(s) de los asistentes. Espera a que firmen o adjunta el acta firmada y escaneada.");
                }
            }
        }
        if (in_array($values['status'] ?? null, ['held', 'minutes_draft', 'minutes_signed'], true)) {
            $values['held_at'] = $this->value($values, $current, 'held_at') ?? now()->toIso8601String();
        }
    }

    private function agreement(string $op, array &$values, ?object $current): void
    {
        $m = DB::selectOne('select status, quorum_reached from committee_meetings where id = ?', [$this->value($values, $current, 'meeting_id')]);
        if ($op === 'create') {
            if (! in_array($m?->status, ['held', 'minutes_draft'], true)) {
                $this->invalidTransition('Los acuerdos se registran en una sesión realizada cuya acta aún no está firmada.');
            }
            if (! $m->quorum_reached) {
                $this->fail('meeting_id', 'La sesión no tuvo quórum: no se adoptan acuerdos.');
            }
            if (! isset($values['number'])) {
                $this->lockSeries('meeting_agreements:'.$values['meeting_id']);
            }
            $values['number'] ??= (int) DB::selectOne('select coalesce(max(number), 0) + 1 as n from meeting_agreements where meeting_id = ?', [$values['meeting_id']])->n;
        }
        if (($values['status'] ?? null) === 'fulfilled') {
            $values['fulfilled_at'] = $this->value($values, $current, 'fulfilled_at') ?? now()->toIso8601String();
        }
    }
}
