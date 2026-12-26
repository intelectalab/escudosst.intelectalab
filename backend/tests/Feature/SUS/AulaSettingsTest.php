<?php

// Panel › Proveedores y claves › Aula virtual: dominio de los paquetes, proveedor de video, tamaño y meses de los foros. Vacío = apagado.

use App\Modules\AUL\AulaPlatform;
use App\Modules\AUL\Forum\ForumRetention;
use App\Modules\AUL\Scorm\ContentDomain;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
    $this->owner = DB::connection('platform')->selectOne('select id from users where email = ?', [ADMIN_EMAIL])->id;
    $this->before = array_combine(AulaPlatform::KEYS, array_map(fn ($k) => AulaPlatform::get($k), AulaPlatform::KEYS));
    foreach (AulaPlatform::KEYS as $key) {
        AulaPlatform::set($key, AulaPlatform::UNSET, $this->owner);
    }
    ContentDomain::forget();
});

afterEach(function () {
    DB::connection('pgsql')->rollBack(0);
    foreach (AulaPlatform::KEYS as $key) {
        AulaPlatform::set($key, $this->before[$key] ?? AulaPlatform::UNSET, $this->owner);
    }
    ContentDomain::forget();
});

const AULA_EMPTY = ['content_domain' => null, 'video_provider' => null, 'video_max_mb' => null, 'forum_months' => null, 'xapi_months' => null];

it('empieza apagado; el Dueño escribe y borra los valores y Soporte solo los ve', function () {
    $h = authHeaders(tokenFor(ADMIN_EMAIL));
    $this->getJson('/api/v1/internal/aula', $h)->assertOk()->assertJson(['data' => AULA_EMPTY]);
    $put = fn (array $v) => $this->putJson('/api/v1/internal/aula', $v + AULA_EMPTY, $h);
    $put(['content_domain' => 'https://Paquetes-Prueba.example.org/', 'video_provider' => 'mux', 'video_max_mb' => 500, 'forum_months' => 24])->assertOk()
        ->assertJson(['data' => ['content_domain' => 'paquetes-prueba.example.org', 'video_provider' => 'mux', 'video_max_mb' => 500, 'forum_months' => 24]]);
    expect(ContentDomain::host())->toBe('paquetes-prueba.example.org');
    foreach ([['content_domain' => 'no es un dominio'], ['content_domain' => (string) parse_url((string) config('escudo.frontend_url'), PHP_URL_HOST)], ['video_provider' => 'otro'], ['video_max_mb' => 0], ['forum_months' => 0]] as $bad) {
        $put($bad)->assertStatus(422);
    }
    expect(ContentDomain::host())->toBe('paquetes-prueba.example.org');   // un error no guarda nada a medias
    $put([])->assertOk()->assertJson(['data' => AULA_EMPTY]);
    expect(ContentDomain::host())->toBeNull();
    $this->getJson('/api/v1/internal/aula', authHeaders(tokenFor(CORPORATIVO_EMAIL)))->assertStatus(403);
});

it('comprueba que el dominio llegue a este servidor', function () {
    $h = authHeaders(tokenFor(ADMIN_EMAIL));
    $this->postJson('/api/v1/internal/aula/check', [], $h)->assertOk()->assertJsonPath('data.ok', false);
    $this->putJson('/api/v1/internal/aula', ['content_domain' => 'example.org'] + AULA_EMPTY, $h)->assertOk();
    Http::fake(['example.org/*' => Http::sequence()->push(['proof' => 'otro servidor'])->push(['proof' => ContentDomain::proof('example.org')])]);
    $first = $this->postJson('/api/v1/internal/aula/check', [], $h)->assertOk()->json('data');
    expect($first['ok'])->toBeFalse();
    if (! str_contains($first['message'], 'todavía no apunta')) {   // sin internet no se resuelve el nombre
        $this->postJson('/api/v1/internal/aula/check', [], $h)->assertOk()->assertJsonPath('data.ok', true);
    }
});

it('los foros archivados pierden su texto al vencer los meses, solo si hay un valor', function () {
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    $db = DB::connection();
    $course = DB::selectOne("insert into courses (company_id, code, title, status) values (?, ?, 'Viejo', 'archived') returning id", [HUAYLAS_ID, 'RET-'.random_int(1000, 9999)])->id;
    $user = DB::selectOne('select id from app_auth_lookup_user(?)', [CORPORATIVO_EMAIL])->id;
    $forum = DB::selectOne("insert into course_forums (company_id, course_id, code, title, status, archived_at) values (?, ?, 'F-01', 'Consultas', 'archived', now() - interval '13 months') returning id", [HUAYLAS_ID, $course])->id;
    $thread = DB::selectOne("insert into forum_threads (company_id, forum_id, thread_number, title, author_user_id) values (?, ?, 1, 'Me duele la espalda', ?) returning id", [HUAYLAS_ID, $forum, $user])->id;
    $post = DB::selectOne("insert into forum_posts (company_id, forum_id, thread_id, author_user_id, body) values (?, ?, ?, ?, 'Dato personal') returning id", [HUAYLAS_ID, $forum, $thread, $user])->id;
    $body = fn () => DB::selectOne('select body from forum_posts where id = ?', [$post])->body;
    expect(ForumRetention::forCompany($db, HUAYLAS_ID))->toBe(0)->and($body())->toBe('Dato personal');
    $set = fn (int $m) => DB::insert("insert into legal_parameters (company_id, key, value, value_type, description, valid_from) values (?, 'aul.forum_retention_months', ?, 'integer', 'x', current_date - ?::int)", [HUAYLAS_ID, (string) $m, 300 - $m]);
    $set(24);
    expect(ForumRetention::forCompany($db, HUAYLAS_ID))->toBe(0);
    DB::update("update legal_parameters set value = '12' where company_id = ? and key = 'aul.forum_retention_months'", [HUAYLAS_ID]);
    expect(ForumRetention::forCompany($db, HUAYLAS_ID))->toBe(1)->and($body())->toBe(ForumRetention::MARK)
        ->and(DB::selectOne('select title from forum_threads where id = ?', [$thread])->title)->toBe('Tema 1')->and(ForumRetention::forCompany($db, HUAYLAS_ID))->toBe(0);
});
