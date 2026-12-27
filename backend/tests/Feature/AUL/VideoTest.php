<?php

// Video propio de la empresa (SCR-AUL-20 a 22, RN-AUL-43 y 44): conexión sin devolver claves, subida directa con cada proveedor,
// procesamiento, permiso de reproducción del participante, minutos del mes y su aviso. Los proveedores se simulan.

use App\Core\Auth\Permissions;
use App\Modules\AUL\Video\VideoLibrary;
use App\Modules\AUL\Video\VideoUsage;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
    Event::listen(RequestHandled::class, fn () => app('auth')->forgetGuards());
    $db = DB::connection('platform');
    $this->flags = $db->select("select id, mode, source from feature_flags where company_id = ? and module_code = 'AUL'", [HUAYLAS_ID]);
    $db->update("update feature_flags set mode = 'enabled' where company_id = ? and module_code = 'AUL'", [HUAYLAS_ID]);
    $this->plan = $db->selectOne('select p.id, p.video_minutes_month from subscriptions s join plans p on p.id = s.plan_id where s.company_id = ? and s.deleted_at is null order by s.created_at desc limit 1', [HUAYLAS_ID]);
    Permissions::flush();
    $this->h = authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);
    Http::preventStrayRequests();
});

afterEach(function () {
    DB::connection('pgsql')->rollBack(0);
    $db = DB::connection('platform');
    $db->update('update plans set video_minutes_month = ? where id = ?', [$this->plan->video_minutes_month, $this->plan->id]);
    foreach ($this->flags as $f) {
        $db->update('update feature_flags set mode = ?, source = ? where id = ?', [$f->mode, $f->source, $f->id]);
    }
    Permissions::flush();
});

function vidDb(callable $fn): mixed
{
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);

    return $fn();
}

/** Datos de prueba de cada proveedor; la llave de firma de Mux se genera aquí. */
function vidData(string $provider): array
{
    if ($provider === 'mux') {
        openssl_pkey_export(openssl_pkey_new(['private_key_bits' => 2048]), $pem);
    }

    return ['name' => "Cuenta {$provider}", 'provider' => $provider] + [
        'bunny_stream' => ['fields' => ['library_id' => '4321'], 'secrets' => ['api_key' => 'api-de-prueba-larga-0001', 'token_key' => 'token-de-prueba-larga-02']],
        'cloudflare_stream' => ['fields' => ['library_id' => 'abc123', 'playback_hostname' => 'https://customer-x1.cloudflarestream.com/'], 'secrets' => ['api_token' => 'cf-de-prueba-larga-00003']],
        'mux' => ['fields' => [], 'secrets' => ['token_id' => 'mux-id', 'token_secret' => 'mux-secreto', 'signing_key_id' => 'llave-1', 'signing_private_key' => base64_encode($pem ?? '')]],
        'vimeo' => ['fields' => ['allowed_domains' => 'aula.cliente.pe'], 'secrets' => ['access_token' => 'vimeo-de-prueba-larga-04']],
        's3_compatible' => ['fields' => ['api_base_url' => 'https://93.184.216.34', 'storage_bucket' => 'videos', 'storage_region' => 'us-east-1', 'playback_hostname' => 'videos.example.org'], 'secrets' => ['access_key' => 'AKIAPRUEBA', 'secret_key' => 'secreto-de-prueba']],
    ][$provider];
}

function vidFakes(): array
{
    return [
        'video.bunnycdn.com/library/4321/videos?*' => Http::response(['items' => []]),
        'video.bunnycdn.com/library/4321/videos/guid-1' => Http::response(['status' => 4, 'length' => 120, 'width' => 1280, 'height' => 720, 'storageSize' => 2097152]),
        'video.bunnycdn.com/library/4321/videos' => Http::response(['guid' => 'guid-1']),
        'api.cloudflare.com/*/stream?direct_user=true' => Http::response('', 201, ['Location' => 'https://upload.cloudflarestream.com/tus/1', 'stream-media-id' => 'cf-1']),
        'api.cloudflare.com/*/stream/cf-1/token' => Http::response(['result' => ['token' => 'permiso-cf']]),
        'api.cloudflare.com/*/stream/cf-1' => Http::response(['result' => ['readyToStream' => true, 'status' => ['state' => 'ready'], 'duration' => 120.4, 'size' => 100, 'input' => ['width' => 10, 'height' => 10]]]),
        'api.cloudflare.com/*/stream' => Http::response(['result' => []]),
        'api.mux.com/video/v1/assets?limit=1' => Http::response(['data' => []]),
        'api.mux.com/video/v1/uploads' => Http::response(['data' => ['id' => 'up-1', 'url' => 'https://storage.mux.example/1']], 201),
        'api.mux.com/video/v1/uploads/up-1' => Http::response(['data' => ['status' => 'asset_created', 'asset_id' => 'as-1']]),
        'api.mux.com/video/v1/assets/as-1' => Http::response(['data' => ['status' => 'ready', 'duration' => 120.2, 'playback_ids' => [['id' => 'pb-1', 'policy' => 'signed']], 'tracks' => [['type' => 'video', 'max_width' => 5, 'max_height' => 5]]]]),
        'api.vimeo.com/me?fields=name' => Http::response(['name' => 'Mi empresa']),
        'api.vimeo.com/me/videos*' => Http::response(['uri' => '/videos/777', 'upload' => ['upload_link' => 'https://files.tus.vimeo.com/1']]),
        'api.vimeo.com/videos/777/privacy/domains/*' => Http::response('', 204),
        'api.vimeo.com/videos/777*' => Http::response(['duration' => 120, 'upload' => ['status' => 'complete'], 'transcode' => ['status' => 'complete'], 'player_embed_url' => 'https://player.vimeo.com/video/777?h=abc9']),
        '93.184.216.34/*' => Http::response('', 200),
    ];
}

/** Conecta y prueba la cuenta. @return array<string, mixed> */
function vidConnect(object $t, string $provider): array
{
    $c = $t->postJson('/api/v1/aul/admin/video/connections', vidData($provider), $t->h)->assertCreated()->json('data');
    $t->postJson("/api/v1/aul/admin/video/connections/{$c['id']}/test", [], $t->h)->assertOk()->assertJsonPath('data.ok', true);

    return $c;
}

function vidUpload(object $t, array $extra = []): array
{
    return $t->postJson('/api/v1/aul/admin/video/assets', $extra + ['title' => 'Uso del arnés', 'bytes' => 1048576, 'mime' => 'video/mp4', 'duration' => 118], $t->h)->assertCreated()->json('data');
}

it('sube directo, espera el procesamiento y firma la reproducción con cada proveedor', function (string $provider, string $method, string $kind, string $url) {
    Http::fake(vidFakes());
    $c = vidConnect($this, $provider);
    $up = vidUpload($this);
    expect($up['upload']['method'])->toBe($method)->and($up['upload']['url'])->toStartWith('https://');
    foreach (vidData($provider)['secrets'] as $k => $secret) {
        if (! in_array($k, ['access_key'], true)) {   // el id de la clave de S3 va siempre en la dirección firmada: no es secreto
            expect(json_encode([$c, $up]))->not->toContain($secret);
        }
    }
    $r = $this->postJson("/api/v1/aul/admin/video/assets/{$up['id']}/uploaded", [], $this->h)->assertOk()->json('data');
    expect($r['processing_status'])->toBe('ready')->and($r['duration_seconds'])->toBeIn([118, 120, 121]);
    $p = $this->getJson("/api/v1/aul/admin/video/assets/{$up['id']}/playback", $this->h)->assertOk()->json('data');
    expect($p['kind'])->toBe($kind)->and($p['url'])->toContain($url)->and(strtotime($p['expires_at']))->toBeGreaterThan(time() + 600)->toBeLessThan(time() + 800);
    $this->deleteJson("/api/v1/aul/admin/video/assets/{$up['id']}", [], $this->h)->assertOk();
    $this->deleteJson("/api/v1/aul/admin/video/connections/{$c['id']}", [], $this->h)->assertOk();
    Http::assertSent(fn ($q) => $q->method() === 'DELETE');
})->with([
    'Bunny' => ['bunny_stream', 'tus', 'playerjs', 'player.mediadelivery.net/embed/4321/guid-1?token='],
    'Cloudflare' => ['cloudflare_stream', 'tus', 'hls', 'https://customer-x1.cloudflarestream.com/permiso-cf/manifest/video.m3u8'],
    'Mux' => ['mux', 'put', 'hls', 'https://stream.mux.com/pb-1.m3u8?token='],
    'Vimeo' => ['vimeo', 'tus', 'vimeo', 'https://player.vimeo.com/video/777?dnt=1&api=1&h=abc9'],
    'Propio' => ['s3_compatible', 'put_whole', 'file', 'X-Amz-Signature='],
]);

it('no devuelve claves, las pide de nuevo si cambia la cuenta y solo la configura quien debe', function () {
    Http::fake(vidFakes());
    $c = vidConnect($this, 'bunny_stream');
    expect($c['secrets_set']['api_key'])->toBe('•••0001')->and($c['is_default'])->toBeTrue()->and($c['status'])->toBe('pending');
    $raw = vidDb(fn () => DB::selectOne('select credentials_enc as v from media_connections where id = ?', [$c['id']])->v);
    expect($raw)->not->toContain('api-de-prueba');
    $put = fn (array $v, array $h) => $this->putJson("/api/v1/aul/admin/video/connections/{$c['id']}", $v + ['name' => 'Otra', 'fields' => ['library_id' => '4321'], 'secrets' => []], $h);
    $put([], $this->h)->assertOk()->assertJsonPath('data.status', 'active');   // solo el nombre: no pide probar de nuevo
    $put(['fields' => ['library_id' => '9999']], $this->h)->assertStatus(422);
    $put(['secrets' => ['api_key' => 'otra-clave-de-prueba-larga']], $this->h)->assertOk()->assertJsonPath('data.status', 'pending');
    $this->postJson('/api/v1/aul/admin/video/assets', ['title' => 'Sin probar', 'bytes' => 10, 'mime' => 'video/mp4'], $this->h)->assertStatus(409);
    $this->postJson('/api/v1/aul/admin/video/connections', ['provider' => 'mux', 'name' => 'Incompleta', 'secrets' => ['token_id' => 'a', 'token_secret' => 'b']], $this->h)->assertStatus(422);
    foreach (['http://93.184.216.34', 'https://127.0.0.1', 'https://169.254.169.254'] as $bad) {
        $v = vidData('s3_compatible');
        $v['fields']['api_base_url'] = $bad;
        $this->postJson('/api/v1/aul/admin/video/connections', $v, $this->h)->assertStatus(422);
    }
    // El dominio público del bucket solo hace falta cuando los enlaces no van firmados.
    $v = vidData('s3_compatible');
    $v['fields']['playback_hostname'] = '';
    $this->postJson('/api/v1/aul/admin/video/connections', ['signed_playback_enabled' => false] + $v, $this->h)->assertStatus(422)->assertJsonValidationErrors('fields.playback_hostname');
    $this->postJson('/api/v1/aul/admin/video/connections', $v, $this->h)->assertCreated();

    [$worker, $trainer] = vidDb(function () {
        $ids = [];
        foreach ([PROFESIONAL_EMAIL => 'worker', ESENCIAL_EMAIL => 'trainer'] as $email => $role) {
            $uid = DB::selectOne('select id from app_auth_lookup_user(?)', [$email])->id;
            DB::insert("insert into memberships (company_id, user_id, role_id, status, accepted_at) select ?, ?, id, 'active', now() from roles where account_id is null and code = ?", [HUAYLAS_ID, $uid, $role]);
            $ids[] = authHeaders(tokenFor($email), HUAYLAS_ID);
        }
        Permissions::flush();

        return $ids;
    });
    $this->getJson('/api/v1/aul/admin/video', $worker)->assertStatus(403);
    $this->getJson('/api/v1/aul/admin/video', $trainer)->assertOk()->assertJsonPath('data.can.connect', false)->assertJsonPath('data.can.upload', true);
    $put([], $trainer)->assertStatus(403);
    $audit = json_encode(vidDb(fn () => DB::select("select changes from audit_logs where action = 'aul.video_connection_saved' and company_id = ?", [HUAYLAS_ID])));
    expect($audit)->toContain('secrets_changed')->not->toContain('de-prueba');
});

it('avisa si la clave no sirve y si la subida no terminó', function () {
    Http::fake(['video.bunnycdn.com/library/4321/videos?*' => Http::response([], 401), 'video.bunnycdn.com/library/4321/videos/guid-1' => Http::response(['status' => 0]), 'video.bunnycdn.com/library/4321/videos' => Http::response(['guid' => 'guid-1'])]);
    $c = $this->postJson('/api/v1/aul/admin/video/connections', vidData('bunny_stream'), $this->h)->assertCreated()->json('data');
    expect($this->postJson("/api/v1/aul/admin/video/connections/{$c['id']}/test", [], $this->h)->assertOk()->json('data'))->ok->toBeFalse()->message->toContain('rechazó la clave');
    vidDb(fn () => DB::update("update media_connections set status = 'active' where id = ?", [$c['id']]));
    $up = vidUpload($this);
    vidDb(fn () => VideoLibrary::syncPending(DB::connection(), HUAYLAS_ID));
    $status = fn () => vidDb(fn () => DB::selectOne('select processing_status as s from media_assets where id = ?', [$up['id']])->s);
    expect($status())->toBe('uploading');
    $this->getJson("/api/v1/aul/admin/video/assets/{$up['id']}/playback", $this->h)->assertStatus(409);
    vidDb(fn () => DB::update("update media_assets set created_at = now() - interval '3 days' where id = ?", [$up['id']]));
    vidDb(fn () => VideoLibrary::syncPending(DB::connection(), HUAYLAS_ID));
    expect($status())->toBe('error');
});

it('el participante lo ve en su lección, se mide con la duración real y el plan avisa al 90 %', function () {
    Http::fake(vidFakes());
    vidConnect($this, 'cloudflare_stream');
    $up = vidUpload($this);
    $course = $this->postJson('/api/v1/aul/admin/courses', ['title' => 'Con video '.uniqid(), 'hours' => 1, 'category' => 'Alto riesgo'], $this->h)->assertCreated()->json('data.id');
    $lesson = ['lesson_type' => 'video', 'title' => 'Mira', 'media_asset_id' => $up['id']];
    $this->postJson("/api/v1/aul/admin/courses/{$course}/lessons", $lesson, $this->h)->assertStatus(422);   // aún no está listo
    $this->postJson("/api/v1/aul/admin/video/assets/{$up['id']}/uploaded", [], $this->h)->assertOk();
    $this->postJson("/api/v1/aul/admin/courses/{$course}/lessons", $lesson, $this->h)->assertCreated();
    $this->deleteJson("/api/v1/aul/admin/video/assets/{$up['id']}", [], $this->h)->assertStatus(409);
    $this->postJson("/api/v1/aul/admin/courses/{$course}/publish", ['publish' => true], $this->h)->assertOk();
    $wid = $this->postJson('/api/v1/records/TRB/workers', ['document_number' => (string) random_int(40000000, 79999999), 'first_name' => 'Video', 'paternal_last_name' => 'Aula'], $this->h)->assertCreated()->json('data.id');
    [$e, $l] = vidDb(function () use ($course, $wid) {
        return [DB::selectOne("insert into course_enrollments (company_id, course_id, worker_id, source, status, enrolled_at) values (?, ?, ?, 'manual', 'enrolled', now()) returning id", [HUAYLAS_ID, $course, $wid])->id,
            DB::selectOne('select id from course_lessons where course_id = ?', [$course])->id];
    });
    $p = $this->getJson("/api/v1/aul/enrollments/{$e}", $this->h)->assertOk()->json('data.lessons.0');
    expect($p['has_video'])->toBeTrue()->and($p['duration_minutes'])->toBe(3)->and($p)->not->toHaveKey('media_asset_id');
    $this->getJson("/api/v1/aul/enrollments/{$e}/lessons/{$l}/video", $this->h)->assertOk()->assertJsonPath('data.kind', 'hls');
    $watch = fn (int $s) => vidDb(fn () => DB::insert("insert into learning_activity_sessions (company_id, enrollment_id, lesson_id, client_session_id, started_at, last_heartbeat_at, last_heartbeat_seq, active_seconds, video_seconds, video_max_position_seconds)
        values (?, ?, ?, ?, now(), now(), 1, ?, ?, ?)", [HUAYLAS_ID, $e, $l, uniqid(), $s, $s, $s]));
    $before = vidDb(fn () => VideoUsage::month(DB::connection(), HUAYLAS_ID)['minutes']);
    $watch(60);
    $this->postJson("/api/v1/aul/enrollments/{$e}/lessons/{$l}/done", [], $this->h)->assertStatus(409);
    $watch(115);   // 115 de 121 segundos: pasa del 90 % real, aunque no llega al 90 % de los 3 minutos redondeados
    $this->postJson("/api/v1/aul/enrollments/{$e}/lessons/{$l}/done", [], $this->h)->assertOk();

    expect(vidDb(fn () => VideoUsage::month(DB::connection(), HUAYLAS_ID)['minutes']))->toBe($before + 2);
    $alerts = fn () => vidDb(fn () => (int) DB::selectOne("select count(*) as n from notifications where event_code = 'aul.video_minutes_90'")->n);
    vidDb(fn () => VideoUsage::alert(DB::connection(), HUAYLAS_ID));
    expect($alerts())->toBe(0);   // el plan no fija minutos
    DB::connection('platform')->update('update plans set video_minutes_month = ? where id = ?', [$before + 2, $this->plan->id]);
    vidDb(fn () => DB::insert("insert into memberships (company_id, user_id, role_id, status, accepted_at) select ?, u.id, r.id, 'active', now() from app_auth_lookup_user(?) u, roles r where r.account_id is null and r.code = 'account_admin'", [HUAYLAS_ID, ESENCIAL_EMAIL]));
    vidDb(fn () => [VideoUsage::alert(DB::connection(), HUAYLAS_ID), VideoUsage::alert(DB::connection(), HUAYLAS_ID)]);
    expect($alerts())->toBe(1);

    // La versión nueva del curso conserva el video.
    $v2 = $this->postJson("/api/v1/aul/admin/courses/{$course}/new-version", [], $this->h)->assertSuccessful()->json('data.id');
    expect(vidDb(fn () => DB::selectOne('select media_asset_id as a from course_lessons where course_id = ?', [$v2])->a))->toBe($up['id']);
});

it('cada curso puede usar su cuenta de video y decidir si se descargan; si no dice nada, manda la empresa', function () {
    Http::fake(['api.cloudflare.com/*/stream/cf-1/downloads' => Http::sequence()->push(['result' => []])->push(['result' => ['default' => ['status' => 'inprogress', 'percentComplete' => 10]]])
        ->whenEmpty(Http::response(['result' => ['default' => ['status' => 'ready', 'url' => 'https://x/y.mp4']]]))] + vidFakes());
    $bunny = vidConnect($this, 'bunny_stream');
    $cf = vidConnect($this, 'cloudflare_stream');
    $course = $this->postJson('/api/v1/aul/admin/courses', ['title' => 'Con cuenta '.uniqid(), 'hours' => 1, 'category' => 'Alto riesgo'], $this->h)->assertCreated()->json('data.id');
    $rules = fn (?string $conn, ?bool $down) => $this->putJson("/api/v1/aul/admin/courses/{$course}/video", ['media_connection_id' => $conn, 'video_download_allowed' => $down], $this->h);
    $rules((string) Illuminate\Support\Str::uuid(), null)->assertStatus(422);
    $rules($cf['id'], null)->assertOk();
    $up = vidUpload($this, ['course_id' => $course, 'thumbnail' => 'data:image/jpeg;base64,/9j/4AAQ']);
    $row = vidDb(fn () => DB::selectOne('select media_connection_id, thumbnail_url from media_assets where id = ?', [$up['id']]));
    expect($row->media_connection_id)->toBe($cf['id'])->and($row->thumbnail_url)->toStartWith('data:image/jpeg');
    $other = vidUpload($this);   // sin curso, la cuenta por defecto de la empresa
    expect(vidDb(fn () => DB::selectOne('select media_connection_id as c from media_assets where id = ?', [$other['id']])->c))->toBe($bunny['id']);
    $this->postJson('/api/v1/aul/admin/video/assets', ['title' => 'Malo', 'bytes' => 10, 'mime' => 'video/mp4', 'thumbnail' => 'data:image/svg+xml;base64,AAAA'], $this->h)->assertStatus(422);

    $this->postJson("/api/v1/aul/admin/video/assets/{$up['id']}/uploaded", [], $this->h)->assertOk();
    $this->postJson("/api/v1/aul/admin/courses/{$course}/lessons", ['lesson_type' => 'video', 'title' => 'Mira', 'media_asset_id' => $up['id']], $this->h)->assertCreated();
    $this->postJson("/api/v1/aul/admin/courses/{$course}/publish", ['publish' => true], $this->h)->assertOk();
    $wid = $this->postJson('/api/v1/records/TRB/workers', ['document_number' => (string) random_int(40000000, 79999999), 'first_name' => 'Baja', 'paternal_last_name' => 'Video'], $this->h)->assertCreated()->json('data.id');
    [$e, $l] = vidDb(fn () => [DB::selectOne("insert into course_enrollments (company_id, course_id, worker_id, source, status, enrolled_at) values (?, ?, ?, 'manual', 'enrolled', now()) returning id", [HUAYLAS_ID, $course, $wid])->id,
        DB::selectOne('select id from course_lessons where course_id = ?', [$course])->id]);
    $url = "/api/v1/aul/enrollments/{$e}/lessons/{$l}/video/download";
    $offers = fn () => $this->getJson("/api/v1/aul/enrollments/{$e}", $this->h)->assertOk()->json('data.lessons.0.can_download');
    expect($offers())->toBeFalse();   // el valor general es no
    $this->getJson($url, $this->h)->assertForbidden();
    $this->putJson('/api/v1/company-settings/aul.video_download_allowed', ['value' => true], $this->h)->assertOk();
    expect($offers())->toBeTrue();
    $this->getJson($url, $this->h)->assertStatus(409);   // Cloudflare lo está preparando
    expect($this->getJson($url, $this->h)->assertOk()->json('data.url'))->toBe('https://customer-x1.cloudflarestream.com/permiso-cf/downloads/default.mp4?filename=uso-del-arnes');
    $rules(null, false)->assertOk();   // el curso manda sobre la empresa
    expect($offers())->toBeFalse();
    $this->getJson($url, $this->h)->assertForbidden();
    $p = collect($this->getJson("/api/v1/aul/admin/params?course_id={$course}", $this->h)->json('data.rows'))->firstWhere('key', 'aul.video_download_allowed');
    expect($p)->toMatchArray(['value' => false, 'origin' => 'course']);
    // La versión nueva del curso conserva su regla.
    $v2 = $this->postJson("/api/v1/aul/admin/courses/{$course}/new-version", [], $this->h)->assertSuccessful()->json('data.id');
    expect(vidDb(fn () => DB::selectOne('select video_download_allowed as v from courses where id = ?', [$v2])->v))->toBeFalse();
});

it('entrega el archivo con el almacenamiento propio y con Vimeo si su plan lo permite', function () {
    $links = [['link' => 'https://vod.example/2160.mp4', 'height' => 2160], ['link' => 'https://vod.example/720.mp4', 'height' => 720], ['link' => 'https://vod.example/1080.mp4', 'height' => 1080]];
    Http::fake(['api.vimeo.com/videos/777?fields=download' => Http::sequence()->push(['download' => []])->push(['download' => $links])] + vidFakes());
    foreach (['s3_compatible', 'vimeo'] as $p) {
        $c = vidConnect($this, $p);
        $a[$p] = vidUpload($this, ['connection_id' => $c['id']])['id'];
        $this->postJson("/api/v1/aul/admin/video/assets/{$a[$p]}/uploaded", [], $this->h)->assertOk()->assertJsonPath('data.processing_status', 'ready');
    }
    $get = fn (string $p) => vidDb(fn () => VideoLibrary::download(DB::selectOne('select * from media_assets where id = ?', [$a[$p]])));
    expect(urldecode($get('s3_compatible')))->toContain('attachment; filename="uso-del-arnes.mp4"')->toContain('X-Amz-Signature=');
    expect(fn () => $get('vimeo'))->toThrow(App\Core\Http\ApiProblem::class);
    expect($get('vimeo'))->toBe('https://vod.example/1080.mp4');
});

it('un video que falló avisa a quien lo subió y se vuelve a procesar sin subirlo de nuevo si el proveedor lo conserva', function () {
    $state = 5;
    $gone = true;
    Http::fake(['video.bunnycdn.com/library/4321/videos/guid-1/reencode' => function () use (&$gone) {
        return Http::response([], $gone ? 400 : 200);
    }, 'video.bunnycdn.com/library/4321/videos/guid-1' => function () use (&$state) {
        return Http::response(['status' => $state, 'length' => 120]);
    }] + vidFakes());
    vidConnect($this, 'bunny_stream');
    $up = vidUpload($this);
    $this->postJson("/api/v1/aul/admin/video/assets/{$up['id']}/retry", [], $this->h)->assertStatus(409);   // no falló
    $this->postJson("/api/v1/aul/admin/video/assets/{$up['id']}/uploaded", [], $this->h)->assertOk()->assertJsonPath('data.processing_status', 'error');
    expect(vidDb(fn () => (int) DB::selectOne("select count(*) as n from notifications where event_code = 'aul.video_failed' and subject_id = ?", [$up['id']])->n))->toBe(1);
    expect($this->postJson("/api/v1/aul/admin/video/assets/{$up['id']}/retry", [], $this->h)->assertStatus(409)->json('detail'))->toContain('archivo original');
    $gone = false;
    $this->postJson("/api/v1/aul/admin/video/assets/{$up['id']}/retry", [], $this->h)->assertOk()->assertJsonPath('data.processing_status', 'processing');
    $state = 4;
    $this->postJson("/api/v1/aul/admin/video/assets/{$up['id']}/refresh", [], $this->h)->assertOk()->assertJsonPath('data.processing_status', 'ready');

    // Archivado: sale de las lecciones nuevas y se puede devolver.
    $this->postJson("/api/v1/aul/admin/video/assets/{$up['id']}/archive", ['archive' => true], $this->h)->assertOk();
    $course = $this->postJson('/api/v1/aul/admin/courses', ['title' => 'Archivo '.uniqid(), 'hours' => 1], $this->h)->assertCreated()->json('data.id');
    $lesson = ['lesson_type' => 'video', 'title' => 'Mira', 'media_asset_id' => $up['id']];
    $this->postJson("/api/v1/aul/admin/courses/{$course}/lessons", $lesson, $this->h)->assertStatus(422);
    expect(collect($this->getJson('/api/v1/aul/admin/video', $this->h)->json('data.assets'))->firstWhere('id', $up['id'])['status'])->toBe('archived');
    $this->postJson("/api/v1/aul/admin/video/assets/{$up['id']}/archive", ['archive' => false], $this->h)->assertOk();
    $this->postJson("/api/v1/aul/admin/courses/{$course}/lessons", $lesson, $this->h)->assertCreated();
});
