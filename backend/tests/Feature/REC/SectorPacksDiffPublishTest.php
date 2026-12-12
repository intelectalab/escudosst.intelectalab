<?php

// Paquetes sectoriales (M-PSE): Actualizaciones muestra qué cambia en el contenido de cada ítem (SCR-PSE-03, RN-PSE-03 y
// criterio 2) y, al publicar EscudoSST una versión nueva, la instalación queda «actualización disponible» y el Jefe SST
// recibe el aviso en ese momento, en la app y por correo (§7.3, §9 y §10).

use App\Core\Auth\Permissions;
use App\Modules\NOT\AlertDelivery;
use App\Modules\NOT\AlertMail;
use App\Modules\SUS\Services\AccountsService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    DB::update("update feature_flags set mode = 'enabled' where company_id = ? and module_code in ('PSE', 'INS', 'PTR', 'CAP') and deleted_at is null", [HUAYLAS_ID]);
    Permissions::flush();
    $this->h = authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);
    $this->admin = authHeaders(tokenFor(ADMIN_EMAIL));
    $this->pack = DB::connection('platform')->selectOne("select p.id, p.version_number from sector_packs p where p.status = 'published' and p.deleted_at is null
        and exists (select 1 from sector_pack_items i where i.sector_pack_id = p.id and i.item_type = 'inspection_template') order by p.name limit 1");
    $this->items = DB::connection('platform')->select('select id, version from sector_pack_items where sector_pack_id = ?', [$this->pack->id]);
});

afterEach(function () {
    foreach ($this->items as $i) {
        DB::connection('platform')->update('update sector_pack_items set version = ? where id = ?', [$i->version, $i->id]);
    }
    DB::connection('platform')->update("update sector_packs set version_number = ?, status = 'published' where id = ?", [$this->pack->version_number, $this->pack->id]);
});

it('SCR-PSE-03: Actualizaciones muestra por ítem lo que cambia entre el contenido de la empresa y la versión nueva', function () {
    $pack = $this->pack->id;
    $this->postJson("/api/v1/pse/packs/{$pack}/install", [], $this->h)->assertCreated();
    $item = DB::connection('platform')->selectOne("select id from sector_pack_items where sector_pack_id = ? and item_type = 'inspection_template' limit 1", [$pack])->id;
    $tpl = DB::selectOne('select id, name from inspection_templates where company_id = ? and sector_pack_id = ? limit 1', [HUAYLAS_ID, $pack]);

    DB::update("update inspection_templates set name = 'Plantilla propia de la obra', updated_at = now() where id = ?", [$tpl->id]);
    $q = DB::selectOne('select id, question from inspection_template_items where template_id = ? and deleted_at is null order by sort_order limit 1', [$tpl->id]);
    DB::update("update inspection_template_items set question = 'Pregunta cambiada por la empresa' where id = ?", [$q->id]);
    DB::connection('platform')->update('update sector_pack_items set version = version + 1 where id = ?', [$item]);

    $u = collect($this->getJson("/api/v1/pse/packs/{$pack}/updates", $this->h)->assertOk()->json('data.items'))->firstWhere('id', $item);
    expect($u)->toMatchArray(['change' => 'changed', 'edited' => true]);
    $diff = collect($u['diff']);
    expect($diff->firstWhere('field', 'Nombre'))->toMatchArray(['before' => 'Plantilla propia de la obra', 'after' => $tpl->name]);
    expect($diff->firstWhere('field', 'Preguntas')['changed'])->toContain("«Pregunta cambiada por la empresa» → «{$q->question}»");
});

it('al publicar una versión nueva la instalación queda con actualización disponible y el Jefe SST recibe el aviso en la app y por correo', function () {
    $pack = $this->pack->id;
    $this->postJson("/api/v1/pse/packs/{$pack}/install", [], $this->h)->assertCreated();
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    expect(DB::selectOne("select status, update_available from company_sector_packs where sector_pack_id = ? and status <> 'uninstalled' order by created_at desc limit 1", [$pack]))
        ->update_available->toBeFalse();

    $this->app['auth']->forgetGuards();
    $r = $this->postJson("/api/v1/internal/catalogs/sector-packs/{$pack}/publish-version", [], $this->admin);
    $this->app['auth']->forgetGuards();
    expect($r->status())->toBe(200, $r->getContent());
    expect($r->json('data.version'))->toBe($this->pack->version_number + 1)->and($r->json('data.companies'))->toBeGreaterThanOrEqual(1);

    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    $inst = DB::selectOne("select id, status, update_available from company_sector_packs where sector_pack_id = ? and status <> 'uninstalled' order by created_at desc limit 1", [$pack]);
    expect($inst->status)->toBe('update_available')->and($inst->update_available)->toBeTrue();
    $n = DB::select("select recipient_user_id from notifications where event_code = 'pse.new_version' and subject_id = ? and deleted_at is null", [$inst->id]);
    expect($n)->not->toBeEmpty();
    expect(collect($this->getJson('/api/v1/pse/packs', $this->h)->json('data'))->firstWhere('id', $pack))->update_available->toBeTrue();

    // El correo sale con la entrega de avisos (AlertDelivery, cada minuto): pse.new_version va por correo en el momento.
    Mail::fake();
    app(AccountsService::class)->withCompany(HUAYLAS_ID, fn ($db) => app(AlertDelivery::class)->forCompany($db, HUAYLAS_ID));
    Mail::assertSent(AlertMail::class);
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    expect(DB::selectOne("select count(*) as n from notification_deliveries d join notifications x on x.id = d.notification_id
                          where x.event_code = 'pse.new_version' and x.subject_id = ? and d.channel = 'email' and d.status = 'sent'", [$inst->id])->n)->toBeGreaterThanOrEqual(1);
});
