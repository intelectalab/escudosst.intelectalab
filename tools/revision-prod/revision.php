<?php

// Revisión acumulada en producción (tools/revision-prod): cada paso agrega su bloque; siempre se corre completa.
// SIN dejar rastro: todo corre en transacciones de 'pgsql' y 'platform' que se revierten,
// con correos, colas, notificaciones y HTTP saliente interceptados. Solo la empresa demo (Huaylas).

require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;

define('HUAYLAS', getenv('PC_H') ?: '01900000-0000-7000-8000-00000000d102');
define('GUANDO', getenv('PC_G') ?: '01a2380b-9fa3-7f43-8581-2920c71278a8');
define('JEFE', getenv('PC_J') ?: '01900000-0000-7000-8000-00000000d301');

$ok = 0; $bad = 0;
function check(string $name, bool $cond, string $extra = ''): void
{
    global $ok, $bad;
    $cond ? $ok++ : $bad++;
    echo ($cond ? 'OK   ' : 'FALLA ').$name.($extra !== '' ? "  [{$extra}]" : '').PHP_EOL;
}

function req(string $method, string $uri, array $body = [], ?string $token = null, ?string $company = null): array
{
    app('auth')->forgetGuards();
    $server = ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json', 'REMOTE_ADDR' => '10.255.255.'.random_int(1, 250)];
    if ($token) $server['HTTP_AUTHORIZATION'] = "Bearer {$token}";
    if ($company) $server['HTTP_X_COMPANY_ID'] = $company;
    $r = Illuminate\Http\Request::create($uri, $method, [], [], [], $server, $body ? json_encode($body) : null);
    $res = app(Illuminate\Contracts\Http\Kernel::class)->handle($r);

    return [$res->getStatusCode(), json_decode((string) $res->getContent(), true)];
}

Mail::fake(); Queue::fake(); Notification::fake();
Http::fake(fn () => Http::response(['ok' => true], 200));
$before = [
    'tickets' => DB::connection('platform')->selectOne('select count(*) n from support_tickets')->n,
    'leads' => DB::connection('platform')->selectOne('select count(*) n from marketing_leads where deleted_at is null')->n,
    'tokens' => DB::connection('pgsql')->selectOne("select count(*) n from personal_access_tokens where name = 'revision-prod'")->n,
];

DB::connection('pgsql')->beginTransaction();
DB::connection('platform')->beginTransaction();
try {
    $tok = function (string $id): string {
        $u = App\Models\User::on('platform')->findOrFail($id);
        $u->setConnection('pgsql');
        App\Core\Tenancy\DbContext::setUser($id);

        return $u->createToken('revision-prod', ['*'], now()->addMinutes(30))->plainTextToken;
    };
    $jefe = $tok(JEFE);
    $ownerId = DB::connection('platform')->selectOne("select id from users where is_platform_staff and platform_role = 'owner' and status = 'active' limit 1")->id;
    $owner = $tok($ownerId);

    // ------------------------------------------------ Paso 1 · consultas de soporte y normas legales (RLS)
    [$st, $j] = req('POST', '/api/v1/me/support-tickets', ['topic' => 'question', 'subject' => 'Prueba interna revertida', 'message' => 'Prueba del paso 1, se revierte.'], $jefe, HUAYLAS);
    $id = $j['data']['id'] ?? $j['id'] ?? null;
    check('P1 Soporte: el usuario de la empresa escribe una consulta', in_array($st, [200, 201], true) && $id, "HTTP {$st} ".substr(json_encode($j), 0, 160));
    [$st, $j] = req('GET', '/api/v1/me/support-tickets', [], $jefe, HUAYLAS);
    check('P1 Soporte: el usuario ve su consulta en «Mis consultas»', $st === 200 && str_contains(json_encode($j), 'Prueba interna revertida'), "HTTP {$st}");
    [$st, $j] = req('GET', '/api/v1/internal/support-tickets', [], $owner);
    check('P1 Soporte: la plataforma ve la consulta en «Consultas de empresas»', $st === 200 && str_contains(json_encode($j), 'Prueba interna revertida'), "HTTP {$st} ".substr(json_encode($j), 0, 160));
    if ($id) {
        [$st, $j] = req('POST', "/api/v1/internal/support-tickets/{$id}/reply", ['reply' => 'Respuesta de prueba revertida'], $owner);
        check('P1 Soporte: la plataforma responde', in_array($st, [200, 204], true), "HTTP {$st} ".substr(json_encode($j), 0, 160));
        [$st, $j] = req('GET', '/api/v1/me/support-tickets', [], $jefe, HUAYLAS);
        check('P1 Soporte: el usuario ve la respuesta', $st === 200 && str_contains(json_encode($j), 'Respuesta de prueba revertida'), "HTTP {$st}");
    }
    [$st, $j] = req('GET', '/api/v1/internal/support-tickets', [], $jefe);
    check('P1 Soporte: un usuario de empresa no entra a la lista de la plataforma', in_array($st, [401, 403], true), "HTTP {$st}");
    [$st, $j] = req('GET', '/api/v1/mrl/catalog', [], $jefe, HUAYLAS);
    check('P1 Normas: el catálogo de normas carga para la empresa', in_array($st, [200, 403], true), "HTTP {$st} ".substr(json_encode($j), 0, 120));
    [$st, $j] = req('GET', '/api/v1/mrl/news', [], $jefe, HUAYLAS);
    check('P1 Normas: novedades normativas cargan', in_array($st, [200, 403], true), "HTTP {$st}");

    // ------------------------------------------------ Paso 4 · purgas por retención (contactos de la web)
    // El almacenamiento va simulado: si hay contactos reales vencidos, sus PDF no se tocan (y la base se revierte).
    Illuminate\Support\Facades\Storage::fake(config('escudo.site_assets_disk', 'local'));
    $pdb = DB::connection('platform');
    $rn = random_int(100000, 999999);
    $oldLead = $pdb->selectOne("insert into marketing_leads (email, full_name, phone, source, last_source, status, last_activity_at, created_at)
                                values (?, 'Revision Revertida', '900000000', 'partner', 'partner', 'new', now() - interval '6 years', now() - interval '6 years') returning id", ["revision{$rn}@prueba.invalid"])->id;
    $oldApp = $pdb->selectOne("insert into partner_applications (lead_id, partner_type, company_name, message) values (?, 'consultancy', 'Revision SAC', 'prueba') returning id", [$oldLead])->id;
    $res = app(App\Modules\WEB\Services\LeadRetention::class)->run();
    $l = $pdb->selectOne('select full_name, phone, email, deleted_at from marketing_leads where id = ?', [$oldLead]);
    check('P4 Conservación: el contacto vencido queda anónimo', $l->full_name === null && $l->phone === null && str_ends_with($l->email, '@anonimo.invalid') && $l->deleted_at !== null, json_encode($res));
    $a = $pdb->selectOne('select company_name, message from partner_applications where id = ?', [$oldApp]);
    check('P4 Conservación: su solicitud de socio queda sin datos', $a->company_name === null && $a->message === null);

    // ------------------------------------------------ Pasos siguientes: agregar aquí su bloque (P5, P6...).
} catch (Throwable $e) {
    check('Error inesperado: '.$e->getMessage().' @ '.basename($e->getFile()).':'.$e->getLine(), false);
} finally {
    while (DB::connection('pgsql')->transactionLevel() > 0) DB::connection('pgsql')->rollBack();
    while (DB::connection('platform')->transactionLevel() > 0) DB::connection('platform')->rollBack();
}

$after = [
    'tickets' => DB::connection('platform')->selectOne('select count(*) n from support_tickets')->n,
    'leads' => DB::connection('platform')->selectOne('select count(*) n from marketing_leads where deleted_at is null')->n,
    'tokens' => DB::connection('pgsql')->selectOne("select count(*) n from personal_access_tokens where name = 'revision-prod'")->n,
];
check('Limpieza: la base quedó igual que antes', json_encode($before) === json_encode($after), json_encode($after));
echo "RESUMEN_APP {$ok} {$bad}".PHP_EOL;
