<?php

// Cambios de estado automáticos de la revisión diaria: sede temporal cerrada al pasar su fecha de fin (M-TEN RN-TEN-07 / §9)
// y acuerdo del comité vencido al pasar su fecha (M-COM §9).

use App\Modules\NOT\SstAlerts;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
});

it('cierra la sede temporal vencida y marca vencido el acuerdo que pasó su fecha', function () {
    $temp = DB::selectOne("insert into sites (company_id, code, name, is_temporary, starts_on, ends_on, status)
                           values (?, 'TMP-V'||floor(random()*1e6)::text, 'Obra temporal vencida', true, current_date - 30, current_date - 1, 'active') returning id", [HUAYLAS_ID])->id;
    $live = DB::selectOne("insert into sites (company_id, code, name, is_temporary, starts_on, ends_on, status)
                           values (?, 'TMP-C'||floor(random()*1e6)::text, 'Obra temporal en curso', true, current_date - 30, current_date + 10, 'active') returning id", [HUAYLAS_ID])->id;
    $com = DB::selectOne("insert into committees (company_id, committee_type, name, period_start_on, period_end_on, status)
                          values (?, 'committee', 'Comité de prueba AS', current_date - 100, current_date + 600, 'active') returning id", [HUAYLAS_ID])->id;
    $meet = DB::selectOne('insert into committee_meetings (company_id, committee_id) values (?, ?) returning id', [HUAYLAS_ID, $com])->id;
    $agr = DB::selectOne("insert into meeting_agreements (company_id, meeting_id, number, description, status, due_on)
                          values (?, ?, 1, 'Instalar barandas', 'agreed', current_date - 2) returning id", [HUAYLAS_ID, $meet])->id;
    $other = DB::selectOne("insert into meeting_agreements (company_id, meeting_id, number, description, status, due_on)
                            values (?, ?, 2, 'Señalizar el almacén', 'in_progress', current_date + 5) returning id", [HUAYLAS_ID, $meet])->id;

    app(SstAlerts::class)->forCompany(DB::connection(), HUAYLAS_ID);

    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    expect(DB::selectOne('select status from sites where id = ?', [$temp])->status)->toBe('closed')
        ->and(DB::selectOne('select status from sites where id = ?', [$live])->status)->toBe('active')
        ->and(DB::selectOne('select status from meeting_agreements where id = ?', [$agr])->status)->toBe('overdue')
        ->and(DB::selectOne('select status from meeting_agreements where id = ?', [$other])->status)->toBe('in_progress');
});
