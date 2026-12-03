<?php

// M-AUI RN-AUI-07: plantilla del checklist ISO 45001 que escribe la empresa (o el administrador de la plataforma, en el parámetro
// global); EscudoSST no trae el texto de la norma. Al crear una auditoría ISO 45001 se precarga desde la plantilla si existe.

use App\Core\Auth\Permissions;
use App\Modules\REC\AuditToolsController;
use Illuminate\Support\Facades\DB;

function isoClearOverride(): void
{
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    DB::update('update legal_parameters set deleted_at = now() where key = ? and company_id = ? and deleted_at is null', [AuditToolsController::ISO_TEMPLATE_KEY, HUAYLAS_ID]);
    DB::select("select set_config('app.company_id', '', false)");
}

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    DB::update("update feature_flags set mode = 'enabled' where company_id = ? and module_code = 'AUI' and deleted_at is null", [HUAYLAS_ID]);
    DB::select("select set_config('app.company_id', '', false)");
    isoClearOverride();
    app('auth')->forgetGuards();
    Permissions::flush();
    $this->h = authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);
});

afterEach(fn () => isoClearOverride());

it('sin plantilla la auditoría ISO 45001 nace sin ítems y la precarga lo explica; la plantilla global empieza vacía', function () {
    expect(DB::selectOne('select value from legal_parameters where key = ? and company_id is null and deleted_at is null', [AuditToolsController::ISO_TEMPLATE_KEY])->value)->toBe('[]');
    $t = $this->getJson('/api/v1/aui/checklist-template', $this->h)->assertOk()->json('data');
    expect($t['items'])->toBe([])->and($t['own'])->toBeFalse()->and($t['can_edit'])->toBeTrue();

    $id = $this->postJson('/api/v1/records/AUI/audits', ['audit_type' => 'internal', 'standard' => 'iso_45001', 'starts_on' => '2031-06-01', 'ends_on' => '2031-06-02'], $this->h)
        ->assertCreated()->json('data.id');
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    expect(DB::selectOne('select count(*) as n from audit_checklist_items where audit_id = ? and deleted_at is null', [$id])->n)->toBe(0);
    $this->postJson("/api/v1/aui/audits/{$id}/checklist", [], $this->h)->assertStatus(422)->assertJsonValidationErrors('standard');
});

it('la empresa escribe la plantilla con cláusulas y la auditoría ISO 45001 se precarga desde ella', function () {
    $this->putJson('/api/v1/aui/checklist-template', ['items' => [['clause' => '9.2', 'requirement' => '']]], $this->h)
        ->assertStatus(422)->assertJsonValidationErrors('items');
    $t = $this->putJson('/api/v1/aui/checklist-template', ['items' => [
        ['clause' => 'C-1', 'requirement' => 'Requisito de prueba uno'],
        ['clause' => 'C-2', 'requirement' => 'Requisito de prueba dos'],
        ['clause' => '', 'requirement' => ''],
    ]], $this->h)->assertOk()->json('data');
    expect($t['own'])->toBeTrue()->and($t['items'])->toHaveCount(2);

    $id = $this->postJson('/api/v1/records/AUI/audits', ['audit_type' => 'internal', 'standard' => 'iso_45001', 'starts_on' => '2031-07-01', 'ends_on' => '2031-07-02'], $this->h)
        ->assertCreated()->json('data.id');
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    $items = DB::select('select clause_code, requirement from audit_checklist_items where audit_id = ? and deleted_at is null order by sort_order', [$id]);
    expect(array_map(fn ($i) => [$i->clause_code, $i->requirement], $items))->toBe([['C-1', 'Requisito de prueba uno'], ['C-2', 'Requisito de prueba dos']]);
    // Volver a precargar no duplica.
    expect($this->postJson("/api/v1/aui/audits/{$id}/checklist", [], $this->h)->assertOk()->json('data.added'))->toBe(0);

    // La auditoría de la Ley 29783 no toma la plantilla ISO.
    $ley = $this->postJson('/api/v1/records/AUI/audits', ['audit_type' => 'internal', 'standard' => 'ley_29783', 'starts_on' => '2031-08-01', 'ends_on' => '2031-08-02'], $this->h)
        ->assertCreated()->json('data.id');
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    expect(DB::selectOne("select count(*) as n from audit_checklist_items where audit_id = ? and requirement like 'Requisito de prueba%'", [$ley])->n)->toBe(0);
});
