<?php

// Decisiones de seguridad aprobadas el 22/12 (grupo B):
//  - Adjuntos médicos: abrir un archivo con is_medical por /files pide la misma clave médica que los datos clínicos de EMO,
//    VMD y DES (401 reauth_required; con la clave, 200). Los archivos que no son médicos no cambian.
//  - Avisos críticos: pasan por encima de lo que la PERSONA apagó en sus preferencias (llegan por correo), pero no de la
//    regla de la EMPRESA (aviso desactivado = no se envía).

use App\Core\Auth\Permissions;
use App\Modules\NOT\AlertDelivery;
use App\Modules\NOT\AlertMail;
use App\Modules\SUS\Services\AccountsService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
});

afterEach(function () {
    DB::connection('pgsql')->rollBack(0);   // como en NOT/AlertDeliveryTest: AccountsService::withCompany deja la transacción abierta
    app('auth')->forgetGuards();
    Permissions::flush();
});

/** El usuario Esencial atiende como médico ocupacional de Huaylas (solo durante la prueba); devuelve su id. */
function decisionesBDoctor(): string
{
    DB::select("select set_config('app.company_id', ?, false)", [AGRO_ID]);
    $uid = DB::selectOne('select id from users where email = ?', [ESENCIAL_EMAIL])->id;
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    $role = DB::selectOne("select id from roles where account_id is null and code = 'occupational_doctor'")->id;
    DB::insert("insert into memberships (company_id, user_id, role_id, status, accepted_at) values (?, ?, ?, 'active', now())", [HUAYLAS_ID, $uid, $role]);
    DB::select("select set_config('app.company_id', '', false)");

    return $uid;
}

/** Archivo de Huaylas subido por $uid (médico o no), guardado en el disco local falso. */
function decisionesBFile(string $uid, bool $medical, string $content): string
{
    $id = (string) Str::uuid7();
    $key = HUAYLAS_ID.'/'.($medical ? 'EMO' : 'DOC')."/{$id}/{$id}.pdf";
    Storage::disk('local')->put($key, $content);
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    DB::insert("insert into files (id, company_id, bucket, object_key, original_name, mime_type, size_bytes, sha256, module_code, status, exif_stripped, uploaded_by, is_medical)
                values (?, ?, 'local', ?, 'informe.pdf', 'application/pdf', ?, decode(?, 'hex'), ?, 'available', false, ?, ?)",
        [$id, HUAYLAS_ID, $key, strlen($content), hash('sha256', $content), $medical ? 'EMO' : 'DOC', $uid, $medical ? 'true' : 'false']);
    DB::select("select set_config('app.company_id', '', false)");

    return $id;
}

it('los adjuntos médicos no se guardan en los archivos generales: solo en la base médica, que pide la clave médica', function () {
    // Decisión 3 (22/12): abrir un adjunto médico pide la clave médica. La base ya lo garantiza: files no acepta archivos
    // médicos (ck_files_1); los médicos van a medical_exam_files en la base médica, cuyas lecturas exigen la re-autenticación.
    // FilesController además pide la clave si algún día un archivo médico llegara a files (defensa adicional).
    $uid = decisionesBDoctor();
    expect(fn () => decisionesBFile($uid, true, "%PDF-1.4\n"))->toThrow(QueryException::class, 'ck_files_1');
});

it('un archivo que no es médico se abre igual que antes, sin clave médica', function () {
    Storage::fake('local');
    $uid = decisionesBDoctor();
    $pdf = "%PDF-1.4\n% procedimiento\n";
    $file = decisionesBFile($uid, false, $pdf);
    $doc = authHeaders(tokenFor(ESENCIAL_EMAIL), HUAYLAS_ID);

    expect($this->get("/api/v1/files/{$file}", $doc)->assertOk()->streamedContent())->toBe($pdf);
});

// ---------------------------------------------------------------- Avisos críticos

function decisionesBNotify(string $uid, string $priority): string
{
    return app(AccountsService::class)->withCompany(ANDINAS_ID, fn ($db) => $db->selectOne(
        "insert into notifications (company_id, event_code, subject_type, subject_id, recipient_user_id, title, body, link, priority, dedupe_key)
         values (?, 'acc.event_registered', 'sst_events', ?, ?, 'Accidente mortal registrado: EV-B', 'Accidente mortal EV-B en Planta.', '/m/acc', ?, ?) returning id",
        [ANDINAS_ID, (string) Str::uuid(), $uid, $priority, 'acc.event_registered:'.Str::random(8).':'.$uid])->id);
}

/** @return list<array{0: string, 1: string, 2: ?string}> canal, estado y código de las entregas por correo */
function decisionesBEmail(string $notification): array
{
    return array_map(fn ($r) => [$r->channel, $r->status, $r->error_code], app(AccountsService::class)->withCompany(ANDINAS_ID,
        fn ($db) => $db->select("select channel, status, error_code from notification_deliveries where notification_id = ? and channel = 'email' order by attempted_at", [$notification])));
}

function decisionesBRun(): void
{
    app(AccountsService::class)->withCompany(ANDINAS_ID, fn ($db) => app(AlertDelivery::class)->forCompany($db, ANDINAS_ID));
}

it('un aviso crítico llega por correo aunque la persona apagó ese correo; uno no crítico respeta su preferencia', function () {
    Mail::fake();
    $uid = DB::connection('platform')->selectOne('select id from users where email = ?', [PROFESIONAL_EMAIL])->id;
    app(AccountsService::class)->withCompany(ANDINAS_ID, function ($db) use ($uid) {
        $db->update('update user_notification_prefs set deleted_at = now() where company_id = ? and user_id = ? and deleted_at is null', [ANDINAS_ID, $uid]);
        $db->insert("insert into user_notification_prefs (company_id, user_id, channel, event_category, enabled) values (?, ?, 'email', 'acc', false)", [ANDINAS_ID, $uid]);
    });
    $critical = decisionesBNotify($uid, 'critical');
    $high = decisionesBNotify($uid, 'high');

    decisionesBRun();

    expect(decisionesBEmail($critical))->toBe([['email', 'sent', null]])
        ->and(decisionesBEmail($high))->toBe([['email', 'suppressed', 'preference_off']]);
    Mail::assertSent(AlertMail::class, fn ($m) => $m->hasTo(PROFESIONAL_EMAIL) && $m->title === 'Accidente mortal registrado: EV-B');
});

it('un aviso crítico no se envía si la empresa desactivó ese aviso en sus reglas', function () {
    Mail::fake();
    $uid = DB::connection('platform')->selectOne('select id from users where email = ?', [PROFESIONAL_EMAIL])->id;
    app(AccountsService::class)->withCompany(ANDINAS_ID, function ($db) {
        $db->update("update notification_rules set deleted_at = now() where company_id = ? and event_code = 'acc.event_registered' and deleted_at is null", [ANDINAS_ID]);
        $db->insert("insert into notification_rules (company_id, event_code, name, module_code, recipients_spec, channels, is_active, template_code, priority)
                     values (?, 'acc.event_registered', 'Accidente registrado', 'ACC', '{}'::jsonb, '{in_app,email}'::text[], false, 'acc.event_registered', 'critical')", [ANDINAS_ID]);
    });
    $critical = decisionesBNotify($uid, 'critical');

    decisionesBRun();

    expect(decisionesBEmail($critical))->toBe([['email', 'suppressed', 'rule_off']]);
    Mail::assertNothingSent();
});
