<?php

// Historias pendientes de Proyectos, grupo 4: COM-05 (libro de actas), INS-03 (inspecciones que se repiten), EQE-03 (consumos y
// reposición del botiquín), AUL-T01 (interfaz VideoProvider con Vimeo) y VTA-05 (carrito con varios cursos en un pedido).

use App\Core\Auth\Permissions;
use App\Core\Http\ApiProblem;
use App\Core\Tenancy\DbContext;
use App\Modules\AUL\Video\Videos;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
    $this->h = authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);
});

afterEach(function () {
    DB::connection('pgsql')->rollBack(0);
    Permissions::flush();
});

function g4Site($test): string
{
    return $test->postJson('/api/v1/records/TEN/sites', ['code' => 'G4-'.substr(uniqid(), -5), 'name' => 'Sede grupo 4'], $test->h)->assertCreated()->json('data.id');
}

it('el libro de actas lista en orden las actas firmadas del comité (COM-05)', function () {
    $c = $this->getJson('/api/v1/com/committee', $this->h)->assertOk()->json('data.committee');
    if (! $c) {
        $this->markTestSkipped('La empresa de prueba no tiene comité.');
    }
    $b = $this->getJson("/api/v1/com/committees/{$c['id']}/minutes-book", $this->h)->assertOk()->json('data');
    expect($b)->toHaveKeys(['company', 'committee', 'meetings'])->and($b['committee']['id'])->toBe($c['id']);
    $this->getJson('/api/v1/com/committees/01900000-0000-7000-8000-00000000ffff/minutes-book', $this->h)->assertNotFound();
});

it('programa de una vez una inspección que se repite cada mes (INS-03)', function () {
    $site = g4Site($this);
    $start = now('America/Lima')->addDays(3)->format('Y-m-d');
    $base = ['title' => 'Extintores G4', 'inspection_type' => 'emergency_equipment', 'site_id' => $site, 'start_on' => $start, 'frequency' => 'monthly'];
    $this->postJson('/api/v1/ins/inspections/series', $base + ['occurrences' => 1], $this->h)->assertStatus(422)->assertJsonValidationErrors('occurrences');
    $this->postJson('/api/v1/ins/inspections/series', array_merge($base, ['start_on' => '2020-01-01', 'occurrences' => 3]), $this->h)->assertStatus(422);
    $r = $this->postJson('/api/v1/ins/inspections/series', $base + ['occurrences' => 3], $this->h)->assertCreated()->json('data');
    expect($r['created'])->toBe(3);
    DbContext::setCompany(HUAYLAS_ID);
    $dates = array_column(DB::select('select scheduled_on::text as d from inspections where id = any(?::uuid[]) order by scheduled_on', ['{'.implode(',', $r['ids']).'}']), 'd');
    DbContext::setCompany(null);
    expect($dates[0])->toBe($start)->and($dates[2])->toBe(Carbon::parse($start)->addMonths(2)->format('Y-m-d'))->and($r['last_on'])->toBe($dates[2]);
});

it('registra consumos y reposiciones del botiquín y cambia su estado (EQE-03)', function () {
    $site = g4Site($this);
    $kit = $this->postJson('/api/v1/records/EQE/first_aid_kits', ['code' => 'BQ-G4-'.substr(uniqid(), -4), 'site_id' => $site], $this->h)->assertCreated()->json('data.id');
    $item = $this->postJson('/api/v1/records/EQE/first_aid_kit_items', ['kit_id' => $kit, 'item_name' => 'Gasas', 'required_quantity' => 5, 'current_quantity' => 6, 'unit' => 'un'], $this->h)
        ->assertCreated()->json('data.id');
    $this->postJson("/api/v1/eqe/kit-items/{$item}/movements", ['movement_type' => 'consumption', 'quantity' => 10, 'reason' => 'Atención'], $this->h)->assertStatus(422)->assertJsonValidationErrors('quantity');
    $this->postJson("/api/v1/eqe/kit-items/{$item}/movements", ['movement_type' => 'consumption', 'quantity' => 2], $this->h)->assertStatus(422)->assertJsonValidationErrors('reason');
    $r = $this->postJson("/api/v1/eqe/kit-items/{$item}/movements", ['movement_type' => 'consumption', 'quantity' => 2, 'reason' => 'Corte leve en almacén'], $this->h)->assertCreated()->json('data');
    expect((float) $r['quantity_after'])->toBe(4.0)->and($r['kit_status'])->toBe('incomplete');
    $exp = now()->addYear()->format('Y-m-d');
    $r = $this->postJson("/api/v1/eqe/kit-items/{$item}/movements", ['movement_type' => 'replenishment', 'quantity' => 3, 'expires_on' => $exp, 'lot' => 'L-77'], $this->h)->assertCreated()->json('data');
    expect((float) $r['quantity_after'])->toBe(7.0)->and($r['kit_status'])->not->toBe('incomplete');
    $moves = $this->getJson("/api/v1/eqe/kits/{$kit}/movements", $this->h)->assertOk()->json('data');
    expect($moves)->toHaveCount(2)->and($moves[0]['movement_type'])->toBe('replenishment');
    DbContext::setCompany(HUAYLAS_ID);
    $row = DB::selectOne('select expires_on::text as e, lot from first_aid_kit_items where id = ?', [$item]);
    DbContext::setCompany(null);
    expect($row->e)->toBe($exp)->and($row->lot)->toBe('L-77');
});

it('el aula reconoce el video por la interfaz VideoProvider (AUL-T01)', function () {
    $v = Videos::default();
    expect($v->code())->toBe('vimeo')
        ->and($v->parse('https://vimeo.com/123456789'))->toBe('123456789')
        ->and($v->parse('https://player.vimeo.com/video/987654321?h=abc'))->toBe('987654321')
        ->and($v->parse('123456'))->toBe('123456')
        ->and($v->parse('https://youtube.com/watch?v=x'))->toBeNull()
        ->and($v->embedUrl('123456789'))->toContain('player.vimeo.com/video/123456789');
    expect(fn () => Videos::for('otro'))->toThrow(ApiProblem::class);
});

it('el carrito crea un solo pedido con varios cursos (VTA-05)', function () {
    $db = DB::connection('platform');
    $flags = $db->select("select id, mode, source from feature_flags where company_id = ? and module_code in ('VTA', 'AUL')", [HUAYLAS_ID]);
    $db->update("update feature_flags set mode = 'enabled' where company_id = ? and module_code in ('VTA', 'AUL')", [HUAYLAS_ID]);
    Permissions::flush();
    try {
        DB::transaction(function () {
            DbContext::setCompany(HUAYLAS_ID);
            $mk = fn (string $code, string $title) => DB::selectOne("insert into courses (company_id, code, title, status, published_at) values (?, ?, ?, 'published', now()) returning id", [HUAYLAS_ID, $code, $title])->id;
            $offer = "insert into course_offers (company_id, course_id, slug, title, list_price, sale_price, seats_total, is_public, status) values (?, ?, ?, ?, ?, null, ?, true, 'published')";
            DB::insert($offer, [HUAYLAS_ID, $mk('G4-A', 'Altura G4'), 'g4-altura', 'Altura G4', 100, 5]);
            DB::insert($offer, [HUAYLAS_ID, $mk('G4-B', 'Espacios G4'), 'g4-espacios', 'Espacios G4', 50, null]);
            DbContext::setCompany(null);
        });
        $buyer = ['buyer_type' => 'person', 'document_type' => 'DNI', 'document_number' => '73737373', 'first_name' => 'Ana', 'last_name' => 'Carrito',
            'email' => 'ana.g4@example.com', 'privacy_consent' => true, 'terms_accepted' => true];
        $this->postJson('/api/v1/public/courses/'.HUAYLAS_ID.'/cart', $buyer + ['items' => []])->assertStatus(422);
        $this->postJson('/api/v1/public/courses/'.HUAYLAS_ID.'/cart', $buyer + ['items' => [['offer' => 'g4-altura'], ['offer' => 'g4-altura']]])->assertStatus(422);
        $r = $this->postJson('/api/v1/public/courses/'.HUAYLAS_ID.'/cart', $buyer + ['items' => [['offer' => 'g4-altura'], ['offer' => 'g4-espacios']]])->assertCreated()->json('data');
        expect((float) $r['total'])->toBe(150.0);
        DbContext::setCompany(HUAYLAS_ID);
        $items = DB::select('select i.description, i.total from order_items i join orders o on o.id = i.order_id where o.order_number = ? order by i.description', [$r['order_number']]);
        DbContext::setCompany(null);
        expect(array_column($items, 'description'))->toBe(['Altura G4', 'Espacios G4']);
    } finally {
        foreach ($flags as $f) {
            $db->update('update feature_flags set mode = ?, source = ? where id = ?', [$f->mode, $f->source, $f->id]);
        }
    }
});
