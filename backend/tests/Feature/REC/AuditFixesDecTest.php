<?php

// Correcciones de la revisión literal de fichas (02/12/2026): versión aprobada que entra en vigor sola (M-DOC §9),
// marca de sesión de soporte en la bitácora (RN-AUD-03) e intención del chatbot que vuelve a borrador al editarla (M-WEB).

use App\Modules\NOT\SstAlerts;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
});

it('la versión aprobada con vigencia futura pasa sola a vigente ese día y deja obsoleta la anterior', function () {
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    try {
        $cat = DB::selectOne('select id from document_categories where deleted_at is null and (company_id is null or company_id = ?) limit 1', [HUAYLAS_ID])->id;
        $doc = DB::selectOne("insert into documents (company_id, category_id, code, title, status) values (?, ?, ?, 'Documento con vigencia', 'active') returning id",
            [HUAYLAS_ID, $cat, 'VIG-'.substr(uniqid(), -6)])->id;
        $old = DB::selectOne("insert into document_versions (company_id, document_id, version_number, status, approved_at, effective_on) values (?, ?, 1, 'current', now(), current_date - 30) returning id",
            [HUAYLAS_ID, $doc])->id;
        $new = DB::selectOne("insert into document_versions (company_id, document_id, version_number, status, approved_at, effective_on) values (?, ?, 2, 'approved', now(), current_date + 5) returning id",
            [HUAYLAS_ID, $doc])->id;
        DB::update('update documents set current_version_id = ? where id = ?', [$old, $doc]);

        $alerts = app(SstAlerts::class);
        $alerts->refreshStatuses(DB::connection());
        expect(DB::selectOne('select status from document_versions where id = ?', [$new])->status)->toBe('approved');   // aún no llega su fecha

        DB::update('update document_versions set effective_on = current_date where id = ?', [$new]);
        $alerts->refreshStatuses(DB::connection());
        $rows = collect(DB::select('select id, status, effective_until from document_versions where document_id = ?', [$doc]))->keyBy('id');
        expect($rows[$new]->status)->toBe('current')->and($rows[$old]->status)->toBe('obsolete')->and($rows[$old]->effective_until)->not->toBeNull()
            ->and(DB::selectOne('select current_version_id from documents where id = ?', [$doc])->current_version_id)->toBe($new);
    } finally {
        DB::select("select set_config('app.company_id', '', false)");
    }
});

it('la bitácora marca lo hecho en una sesión de soporte con el id de la autorización', function () {
    $grant = (string) Str::uuid();
    $ids = DB::transaction(function () use ($grant) {
        DB::select("select set_config('app.company_id', ?, true)", [HUAYLAS_ID]);
        $normal = DB::selectOne("insert into audit_logs (company_id, actor_type, action, module_code, entity_type, changes) values (?, 'user', 'update', 'TEN', 'companies', '{\"x\": 1}'::jsonb) returning id", [HUAYLAS_ID])->id;
        DB::select("select set_config('app.support_grant_id', ?, true)", [$grant]);
        $support = DB::selectOne("insert into audit_logs (company_id, actor_type, action, module_code, entity_type, changes) values (?, 'user', 'update', 'TEN', 'companies', '{\"x\": 2}'::jsonb) returning id", [HUAYLAS_ID])->id;
        $rows = collect(DB::select('select id, is_support_session, changes from audit_logs where id in (?, ?)', [$normal, $support]))->keyBy('id');

        return [$rows[$normal], $rows[$support]];
    });
    expect($ids[0]->is_support_session)->toBeFalse()
        ->and($ids[1]->is_support_session)->toBeTrue()
        ->and(json_decode($ids[1]->changes, true))->toMatchArray(['x' => 2, 'support_access_grant_id' => $grant]);
});

it('editar una intención publicada del chatbot la devuelve a borrador', function () {
    DB::connection('platform')->beginTransaction();
    try {
        $h = authHeaders(tokenFor(ADMIN_EMAIL));
        $body = ['name' => 'Horario', 'trigger_phrases' => ['horario'], 'answer' => 'Atendemos de lunes a viernes.', 'cta_type' => 'none'];
        $id = $this->postJson('/api/v1/internal/site/chatbot/intents', $body, $h)->assertCreated()->json('data.id');
        $this->postJson("/api/v1/internal/site/chatbot/intents/{$id}/publish", [], $h)->assertNoContent();
        expect(DB::connection('platform')->selectOne('select status from chatbot_intents where id = ?', [$id])->status)->toBe('published');
        $this->patchJson("/api/v1/internal/site/chatbot/intents/{$id}", ['answer' => 'Atendemos de lunes a sábado.'] + $body, $h)->assertCreated();
        expect(DB::connection('platform')->selectOne('select status from chatbot_intents where id = ?', [$id])->status)->toBe('draft');
    } finally {
        DB::connection('pgsql')->rollBack(0);
        DB::connection('platform')->rollBack(0);
    }
});
