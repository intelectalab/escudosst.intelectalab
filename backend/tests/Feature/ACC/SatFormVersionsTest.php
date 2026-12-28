<?php

// M-ACC RN-ACC-16 y 17: el Dueño cambia los formularios del MTPE por versiones y registra cuándo revisó la norma.
// Las escrituras de la plataforma van por su conexión (fuera de la transacción de la prueba): se limpian siempre.

use App\Core\Auth\Permissions;
use App\Core\Auth\PlatformAccess;
use App\Core\Contracts\MailChannel;
use App\Core\Contracts\PdfRenderer;
use App\Modules\SUS\Services\SystemWatch;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

const SF = '/api/v1/internal/catalogs/sat-forms';

function sfClean(): void
{
    DB::connection('platform')->delete('delete from sat_form_versions');
    DB::connection('pgsql_owner')->delete('delete from sat_form_reviews');
    DB::select("select set_config('app.company_id', '', false)");
}

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
    Permissions::flush();
    sfClean();
});
afterEach(fn () => sfClean());

function sfOwner(): array
{
    app('auth')->forgetGuards();

    return authHeaders(tokenFor(ADMIN_EMAIL));
}

function sfCompany(): array
{
    app('auth')->forgetGuards();

    return authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);
}

/** Cambia una pregunta del contenido por su clave. */
function sfField(array &$content, int $form, string $key, array $more): void
{
    foreach ($content['forms'][$form]['sections'] as &$s) {
        foreach ($s['fields'] as &$f) {
            if ($f['key'] === $key) {
                $f = $more + $f;

                return;
            }
        }
    }
    throw new RuntimeException("No está {$key}");
}

function sfEvent($t): string
{
    $h = sfCompany();
    $site = $t->postJson('/api/v1/records/TEN/sites', ['code' => 'SF-'.substr(uniqid(), -6), 'name' => 'Planta', 'address' => 'Av. Uno 1', 'department' => 'Lima', 'province' => 'Lima', 'district' => 'Ate'], $h)->assertCreated()->json('data.id');

    return $t->postJson('/api/v1/records/ACC/sst_events', ['event_type' => 'dangerous_incident', 'site_id' => $site, 'occurred_at' => now('America/Lima')->subHours(3)->toIso8601String(),
        'description' => 'Se volcó la grúa torre', 'exact_location' => 'Torre B'], $h)->assertCreated()->json('data.id');
}

function sfSheet($t, string $id): array
{
    $d = $t->getJson("/api/v1/acc/events/{$id}/sat-sheet", sfCompany())->assertOk()->json('data');

    return $d + ['by' => collect($d['sections'])->flatMap(fn ($s) => $s['fields'])->keyBy('key')->all()];
}

it('publica una versión nueva: la ficha y el PDF salen con ella y lo ya notificado conserva la suya', function () {
    $old = sfEvent($this);
    $new = sfEvent($this);
    $n = sfSheet($this, $old)['notification']['id'];
    $this->patchJson('/api/v1/records/ACC/event_notifications/'.$n, ['status' => 'sent', 'channel' => 'sat_online', 'notification_number' => 'SAT-1'], sfCompany())->assertOk();
    $this->travel(2)->seconds();

    $d = $this->postJson(SF, [], sfOwner())->assertCreated()->json('data');
    expect($d)->toMatchArray(['version_no' => 2, 'status' => 'draft', 'changes' => [], 'norm' => 'D.S. 006-2022-TR']);
    $this->postJson(SF, [], sfOwner())->assertStatus(409);
    $c = $d['content'];
    sfField($c, 2, 'material_damage', ['label' => 'Daños a la propiedad', 'n' => '19-A']);
    sfField($c, 2, 'damage_amount', ['off' => true]);
    sfField($c, 2, 'emp_headcount', ['optional' => false]);
    $c['forms'][2]['sections'][2]['fields'][] = ['key' => 'x_testigos', 'n' => '21.1', 'label' => 'Cantidad de testigos', 'type' => 'int'];
    $c['forms'][2]['sections'][2]['fields'][] = ['key' => 'x_clima01', 'n' => '21.2', 'label' => 'Clima', 'type' => 'code', 'table' => 'xclima'];
    $c['tables']['xclima'] = ['name' => 'Clima', 'rows' => [['c' => '1', 'l' => 'Lluvia'], ['c' => '2', 'l' => 'Despejado']]];
    foreach ($c['tables']['20']['rows'] as &$r) {
        $r['c'] === '15' && $r['off'] = true;
    }
    unset($r);
    $save = ['norm' => 'D.S. 099-2027-TR', 'norm_published_on' => now()->subDay()->toDateString(), 'content' => $c];
    $d = $this->putJson(SF.'/'.$d['id'], $save, sfOwner())->assertOk()->json('data');
    expect(implode(' ', $d['changes']))->toContain('«Daños materiales» pasa a «Daños a la propiedad»')->toContain('se agrega «Cantidad de testigos»')->toContain('Lista nueva «Clima»')->toContain('obligatoria');
    // Un borrador no llega a las empresas.
    expect(sfSheet($this, $new)['by']['material_damage']['label'])->toBe('Daños materiales');

    $this->postJson(SF."/{$d['id']}/publish", [], sfOwner())->assertOk()->assertJsonPath('data.status', 'published');
    $this->travel(2)->seconds();
    $s = sfSheet($this, $new);
    expect($s['form'])->toMatchArray(['norm' => 'D.S. 099-2027-TR', 'version' => 2])->and($s['by']['material_damage'])->toMatchArray(['label' => 'Daños a la propiedad', 'n' => '19-A'])
        ->and($s['by'])->not->toHaveKey('damage_amount')->and($s['by']['x_testigos']['required'])->toBeTrue()->and(collect($s['missing'])->pluck('key'))->toContain('x_testigos', 'x_clima01')
        ->and(collect($s['tables']['20'])->pluck('c'))->not->toContain('15');
    $o = sfSheet($this, $old);
    expect($o['form'])->toMatchArray(['norm' => 'D.S. 006-2022-TR', 'version' => 1])->and($o['by'])->toHaveKey('damage_amount')->not->toHaveKey('x_testigos');

    // La pregunta agregada se responde con su tipo y su lista; la oculta ya no se acepta.
    $url = "/api/v1/acc/events/{$new}/sat-sheet";
    $this->putJson($url, ['values' => ['x_testigos' => 'dos']], sfCompany())->assertStatus(422)->assertJsonValidationErrors('x_testigos');
    $this->putJson($url, ['values' => ['damage_amount' => '10']], sfCompany())->assertStatus(422);
    $this->putJson($url, ['values' => ['incident_type' => '15']], sfCompany())->assertStatus(422);
    $this->putJson($url, ['values' => ['x_testigos' => '3', 'x_clima01' => '2']], sfCompany())->assertOk();
    $pdf = new class implements PdfRenderer
    {
        public string $html = '';

        public function render(string $html, array $options = []): string
        {
            $this->html = $html;

            return '%PDF-prueba';
        }

        public function name(): string
        {
            return 'prueba';
        }
    };
    app()->instance(PdfRenderer::class, $pdf);
    $this->get("{$url}.pdf", sfCompany())->assertOk();
    expect($pdf->html)->toContain('D.S. 099-2027-TR')->toContain('Daños a la propiedad')->toContain('2 · Despejado')->not->toContain('Cuantificación preliminar');
    $this->get(SF."/{$d['id']}/form.pdf?form=2", sfOwner())->assertOk();
    expect($pdf->html)->toContain('Formulario en blanco')->toContain('Cantidad de testigos');

    // Lo publicado no se edita; la siguiente versión parte de ella y no pierde preguntas ni opciones.
    $this->putJson(SF.'/'.$d['id'], $save, sfOwner())->assertStatus(409);
    $v3 = $this->postJson(SF, [], sfOwner())->assertCreated()->json('data');
    expect($v3['version_no'])->toBe(3);
    $bad = $v3['content'];
    array_pop($bad['forms'][2]['sections'][2]['fields']);
    $this->putJson(SF.'/'.$v3['id'], ['content' => $bad] + $save, sfOwner())->assertStatus(422)->assertJsonPath('detail', fn ($m) => str_contains($m, 'se ocultan, no se borran'));
    $this->postJson(SF."/{$v3['id']}/publish", [], sfOwner())->assertStatus(422);
    $this->deleteJson(SF.'/'.$v3['id'], [], sfOwner())->assertOk();
    $state = collect($this->getJson(SF, sfOwner())->assertOk()->json('data.versions'))->pluck('state', 'version_no')->all();
    expect($state)->toBe([2 => 'current', 1 => 'replaced']);
    expect((int) DB::connection('platform')->selectOne("select count(*) as n from audit_logs where action = 'sat_form_published' and entity_id = ?", [$d['id']])->n)->toBe(1);
});

it('una versión programada no rige hasta su fecha, se puede retirar antes, y se rechaza lo que rompería la ficha', function () {
    $d = $this->postJson(SF, [], sfOwner())->assertCreated()->json('data');
    $put = fn (array $c, array $more = []) => $this->putJson(SF.'/'.$d['id'], $more + ['norm' => 'D.S. 099-2027-TR', 'content' => $c], sfOwner());
    $try = function (callable $change) use ($d, $put) {
        $c = $d['content'];
        $change($c);

        return $put($c)->assertStatus(422)->json('detail');
    };
    $add = fn (array $f) => fn (array &$c) => $c['forms'][1]['sections'][2]['fields'][] = $f + ['n' => '', 'label' => 'Nueva', 'type' => 'text'];
    expect($try($add(['key' => 'x_salud', 'label' => 'Diagnóstico previo'])))->toContain('dato de salud')
        ->and($try($add(['key' => 'inventada'])))->toContain('no se reconoce')
        ->and($try($add(['key' => 'description'])))->toContain('repetida')
        ->and($try($add(['key' => 'x_lista', 'type' => 'code', 'table' => '99'])))->toContain('elige la lista')
        ->and($try(function (array &$c) {
            sfField($c, 1, 'description', ['label' => '  ']);
        }))->toContain('escribe el texto')
        ->and($try(function (array &$c) {
            array_pop($c['tables']['5']['rows']);
        }))->toContain('se ocultan')
        ->and($try(function (array &$c) {
            $c['tables']['5']['rows'][] = ['c' => '1', 'l' => 'Otro'];
        }))->toContain('repetido');
    // El tipo y el enlace de una pregunta del decreto no cambian aunque se envíen.
    $c = $d['content'];
    sfField($c, 1, 'occurred_on', ['type' => 'text', 'label' => 'Día del accidente']);
    $c['forms'][1]['sections'][2]['fields'][] = ['key' => 'x_medico', 'n' => '', 'label' => 'Diagnóstico de ingreso', 'type' => 'text', 'center' => true];
    $from = now('America/Lima')->addDays(10)->toDateString();
    $saved = $put($c, ['valid_from' => $from])->assertOk()->json('data.content.forms.1.sections.2.fields');
    expect(collect($saved)->firstWhere('key', 'occurred_on')['type'])->toBe('date')->and(collect($saved)->firstWhere('key', 'x_medico')['private'])->toBeTrue();
    $put($c, ['valid_from' => now('America/Lima')->subDays(3)->toDateString()])->assertOk();
    $this->postJson(SF."/{$d['id']}/publish", [], sfOwner())->assertStatus(422)->assertJsonValidationErrors('valid_from');
    $put($c, ['valid_from' => $from])->assertOk();
    $this->postJson(SF."/{$d['id']}/publish", [], sfOwner())->assertOk();
    $states = fn () => collect($this->getJson(SF, sfOwner())->json('data.versions'))->pluck('state', 'version_no')->all();
    expect($states())->toBe([2 => 'scheduled', 1 => 'current']);
    $this->postJson(SF."/{$d['id']}/unpublish", [], sfOwner())->assertOk()->assertJsonPath('data.status', 'draft');
    $this->postJson(SF."/{$d['id']}/publish", [], sfOwner())->assertOk();
    $this->travelTo(now('America/Lima')->addDays(11));
    $GLOBALS['sus_tokens'] = [];   // la sesión anterior ya venció
    expect($states())->toBe([2 => 'current', 1 => 'replaced']);
    $this->postJson(SF."/{$d['id']}/unpublish", [], sfOwner())->assertStatus(409);
});

it('recuerda revisar la norma en la campana y por correo hasta que el Dueño lo anota; las empresas no entran', function () {
    // El aviso sale en horario de oficina. La hora se fija antes de entrar: si se adelanta después, de madrugada la sesión ya venció.
    $this->travelTo(now('America/Lima')->setTime(10, 0));
    $this->getJson(SF, sfCompany())->assertForbidden();
    $this->postJson(SF, [], sfCompany())->assertForbidden();
    $this->postJson(SF.'/reviews', ['outcome' => 'no_change', 'months' => 3], sfCompany())->assertForbidden();
    $bell = fn () => collect($this->getJson('/api/v1/internal/notifications', sfOwner())->assertOk()->json('data'))->pluck('key')->contains('sat_form_review');
    expect($bell())->toBeTrue();

    $mail = Mockery::spy(MailChannel::class);
    app()->instance(MailChannel::class, $mail);
    Cache::forget('system-watch:sat-form');
    $watch = fn () => (new ReflectionMethod(SystemWatch::class, 'satForm'))->invoke(app(SystemWatch::class));
    $watch();
    $watch();
    $sent = json_decode(DB::connection('platform')->selectOne('select public_site_settings() as s')->s, true);
    // Al correo de contacto (o de ventas); sin ninguno, a quienes atienden los catálogos: los Dueños activos.
    $to = ($sent['contact_email'] ?? null) || ($sent['sales_email'] ?? null) ? 1 : count(PlatformAccess::attending('catalogs'));
    expect($to)->toBeGreaterThan(0);
    $mail->shouldHaveReceived('send')->times($to);

    $this->postJson(SF.'/reviews', ['outcome' => 'no_change', 'months' => 40], sfOwner())->assertStatus(422);
    $this->postJson(SF.'/reviews', ['outcome' => 'no_change', 'months' => 3, 'note' => 'Buscado en El Peruano'], sfOwner())->assertCreated()
        ->assertJsonPath('data.due', false)->assertJsonPath('data.last.next_review_on', now('America/Lima')->addMonthsNoOverflow(3)->toDateString());
    expect($bell())->toBeFalse();
    $this->travel(4)->months();
    $GLOBALS['sus_tokens'] = [];
    expect($bell())->toBeTrue();
    Cache::forget('system-watch:sat-form');
});
