<?php

// ESC-EMO-05: importar la sábana de una clínica con sus propias columnas. Lo clínico va solo a la base médica, las filas malas no
// frenan a las demás y volver a cargar el mismo archivo no duplica nada.

use App\Core\Auth\Permissions;
use App\Core\Support\Xlsx;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
    DB::connection('medical')->beginTransaction();
    DB::select("select set_config('app.company_id', ?, false)", [AGRO_ID]);
    $uid = DB::selectOne('select id from users where email = ?', [ESENCIAL_EMAIL])->id;
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    DB::insert("insert into memberships (company_id, user_id, role_id, status, accepted_at) values (?, ?, (select id from roles where account_id is null and code = 'occupational_doctor'), 'active', now())", [HUAYLAS_ID, $uid]);
    DB::select("select set_config('app.company_id', '', false)");
});

afterEach(fn () => DB::connection('medical')->rollBack());

function emoSheet(array $rows): UploadedFile
{
    return UploadedFile::fake()->createWithContent('clinica.xlsx', Xlsx::build('Resultados', [['Clínica Andina S.A.'], ['Resultados de julio'],
        ['N°', 'DNI', 'Trabajador', 'Tipo de EMO', 'Fecha Examen', 'Aptitud', 'Restricciones', 'Audiometría'], ...$rows], 3));
}

it('importa los resultados de la clínica, informa las filas malas y no duplica al repetir', function () {
    $sst = authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);
    $ids = [];
    foreach (['07171717' => 'Rosa', '72727272' => 'Luis'] as $dni => $n) {
        $ids[$n] = $this->postJson('/api/v1/records/TRB/workers', ['document_number' => (string) $dni, 'first_name' => $n, 'paternal_last_name' => 'Clínica'], $sst)->assertCreated()->json('data.id');
    }
    $on = now()->subDays(3)->format('d/m/Y');
    $file = fn () => emoSheet([
        ['1', '7171717', 'Rosa', 'Periódico', $on, 'APTO', '', 'Normal'],   // Excel quitó el cero del DNI
        ['2', '72727272', 'Luis', 'Examen periódico', $on, 'Apto con restricciones', 'No levantar más de 10 kg', 'Hipoacusia leve'],
        ['3', '99999999', 'Nadie', 'Periódico', $on, 'Apto', '', ''],
        ['4', '72727272', 'Luis', 'Periódico', 'ayer', 'Quizá', '', ''],
    ]);
    $doc = authHeaders(tokenFor(ESENCIAL_EMAIL), HUAYLAS_ID);
    $this->post('/api/v1/emo/results/import/preview', ['file' => $file()], $doc)->assertStatus(401);
    $m = $doc + ['X-Medical-Reauth' => medReauth('/api/v1/emo/reauth', $doc, ESENCIAL_EMAIL)->assertOk()->json('data.reauth_id')];

    // Reconoce las columnas de la clínica y revisa sin guardar.
    $p = $this->post('/api/v1/emo/results/import/preview', ['file' => $file()], $m)->assertOk()->json('data');
    expect($p['map'])->toMatchArray(['document' => 1, 'exam_type' => 3, 'exam_on' => 4, 'fitness' => 5, 'work_restrictions' => 6])
        ->and([$p['total'], $p['valid'], $p['with_errors'], $p['already']])->toBe([4, 2, 2, 0])
        ->and($p['rows'][2]['errors'])->toBe(['No hay un trabajador con ese documento.'])
        ->and($p['rows'][3]['errors'])->toHaveCount(2);

    $r = $this->post('/api/v1/emo/results/import', ['file' => $file(), 'map' => $p['map'], 'results' => [7]], $m)->assertCreated()->json('data');
    expect([$r['imported'], $r['already'], $r['failed']])->toBe([2, 0, 2]);

    // A la base principal pasa solo la aptitud; el resultado de la audiometría no.
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    $fit = DB::selectOne('select status, work_restrictions, valid_until from fitness_status where worker_id = ? and is_current', [$ids['Luis']]);
    expect($fit->status)->toBe('fit_with_restrictions')->and($fit->work_restrictions)->toBe('No levantar más de 10 kg')->and($fit->valid_until)->not->toBeNull();
    $b = DB::selectOne('select b.*, (select string_agg(coalesce(payload::text, \'\') || coalesce(errors::text, \'\'), \' \') from bulk_import_rows where bulk_import_id = b.id) as rows from bulk_imports b where id = ?', [$r['import_id']]);
    expect($b->file_id)->toBeNull()->and([(int) $b->ok_rows, (int) $b->error_rows])->toBe([2, 2])->and($b->options)->toContain('clinica.xlsx')
        ->and($b->rows.$b->options)->not->toContain('Hipoacusia')->not->toContain('restriccion')->not->toContain('72727272');
    DB::select("select set_config('app.company_id', '', false)");
    $h = $this->getJson("/api/v1/emo/workers/{$ids['Luis']}/history", $m)->assertOk()->json('data.exams');
    expect($h)->toHaveCount(1)->and($h[0]['results'])->toBe([['exam' => 'Audiometría', 'result' => 'Hipoacusia leve']]);

    // El mismo archivo otra vez: nada se duplica.
    $again = $this->post('/api/v1/emo/results/import', ['file' => $file()], $m)->assertCreated()->json('data');
    expect([$again['imported'], $again['already'], $again['failed']])->toBe([0, 2, 2])
        ->and($this->getJson("/api/v1/emo/workers/{$ids['Luis']}/history", $m)->json('data.exams'))->toHaveCount(1);

    // El Jefe SST no importa resultados médicos.
    app('auth')->forgetGuards();
    Permissions::flush();
    $this->post('/api/v1/emo/results/import/preview', ['file' => $file()], $sst)->assertStatus(403);
    $this->post('/api/v1/emo/results/import', ['file' => $file()], $sst + ['X-Medical-Reauth' => $m['X-Medical-Reauth']])->assertStatus(403);
});
