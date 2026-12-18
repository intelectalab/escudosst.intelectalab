<?php

// docs/04 §6 y docs/10 §9: los archivos de los documentos publicados quedan con su fecha de conservación (plazo de la
// categoría); el vencido se borra solo si el plazo está confirmado, y nunca se toca uno vigente.

use App\Core\Support\FileRetention;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    DB::select("select set_config('app.company_id', ?, false)", [ANDINAS_ID]);
});

afterEach(function () {
    DB::select("select set_config('app.company_id', '', false)");
});

/** Documento con una versión en el estado dado (obsoleta desde $obsoleted, si se indica) y su archivo guardado. */
function frDocument(string $status, ?string $obsoleted = null): array
{
    Storage::disk('local')->put($key = 'fr/'.uniqid().'.pdf', '%PDF-1.4 prueba');
    $file = DB::selectOne("insert into files (company_id, bucket, object_key, original_name, mime_type, size_bytes, status)
                           values (?, 'local', ?, 'registro.pdf', 'application/pdf', 15, 'available') returning id", [ANDINAS_ID, $key])->id;
    $cat = DB::selectOne("insert into document_categories (company_id, code, name, retention_param_key) values (?, ?, 'Registro FR', 'fr_test_years') returning id",
        [ANDINAS_ID, 'FR-'.random_int(1000, 999999)])->id;
    $doc = DB::selectOne("insert into documents (company_id, category_id, code, title, status) values (?, ?, ?, 'Registro FR', 'active') returning id",
        [ANDINAS_ID, $cat, 'FR-'.random_int(1000, 999999)])->id;
    DB::insert("insert into document_versions (company_id, document_id, version_number, version_label, change_summary, status, file_id, obsoleted_at, approved_at)
                values (?, ?, 1, 'v1', 'Primera', ?, ?, ?, case when ? = 'draft' then null else now() end)", [ANDINAS_ID, $doc, $status, $file, $obsoleted, $status]);

    return ['file' => $file, 'key' => $key];
}

function frParam(string $years, bool $toConfirm): void
{
    DB::insert("insert into legal_parameters (company_id, key, value, value_type, description, valid_from, to_confirm)
                values (?, 'fr_test_years', ?, 'integer', 'Plazo de prueba', '2000-01-01', ?)", [ANDINAS_ID, $years, $toConfirm]);
}

function frFile(string $id): object
{
    return DB::selectOne('select status, retention_until::text as until, original_name from files where id = ?', [$id]);
}

it('fecha la conservación de los archivos publicados y no la de un borrador', function () {
    frParam('10', true);
    $vigente = frDocument('current');
    $borrador = frDocument('draft');

    $out = app(FileRetention::class)->run(false, ANDINAS_ID);

    expect(frFile($vigente['file'])->until)->toBe(now('America/Lima')->addYears(10)->toDateString())
        ->and(frFile($borrador['file'])->until)->toBeNull()
        ->and($out['dated'])->toBeGreaterThanOrEqual(1)
        ->and(DB::selectOne("select count(*) as n from audit_logs where company_id = ? and action = 'files_retention'", [ANDINAS_ID])->n)->toBeGreaterThan(0);
});

it('con el plazo «a confirmar» conserva el archivo vencido', function () {
    frParam('1', true);
    $viejo = frDocument('obsolete', '2020-01-01');

    $out = app(FileRetention::class)->run(false, ANDINAS_ID);

    expect(frFile($viejo['file'])->status)->toBe('available')
        ->and(Storage::disk('local')->exists($viejo['key']))->toBeTrue()
        ->and($out['waiting_confirmation'])->toBeGreaterThanOrEqual(1)
        ->and($out['deleted'])->toBe(0);
});

it('con el plazo confirmado borra el vencido y conserva el que sigue en plazo', function () {
    frParam('1', false);
    $viejo = frDocument('obsolete', '2020-01-01');
    $nuevo = frDocument('current');

    app(FileRetention::class)->run(false, ANDINAS_ID);

    expect(frFile($viejo['file'])->status)->toBe('deleted')
        ->and(frFile($viejo['file'])->original_name)->toBeNull()
        ->and(Storage::disk('local')->exists($viejo['key']))->toBeFalse()
        ->and(frFile($nuevo['file'])->status)->toBe('available')
        ->and(Storage::disk('local')->exists($nuevo['key']))->toBeTrue();
});

it('la fecha de conservación solo se alarga: un plazo menor no la acorta', function () {
    frParam('10', true);
    $doc = frDocument('current');
    app(FileRetention::class)->run(false, ANDINAS_ID);
    $antes = frFile($doc['file'])->until;

    DB::update("update legal_parameters set value = '2' where company_id = ? and key = 'fr_test_years'", [ANDINAS_ID]);
    app(FileRetention::class)->run(false, ANDINAS_ID);

    expect(frFile($doc['file'])->until)->toBe($antes);
});
