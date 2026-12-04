<?php

// Endurecimiento RLS: signature_strokes, user_signatures, audit_archives y revocación de platform_providers a escudo_app.

use App\Core\Support\Providers;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

const RLS_TINY_PNG = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=';

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
});

afterEach(function () {
    DB::select("select set_config('app.company_id', '', false), set_config('app.user_id', '', false)");
    app('auth')->forgetGuards();
});

it('impide que escudo_app lea platform_providers pero Providers::get sigue funcionando por la conexión platform', function () {
    expect(fn () => DB::transaction(fn () => DB::select('select code from platform_providers')))->toThrow(QueryException::class);
    expect(Providers::get('ai')['code'])->toBe('ai');
});

it('aísla user_signatures por usuario en escritura y por empresa en lectura', function () {
    $hAndinas = authHeaders(tokenFor(PROFESIONAL_EMAIL), ANDINAS_ID);
    $hHuaylas = authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);
    $andinasUser = DB::connection('platform')->selectOne('select id from users where email = ?', [PROFESIONAL_EMAIL])->id;
    $huaylasUser = DB::connection('platform')->selectOne('select id from users where email = ?', [CORPORATIVO_EMAIL])->id;

    $this->putJson('/api/v1/me/signature', ['image' => RLS_TINY_PNG, 'kind' => 'drawn'], $hAndinas)->assertOk();
    $this->getJson('/api/v1/me/signature', $hAndinas)->assertOk()->assertJsonPath('data.kind', 'drawn');

    // Desde otra empresa y otro usuario: no puede leer ni modificar la firma del usuario de Andinas.
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    DB::select("select set_config('app.user_id', ?, false)", [$huaylasUser]);
    expect(DB::selectOne('select user_id from user_signatures where user_id = ?', [$andinasUser]))->toBeNull();
    expect(DB::delete('delete from user_signatures where user_id = ?', [$andinasUser]))->toBe(0);

    // Dentro de la misma empresa sí se puede leer (p. ej. impresión de certificados validados por el Jefe SST).
    DB::select("select set_config('app.company_id', ?, false)", [ANDINAS_ID]);
    expect(DB::selectOne('select user_id from user_signatures where user_id = ?', [$andinasUser]))->not->toBeNull();

    // Limpieza con el propio usuario.
    $this->deleteJson('/api/v1/me/signature', [], $hAndinas)->assertNoContent();
    expect($hHuaylas)->not->toBeEmpty();
});

it('aísla signature_strokes y audit_archives por empresa con RLS forzado', function () {
    $h = authHeaders(tokenFor(PROFESIONAL_EMAIL), ANDINAS_ID);
    $me = DB::connection('platform')->selectOne('select id from users where email = ?', [PROFESIONAL_EMAIL])->id;
    $doc = $this->postJson('/api/v1/records/ACT/substandard_reports', ['report_type' => 'suggestion', 'description' => 'RLS trazo firma'], $h)->assertCreated()->json('data.id');
    $req = $this->postJson('/api/v1/fir/requests', ['subject_table' => 'substandard_reports', 'subject_id' => $doc, 'signer_user_id' => $me, 'role_in_document' => 'approver'], $h)->assertCreated()->json('data.id');
    $this->postJson("/api/v1/fir/requests/{$req}/sign", ['password' => DEMO_PASSWORD, 'image' => RLS_TINY_PNG], $h)->assertOk();

    DB::select("select set_config('app.company_id', ?, false)", [ANDINAS_ID]);
    $sig = DB::selectOne('select id from signatures where signature_request_id = ?', [$req])?->id;
    expect($sig)->not->toBeNull();
    expect((int) DB::selectOne('select count(*) as n from signature_strokes where signature_id = ?', [$sig])->n)->toBe(1);

    // Desde otra empresa, el trazo de firma es invisible.
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    expect((int) DB::selectOne('select count(*) as n from signature_strokes where signature_id = ?', [$sig])->n)->toBe(0);

    // audit_archives tampoco permite ver ni insertar registros de otra empresa.
    expect(fn () => DB::transaction(fn () => DB::insert(
        'insert into audit_archives (company_id, period, rows_count, sha256, local_key, remote_status) values (?, ?, 1, ?, ?, ?)',
        [ANDINAS_ID, '2020-01-01', str_repeat('a', 64), 'audit/test.enc', 'skipped']
    )))->toThrow(QueryException::class);
});
