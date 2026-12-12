<?php

// M-SUN: top de brechas ponderadas por gravedad con su acción sugerida en ACR (SCR-SUN-01, §12), copia congelada con versiones
// que leen el PDF y el ZIP (RN-SUN-05), los registros de REG como puntos propios (§11), el visor del inspector con el documento
// visto en el historial (SCR-SUN-07, RN-SUN-09) y el mínimo de extintores por tipo de riesgo (M-EQE RN-EQE-08).

use App\Modules\REG\RegistersController;
use App\Modules\SUN\DiagnosisController;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
    Storage::fake(config('escudo.files_disk', 'local'));
    $this->h = authHeaders(tokenFor(PROFESIONAL_EMAIL), ANDINAS_ID);
    $this->me = DB::connection('platform')->selectOne('select id from users where email = ?', [PROFESIONAL_EMAIL])->id;
});

function sunFile(string $name, string $body): string
{
    DB::select("select set_config('app.company_id', ?, false)", [ANDINAS_ID]);
    $id = (string) Str::uuid7();
    Storage::disk(config('escudo.files_disk', 'local'))->put("company/x/{$id}.pdf", $body);
    DB::insert("insert into files (id, company_id, bucket, object_key, original_name, mime_type, size_bytes, sha256, module_code, status, exif_stripped)
                values (?, ?, ?, ?, ?, 'application/pdf', ?, decode(?, 'hex'), 'REG', 'available', false)",
        [$id, ANDINAS_ID, config('escudo.files_disk', 'local'), "company/x/{$id}.pdf", $name, strlen($body), hash('sha256', $body)]);

    return $id;
}

it('ordena las brechas por gravedad y crea su acción sugerida en ACR solo cuando se pide', function () {
    $d = $this->getJson('/api/v1/sun/diagnosis', $this->h)->assertOk()->json('data');
    expect($d['top_gaps'])->not->toBeEmpty()->and(count($d['top_gaps']))->toBeLessThanOrEqual(DiagnosisController::TOP_GAPS);
    $w = collect($d['top_gaps'])->pluck('gap_weight')->all();
    expect($w)->toBe(collect($w)->sortDesc()->values()->all());
    $gap = $d['top_gaps'][0];
    expect($gap['suggested_action']['title'])->toBe(DiagnosisController::actionTitle($gap['name']))->and($gap['action'])->toBeNull();
    // Sugerida, no abierta sola.
    DB::select("select set_config('app.company_id', ?, false)", [ANDINAS_ID]);
    expect(DB::selectOne('select count(*) as n from corrective_actions where title = ? and deleted_at is null', [$gap['suggested_action']['title']])->n)->toBe(0);

    $a = $this->postJson("/api/v1/sun/diagnosis/{$gap['code']}/action", [], $this->h)->assertCreated()->json('data');
    expect($a['status'])->toBe('open')->and($a['title'])->toBe($gap['suggested_action']['title'])->and($a['priority'])->toBe(DiagnosisController::ACTION_PRIORITY[$gap['severity']]);
    $this->postJson("/api/v1/sun/diagnosis/{$gap['code']}/action", [], $this->h)->assertStatus(409);
    $again = collect($this->getJson('/api/v1/sun/diagnosis', $this->h)->json('data.areas'))->firstWhere('code', $gap['code']);
    expect($again['action']['id'])->toBe($a['id']);
    $this->postJson('/api/v1/sun/diagnosis/no_existe/action', [], $this->h)->assertNotFound();
});

it('evalúa el mínimo de extintores por tipo de riesgo configurado en el autodiagnóstico y en el expediente', function () {
    $area = fn () => collect($this->getJson('/api/v1/sun/diagnosis', $this->h)->json('data.areas'))->firstWhere('code', 'extinguishers');
    $m = $this->postJson('/api/v1/records/EQE/extinguisher_minimums', ['risk_type' => 'Riesgo de prueba', 'min_extinguishers' => 2], $this->h)->assertCreated()->json('data.id');
    $site = $this->postJson('/api/v1/records/TEN/sites', ['code' => 'EXM'.random_int(1000, 99999), 'name' => 'Sede extintores mínimo', 'extinguisher_minimum_id' => $m], $this->h)->assertCreated()->json('data.id');
    $this->postJson('/api/v1/records/EQE/emergency_equipment', ['code' => 'EXM-'.random_int(1000, 99999), 'equipment_type' => 'fire_extinguisher', 'site_id' => $site,
        'last_recharge_on' => now()->toDateString()], $this->h)->assertCreated();
    $a = $area();
    expect($a['result'])->not->toBe('complies')->and($a['detail'])->toContain('Sede extintores mínimo (1 de 2, riesgo Riesgo de prueba)');

    $d = $this->postJson('/api/v1/records/SUN/inspection_dossiers', ['title' => 'Extintores', 'period_from' => date('Y-01-01'), 'period_to' => date('Y-m-d')], $this->h)->json('data.id');
    $items = collect(sunBuild($d, [], $this->h)->json('data.items'));
    expect($items->firstWhere('code', '32')['status'])->toBe('missing')->and($items->firstWhere('code', '32')['gap'])->toContain('Sede extintores mínimo');
});

it('congela cada ítem con versiones, lee la copia en el PDF y el ZIP y pone cada registro de REG como punto propio', function () {
    $fa = sunFile('registro-accidentes-original.pdf', '%PDF-1.4 original');
    DB::select("select set_config('app.company_id', ?, false)", [ANDINAS_ID]);
    $reg = DB::selectOne("insert into register_exports (company_id, register_type, period_from, period_to, format, status, file_id, generated_at)
                          values (?, 'accidents', '2026-01-01', '2026-12-31', 'pdf', 'signed', ?, now()) returning id", [ANDINAS_ID, $fa])->id;
    $d = $this->postJson('/api/v1/records/SUN/inspection_dossiers', ['title' => 'Congelado', 'period_from' => '2026-01-01', 'period_to' => '2026-06-30'], $this->h)->json('data.id');
    $st = sunBuild($d, [], $this->h)->assertJsonPath('data.version', 1)->json('data');
    $regs = collect($st['items'])->filter(fn ($i) => str_starts_with($i['code'], 'R'));
    expect($regs)->toHaveCount(count(RegistersController::TYPES))
        ->and($regs->firstWhere('code', 'R01')['status'])->toBe('included')->and($regs->firstWhere('code', 'R01')['id'])->toBe($reg);
    DB::select("select set_config('app.company_id', ?, false)", [ANDINAS_ID]);
    expect(DB::selectOne('select count(*) as n from dossier_items where dossier_id = ? and deleted_at is null and (snapshot is null or snapshot_hash is null or dossier_version <> 1)', [$d])->n)->toBe(0)
        ->and(DB::selectOne("select register_type from dossier_items where dossier_id = ? and section_code = 'R01' and deleted_at is null", [$d])->register_type)->toBe('accidents');

    // Después de armar, el registro cambia de archivo: el PDF y el ZIP siguen con la copia congelada.
    $fb = sunFile('registro-accidentes-cambiado.pdf', '%PDF-1.4 cambiado');
    DB::update('update register_exports set file_id = ? where id = ?', [$fb, $reg]);
    $p = collect($this->getJson("/api/v1/sun/dossiers/{$d}/print", $this->h)->assertOk()->json('data.items'))->firstWhere('code', 'R01');
    expect($p['files'])->toBe(['registro-accidentes-original.pdf'])->and($p['snapshot_hash'])->not->toBeNull()->and($p['frozen'])->not->toBeEmpty();
    $zipPath = $this->get("/api/v1/sun/dossiers/{$d}/zip", $this->h)->assertOk()->baseResponse->getFile()->getPathname();
    $zip = new ZipArchive;
    $zip->open($zipPath);
    $names = collect(range(0, $zip->numFiles - 1))->map(fn ($i) => $zip->getNameIndex($i));
    expect($names->implode(' '))->toContain('registro-accidentes-original.pdf')->not->toContain('cambiado');

    // Volver a armar es una nueva versión; la anterior queda en el historial.
    sunBuild($d, [], $this->h)->assertJsonPath('data.version', 2);
    $v = $this->getJson("/api/v1/sun/dossiers/{$d}/versions", $this->h)->assertOk()->json('data');
    expect($v['current'])->toBe(2)->and(collect($v['versions'])->pluck('version')->all())->toBe([2, 1])
        ->and($v['versions'][0]['current'])->toBeTrue()->and($v['versions'][1]['current'])->toBeFalse();
});

it('el inspector abre cada documento en el visor y queda en el historial qué documento vio', function () {
    $fa = sunFile('registro-visor.pdf', '%PDF-1.4 visor');
    DB::select("select set_config('app.company_id', ?, false)", [ANDINAS_ID]);
    DB::insert("insert into register_exports (company_id, register_type, period_from, period_to, format, status, file_id, generated_at)
                values (?, 'accidents', '2026-01-01', '2026-12-31', 'pdf', 'generated', ?, now())", [ANDINAS_ID, $fa]);
    $d = $this->postJson('/api/v1/records/SUN/inspection_dossiers', ['title' => 'Visor', 'period_from' => '2026-01-01', 'period_to' => '2026-03-31'], $this->h)->json('data.id');
    sunBuild($d, [], $this->h);
    $s = $this->postJson("/api/v1/sun/dossiers/{$d}/share", ['days' => 2, 'max_views' => 5], $this->h)->assertCreated()->json('data');
    approveShareLink($s['id'], ANDINAS_ID);
    [$company, $token] = array_slice(explode('/', $s['url']), -2);

    $index = $this->getJson("/api/v1/public/sun/{$company}/{$token}")->assertOk()->json('data');
    $r01 = collect($index['items'])->firstWhere('code', 'R01');
    expect($r01['viewable'])->toBeTrue();
    $doc = $this->getJson("/api/v1/public/sun/{$company}/{$token}/items/{$r01['id']}")->assertOk()->json('data');
    expect($doc['files'][0]['name'])->toBe('registro-visor.pdf')->and($doc['snapshot_hash'])->not->toBeNull();
    $file = $this->get("/api/v1/public/sun/{$company}/{$token}/items/{$r01['id']}/files/{$doc['files'][0]['id']}")->assertOk();
    expect($file->headers->get('content-disposition'))->toContain('inline');
    // Un punto faltante no se abre; abrir documentos no gasta visitas.
    $missing = collect($index['items'])->firstWhere('viewable', false);
    $this->getJson("/api/v1/public/sun/{$company}/{$token}/items/{$missing['id']}")->assertStatus(409);
    $l = collect($this->getJson("/api/v1/sun/dossiers/{$d}/share-links", $this->h)->json('data'))->firstWhere('id', $s['id']);
    expect($l['view_count'])->toBe(1);
    $docs = collect($l['accesses'])->where('action', 'document');
    expect($docs)->toHaveCount(2)->and($docs->pluck('detail')->implode(' '))->toContain('registro-visor.pdf');
    DB::select("select set_config('app.company_id', ?, false)", [ANDINAS_ID]);
    expect(DB::selectOne("select count(*) as n from dossier_share_accesses where share_link_id = ? and action = 'document' and dossier_item_id = ?", [$s['id'], $r01['id']])->n)->toBe(2);
});
