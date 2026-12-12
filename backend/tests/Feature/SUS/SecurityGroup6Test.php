<?php

// Grupo 6 (docs/10): fotos sin EXIF en todas las subidas (§6), antivirus de las subidas (§6) y baja de la suscripción
// con retención (docs/06 §20, docs/03 §8).
//
// La conexión 'platform' no entra en la transacción de la prueba: se guarda el estado de la suscripción de Agro y de sus
// módulos y se restaura después, igual que en AccountsTest.

use App\Core\Auth\Permissions;
use App\Core\Support\ImageClean;
use App\Modules\SUS\Services\RenewalService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;

// subscriptionOf() y flagMode() vienen de AccountsTest; si este archivo corre solo, se definen aquí.
if (! function_exists('subscriptionOf')) {
    function subscriptionOf(string $companyId): object
    {
        return DB::connection('platform')->selectOne('select s.id, s.status from subscriptions s where s.company_id = ? and s.deleted_at is null order by s.started_at desc limit 1', [$companyId]);
    }
}
if (! function_exists('flagMode')) {
    function flagMode(string $companyId, string $module): string
    {
        return DB::connection('platform')->selectOne('select mode from feature_flags where company_id = ? and module_code = ? and deleted_at is null', [$companyId, $module])->mode;
    }
}

/** JPEG de $w × $h con un bloque EXIF (orientación $orientation y un texto que simula el GPS del celular). */
function jpegWithExif(int $w, int $h, int $orientation = 1): string
{
    $img = imagecreatetruecolor($w, $h);
    imagefilledrectangle($img, 0, 0, (int) ($w / 2), $h, imagecolorallocate($img, 200, 30, 30));
    ob_start();
    imagejpeg($img, null, 90);
    $jpeg = (string) ob_get_clean();
    imagedestroy($img);
    $soft = "GPS-12.0464S-77.0428W\0";
    // TIFF little-endian con 2 entradas: orientación (0x0112) y «Software» (0x0131, texto con la ubicación de prueba).
    $tiff = "II*\0".pack('V', 8).pack('v', 2)
        .pack('vvVvv', 0x0112, 3, 1, $orientation, 0)
        .pack('vvVV', 0x0131, 2, strlen($soft), 8 + 2 + 24 + 4)
        .pack('V', 0).$soft;
    $app1 = "Exif\0\0".$tiff;

    return "\xFF\xD8\xFF\xE1".pack('n', strlen($app1) + 2).$app1.substr($jpeg, 2);
}

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
    $db = DB::connection('platform');
    $this->sub = $db->selectOne('select id, status, cancel_at, cancelled_at, cancel_reason, current_period_end, grace_until from subscriptions where company_id = ? and deleted_at is null order by started_at desc limit 1', [AGRO_ID]);
    $this->flags = $db->select('select id, mode, source from feature_flags where company_id = ?', [AGRO_ID]);
    $this->retention = $db->selectOne('select data_retention_until from companies where id = ?', [AGRO_ID])->data_retention_until;
    $db->update("update subscriptions set status = 'active', grace_until = null, cancel_at = null, cancel_reason = null,
                        current_period_end = now() + interval '20 days' where id = ?", [$this->sub->id]);
    $db->select('select refresh_feature_flags(?)', [AGRO_ID]);
    // El administrador de la cuenta (en la base demo, Agro solo tiene un Jefe SST: dentro de la transacción de la prueba).
    // El token se pide antes de cambiar el rol (el administrador de cuenta exige MFA para ingresar).
    $this->h = authHeaders(tokenFor(ESENCIAL_EMAIL), AGRO_ID);
    setRoleG6('account_admin');
});

function setRoleG6(string $role): void
{
    DB::select("select set_config('app.company_id', ?, false)", [AGRO_ID]);
    DB::update('update memberships set role_id = (select id from roles where account_id is null and code = ?)
                 where company_id = ? and user_id = (select id from app_auth_lookup_user(?))', [$role, AGRO_ID, ESENCIAL_EMAIL]);
    Permissions::flush();
}

afterEach(function () {
    DB::connection('pgsql')->rollBack(0);
    $db = DB::connection('platform');
    $db->transaction(function () use ($db) {
        $s = $this->sub;
        $db->update('update subscriptions set status = ?, cancel_at = ?, cancelled_at = ?, cancel_reason = ?, current_period_end = ?, grace_until = ? where id = ?',
            [$s->status, $s->cancel_at, $s->cancelled_at, $s->cancel_reason, $s->current_period_end, $s->grace_until, $s->id]);
        foreach ($this->flags as $f) {
            $db->update('update feature_flags set mode = ?, source = ? where id = ?', [$f->mode, $f->source, $f->id]);
        }
        $db->update('update companies set data_retention_until = ? where id = ?', [$this->retention, AGRO_ID]);
        $db->update("update legal_parameters set value = 'por_definir' where company_id is null and key = 'subscription_cancelled_retention_days'");
    });
});

it('las fotos subidas se guardan re-codificadas: sin EXIF, giradas según la orientación', function () {
    $h = $this->h + ['Accept' => 'application/json'];
    $raw = jpegWithExif(40, 20, 6);   // 6 = girar 90° a la derecha para verla derecha
    expect($raw)->toContain('GPS-12.0464S');

    $id = $this->post('/api/v1/files', ['file' => UploadedFile::fake()->createWithContent('foto.jpg', $raw), 'module' => 'ACT'], $h)->assertCreated()->json('data.id');
    $f = DB::selectOne('select bucket, object_key, exif_stripped, size_bytes, encode(sha256, \'hex\') as sha from files where id = ?', [$id]);
    $stored = Storage::disk($f->bucket)->get($f->object_key);
    expect($f->exif_stripped)->toBeTrue()
        ->and($stored)->not->toContain('GPS-12.0464S')
        ->and($stored)->not->toContain("Exif\0\0")
        ->and((int) $f->size_bytes)->toBe(strlen($stored))
        ->and($f->sha)->toBe(hash('sha256', $stored));
    [$w, $hh] = getimagesizefromstring($stored);
    expect([$w, $hh])->toBe([20, 40]);   // quedó derecha

    // PNG y WebP conservan su formato; un PDF no se toca.
    foreach (['image/png' => fn ($i) => imagepng($i), 'image/webp' => fn ($i) => imagewebp($i)] as $mime => $enc) {
        $img = imagecreatetruecolor(8, 8);
        ob_start();
        $enc($img);
        $bytes = (string) ob_get_clean();
        $clean = ImageClean::bytes($bytes, $mime);
        expect($clean)->not->toBeNull()->and((new finfo(FILEINFO_MIME_TYPE))->buffer($clean))->toBe($mime);
    }
    expect(ImageClean::handles('application/pdf'))->toBeFalse();

    // Una «imagen» que no se puede leer se rechaza.
    $this->post('/api/v1/files', ['file' => UploadedFile::fake()->createWithContent('rota.jpg', "\xFF\xD8\xFF\xE0".str_repeat('x', 300)), 'module' => 'ACT'], $h)
        ->assertStatus(422)->assertJsonPath('detail', 'La imagen está dañada o no se puede leer. Ábrela y guárdala de nuevo, o sube otra.');
});

it('con el antivirus configurado, si no responde no se guarda el archivo; sin configurar no interviene', function () {
    $h = $this->h + ['Accept' => 'application/json'];
    config(['escudo.antivirus.host' => '127.0.0.1', 'escudo.antivirus.port' => 9, 'escudo.antivirus.timeout' => 5]);
    $before = (int) DB::selectOne('select count(*) as n from files where company_id = ?', [AGRO_ID])->n;
    $this->post('/api/v1/files', ['file' => UploadedFile::fake()->createWithContent('doc.pdf', samplePdfForTests()), 'module' => 'DOC'], $h)
        ->assertStatus(503)->assertJsonPath('title', 'No pudimos revisar el archivo');
    expect((int) DB::selectOne('select count(*) as n from files where company_id = ?', [AGRO_ID])->n)->toBe($before);

    config(['escudo.antivirus.host' => '']);
    $this->post('/api/v1/files', ['file' => UploadedFile::fake()->createWithContent('doc.pdf', samplePdfForTests()), 'module' => 'DOC'], $h)->assertCreated();
});

it('el administrador programa la baja, la revierte, y al terminar el periodo queda cancelada en solo lectura', function () {
    Mail::fake();
    $h = $this->h;
    $db = DB::connection('platform');

    $this->postJson('/api/v1/me/subscription/cancel', [], $h)->assertStatus(422);
    $this->postJson('/api/v1/me/subscription/cancel', ['reason' => 'Cerramos la operación'], $h)->assertOk()->assertJsonPath('data.status', 'pending_cancellation');
    expect(subscriptionOf(AGRO_ID)->status)->toBe('pending_cancellation')
        ->and(flagMode(AGRO_ID, 'IPC'))->toBe('enabled');   // sigue activa hasta el fin del periodo
    $this->getJson('/api/v1/me/subscription/detail', $h)->assertOk()->assertJsonPath('data.plan.cancel_reason', 'Cerramos la operación');
    $this->postJson('/api/v1/me/subscription/cancel', ['reason' => 'Otra vez'], $h)->assertStatus(409);
    expect(DB::selectOne("select count(*) as n from notifications where company_id = ? and event_code = 'subscription.cancel_requested'", [AGRO_ID])->n)->toBeGreaterThan(0);

    $this->postJson('/api/v1/me/subscription/cancel/revert', [], $h)->assertOk()->assertJsonPath('data.status', 'active');
    expect(subscriptionOf(AGRO_ID)->status)->toBe('active');

    // Se vuelve a programar y termina el periodo: el proceso diario la cancela. Retención «por definir»: sin fecha de fin.
    $this->postJson('/api/v1/me/subscription/cancel', ['reason' => 'Cerramos la operación'], $h)->assertOk();
    $db->update("update subscriptions set cancel_at = now() - interval '1 hour', current_period_end = now() - interval '1 hour' where id = ?", [$this->sub->id]);
    expect(app(RenewalService::class)->run()['cancelled'])->toBe(1);
    $s = $db->selectOne('select status, cancelled_at from subscriptions where id = ?', [$this->sub->id]);
    expect($s->status)->toBe('cancelled')->and($s->cancelled_at)->not->toBeNull()
        ->and(flagMode(AGRO_ID, 'IPC'))->toBe('read_only')
        ->and($db->selectOne('select data_retention_until from companies where id = ?', [AGRO_ID])->data_retention_until)->toBeNull();

    // Con el parámetro definido, la retención tiene fecha.
    $db->update("update subscriptions set status = 'pending_cancellation' where id = ?", [$this->sub->id]);
    $db->update("update legal_parameters set value = '30' where company_id is null and key = 'subscription_cancelled_retention_days'");
    expect(app(RenewalService::class)->run()['cancelled'])->toBe(1)
        ->and($db->selectOne('select data_retention_until from companies where id = ?', [AGRO_ID])->data_retention_until)->toBe(now('America/Lima')->addDays(30)->toDateString());
});

it('solo el administrador de la cuenta da de baja la suscripción', function () {
    setRoleG6('sst_manager');
    $this->postJson('/api/v1/me/subscription/cancel', ['reason' => 'Cerramos la operación'], $this->h)
        ->assertForbidden();
    expect(subscriptionOf(AGRO_ID)->status)->toBe('active');
});
