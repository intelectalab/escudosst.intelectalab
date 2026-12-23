<?php

// Código automático al crear, exportación con el código e importación desde Excel con plantilla (REC/RecordImport).

use App\Modules\REC\RecordImport;
use App\Modules\REC\Registry;
use App\Modules\TRB\SheetReader;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
});

function impH(): array
{
    return authHeaders(tokenFor(PROFESIONAL_EMAIL), ANDINAS_ID);
}

function impFile(array $rows): UploadedFile
{
    $lines = array_map(fn ($r) => implode(';', array_map(fn ($c) => '"'.str_replace('"', '""', (string) $c).'"', $r)), $rows);

    return UploadedFile::fake()->createWithContent('datos.csv', implode("\n", $lines));
}

it('genera el código si se deja vacío, respeta el propio y lo envía en la lista', function () {
    $h = impH();
    $a = $this->postJson('/api/v1/records/TEN/sites', ['name' => 'Sin código A'], $h)->assertCreated()->json('data.code');
    $b = $this->postJson('/api/v1/records/TEN/sites', ['name' => 'Sin código B', 'code' => ''], $h)->assertCreated()->json('data.code');
    $c = $this->postJson('/api/v1/records/TEN/sites', ['name' => 'Con código', 'code' => 'MI-SEDE'], $h)->assertCreated()->json('data.code');
    expect($a)->toMatch('/^SEDE-\d{3}$/')->and($b)->toBe(sprintf('SEDE-%03d', (int) substr($a, 5) + 1))->and($c)->toBe('MI-SEDE');

    $codes = collect($this->getJson('/api/v1/records/TEN/sites?per_page=100', $h)->json('data'))->pluck('code');
    expect($codes)->toContain($a, 'MI-SEDE');
    // Un equipo muestra su código en la lista aunque la columna no fuera visible antes.
    $f = collect(collect($this->getJson('/api/v1/records/TEN', $h)->json('resources'))->firstWhere('table', 'sites')['fields'])->firstWhere('name', 'code');
    expect($f)->toMatchArray(['auto' => true])->and($f)->not->toHaveKey('required');
});

it('entrega una plantilla que el propio lector entiende', function () {
    $r = $this->get('/api/v1/records/TEN/areas/import/template', impH())->assertOk();
    $path = tempnam(sys_get_temp_dir(), 'pl');
    file_put_contents($path, $r->getContent());
    $rows = SheetReader::read($path, 'plantilla.xlsx');
    expect($rows[3])->toContain('Sede *', 'Código', 'Nombre *', 'Área superior');
    $zip = new ZipArchive;
    $zip->open($path);
    $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
    expect($sheet)->toContain('<dataValidations')->and($zip->getFromName('xl/worksheets/sheet3.xml'))->toContain('Área superior')
        ->and($zip->getFromName('xl/worksheets/sheet2.xml'))->toContain('¿Obligatorio?')
        ->and(strpos($sheet, '<autoFilter'))->toBeLessThan(strpos($sheet, '<mergeCells'));
    $zip->close();
});

it('la plantilla de cada lista permitida se genera', function () {
    $h = impH();
    $n = 0;
    foreach ((new ReflectionClass(RecordImport::class))->getConstant('TABLES') as $table => $cfg) {
        $res = Registry::data()['resources'][$table];
        foreach (array_merge(...$cfg['keys'], ...[$cfg['skip'] ?? []]) as $c) {
            expect(Registry::field($res, $c))->not->toBeNull("{$table}.{$c}");
        }
        $r = $this->get("/api/v1/records/{$res['module']}/{$table}/import/template", $h);
        expect(in_array($r->status(), [200, 403], true))->toBeTrue("{$table}: {$r->status()} {$r->getContent()}");
        $n += $r->status() === 200 ? 1 : 0;
    }
    expect($n)->toBeGreaterThan(15);
});

it('revisa sin guardar y luego importa: nuevas, existentes, sin cambios y con error', function () {
    $h = impH();
    $this->postJson('/api/v1/records/TEN/sites', ['code' => 'IMP-1', 'name' => 'Planta uno', 'address' => 'Av. Uno'], $h)->assertCreated();
    $this->postJson('/api/v1/records/TEN/sites', ['code' => 'IMP-2', 'name' => 'Planta dos'], $h)->assertCreated();
    $before = DB::table('sites')->count();
    $rows = [
        ['Plantilla'],
        ['Código', 'Nombre *', 'Tipo de sede', 'Dirección', 'Temporal', 'Fecha de inicio'],
        ['IMP-1', 'Planta uno', '', 'Av. Nueva 123', '', ''],       // existe, cambia
        ['imp-2', 'Planta dos', '', '', '', ''],                      // existe, sin cambios
        ['', 'Obra norte', '', 'Jr. Norte', 'Sí', '15/01/2027'],     // nueva, código automático
        ['IMP-9', '', '', '', '', ''],                               // falta el nombre
        ['IMP-8', 'Mala', 'Castillo', '', '', ''],                    // opción que no existe
        ['IMP-7', 'Temporal sin fecha', '', '', 'Sí', ''],           // regla del módulo
        ['', 'Obra norte', '', '', '', ''],                           // repetida en el archivo
    ];
    $p = $this->post('/api/v1/records/TEN/sites/import/preview', ['file' => impFile($rows)], $h)->assertOk()->json('data');
    expect(collect($p)->only(['total', 'new', 'existing', 'unchanged', 'with_errors'])->all())
        ->toBe(['total' => 7, 'new' => 1, 'existing' => 1, 'unchanged' => 1, 'with_errors' => 4])
        ->and(DB::table('sites')->count())->toBe($before);
    $err = collect($p['rows'])->where('action', 'error')->pluck('errors', 'row');
    expect($err[6][0])->toBe('Falta «Nombre».')->and($err[7][0])->toContain('«Castillo» no es una opción')
        ->and($err[8][0])->toContain('necesita fecha de inicio')->and($err[9][0])->toContain('igual a la fila 5')
        ->and($p['rows'][0]['changes'][0])->toBe(['field' => 'Dirección', 'from' => 'Av. Uno', 'to' => 'Av. Nueva 123']);

    // Dejar lo existente como está.
    $r = $this->post('/api/v1/records/TEN/sites/import', ['file' => impFile($rows), 'existing' => 'skip'], $h)->assertOk()->json('data');
    expect([$r['created'], $r['updated'], $r['skipped'], $r['unchanged'], $r['failed']])->toBe([1, 0, 1, 1, 4])
        ->and(DB::table('sites')->where('code', 'IMP-1')->value('address'))->toBe('Av. Uno');
    // La misma plantilla otra vez, ahora actualizando: no duplica la obra creada.
    $r = $this->post('/api/v1/records/TEN/sites/import', ['file' => impFile($rows), 'existing' => 'update'], $h)->assertOk()->json('data');
    expect([$r['created'], $r['updated']])->toBe([0, 1])
        ->and(DB::table('sites')->where('code', 'IMP-1')->value('address'))->toBe('Av. Nueva 123')
        ->and(DB::table('sites')->where('name', 'Obra norte')->count())->toBe(1);
    $log = DB::table('bulk_imports')->where('id', $r['import_id'])->first();
    expect($log->status)->toBe('completed_with_errors')->and(DB::table('bulk_import_rows')->where('bulk_import_id', $log->id)->count())->toBe(7);
});

it('encuentra la sede por nombre y el área superior en otra fila del mismo archivo', function () {
    $h = impH();
    $s1 = $this->postJson('/api/v1/records/TEN/sites', ['code' => 'IA-1', 'name' => 'Local IA'], $h)->json('data.id');
    $rows = [
        ['Sede', 'Área superior', 'Código', 'Nombre'],
        ['Local IA', 'Taller IA', '', 'Soldadura IA'],
        ['IA-1', '', '', 'Taller IA'],
        ['Local IA', 'No existe', '', 'Suelta'],
        ['Otra sede', '', '', 'Huérfana'],
    ];
    $r = $this->post('/api/v1/records/TEN/areas/import', ['file' => impFile($rows)], $h)->assertOk()->json('data');
    expect([$r['created'], $r['failed']])->toBe([2, 2]);
    $w = DB::table('areas')->where('name', 'Soldadura IA')->first();
    expect($w->site_id)->toBe($s1)->and($w->parent_area_id)->toBe(DB::table('areas')->where('name', 'Taller IA')->value('id'));
});

it('importa el contenido de un botiquín dentro de su ficha', function () {
    $h = impH();
    $site = $this->postJson('/api/v1/records/TEN/sites', ['name' => 'Sede botiquín'], $h)->json('data.id');
    $kit = $this->postJson('/api/v1/records/EQE/first_aid_kits', ['site_id' => $site, 'location_text' => 'Pasillo'], $h)->assertCreated()->json('data.id');
    $rows = [['Nombre del ítem', 'Cantidad requerida', 'Fecha de vencimiento'], ['Gasas', '10', '46500'], ['Alcohol', 'dos', '']];
    $r = $this->post('/api/v1/records/EQE/first_aid_kit_items/import', ['file' => impFile($rows), 'fixed' => ['kit_id' => $kit]], $h)->assertOk()->json('data');
    expect([$r['created'], $r['failed']])->toBe([1, 1]);
    $i = DB::table('first_aid_kit_items')->where('kit_id', $kit)->first();
    expect($i->item_name)->toBe('Gasas')->and($i->expires_on)->toBe('2027-04-23');
});

it('no importa listas que no lo permiten ni archivos sin los títulos', function () {
    $h = impH();
    $this->get('/api/v1/records/ACC/sst_events/import/template', $h)->assertNotFound();
    $this->post('/api/v1/records/TEN/sites/import/preview', ['file' => impFile([['a', 'b'], ['1', '2']])], $h)
        ->assertStatus(422)->assertJsonPath('type', 'validation_failed');
});
