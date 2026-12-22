<?php

// Análisis externo (21/12): la base hace cumplir lo que antes solo decía un comentario.
//  - users.mfa_exempt solo se cambia desde la consola (conexión de la plataforma), nunca con la de la aplicación.
//  - Las tablas inalterables rechazan también TRUNCATE (historial del enlace del inspector, reprogramaciones, visitas).

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

it('la conexión de la aplicación no puede marcar una cuenta sin verificación en dos pasos', function () {
    $id = DB::selectOne('select id from app_auth_lookup_user(?)', [ESENCIAL_EMAIL])->id;
    DB::select("select set_config('app.company_id', ?, false)", [AGRO_ID]);

    // Los demás campos se siguen actualizando con la conexión de la aplicación.
    expect(DB::update('update users set full_name = full_name where id = ?', [$id]))->toBe(1);

    $blocked = false;
    try {
        DB::transaction(fn () => DB::update('update users set mfa_exempt = true where id = ?', [$id]));
    } catch (QueryException $e) {
        $blocked = str_contains($e->getMessage(), 'solo se cambia desde la consola');
    }
    expect($blocked)->toBeTrue()
        ->and(DB::selectOne('select mfa_exempt from users where id = ?', [$id])->mfa_exempt)->toBeFalse();
});

it('las tablas inalterables rechazan TRUNCATE aun con el rol dueño', function (string $table) {
    $owner = DB::connection('pgsql_owner');
    $owner->beginTransaction();
    try {
        $owner->statement("truncate table {$table}");
        $rejected = false;
    } catch (QueryException $e) {
        $rejected = str_contains($e->getMessage(), 'inalterable');
    } finally {
        $owner->rollBack();
    }
    expect($rejected)->toBeTrue();
})->with(['dossier_share_accesses', 'activity_reschedules', 'access_visits']);

it('las referencias de traslados de presupuesto, reposición de EPP y entregas del RISST son de la misma empresa', function () {
    $rows = DB::connection('pgsql_owner')->select("select conname, convalidated from pg_constraint where conname in (
        'fk_budget_transfers_from_line_company', 'fk_budget_transfers_to_line_company', 'fk_budget_transfers_from_line_budget',
        'fk_budget_transfers_to_line_budget', 'fk_ppe_replacement_requests_worker_company', 'fk_ppe_replacement_requests_item_company',
        'fk_ppe_replacement_requests_delivery_company', 'fk_ppe_replacement_requests_new_delivery_company',
        'fk_risst_deliveries_contractor_worker_company')");
    expect($rows)->toHaveCount(9)
        ->and(collect($rows)->every(fn ($r) => $r->convalidated))->toBeTrue();
});
