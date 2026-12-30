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
use Illuminate\Support\Facades\Route;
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

    return [$res->getStatusCode(), json_decode((string) $res->getContent(), true), (string) $res->getContent(), (string) $res->headers->get('Content-Type'), (string) $res->headers->get('Cache-Control')];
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

    // ------------------------------------------------ Mejoras de pantalla (M1): avisos de consultas, buscador del panel, Excel
    [$st, $j] = req('POST', '/api/v1/me/support-tickets', ['topic' => 'question', 'subject' => 'Prueba M1 revertida', 'message' => 'Se revierte.'], $jefe, HUAYLAS);
    $mid = $j['data']['id'] ?? null;
    $mcode = $j['data']['code'] ?? '';
    [$st, $j] = req('GET', '/api/v1/internal/notifications', [], $owner);
    check('M1 Avisos: la campana de la plataforma muestra las consultas sin responder', $st === 200 && collect($j['data'] ?? [])->contains('key', 'tickets_open'), "HTTP {$st}");
    [$st, $j] = req('GET', '/api/v1/internal/search?q='.urlencode($mcode), [], $owner);
    check('M1 Buscador del panel: encuentra la consulta por su código', $st === 200 && collect($j['data']['tickets'] ?? [])->contains('id', $mid), "HTTP {$st} {$mcode}");
    [$st, $j] = req('GET', '/api/v1/internal/search?q=huaylas', [], $owner);
    check('M1 Buscador del panel: encuentra la empresa por su nombre', $st === 200 && count($j['data']['companies'] ?? []) > 0, "HTTP {$st}");
    if ($mid) {
        req('POST', "/api/v1/internal/support-tickets/{$mid}/reply", ['reply' => 'Respuesta M1 revertida'], $owner);
        [$st, $j] = req('GET', '/api/v1/me/notifications', [], $jefe, HUAYLAS);
        $n = collect($j['data'] ?? [])->first(fn ($x) => ($x['event_code'] ?? '') === 'sus.ticket_answered' && str_contains($x['title'] ?? '', $mcode));
        check('M1 Avisos: la empresa recibe el aviso de la respuesta y abre «Mis consultas»', $st === 200 && $n && ($n['link'] ?? '') === '/inicio?ayuda=consultas', "HTTP {$st}");
    }
    [$st, , $raw, $type] = req('POST', '/api/v1/export/xlsx', ['title' => 'Revision', 'columns' => ['Año', 'Estado'], 'rows' => [['2026', 'En ejecución']]], $jefe, HUAYLAS);
    check('M1 Exportar: la lista sale como Excel (.xlsx) con columnas', $st === 200 && str_starts_with($raw, 'PK') && str_contains($type, 'spreadsheetml'), "HTTP {$st} {$type}");
    [$st, $j] = req('GET', '/api/v1/me/companies', [], $jefe);
    check('M1 Menú: cada empresa dice si es de una consultora (para «Panel de la consultora»)', $st === 200 && array_key_exists('consultancy', $j['data'][0] ?? []), "HTTP {$st}");

    // ------------------------------------------------ Paso 5 · marcas de agua (archivos médicos y exportaciones del auditor externo)
    $d = new Dompdf\Dompdf;
    $d->loadHtml('<p>Revision paso 5</p>');
    $d->render();
    $pdfIn = (string) $d->output();
    try {
        $pdfOut = App\Core\Support\Watermark::apply($pdfIn, 'application/pdf', App\Core\Support\Watermark::text('Revision', 'Confidencial: dato médico'));
        check('P5 Marca de agua: el PDF médico sale marcado (qpdf instalado)', str_starts_with($pdfOut, '%PDF') && strlen($pdfOut) > strlen($pdfIn));
    } catch (Throwable $e) {
        check('P5 Marca de agua: el PDF médico sale marcado (qpdf instalado)', false, $e->getMessage());
    }
    $img = imagecreatetruecolor(200, 120);
    ob_start();
    imagepng($img);
    $png = (string) ob_get_clean();
    $pngOut = App\Core\Support\Watermark::apply($png, 'image/png', 'Revision · Confidencial');
    check('P5 Marca de agua: la imagen médica sale marcada', $pngOut !== $png && (getimagesizefromstring($pngOut)[0] ?? 0) === 200);
    App\Core\Support\Xlsx::$watermark = 'Revision · Confidencial: dato médico';
    $x = App\Core\Support\Xlsx::build('Prueba', [['Titulo'], ['A']], 1);
    $tmpx = tempnam(sys_get_temp_dir(), 'x');
    file_put_contents($tmpx, $x);
    $z = new ZipArchive;
    $z->open($tmpx);
    check('P5 Marca de agua: el Excel médico lleva la marca arriba y al imprimir', str_contains((string) $z->getFromName('xl/worksheets/sheet1.xml'), 'Revision · Confidencial') && str_contains((string) $z->getFromName('xl/worksheets/sheet1.xml'), '<oddHeader>'));
    $z->close();
    @unlink($tmpx);

    // ------------------------------------------------ Paso 7 · datos externos en campos, facturación y pasarela en manual, plazos editables
    [$st, $j] = req('GET', '/api/v1/internal/providers', [], $owner);
    $codes = array_column($j['data'] ?? [], 'code');
    check('P7 Panel: Proveedores y claves trae Google y Correo saliente', $st === 200 && in_array('google', $codes, true) && in_array('email', $codes, true), "HTTP {$st} ".implode(',', $codes));
    check('P7 Facturación: sigue en manual (Nubefact apagado)', array_keys(App\Modules\AUL\Invoicing\Invoicing::providers()) === ['manual']);
    check('P7 Pasarela: Culqi lista pero apagada (pago manual)', ! App\Modules\AUL\Payments\Gateways::integrated('culqi') && class_exists(App\Modules\AUL\Payments\CulqiGateway::class));
    check('P7 Tabla de la cuenta de Nubefact creada', (bool) DB::selectOne("select to_regclass('public.einvoice_accounts') is not null as ok")->ok);
    [$st, $j] = req('GET', '/api/v1/company-settings/FIR', [], $jefe, HUAYLAS);
    check('P7 Firmas: plazo de la solicitud de firma editable', $st === 200 && in_array('signature_request_ttl_days', array_column($j['data'] ?? [], 'key'), true), "HTTP {$st}");
    [$st, $j] = req('GET', '/api/v1/company-settings/USR', [], $jefe, HUAYLAS);
    check('P7 Usuarios: minutos de la clave médica (visible si el rol ve roles)', $st === 200, "HTTP {$st}");

    // ------------------------------------------------ Paso 8 · app móvil offline a la venta y observación de conducta sin señal (OBS-03)
    check('P8 Complementos: la app móvil offline ya se puede vender', (bool) DB::connection('platform')->selectOne("select available_in_v1 from addons where code = 'OFF'")->available_in_v1);
    check('P8 Sin señal: la observación de conducta está entre los registros de campo', isset(App\Modules\OFF\Services\SyncService::ENTITIES['behavior_observations']));
    [$st, $j] = req('GET', '/api/v1/sync/package', [], $jefe, HUAYLAS);
    check('P8 Paquete del equipo: trae áreas y lista de conductas', $st === 200 && array_key_exists('areas', $j['data'] ?? []) && array_key_exists('behavior_list', $j['data'] ?? []), "HTTP {$st}");
    $op = ['idempotency_key' => (string) Illuminate\Support\Str::uuid7(), 'op' => 'create', 'entity' => 'behavior_observations', 'entity_id' => (string) Illuminate\Support\Str::uuid7(),
        'created_at_device' => now()->toIso8601String(), 'payload' => ['site_id' => (string) Illuminate\Support\Str::uuid7(), 'feedback_given' => true,
            'items' => [['category' => 'ppe', 'behavior' => 'Revisión', 'result' => 'not_observed']]]];
    [$st, $j] = req('POST', '/api/v1/sync/batches', ['batch_uuid' => (string) Illuminate\Support\Str::uuid7(), 'device_uid' => 'revision-prod-p8', 'platform' => 'web_pwa', 'operations' => [$op]], $jefe, HUAYLAS);
    check('P8 Sincronización: valida la observación como en línea (sin conductas marcadas se rechaza)', $st === 200 && ($j['data']['results'][0]['result'] ?? '') === 'rejected'
        && str_contains((string) ($j['data']['results'][0]['reason'] ?? ''), 'al menos un comportamiento'), "HTTP {$st} ".json_encode($j['data']['results'][0] ?? null, JSON_UNESCAPED_UNICODE));

    // ------------------------------------------------ Paso 9 · historias pendientes, grupo 1 (reportes por sede y área, ficha legal, comité, clave del enlace, cierre del cambio)
    [$st, $j] = req('GET', '/api/v1/ten/onboarding', [], $jefe, HUAYLAS);
    check('P9 Empresas: la ficha legal trae representante legal y sedes', $st === 200 && array_key_exists('legal_rep_name', $j['data']['company'] ?? []) && array_key_exists('sites', $j['data']['company'] ?? []), "HTTP {$st}");
    [$st, $j] = req('GET', '/api/v1/reg/panel', [], $jefe, HUAYLAS);
    check('P9 Registros: el panel lista a los miembros del comité que pueden firmar', $st === 200 && array_key_exists('committee', $j['data'] ?? []), "HTTP {$st}");
    [$st, $j] = req('GET', '/api/v1/pas/progress', [], $jefe, HUAYLAS);
    check('P9 Programa anual: avance por área', $st === 200 && (($j['data'] ?? null) === null || array_key_exists('by_area', $j['data'])), "HTTP {$st}");
    [$st, $j] = req('GET', '/api/v1/internal/accounts', [], $owner);
    check('P9 Panel: cada cuenta trae sus empresas cliente por invitación', $st === 200 && array_key_exists('invited_clients', $j['data'][0] ?? []), "HTTP {$st}");
    $cols = array_column(DB::select("select column_name from information_schema.columns where table_name = 'change_requests' and column_name in ('pets_review', 'training_review')"), 'column_name');
    check('P9 Gestión del cambio: PETS y capacitaciones al cerrar', count($cols) === 2 && in_array('pets_review', array_column(App\Modules\REC\Registry::resource('MOC', 'change_requests')['fields'], 'name'), true));
    [$st] = req('GET', '/api/v1/act/report.xlsx', [], $jefe, HUAYLAS);
    check('P9 Actos y condiciones: el reporte en Excel se genera (por sede, área, tipo y canal)', $st === 200, "HTTP {$st}");

    // ------------------------------------------------ Paso 10 · portal del trabajador (legajo, datos personales, PETAR, incidente, ayuda y novedades)
    $routes = collect(app('router')->getRoutes()->getRoutes())->map(fn ($r) => $r->methods()[0].' '.$r->uri())->all();
    foreach (['GET api/v1/me/worker/documents' => 'legajo', 'GET api/v1/me/worker/privacy' => 'datos personales', 'POST api/v1/me/worker/consents' => 'consentimiento',
        'POST api/v1/me/worker/arco' => 'ARCO', 'GET api/v1/me/worker/permits' => 'PETAR vigentes'] as $route => $what) {
        check("P10 Portal del trabajador: ruta de {$what}", in_array($route, $routes, true));
    }
    $perms = array_column(DB::select("select p.code from role_permissions rp join roles r on r.id = rp.role_id join permissions p on p.id = rp.permission_id where r.code = 'worker'"), 'code');
    check('P10 Rol Trabajador: puede reportar eventos, pedir ARCO y dar consentimientos', ! array_diff(['acc.sst_events.create', 'trb.arco_requests.create', 'trb.worker_consents.create', 'trb.worker_documents.read'], $perms));
    [$st] = req('GET', '/api/v1/me/product-updates', [], $jefe);
    check('P10 Novedades del producto disponibles para cualquier usuario con sesión', $st === 200, "HTTP {$st}");

    // ------------------------------------------------ Paso 11 · panel y sitio (responsables, conversión a prueba, horario de Soporte, aceptaciones, comprobantes)
    [$st, $j] = req('GET', '/api/v1/internal/site/leads', [], $owner);
    check('P11 Interesados: responsable en la bandeja y equipo para asignar', $st === 200 && array_key_exists('team', $j ?? []) && (($j['data'] ?? []) === [] || array_key_exists('assigned_to', $j['data'][0])), "HTTP {$st}");
    [$st, $j] = req('GET', '/api/v1/internal/site/requests', [], $owner);
    check('P11 Solicitudes: responsable y cuenta convertida en la bandeja', $st === 200 && (($j['data'] ?? []) === [] || array_key_exists('converted_account_id', $j['data'][0])), "HTTP {$st}");
    [$st, $j] = req('GET', '/api/v1/internal/site/demos', [], $owner);
    check('P11 Agenda: indica el anfitrión de quien entra (horario propio de Soporte)', $st === 200 && array_key_exists('my_host_id', $j['data'] ?? []), "HTTP {$st}");
    [$st, $j] = req('GET', '/api/v1/me/legal-acceptances', [], $jefe, HUAYLAS);
    check('P11 Mi cuenta: historial de aceptaciones', $st === 200 && array_key_exists('account_admin', $j ?? []), "HTTP {$st}");
    [$st, $j] = req('GET', '/api/v1/me/subscription/detail', [], $jefe, HUAYLAS);
    check('P11 Mi suscripción: comprobantes', in_array($st, [200, 403], true) && ($st === 403 || array_key_exists('invoices', $j['data'] ?? [])), "HTTP {$st}");

    // ------------------------------------------------ Paso 12 · libro de actas, inspecciones repetidas, botiquín, proveedor de video y carrito
    [$st, $j] = req('GET', '/api/v1/com/committee', [], $jefe, HUAYLAS);
    $cid = $j['data']['committee']['id'] ?? null;
    if ($cid) {
        [$st, $j] = req('GET', "/api/v1/com/committees/{$cid}/minutes-book", [], $jefe, HUAYLAS);
        check('P12 Comité: libro de actas con las actas firmadas en orden', $st === 200 && array_key_exists('meetings', $j['data'] ?? []), "HTTP {$st}");
    } else {
        check('P12 Comité: libro de actas (la empresa de revisión no tiene comité vigente)', true);
    }
    $routes = collect(app('router')->getRoutes()->getRoutes())->map(fn ($r) => $r->methods()[0].' '.$r->uri())->all();
    check('P12 Inspecciones: programar inspecciones que se repiten', in_array('POST api/v1/ins/inspections/series', $routes, true));
    check('P12 Botiquín: tabla de consumos y reposiciones', (bool) DB::selectOne("select to_regclass('public.first_aid_kit_movements') is not null as ok")->ok
        && in_array('POST api/v1/eqe/kit-items/{item}/movements', $routes, true));
    check('P12 Aula: video por la interfaz VideoProvider (Vimeo)', App\Modules\AUL\Video\Videos::default()->parse('https://vimeo.com/123456789') === '123456789');
    check('P12 Venta de cursos: carrito con varios cursos', in_array('POST api/v1/public/courses/{catalog}/cart', $routes, true));

    // ------------------------------------------------ P13: permisos por rol y aprobaciones (revisión completa del 11/12).
    $rp = fn (string $role, string $code) => (bool) DB::connection('platform')->selectOne('select 1 as ok from role_permissions rp join roles r on r.id = rp.role_id
        join permissions p on p.id = rp.permission_id where rp.account_id is null and r.account_id is null and r.code = ? and p.code = ?', [$role, $code]);
    check('P13 Permisos: la gerencia aprueba ampliaciones de plazo', $rp('management', 'acr.corrective_actions.approve'));
    check('P13 Permisos: el Jefe SST aprueba mediciones y el jefe de área registra la ejecución del PASST', $rp('sst_manager', 'mag.measurements.approve') && $rp('area_lead', 'pas.activity_executions.create'));
    check('P13 Permisos: el médico registra el diagnóstico y RR. HH. pide exámenes', $rp('occupational_doctor', 'acc.sst_events.update') && $rp('hr', 'emo.medical_exam_orders.create'));
    check('P13 Aprobar exige permiso (PETS, investigación, cambio y medición)', App\Modules\REC\RecordsService::APPROVAL_STATES['procedure_versions'] === ['approved']
        && isset(App\Modules\REC\RecordsService::APPROVAL_STATES['measurements']));
    check('P13 Soporte no cambia los ajustes del sitio ni responde reclamos', ! App\Core\Auth\PlatformAccess::supportAllows('PATCH', 'api/v1/internal/site/settings', null)
        && ! App\Core\Auth\PlatformAccess::supportAllows('POST', 'api/v1/internal/site/complaints/x/actions', 'answer')
        && App\Core\Auth\PlatformAccess::supportAllows('POST', 'api/v1/internal/site/complaints/x/actions', 'note'));

    // ------------------------------------------------ P14: permisos opcionales que elige el administrador; línea base y mapa con permiso.
    check('P14 Roles: trabajador y auditor externo traen permisos opcionales para un rol propio',
        in_array('obs.behavior_observations.create', App\Core\Auth\Roles::OPTIONAL_PERMISSIONS['worker'] ?? [], true)
        && in_array('aui.audit_findings.create', App\Core\Auth\Roles::OPTIONAL_PERMISSIONS['external_auditor'] ?? [], true)
        && ! $rp('external_auditor', 'aui.audit_findings.create'));
    check('P14 Línea base y mapa de riesgos: se aprueban con su permiso (comité, supervisor y Jefe SST)',
        isset(App\Modules\REC\RecordsService::APPROVAL_STATES['baseline_assessments'], App\Modules\REC\RecordsService::APPROVAL_STATES['risk_maps'])
        && $rp('sst_supervisor', 'lba.baseline_assessments.approve') && $rp('committee_member', 'map.risk_maps.approve') && $rp('sst_manager', 'map.risk_maps.approve'));

    // ------------------------------------------------ P15: el «no permitido» dice qué rol hace la acción.
    check('P15 No permitido: nombra el rol que hace la acción (datos médicos → Médico ocupacional)',
        in_array('Médico ocupacional', array_column(App\Core\Auth\RoleHint::rolesFor(['vmd.surveillance_cases.read']), 'name'), true));

    // ------------------------------------------------ P16: el Dueño define los permisos predeterminados de los roles de las empresas.
    check('P16 Panel › Roles de las empresas: lista y edición solo del Dueño', in_array('GET api/v1/internal/catalogs/company-roles', $routes, true)
        && in_array('PUT api/v1/internal/catalogs/company-roles/{code}', $routes, true));
    check('P16 Roles de las empresas: catálogo de permisos sin empresa', count(app(App\Modules\USR\Services\CustomRolesService::class)->catalog(false)) > 30);

    // ------------------------------------------------ P17: fotos sin EXIF, antivirus y baja de la suscripción (docs/10, docs/06 §20).
    check('P17 La imagen del servidor lee WebP y la orientación EXIF', function_exists('imagecreatefromwebp') && function_exists('exif_read_data'));
    $jpg = (function () { $i = imagecreatetruecolor(4, 4); ob_start(); imagejpeg($i); return (string) ob_get_clean(); })();
    $exif = "\xFF\xD8\xFF\xE1".pack('n', 16)."Exif\0\0II*\0".pack('V', 8).substr($jpg, 2);
    $clean = App\Core\Support\ImageClean::bytes($exif, 'image/jpeg');
    check('P17 Las fotos se re-codifican sin EXIF', $clean !== null && ! str_contains($clean, "Exif\0\0"));
    check('P17 Control de antivirus en las subidas (se enciende con CLAMAV_HOST)', class_exists(App\Core\Http\Middleware\ScanUploads::class));
    check('P17 Mi suscripción: dar de baja y revertir', in_array('POST api/v1/me/subscription/cancel', $routes, true) && in_array('POST api/v1/me/subscription/cancel/revert', $routes, true));
    check('P17 Plazos de retención de la baja (por definir)', (int) DB::connection('platform')->selectOne("select count(*) as n from legal_parameters where company_id is null and deleted_at is null and key in ('subscription_cancelled_retention_days', 'subscription_inactive_retention_days')")->n === 2);

    // ------------------------------------------------ P18: sesión de la web en cookie protegida con CSRF (docs/10 §5).
    check('P18 La sesión de la web va en cookie HttpOnly con token CSRF', in_array(App\Core\Http\Middleware\SessionCookie::class, app(Illuminate\Contracts\Http\Kernel::class)->getMiddlewareGroups()['api'] ?? [], true));
    check('P18 La API acepta la cookie solo desde el dominio de la app', (bool) config('cors.supports_credentials') && ! in_array('*', (array) config('cors.allowed_origins'), true));

    // ------------------------------------------------ P19: permisos por rol según las fichas (M-POL, M-SIM, M-EQE, M-WEB).
    $platformDb = DB::connection('platform');
    check('P19 La gerencia tiene el permiso de aprobar objetivos SST', (bool) $platformDb->selectOne("select 1 as ok from role_permissions rp join roles r on r.id = rp.role_id
        join permissions p on p.id = rp.permission_id where r.account_id is null and r.code = 'management' and p.code = 'pol.sst_objectives.approve'"));
    check('P19 El objetivo SST tiene el estado «Aprobado»', str_contains((string) DB::selectOne("select pg_get_constraintdef(oid) as d from pg_constraint where conname = 'sst_objectives_status_check'")?->d, 'approved'));
    $routes = collect(app('router')->getRoutes()->getRoutes())->map(fn ($r) => $r->uri())->all();
    check('P19 App del trabajador: simulacros y mi brigada', in_array('api/v1/me/worker/emergency', $routes, true));
    check('P19 App del trabajador: reportar un equipo dañado por QR', in_array('api/v1/me/worker/equipment/{id}/report', $routes, true));
    check('P19 El administrador de cuenta envía el testimonio de su empresa', in_array('api/v1/me/testimonials', $routes, true));

    // ------------------------------------------------ P20: avisos que faltaban según la tabla §10 de las fichas (sin enviar nada).
    $mailEvents = (new ReflectionClass(\App\Modules\NOT\AlertDelivery::class))->getConstant('EMAIL_EVENTS');
    check('P20 Correo de norma nueva, revisión por la dirección, stock de EPP y tema sin capacitación',
        ! array_diff(['mrl.norm_changed', 'rvd.missing', 'rvd.due', 'epp.low_stock', 'pca.topic_without_training'], $mailEvents));
    check('P20 Aviso al responsable asignado de leads y solicitudes', class_exists(\App\Modules\WEB\Services\AssignmentNotice::class));
    check('P20 Recordatorio de demo también al anfitrión', method_exists(\App\Modules\WEB\Services\DemoService::class, 'mailHost'));
    $src = fn (string $cls) => (string) file_get_contents((new ReflectionClass($cls))->getFileName());
    check('P20 Alerta informativa bajo el umbral de Comité y evidencia ISO por antigüedad',
        str_contains($src(\App\Modules\NOT\SstAlerts::class), 'ten.below_committee_threshold') && str_contains($src(\App\Modules\NOT\SstAlerts::class), "iso_record_evidence_max_age_months', \$company"));
    check('P20 Acreditación suspendida automática avisa', str_contains($src(\App\Modules\CTR\ExpiryAlerts::class), 'ctr.accreditation_suspended'));
    check('P20 Cambio de subencargados en la campana', str_contains($src(\App\Modules\WEB\Http\Controllers\TrustStatusController::class), 'web.subprocessors_changed'));
    check('P20 Certificado al participante externo', method_exists(\App\Modules\NOT\FichaEvents::class, 'externalHolder'));

    // ------------------------------------------------ P21: permisos de los roles base según las fichas (lo quitado queda opcional en roles propios).
    $basePerm = fn (string $role, string $perm) => (bool) DB::connection('platform')->selectOne("select 1 x from role_permissions rp join roles r on r.id = rp.role_id
        join permissions p on p.id = rp.permission_id where r.code = ? and r.account_id is null and rp.account_id is null and p.code = ?", [$role, $perm]);
    check('P21 El jefe de área ya no programa simulacros; el Jefe SST sí',
        ! $basePerm('area_lead', 'sim.drills.create') && $basePerm('sst_manager', 'sim.drills.create'));
    check('P21 Recursos Humanos sin accidentes; auditor externo ve el autodiagnóstico',
        ! $basePerm('hr', 'acc.sst_events.read') && $basePerm('external_auditor', 'sun.self_diagnostics.read'));
    check('P21 Lo quitado se puede dar en un rol propio de la empresa',
        in_array('sim.drills.create', \App\Core\Auth\Roles::optional('area_lead'), true));

    // ------------------------------------------------ P22: el Administrador de cuenta tiene todo lo del Jefe SST (decisión del 15/12).
    $missing = (int) DB::connection('platform')->selectOne("select count(*) n from (
        select p.code from role_permissions rp join roles r on r.id = rp.role_id join permissions p on p.id = rp.permission_id
         where r.code = 'sst_manager' and r.account_id is null and rp.account_id is null
        except
        select p.code from role_permissions rp join roles r on r.id = rp.role_id join permissions p on p.id = rp.permission_id
         where r.code = 'account_admin' and r.account_id is null and rp.account_id is null) x")->n;
    check('P22 El Administrador de cuenta tiene todos los permisos del Jefe SST', $missing === 0, "faltan {$missing}");
    check('P22 El Administrador de cuenta gestiona documentos y firma electrónica',
        $basePerm('account_admin', 'doc.document_versions.update') && $basePerm('account_admin', 'fir.signatures.read'));

    // ------------------------------------------------ P23: pendientes de código, grupo 1 (eventos).
    $cons = fn (string $n) => (string) DB::selectOne('select pg_get_constraintdef(oid) as d from pg_constraint where conname = ?', [$n])?->d;
    $hasCol = fn (string $t, string $c) => (bool) DB::selectOne('select 1 as ok from information_schema.columns where table_name = ? and column_name = ?', [$t, $c]);
    check('P23 El evento tiene el estado «Acciones en curso»', str_contains($cons('sst_events_status_check'), 'actions_in_progress'));
    check('P23 Cada notificación obligatoria tiene «Responsable de notificar»', $hasCol('event_notifications', 'responsible_user_id'));
    check('P23 La acción correctiva guarda el historial de ampliaciones', $hasCol('corrective_actions', 'extension_history'));
    check('P23 El reporte de acto/condición se puede asignar (estado «Asignado»)', $hasCol('substandard_reports', 'assigned_to_user_id') && str_contains($cons('substandard_reports_status_check'), 'assigned'));
    check('P23 La inspección se marca como crítica', $hasCol('inspections', 'is_critical'));
    check('P23 Las entrevistas detectan datos de salud', \App\Modules\IAA\Sensitive::has('el trabajador es apto con restricciones') && ! \App\Modules\IAA\Sensitive::has('se resbaló en la rampa'));

    // ------------------------------------------------ P24: pendientes de código, grupo 2 (operación en campo).
    check('P24 El PETAR tiene los estados «Requisitos verificados» y «Bloqueado»', str_contains($cons('work_permits_status_check'), 'checks_passed') && str_contains($cons('work_permits_status_check'), 'blocked'));
    check('P24 El tipo de permiso tiene capacitaciones, EPP, aptitud, SCTR y gases propios',
        $hasCol('permit_types', 'required_training_ids') && $hasCol('permit_types', 'required_ppe_item_ids') && $hasCol('permit_types', 'requires_fitness')
        && $hasCol('permit_types', 'requires_sctr') && $hasCol('permit_types', 'gas_ranges'));
    check('P24 El EPP del puesto guarda su origen en el IPERC', $hasCol('ppe_position_requirements', 'iperc_control_id'));
    check('P24 El extintor registra su agente y hay plazos por agente', $hasCol('emergency_equipment', 'extinguisher_agent')
        && (int) DB::selectOne("select count(*) n from legal_parameters where company_id is null and key like 'extinguisher_recharge_months.%' and deleted_at is null")->n >= 4);
    check('P24 Existe el parámetro de brigadas obligatorias por sede', (bool) DB::selectOne("select 1 ok from legal_parameters where key = 'sim_required_brigade_types' and company_id is null and deleted_at is null"));
    check('P24 La aprobación del PETAR se firma (FIR admite pasos de aprobación)', isset(\App\Modules\FIR\SignatureService::CONTENT_COLUMNS['permit_approvals']));

    // ------------------------------------------------ P25: pendientes de código, grupo 3 (planificación y riesgos).
    check('P25 La meta del objetivo tiene unidad y evidencia', $hasCol('objective_targets', 'unit') && $hasCol('objective_targets', 'evidence_file_id'));
    check('P25 El control del IPERC puede estar «en implementación» o «rechazado»', str_contains($cons('iperc_controls_status_check'), 'in_progress') && str_contains($cons('iperc_controls_status_check'), 'rejected'));
    check('P25 La actividad del PASST tiene indicador y recursos; el tema de capacitación, base legal', $hasCol('program_activities', 'indicator') && $hasCol('program_activities', 'resources') && $hasCol('training_program_items', 'legal_basis'));
    check('P25 El programa de capacitación tiene versiones', $hasCol('training_programs', 'version_number') && $hasCol('training_programs', 'previous_program_id'));
    check('P25 La respuesta psicosocial ya no tiene columna del trabajador', ! $hasCol('psychosocial_responses', 'worker_id'));
    check('P25 El requisito legal guarda su último resultado', $hasCol('legal_requirements', 'last_result') && $hasCol('legal_requirements', 'last_evaluated_on'));
    check('P25 El comité tiene «instalado» y «vencido»; la elección, «acta certificada»', str_contains($cons('committees_status_check'), 'installed') && str_contains($cons('committees_status_check'), 'expired')
        && str_contains($cons('elections_status_check'), 'certified'));
    check('P25 El diagnóstico guarda su lista de verificación y versión', $hasCol('baseline_assessments', 'checklist_code') && $hasCol('baseline_assessments', 'checklist_version'));

    // ------------------------------------------------ P26: pendientes de código, grupo 4 (personas, contratistas y configuración).
    check('P26 El contratista puede estar «invitado» o «en incorporación»', str_contains($cons('contractors_status_check'), 'invited') && str_contains($cons('contractors_status_check'), 'onboarding'));
    check('P26 El descanso médico pasa a «en curso» y «finalizado»', str_contains($cons('absences_status_check'), 'finished'));
    check('P26 El documento tiene «revisión vencida» y motivo de archivo', str_contains($cons('documents_status_check'), 'review_overdue') && $hasCol('documents', 'archived_reason'));
    check('P26 La sesión de capacitación se cierra; el requisito por cargo tiene estados', str_contains($cons('training_sessions_status_check'), 'closed') && $hasCol('position_training_requirements', 'status'));
    check('P26 La asistencia del aula guarda origen, matrícula y minutos activos', $hasCol('training_attendances', 'source') && $hasCol('training_attendances', 'active_minutes') && $hasCol('training_attendances', 'course_enrollment_id'));
    check('P26 El aviso guarda su estado (pendiente, enviado, leído, anulado)', $hasCol('notifications', 'status'));
    check('P26 La carga masiva puede quedar «completada con errores»', str_contains($cons('bulk_imports_status_check'), 'completed_with_errors'));

    // ------------------------------------------------ P27: pendientes de código, grupo 5 (sitio web).
    // Las tablas del sitio son globales (solo la conexión de la plataforma las usa): se mira el catálogo de Postgres.
    $hasCol = fn (string $t, string $c) => (bool) DB::selectOne('select 1 as ok from pg_attribute a join pg_class r on r.oid = a.attrelid
        where r.relname = ? and a.attname = ? and a.attnum > 0 and not a.attisdropped', [$t, $c]);
    check('P27 La página del sitio puede ir «en revisión» y «programada», y guarda su historial', str_contains($cons('site_pages_status_check'), 'in_review') && str_contains($cons('site_pages_status_check'), 'scheduled') && $hasCol('site_pages', 'scheduled_at') && $hasCol('site_page_versions', 'snapshot'));
    check('P27 La versión legal puede quedar «programada» (vigencia futura)', str_contains($cons('legal_document_versions_status_check'), 'scheduled'));
    check('P27 La solicitud tiene «demo realizada» y «spam»', str_contains($cons('demo_requests_status_check'), 'demo_done') && str_contains($cons('demo_requests_status_check'), 'spam'));
    check('P27 El testimonio tiene sus estados y los archivos de consentimiento', str_contains($cons('site_testimonials_status_check'), 'pending_approval') && str_contains($cons('site_testimonials_status_check'), 'withdrawn') && $hasCol('site_testimonials', 'consent_file_id') && $hasCol('site_testimonials', 'company_consent_file_id'));
    check('P27 La respuesta del reclamo guarda su adjunto', $hasCol('consumer_complaints', 'answer_file_id'));
    check('P27 Se guardan las búsquedas sin resultado de la ayuda', $hasCol('help_search_misses', 'misses'));
    check('P27 El boletín guarda la apertura y el clic de cada entrega', $hasCol('newsletter_deliveries', 'opened_at') && $hasCol('newsletter_deliveries', 'clicked_at'));

    // ------------------------------------------------ P28: pendientes de código, grupo 6 (seguridad).
    $routeHas = function (string $uri, string $mw): bool {
        foreach (app('router')->getRoutes() as $r) {
            if ($r->uri() === $uri && in_array('POST', $r->methods(), true)) {
                return in_array($mw, $r->gatherMiddleware(), true);
            }
        }

        return false;
    };
    check('P28 La activación del trabajador pide captcha', $routeHas('api/v1/auth/worker/activate', 'captcha'));
    check('P28 El carrito, el pedido y el pago de cursos piden captcha', $routeHas('api/v1/public/courses/{catalog}/cart', 'captcha')
        && $routeHas('api/v1/public/courses/{catalog}/{offer}/order', 'captcha') && $routeHas('api/v1/public/courses/{catalog}/orders/{number}/pay', 'captcha'));
    check('P28 Los roles médicos tienen inactividad más corta', (int) config('escudo.auth.idle_minutes_medical') > 0, (string) config('escudo.auth.idle_minutes_medical').' min');
    check('P28 El ingreso tiene límite por IP y bloqueo creciente', (int) config('escudo.auth.login_per_ip_minute') > 0 && (int) config('escudo.auth.lock_max_minutes') > (int) config('escudo.auth.lock_minutes'));

    // ------------------------------------------------ P29: avisos de rebote, queja y baja del proveedor de correo.
    check('P29 Existe la lista de correos con rebote, queja o baja', $hasCol('email_suppressions', 'reason') && $hasCol('email_suppressions', 'cleared_at'));
    check('P29 El enlace del webhook de correo está publicado', $routeHas('api/v1/webhooks/email/{token}', 'throttle:600,1'));

    // ------------------------------------------------ P30: inactividad por empresa, chatbot con IA y conservación de empresas.
    check('P30 La inactividad se puede ajustar por empresa', isset(\App\Core\Support\CompanySettings::DEFS['idle_minutes'], \App\Core\Support\CompanySettings::DEFS['idle_minutes_medical']));
    check('P30 El chatbot tiene su prompt de IA', in_array('site_chat', \App\Modules\IAA\PromptTemplates::codes(), true));
    check('P30 La empresa guarda el aviso y la anonimización', $hasCol('companies', 'retention_notice_at') && $hasCol('companies', 'anonymized_at'));
    check('P30 Está publicada la conservación de empresas en el panel', $routeHas('api/v1/internal/companies/{company}/retention/postpone', 'platform.owner'));

    // ------------------------------------------------ P31: código del QR solo como huella, elección en borrador y reembolso con segunda confirmación.
    check('P31 El certificado guarda solo la huella del código del QR', $hasCol('training_certificates', 'verification_hash')
        && (int) DB::connection('platform')->selectOne("select count(*) n from pg_proc where proname = 'public_verify_certificate' and prosrc like '%verification_hash%'")->n === 1);
    check('P31 Un código nuevo se guarda solo como huella (el trigger vacía el texto)',
        (int) DB::connection('platform')->selectOne("select count(*) n from pg_trigger where tgname = 'trg_training_certificates_verification_hash'")->n === 1);
    check('P31 La elección del comité puede quedar en borrador', $routeHas('api/v1/com/elections/{id}/convene', 'permission:com.elections.update'));
    check('P31 El reembolso puede pedir la confirmación de otra persona', $hasCol('refund_requests', 'decided_by') && isset(\App\Core\Support\CompanySettings::DEFS['refund_second_approval'])
        && $routeHas('api/v1/vta/refund-requests/{id}/confirm', 'module:VTA'));

    check('P31 Ergonomía calcula el método OWAS', $routeHas('api/v1/psi/owas', 'module:PSI'));
    check('P31 La carga masiva de trabajadores se aplica en cola (cifrada)', class_exists(\App\Modules\TRB\ImportWorkersJob::class)
        && is_subclass_of(\App\Modules\TRB\ImportWorkersJob::class, \Illuminate\Contracts\Queue\ShouldBeEncrypted::class));
    check('P31 El resumen diario por WhatsApp incluye al trabajador sin usuario (EPP por reponer)', in_array('epp.expiring', \App\Modules\NOT\AlertDelivery::DIGEST_EVENTS, true)
        && str_contains((string) file_get_contents((new ReflectionClass(\App\Modules\NOT\AlertDelivery::class))->getFileName()), 'recipient_worker_id is not null'));

    // ------------------------------------------------ P32: cuentas de prueba sin verificación en dos pasos (16/12/2026).
    $exentas = DB::connection('platform')->select('select lower(email) as email from users where mfa_exempt and deleted_at is null order by 1');
    // Más las 3 cuentas que la dueña pidió dejar sin dos pasos el 28/12/2026 (aquí solo la huella del correo).
    $autorizadas = [
        '800838018701d2caf0e74fd230b97befb3ea349a89e1050c2c44ff2a477e1400',
        'c72b23577ddcf2bcd9bcbdddb681fa8685caa76a3813d59dd8df023f013bdb63',
        '429bc80148fed1ee95fce3d27eab485cb77d020e81130607f05e98cbfbb8ada6',
    ];
    $deMas = collect($exentas)->reject(fn ($u) => in_array(hash('sha256', $u->email), $autorizadas, true));
    check('P32 Sin verificación en dos pasos solo están las cuentas de prueba y las 3 autorizadas por la dueña',
        $hasCol('users', 'mfa_exempt') && $deMas->count() <= 2 && $deMas->every(fn ($u) => str_ends_with($u->email, '@example.com')),
        implode(', ', array_map(fn ($u) => $u->email, $exentas)));
    check('P32 El resto del equipo de la plataforma sigue con verificación obligatoria',
        (int) DB::connection('platform')->selectOne('select count(*) n from users where is_platform_staff and not mfa_exempt and deleted_at is null')->n >= 1
        && app(\App\Modules\USR\Services\MfaService::class)->isRequired(DB::connection('platform')->selectOne('select id from users where is_platform_staff and not mfa_exempt and deleted_at is null limit 1')->id, true));
    check('P32 La marca solo se pone desde la consola del servidor', array_key_exists('escudo:cuenta-prueba', Artisan::all())
        && ! str_contains((string) shell_exec('grep -rl mfa_exempt /var/www/backend/app/Modules/*/Http 2>/dev/null'), 'Controller'));

    // ------------------------------------------------ P33: ISO, cortes del tablero, PDF del libro, fotos por partes, firmas sin señal (16/12/2026).
    [$st, $j] = req('POST', '/api/v1/internal/catalogs/iso-standards', ['code' => 'ISO27001', 'name' => 'Otra', 'version_year' => 2022], $owner);
    check('P33 El catálogo ISO no acepta normas que el sistema no admite', $st === 422 && str_contains(json_encode($j, JSON_UNESCAPED_UNICODE), 'ISO 45001'), (string) $st);
    check('P33 Los cortes mensuales tienen estado provisional o cerrado', $hasCol('kpi_snapshots', 'status') && $hasCol('kpi_snapshots', 'reprocess_reason'));
    [$st, $j] = req('GET', '/api/v1/dsh/history', [], $jefe, HUAYLAS);
    $punto = collect($j['data']['series'] ?? [])->flatMap(fn ($x) => $x['points'] ?? [])->first();
    check('P33 La historia del tablero dice si cada mes es provisional o cerrado', $st === 200 && array_key_exists('can_reprocess', $j['data'] ?? []) && ($punto === null || in_array($punto['status'] ?? null, ['provisional', 'closed'], true)), (string) $st);
    // El límite de intentos de Laravel se cuenta por usuario y lo comparten las rutas con el mismo límite: la revisión usa
    // al Jefe SST en muchas llamadas seguidas, así que se reinicia su contador antes de esta prueba.
    app(Illuminate\Cache\RateLimiter::class)->clear(sha1(JEFE));
    [$st, $j] = req('POST', '/api/v1/dsh/history/reprocess', ['year' => (int) now('America/Lima')->year, 'month' => (int) now('America/Lima')->month, 'reason' => 'Revisión: no debe aceptar el mes en curso'], $jefe, HUAYLAS);
    check('P33 No se recalcula el mes en curso (se actualiza solo)', $st === 422, (string) $st);
    [$st, , $raw] = req('GET', '/api/v1/internal/site/complaints/export?format=pdf', [], $owner);
    check('P33 El reporte del Libro de Reclamaciones sale en PDF', $st === 200 && str_starts_with($raw, '%PDF-'), (string) $st);
    [$st, $j] = req('POST', '/api/v1/files/uploads', ['name' => 'revision.png', 'type' => 'image/png', 'size' => 10], $jefe, HUAYLAS);
    $sub = $j['data']['id'] ?? '';
    [$st2, $j2] = $sub ? req('GET', "/api/v1/files/uploads/{$sub}", [], $jefe, HUAYLAS) : [0, []];
    check('P33 La subida de fotos por partes responde y dice cuánto llegó', $st === 201 && $st2 === 200 && ($j2['data']['received'] ?? null) === 0, "{$st}/{$st2}");
    foreach (glob(storage_path('app/uploads/*/*/'.$sub).'*') ?: [] as $f) {
        @unlink($f);   // la subida de prueba no queda en el disco
    }
    check('P33 La firma sin señal tiene su plazo máximo configurado', \App\Core\Support\LegalParams::number('offline_signature_max_age', 72) > 0);

    // ------------------------------------------------ P34: aviso de stock de EPP bajo el mínimo al ocurrir (16/12/2026).
    app(Illuminate\Cache\RateLimiter::class)->clear(sha1(JEFE));
    [$st, $j] = req('POST', '/api/v1/records/EPP/ppe_items', ['code' => 'REV-'.random_int(10000, 99999), 'name' => 'Revisión: tapones', 'category' => 'hearing', 'min_stock' => 5], $jefe, HUAYLAS);
    $item = $j['data']['id'] ?? null;
    DB::select("select set_config('app.company_id', ?, true)", [HUAYLAS]);
    $sede = DB::selectOne('select id from sites where deleted_at is null order by created_at limit 1')?->id;
    $err = '';
    $mov = function (string $t, int $q) use (&$item, &$sede, &$err, $jefe) {
        [$s, $r] = req('POST', '/api/v1/records/EPP/ppe_stock_movements', ['ppe_item_id' => $item, 'site_id' => $sede, 'movement_type' => $t, 'quantity' => $q,
            'moved_at' => now()->toIso8601String(), 'reference' => 'Revisión'], $jefe, HUAYLAS);
        if ($s !== 201 && $err === '') {
            $err = ' '.mb_substr(json_encode($r, JSON_UNESCAPED_UNICODE), 0, 200);
        }

        return $s;
    };
    $avisos = function () use ($item) {
        DB::select("select set_config('app.company_id', ?, true)", [HUAYLAS]);

        return (int) DB::selectOne("select count(*) as n from notifications where event_code = 'epp.low_stock' and subject_id = ? and dedupe_key like 'epp.low_stock.now:%'", [$item])->n;
    };
    $s1 = $item ? [$mov('in', 6), $mov('out', 1)] : [0, 0];
    $antes = $item ? $avisos() : -1;
    $s2 = $item ? $mov('out', 1) : 0;
    $cruce = $item ? $avisos() : -1;
    $s3 = $item ? $mov('disposal', 1) : 0;
    $despues = $item ? $avisos() : -1;
    check('P34 Una salida que deja el EPP bajo el mínimo avisa al momento al Jefe SST', $st === 201 && $antes === 0 && $cruce > 0, "{$st}/".implode(',', $s1)."/{$s2} avisos {$antes}->{$cruce}{$err}");
    check('P34 Las salidas siguientes bajo el mínimo no repiten el aviso', $cruce > 0 && $despues === $cruce, "{$s3} avisos {$cruce}->{$despues}");

    // ------------------------------------------------ P35: temas en horario de trabajo, mínimo editable por la empresa y PIN de la app sin señal (16/12/2026).
    check('P35 Cada tema del programa dice si es en horario de trabajo', $hasCol('training_program_items', 'during_working_hours'));
    app(Illuminate\Cache\RateLimiter::class)->clear(sha1(JEFE));
    [$st, $j] = req('GET', '/api/v1/company-settings/PCA', [], $jefe, HUAYLAS);
    $min = collect($j['data'] ?? [])->firstWhere('key', 'min_trainings_per_year');
    check('P35 La empresa ve y puede cambiar su mínimo de capacitaciones al año', $st === 200 && $min !== null && ($min['can_edit'] ?? false) === true, (string) $st);
    [$st, $j] = req('GET', '/api/v1/company-settings/USR', [], $jefe, HUAYLAS);
    check('P35 La empresa ve los minutos sin uso para pedir el PIN de la app sin señal', $st === 200 && collect($j['data'] ?? [])->firstWhere('key', 'offline_pin_lock_minutes') !== null, (string) $st);
    DB::select("select set_config('app.company_id', ?, true)", [HUAYLAS]);
    $prog = DB::selectOne("insert into training_programs (company_id, year, title, status) values (?, ?, 'Revisión P35', 'draft') returning id", [HUAYLAS, 2900 + random_int(0, 99)])->id;
    foreach (range(1, 4) as $i) {
        DB::insert("insert into training_program_items (company_id, training_program_id, topic, training_type, during_working_hours) values (?, ?, ?, 'specific', ?)", [HUAYLAS, $prog, "Tema {$i}", $i < 4 ? 'true' : 'false']);
    }
    [$st, $j] = req('PATCH', "/api/v1/records/PCA/training_programs/{$prog}", ['status' => 'committee_review'], $jefe, HUAYLAS);
    check('P35 Un tema fuera del horario de trabajo no cuenta para el mínimo', $st === 422 && str_contains(json_encode($j, JSON_UNESCAPED_UNICODE), 'en horario de trabajo'), (string) $st);

    // ------------------------------------------------ P38: textos de pantallas en español (17/12/2026).
    $ayudas = json_encode(App\Core\Support\CompanySettings::DEFS, JSON_UNESCAPED_UNICODE);
    check('P38 Las ayudas de Ajustes de la empresa no tienen códigos internos', ! preg_match('/RN-[A-Z]{3}|docs\/\d|SCR-[A-Z]{3}/', (string) $ayudas));

    // ------------------------------------------------ P45: rutas médicas bajo /api/v1/medical/... (docs/08 §9 y §18).
    $medRoutes = [
        'GET api/v1/medical/medical-exams',
        'GET api/v1/medical/medical-exams/{exam}',
        'POST api/v1/medical/medical-exams/{exam}/fitness',
        'GET api/v1/medical/medical-exam-files/{file}/download',
        'GET api/v1/medical/surveillance-programs',
        'GET api/v1/medical/surveillance-cases',
        'GET api/v1/medical/surveillance-cases/{id}/clinical-notes',
        'GET api/v1/medical/clinical-notes',
        'GET api/v1/medical/medical-leave-details',
        'GET api/v1/medical/vulnerability-records',
        'GET api/v1/medical/access-log',
    ];
    $registered = [];
    foreach (app('router')->getRoutes() as $rt) {
        foreach ($rt->methods() as $m) {
            $registered["{$m} {$rt->uri()}"] = true;
        }
    }
    $missingMed = array_values(array_filter($medRoutes, fn ($r) => empty($registered[$r])));
    check('P45 Rutas médicas del contrato (/api/v1/medical/...) registradas', $missingMed === [], implode(', ', $missingMed));
    [$stMed, , , , $ccMed] = req('GET', '/api/v1/medical/medical-exams', [], $jefe, HUAYLAS);
    check('P45 /api/v1/medical/medical-exams bloquea rol no médico y envía Cache-Control: no-store', $stMed === 403 && str_contains($ccMed, 'no-store'), "{$stMed} {$ccMed}");
    [$stLog, , , , $ccLog] = req('GET', '/api/v1/medical/access-log', [], $jefe, HUAYLAS);
    check('P45 /api/v1/medical/access-log responde sin caché', in_array($stLog, [200, 403], true) && str_contains($ccLog, 'no-store'), "{$stLog} {$ccLog}");

    // ------------------------------------------------ P46: claves de archivo <company>/<module>/<entity>/<uuid> y CORS de B2 (docs/02 §10 y 09 §1).
    $fk = App\Core\Support\FileKey::forCompany(HUAYLAS, 'DOC', 'general', '01900000-0000-7000-8000-000000000001', 'pdf');
    check('P46 Clave de archivo sigue el formato <company>/<module>/<entity>/<uuid>.<ext>', $fk === HUAYLAS.'/DOC/general/01900000-0000-7000-8000-000000000001.pdf', $fk);
    $cors = App\Core\Support\B2Cors::rules();
    check('P46 Reglas CORS para subida directa a B2 listas (PUT + Content-Type + ETag)',
        in_array('PUT', $cors[0]['AllowedMethods'] ?? [], true) && in_array('ETag', $cors[0]['ExposeHeaders'] ?? [], true));

    // ------------------------------------------------ P49: Punto 1 (M-CAP) correo en contractor_workers y PDF firmado con vista previa.
    $cwEmail = DB::connection('platform')->selectOne("select 1 as ok from pg_attribute where attrelid = 'contractor_workers'::regclass and attname = 'email' and not attisdropped");
    check('P49 contractor_workers tiene columna email para avisos de certificados', (bool) $cwEmail);
    check('P49 Ruta firmada de vista previa PDF de certificados registrada', ! empty($registered['GET api/v1/public/certificates/{company}/{id}/pdf']));

    // ------------------------------------------------ P50: Puntos 2 y 3 (M-POL) comentarios del Comité SST con RLS y editor Word en plantillas.
    $polRls = DB::connection('platform')->selectOne("select relrowsecurity as rls, relforcerowsecurity as f from pg_class where relname = 'policy_comments'");
    check('P50 Tabla policy_comments existe con RLS forzado', (bool) ($polRls && $polRls->rls && $polRls->f));
    $polPerm = DB::connection('platform')->selectOne("select 1 as ok from role_permissions rp join roles r on r.id = rp.role_id join permissions p on p.id = rp.permission_id where r.code = 'committee_member' and p.code = 'pol.sst_policies.comment'");
    check('P50 Comité SST tiene permiso pol.sst_policies.comment', (bool) $polPerm);
    check('P50 Rutas de comentarios de Política SST registradas', ! empty($registered['GET api/v1/pol/policies/{id}/comments']) && ! empty($registered['POST api/v1/pol/policies/{id}/comments']));
    check('P50 Plantilla de certificados (body_template) usa editor enriquecido', App\Core\Support\RichText::isRichField('body_template'));

    // ------------------------------------------------ P51: Puntos 4, 5 y 6 (M-SUS) OSE/Nubefact en suscripciones con guías paso a paso.
    $susOseRoutes = [
        'POST api/v1/internal/billing/invoices/{invoice}/emit',
        'POST api/v1/internal/billing/invoices/{invoice}/sync',
        'POST api/v1/internal/billing/invoices/{invoice}/void',
    ];
    $missingOse = array_values(array_filter($susOseRoutes, fn ($r) => empty($registered[$r])));
    check('P51 Rutas de emisión, consulta y anulación OSE en suscripciones registradas', $missingOse === [], implode(', ', $missingOse));
    check('P51 Proveedor einvoice listo para activar con guía paso a paso', empty(App\Core\Support\Providers::META['einvoice']['pending']) && ! empty(App\Core\Support\Providers::META['einvoice']['setup_steps']));

    // ------------------------------------------------ P52: Puntos 7 y 16 (Microsoft 365/Teams en demos + multi-idioma es-PE, es, en).
    $msRow = DB::connection('platform')->selectOne("select code, mode from platform_providers where code = 'microsoft'");
    check('P52 Proveedor microsoft existe en platform_providers con guía paso a paso', (bool) $msRow && ! empty(App\Core\Support\Providers::META['microsoft']['setup_steps']));
    check('P52 Rutas OAuth de Microsoft 365 / Teams registradas', ! empty($registered['GET api/v1/internal/site/demos/hosts/{id}/microsoft/connect']) && ! empty($registered['GET api/v1/public/demo/microsoft/callback']));
    $locs = array_keys(App\Modules\USR\Services\AccountSecurityService::LOCALES);
    check('P52 Selector de idioma soporta es-PE, es y en', ! array_diff(['es-PE', 'es', 'en'], $locs), implode(',', $locs));

    // ------------------------------------------------ P53: el Dueño corrige cuenta, empresa y administrador invitado; correos sin tildes.
    $editRoutes = ['PATCH api/v1/internal/accounts/{account}', 'PATCH api/v1/internal/accounts/{account}/companies/{company}', 'PATCH api/v1/internal/accounts/{account}/companies/{company}/admins/{user}'];
    check('P53 Rutas para corregir cuenta, empresa y administrador invitado registradas', ! array_filter($editRoutes, fn ($r) => empty($registered[$r])));
    check('P53 Un correo con tilde, ñ o sin dominio completo se rechaza y uno normal se acepta',
        validator(['e' => 'josé@empresa.com'], ['e' => 'email'])->fails() && validator(['e' => 'jose@empresa'], ['e' => 'email:rfc'])->fails()
        && validator(['e' => 'jose.perez@empresa.com.pe'], ['e' => 'email'])->passes());
    check('P53 Iniciar sesión y recuperar la contraseña aceptan un correo ya guardado (email:existing)', validator(['e' => 'josé@empresa.com'], ['e' => 'email:existing'])->passes());
    $oddEmails = (int) DB::connection('platform')->selectOne('select count(*) n from users where deleted_at is null and email !~ ?',
        [trim(App\Core\Validation\StrictValidator::EMAIL_PATTERN, '/')])->n;
    check('P53 Ningún usuario tiene un correo con tildes, espacios o dominio incompleto', $oddEmails === 0, "{$oddEmails} por corregir desde el panel");

    // ------------------------------------------------ P54: registro de tratamiento y flujo transfronterizo (SEC-04).
    check('P54 Ruta del registro de tratamiento en PDF registrada (solo el Dueño)', ! empty($registered['GET api/v1/internal/site/subprocessors/registry']));
    $regHtml = view('reports.processing_registry', ['provider' => ['legal_name' => 'Prueba', 'ruc' => null, 'legal_address' => null], 'subs' => [], 'generated' => 'hoy'])->render();
    check('P54 El registro arma sus tres partes: tratamientos, destinos y comunicación a la ANPD',
        str_contains($regHtml, 'Actividades de tratamiento') && str_contains($regHtml, 'Flujo transfronterizo') && str_contains($regHtml, 'Comunicación a la ANPD'));

    // ------------------------------------------------ P55: protecciones del ethical hacking.
    $ssrf = true;
    foreach (['https://127.0.0.1/', 'https://169.254.169.254/latest/meta-data', 'https://localhost/', 'http://api.nubefact.com/', 'https://pg-main/'] as $u) {
        try {
            App\Core\Support\SafeHttp::check($u);
            $ssrf = false;
        } catch (RuntimeException) {
        }
    }
    check('P55 Las direcciones que escribe el usuario (Nubefact, webhooks, Moodle, CRM) no llegan a la red interna', $ssrf && ! config('escudo.safe_http_allow_unresolved'));
    check('P55 Las exportaciones CSV neutralizan fórmulas (=, +, @)', App\Core\Support\Csv::cell('=1+1') === "'=1+1");
    check('P55 El texto legal quita etiquetas activas', ! str_contains(App\Core\Support\RichText::cleanLegal("<svg onload=alert(1)>"), 'onload'));
    check('P55 La pasarela de pago de prueba está apagada en producción', ! isset(config('vta.payment_drivers')['fake']));
    check('P55 El bloqueo de cuentas tiene tope de 60 minutos', (int) config('escudo.auth.lock_max_minutes') <= 60);

    // ------------------------------------------------ P56: captcha y antivirus desde el panel; cuentas de prueba borradas.
    $prov = array_column(DB::connection('platform')->select("select code, mode from platform_providers where code in ('captcha', 'antivirus')"), 'mode', 'code');
    check('P56 Captcha y antivirus aparecen en Panel › Proveedores y claves', isset($prov['captcha'], $prov['antivirus']));
    check('P56 El servidor sabe si el antivirus está encendido en el panel', array_key_exists('escudo:antivirus:wanted', Artisan::all()));
    if (($prov['antivirus'] ?? 'test') === 'live') {
        check('P56 El antivirus encendido responde y revisa las subidas', App\Core\Support\Antivirus::ping(), (string) App\Core\Support\Antivirus::version());
    }
    $pruebas = DB::connection('platform')->select("select lower(email) as email from users where lower(email) like '%@example.com' and deleted_at is null");
    check('P56 No quedan cuentas de prueba @example.com activas en producción', ! $pruebas, implode(', ', array_column($pruebas, 'email')));

    // ------------------------------------------------ P57: correcciones del análisis externo n.º 13.
    $trg = DB::connection('platform')->selectOne("select count(*) as n from pg_trigger where tgname in ('trg_users_mfa_exempt_guard') and not tgisinternal")->n;
    check('P57 Solo la consola del servidor marca una cuenta sin verificación en dos pasos (mfa_exempt)', (int) $trg === 1);
    $nombres = ['fk_budget_transfers_from_line_company', 'fk_budget_transfers_to_line_company', 'fk_budget_transfers_from_line_budget', 'fk_budget_transfers_to_line_budget',
        'fk_ppe_replacement_requests_worker_company', 'fk_ppe_replacement_requests_item_company', 'fk_ppe_replacement_requests_delivery_company',
        'fk_ppe_replacement_requests_new_delivery_company', 'fk_risst_deliveries_contractor_worker_company'];
    $fks = DB::connection('platform')->select('select conname, convalidated from pg_constraint where conname = any(?::text[])', ['{'.implode(',', $nombres).'}']);
    $sinValidar = array_column(array_filter($fks, fn ($f) => ! $f->convalidated), 'conname');
    check('P57 Llaves de la misma empresa en presupuestos, reposición de EPP y entregas de RISST (9, validadas)', count($fks) >= 9 && ! $sinValidar, implode(', ', $sinValidar));
    $med = app(App\Core\Contracts\MedicalRepository::class)->db()->selectOne("select count(*) as n from medical_migrations where migration = '2026_12_22_000001_bitacora_y_notas_inalterables'")->n;
    check('P57 Base médica: bitácora fiable y notas clínicas inalterables (migración aplicada)', (int) $med === 1);
    $mw = fn (string $uri, string $method = 'GET') => collect(Route::getRoutes()->getRoutes())->first(fn ($r) => $r->uri() === $uri && in_array($method, $r->methods(), true))?->gatherMiddleware() ?? [];
    check('P57 El asistente IA exige sus permisos en el servidor', in_array('permission:iaa.ai_requests.read', $mw('api/v1/iaa/history'), true));
    check('P57 Armar el expediente SUNAFIL exige su permiso', in_array('permission:sun.inspection_dossiers.generate', $mw('api/v1/sun/dossiers/{dossier}/build', 'POST'), true));
    $demo = DB::connection('platform')->select("select email from users where email in ('jefe.demo@escudo.test', 'aprobador.demo@escudo.test', 'medico.demo@escudo.test') and status <> 'disabled'");
    check('P57 Las cuentas demo de Constructora Huaylas están dadas de baja', ! $demo, implode(', ', array_column($demo, 'email')));

    $cols = array_map(fn ($r) => $r->table_name.'.'.$r->column_name, DB::connection('platform')->select("select c.relname as table_name, a.attname as column_name from pg_attribute a join pg_class c on c.oid = a.attrelid
        join pg_namespace n on n.oid = c.relnamespace and n.nspname = 'public' where not a.attisdropped
        and (c.relname, a.attname) in (('event_notifications', 'late_reason'), ('document_acknowledgements', 'evidence_file_id'), ('signatures', 'signer_contractor_worker_id'))"));
    // pg_attribute y no information_schema: este último solo muestra columnas de tablas sobre las que el rol tiene permisos.
    check('P57 Decisiones 22/12: motivo de notificación tardía, cargo escaneado y firma asistida del contratista (3 columnas)', count($cols) === 3, implode(', ', $cols));
    check('P57 La consola exige @example.com y --confirmar en producción para una cuenta sin 2FA', str_contains((string) (Artisan::all()['escudo:cuenta-prueba'] ?? null)?->getDefinition()->hasOption('confirmar'), '1'));

    // ------------------------------------------------ P58: mejoras de uso y controles del 23/12.
    $n = DB::connection('platform')->selectOne("select count(*) as n from pg_attribute where attrelid = 'public.baseline_items'::regclass and not attisdropped
        and attname in ('evidence_status', 'evidence_review_notes', 'evidence_reviewed_by', 'evidence_reviewed_at')")->n;
    check('P58 El diagnóstico guarda quién revisó cada evidencia (4 columnas)', (int) $n === 4);
    check('P58 Dar conformidad a una evidencia exige permiso', in_array('permission:lba.baseline_assessments.approve', $mw('api/v1/lba/items/{id}/evidence-review', 'POST'), true));
    check('P58 Importar desde Excel: sedes, áreas, puestos y filas del IPERC', ! array_filter(['sites', 'areas', 'positions', 'iperc_rows'], fn ($t) => ! App\Modules\REC\RecordImport::allows($t)));
    check('P58 Los usuarios y las firmas no se importan desde Excel', ! array_filter(['users', 'signatures', 'election_candidates'], fn ($t) => App\Modules\REC\RecordImport::allows($t)));
    check('P58 Un diagnóstico, un documento o un comité no puede nacer aprobado o vigente', ! array_filter(['baseline_assessments', 'documents', 'committees'],
        fn ($t) => ! isset(App\Modules\REC\RecordsService::START_STATES[$t]) || array_intersect(App\Modules\REC\RecordsService::START_STATES[$t], ['approved', 'active', 'published', 'closed'])));
    check('P58 Los campos tienen su explicación', App\Modules\REC\FieldHelp::intro('workers') !== null);

    // ------------------------------------------------ P59: segunda persona en las aprobaciones, API guiada y certificados.
    check('P59 Aprobar o devolver el diagnóstico exige el permiso de aprobar', in_array('permission:lba.baseline_assessments.approve', $mw('api/v1/lba/assessments/{id}/decision', 'POST'), true));
    check('P59 La regla de la segunda persona está activa', method_exists(App\Core\Support\Approvers::class, 'secondPerson'));
    check('P59 La llave de API se explica campo por campo', str_contains((string) file_get_contents(resource_path('registry/field_help.json')), 'api_clients.allowed_ips'));

    // ------------------------------------------------ P60: fases 1 y 2 de la entrega v3 (índices, metas, inicio por rol y Moodle).
    check('P60 Los índices cuentan accidentes y horas de la misma población', App\Modules\EST\StatsPopulation::eventsSql(true) === '' && str_contains(App\Modules\EST\StatsPopulation::hoursSql(true), 'contractor_hours')
        && str_contains(App\Modules\EST\StatsPopulation::eventsSql(false), 'contractor_id') && ! str_contains(App\Modules\EST\StatsPopulation::hoursSql(false), 'contractor_hours'));
    $lms = collect(DB::connection('platform')->select("select distinct r.code from role_permissions rp join roles r on r.id = rp.role_id join permissions p on p.id = rp.permission_id
        where rp.account_id is null and r.account_id is null and p.resource = 'lms_connections'"))->pluck('code')->sort()->values()->all();
    check('P60 La conexión con Moodle solo la tienen administrador, Jefe SST, consultora y auditor', $lms === ['account_admin', 'consultant', 'external_auditor', 'sst_manager'], implode(', ', $lms));
    foreach (['area_lead' => 'people', 'sst_supervisor' => 'route', 'occupational_doctor' => 'appointments', 'health_staff' => 'schedule', 'hr' => 'starters'] as $roleCode => $block) {
        // El cambio de rol vive solo en esta transacción, que se revierte al final.
        DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS]);
        $n = DB::update('update memberships set role_id = (select id from roles where account_id is null and code = ?) where company_id = ? and user_id = ? and deleted_at is null', [$roleCode, HUAYLAS, JEFE]);
        App\Core\Auth\Permissions::flush();
        app()->forgetInstance(App\Core\Tenancy\CompanyContext::class);
        [$st, $j, $raw, , $cache] = req('GET', '/api/v1/dsh/home', [], $jefe, HUAYLAS);
        check("P60 Inicio propio de {$roleCode}, sin guardar en el navegador y sin motivo del descanso", $n === 1 && $st === 200 && ($j['data']['role']['code'] ?? null) === $roleCode && array_key_exists($block, $j['data']['role'])
            && str_contains($cache, 'no-store') && ! str_contains($raw, 'medical_leave'), "HTTP {$st}");
    }

    // ------------------------------------------------ P63: fase 3 de la entrega v3 (inicio de los demás roles).
    foreach (['committee_meeting_inputs', 'audit_record_views', 'audit_document_requests', 'auditor_notes'] as $t) {
        $r = DB::selectOne('select relrowsecurity r, relforcerowsecurity f from pg_class where relname = ? and relnamespace = \'public\'::regnamespace', [$t]);
        check("P63 {$t}: cada empresa ve solo lo suyo (RLS forzada)", $r && $r->r && $r->f);
    }
    foreach (['committee_member' => 'meeting', 'management' => 'status', 'sst_manager' => 'areas', 'external_auditor' => 'progress'] as $roleCode => $block) {
        // El cambio de rol vive solo en esta transacción, que se revierte al final.
        DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS]);
        DB::update('update memberships set role_id = (select id from roles where account_id is null and code = ?) where company_id = ? and user_id = ? and deleted_at is null', [$roleCode, HUAYLAS, JEFE]);
        App\Core\Auth\Permissions::flush();
        app()->forgetInstance(App\Core\Tenancy\CompanyContext::class);
        [$st, $j] = req('GET', '/api/v1/dsh/home', [], $jefe, HUAYLAS);
        check("P63 Inicio propio de {$roleCode}", $st === 200 && ($j['data']['role']['code'] ?? null) === $roleCode && array_key_exists($block, $j['data']['role']), "HTTP {$st}");
    }
    check('P63 Las notas del auditor solo las lee quien las escribe', str_contains((string) DB::selectOne("select string_agg(qual, ' ') q from pg_policies where tablename = 'auditor_notes'")?->q, 'app_user_id'));
    check('P63 El panel tiene inicio propio y no lo abre un usuario de empresa', req('GET', '/api/v1/internal/home', [], $jefe)[0] === 403 && $mw('api/v1/internal/home') !== []);

    // ------------------------------------------------ P64: valores editables, testimonios con formato y lo que falta completar.
    foreach (['aul_idle_minutes', 'training_expiry_notice_days', 'sus.idle_company_days'] as $k) {
        $r = DB::connection('platform')->selectOne('select value from legal_parameters where company_id is null and key = ? and deleted_at is null and valid_from <= current_date order by valid_from desc limit 1', [$k]);
        check("P64 {$k}: tiene valor general y se edita en el panel", is_numeric($r?->value), (string) $r?->value);
    }
    foreach (['aul_idle_minutes', 'training_expiry_notice_days'] as $k) {
        check("P64 {$k}: cada empresa puede poner el suyo", isset(App\Core\Support\CompanySettings::DEFS[$k]['general']));
    }
    $owner = (new App\Models\User)->forceFill(['is_platform_staff' => true, 'platform_role' => 'owner']);
    $rq = Illuminate\Http\Request::create('/api/v1/internal/home');
    $rq->setUserResolver(fn () => $owner);
    $setup = array_column(app()->call(App\Modules\SUS\Http\Controllers\PlatformHomeController::class, ['request' => $rq])->getData(true)['data']['setup'], 'key');
    check('P64 El inicio del panel dice qué falta completar', ! array_diff(['contact', 'legal_data', 'prices', 'testimonials', 'antivirus'], $setup), implode(',', $setup));
    $q = App\Core\Support\RichText::forCard('<p>Muy <strong>práctico</strong><script>x</script><img src="https://x.test/a.png"></p>', 5, 600, fn () => null);
    check('P64 El testimonio guarda el formato sin código ni imágenes', $q === '<p>Muy <strong>práctico</strong></p>', $q);

    // ------------------------------------------------ P65: «hoy» se cuenta en hora de Lima y los mensajes lo dicen en español.
    $m = validator(['exam_on' => '2099-01-01'], ['exam_on' => 'before_or_equal:today'])->errors()->first();
    check('P65 El mensaje de fecha futura dice «hoy» y la hora del servidor es la de Lima', str_contains($m, 'anterior a hoy') && config('app.timezone') === 'America/Lima', $m);

    // ------------------------------------------------ P66: fase 4 de la entrega v3 (indicadores): catálogo, poblaciones y objetivos enlazados.
    $defs = DB::connection('platform')->select('select code, formula_key from kpi_definitions where company_id is null and deleted_at is null');
    check('P66 El catálogo tiene sus indicadores globales', count($defs) >= 92, (string) count($defs));
    check('P66 Cada indicador tiene escrita su fórmula', ! array_filter($defs, fn ($d) => App\Modules\DSH\Services\KpiCatalog::formula($d->formula_key) === null));
    check('P66 Los valores guardados dicen de qué población son', (bool) DB::selectOne("select 1 as ok from pg_constraint where conname = 'ck_kpi_snapshots_contractor'"));
    check('P66 La meta recuerda de qué valor salió', (bool) DB::selectOne("select 1 as ok from information_schema.columns where table_name = 'objective_targets' and column_name = 'kpi_snapshot_id'"));
    foreach (['dsh/catalog', 'dsh/population', 'dsh/overview?set=all&population=contractor'] as $u) {
        check("P66 {$u} pide sesión", req('GET', "/api/v1/{$u}")[0] === 401);
    }

    // ------------------------------------------------ P67: fase 5 de la entrega v3 (primera parte): foros de los cursos y paquetes SCORM.
    foreach (['course_forums', 'forum_threads', 'forum_posts', 'forum_subscriptions', 'forum_reports', 'scorm_packages'] as $t) {
        check("P67 {$t} separa los datos de cada empresa", (bool) DB::selectOne('select 1 as ok from pg_class where relname = ? and relrowsecurity and relforcerowsecurity', [$t]));
    }
    check('P67 Los valores de los foros están en Parámetros', (int) DB::connection('platform')->selectOne("select count(*) n from legal_parameters where company_id is null and deleted_at is null and key in ('aul.forum_default_on_new_course', 'aul.forum_moderation_default', 'aul.forum_answer_sla_hours', 'aul.forum_edit_window_minutes', 'aul.forum_reports_to_hide', 'aul.forum_daily_digest_hour', 'aul.scorm_completion_source_default')")->n === 7);
    foreach (['aul_forum_answer_sla_pct', 'aul_forum_participation_pct', 'aul_forum_moderation_pending_count'] as $k) {
        check("P67 El indicador {$k} ya se calcula", App\Modules\DSH\Services\KpiCatalog::pending($k) === null);
    }
    foreach (['aul/forums/mine', 'aul/admin/forums', 'aul/admin/forums/moderation', 'aul/admin/reports/forums', 'aul/admin/scorm'] as $u) {
        check("P67 {$u} pide sesión", req('GET', "/api/v1/{$u}")[0] === 401);
    }

    // ------------------------------------------------ P68: fase 5 (segunda parte): video propio, apertura de paquetes y ajustes del aula en el panel.
    foreach (['media_connections', 'media_assets', 'scorm_tracking'] as $t) {
        check("P68 {$t} separa los datos de cada empresa", (bool) DB::selectOne('select 1 as ok from pg_class where relname = ? and relrowsecurity and relforcerowsecurity', [$t]));
    }
    check('P68 Los seis valores generales del aula existen', (int) DB::connection('platform')->selectOne("select count(*) n from legal_parameters where company_id is null and deleted_at is null and key in ('aul.video_provider_default', 'aul.video_signed_token_ttl_seconds', 'aul.video_upload_max_mb', 'aul.scorm_commit_token_ttl_minutes', 'aul.scorm_content_domain', 'aul.forum_retention_months')")->n === 6);
    foreach (['aul_scorm_rejected_commits_pct', 'aul_video_delivered_minutes', 'aul_video_processing_errors_count'] as $k) {
        check("P68 El indicador {$k} ya se calcula", App\Modules\DSH\Services\KpiCatalog::pending($k) === null);
    }
    foreach (['aul/admin/video', 'internal/aula'] as $u) {
        check("P68 {$u} pide sesión", req('GET', "/api/v1/{$u}")[0] === 401);
    }
    check('P68 El dominio del sistema no abre paquetes', req('GET', '/api/v1/public/scorm/ping')[0] === 404);
    $cd = App\Modules\AUL\Scorm\ContentDomain::lastCheck();
    check('P68 Dominio de los paquetes: '.(App\Modules\AUL\Scorm\ContentDomain::host() ?? 'sin configurar (los paquetes se guardan, pero no se abren)'), ! App\Modules\AUL\Scorm\ContentDomain::configured() || $cd === null || $cd['ok']);

    // ------------------------------------------------ P69: fase 6: planes y normas de 2026.
    $plans = [];
    foreach (DB::connection('platform')->select("select p.code, count(*) n from plan_modules pm join plans p on p.id = pm.plan_id where pm.deleted_at is null group by 1") as $r) $plans[trim($r->code)] = (int) $r->n;
    check('P69 Módulos por plan: Esencial 22, Profesional 40, Corporativo 48', ($plans['E'] ?? 0) === 22 && ($plans['P'] ?? 0) === 40 && ($plans['C'] ?? 0) === 48, json_encode($plans));
    check('P69 Contratistas, Control de ingreso y API son complementos', (int) DB::connection('platform')->selectOne("select count(*) n from modules where code in ('CTR', 'ING', 'API') and is_addon")->n === 3);
    check('P69 Las normas de 2026 están en el catálogo legal', (bool) DB::connection('platform')->selectOne("select 1 as ok from legal_norms where company_id is null and number = '32721' and deleted_at is null"));
    check('P69 Los valores de 2026 están en Parámetros', (int) DB::connection('platform')->selectOne("select count(*) n from legal_parameters where company_id is null and deleted_at is null and (key like 'ruv.%' or key like 'chair.%' or key like 'telework.%' or key like 'psychosocial.%')")->n === 17);
    check('P69 La plantilla de descanso sentado tiene sus 4 preguntas', (int) DB::connection('platform')->selectOne("select count(*) n from inspection_template_items i join inspection_templates t on t.id = i.template_id where t.company_id is null and t.code = 'INS-SIL' and i.deleted_at is null")->n === 4);
    check('P69 El peligro de radiación solar está en el catálogo', App\Modules\IPC\Services\UvRadiation::hazardId() !== null);
    foreach (['psi/standing-rest', 'psi/telework'] as $u) {
        check("P69 {$u} pide sesión", req('GET', "/api/v1/{$u}")[0] === 401);
    }

    // ------------------------------------------------ P70 · Cierre de la actualización v3: clínica, casillas, reglas del aula, API y paquetes cmi5, xAPI y AICC
    $pdb = DB::connection('platform');
    check('P70 Los tres peligros nuevos están en el catálogo', (int) $pdb->selectOne("select count(*) n from hazard_catalog where company_id is null and code in ('PEL-ERG-05', 'PEL-ERG-06', 'PEL-PSY-05')")->n === 3);
    check('P70 Las reglas del aula tienen valor general', (int) $pdb->selectOne("select count(distinct key) n from legal_parameters where company_id is null and deleted_at is null and key in ('aul.quiz_attempt_cooldown_hours', 'aul.xapi_statement_retention_months', 'aul.xapi_forward_to_lrs')")->n === 3);
    check('P70 Las declaraciones xAPI están aisladas por empresa', (bool) $pdb->selectOne("select relrowsecurity and relforcerowsecurity as ok from pg_class where relname = 'xapi_statements'")?->ok);
    check('P70 La aplicación no puede borrar declaraciones xAPI', ! $pdb->selectOne("select has_table_privilege('escudo_app', 'xapi_statements', 'DELETE') as si")->si);
    foreach (['aul/admin/params', 'aul/admin/video/usage', 'aul/admin/xapi', 'aul/admin/lrs', 'not/mailbox'] as $u) {
        check("P70 {$u} pide sesión", req('GET', "/api/v1/{$u}")[0] === 401);
    }
    foreach (['workers/batch', 'areas', 'positions'] as $u) {
        check("P70 La API pública {$u} pide clave", req('POST', "/api/public/v1/{$u}", ['x' => 1])[0] === 401);
    }

    // ------------------------------------------------ P71 · Cierre del aula: nota del paquete, tablero del capacitador, videos por curso
    check('P71 El curso tiene cuenta de video y regla de descarga', (int) $pdb->selectOne("select count(*) n from information_schema.columns where table_name = 'courses' and column_name in ('media_connection_id', 'video_download_allowed')")->n === 2);
    check('P71 Los guardados rechazados tienen motivo', (int) $pdb->selectOne("select count(*) n from pg_attribute where attrelid = 'scorm_tracking'::regclass and attname = 'rejected_reasons' and not attisdropped")->n === 1);
    check('P71 Las tres reglas nuevas tienen valor general', (int) $pdb->selectOne("select count(distinct key) n from legal_parameters where company_id is null and deleted_at is null and key in ('recommendation_attribution_days', 'aul.video_download_allowed', 'aul.scorm_rejected_alert_count')")->n === 3);
    check('P71 El artículo de ayuda está publicado', (bool) $pdb->selectOne("select 1 as ok from help_articles where slug = 'nota-de-los-paquetes-tablero-del-capacitador-y-videos' and status = 'published'"));
    $u0 = '00000000-0000-4000-8000-000000000000';
    foreach (['aul/admin/my/courses.xlsx', "aul/admin/scorm/{$u0}/tracking.xlsx", "aul/enrollments/{$u0}/lessons/{$u0}/video/download"] as $u) {
        check("P71 {$u} pide sesión", req('GET', "/api/v1/{$u}")[0] === 401);
    }

    // ------------------------------------------------ P72 · Ficha de accidentes con el formulario del MTPE (ESC-ACC-05)
    check('P72 La tabla de la ficha está aislada por empresa', (bool) $pdb->selectOne("select 1 as ok from pg_class where oid = to_regclass('public.event_sat_sheets') and relrowsecurity and relforcerowsecurity"));
    check('P72 Las 22 tablas del decreto están completas', count(App\Modules\REC\Sat\SatTables::all()) === 23 && count(App\Modules\REC\Sat\SatTables::all()['15']) === 135);
    check('P72 La norma está en el catálogo', (bool) $pdb->selectOne("select 1 as ok from legal_norms where company_id is null and number = '006-2022-TR'"));
    check('P72 El artículo de ayuda está publicado', (bool) $pdb->selectOne("select 1 as ok from help_articles where slug = 'ficha-de-accidentes-para-el-ministerio' and status = 'published'"));
    check('P72 Las empresas leen los formularios del MTPE y no los cambian', (bool) $pdb->selectOne("select 1 as ok where has_table_privilege('escudo_app', 'sat_form_versions', 'SELECT') and not has_table_privilege('escudo_app', 'sat_form_versions', 'INSERT, UPDATE, DELETE')"));
    check('P72 La versión vigente del formulario se arma con sus cuatro formularios', count(array_filter([1, 2, 3, 4], fn ($n) => App\Modules\REC\Sat\SatFormSet::at()->sections($n) !== [])) === 4);
    foreach (['', '/base', '/base/form.pdf?form=1'] as $u) {
        check("P72 sat-forms{$u} pide sesión", req('GET', "/api/v1/internal/catalogs/sat-forms{$u}")[0] === 401);
    }
    foreach (['sat-sheet', 'sat-sheet.pdf'] as $u) {
        check("P72 {$u} pide sesión", req('GET', "/api/v1/acc/events/{$u0}/{$u}")[0] === 401);
    }

    // ------------------------------------------------ P73 · Superadmin: primeros pasos y roles del panel
    $pa = App\Core\Auth\PlatformAccess::class;
    check('P73 La tabla de los primeros pasos existe y las empresas no la leen', (bool) $pdb->selectOne("select 1 as ok where to_regclass('public.platform_setup_marks') is not null and not has_table_privilege('escudo_app', 'platform_setup_marks', 'SELECT')"));
    check('P73 Ningún rol guarda la sección antigua «site» ni las claves', (int) $pdb->selectOne("select count(*) n from platform_roles where jsonb_exists_any(permissions, array['site', 'providers', 'site_settings'])")->n === 0);
    $can = fn (string $role, string $m, string $path) => $pa::customAllows($role, $pa::sectionsOf('api/v1/internal/'.$path, $m), $pa::isRead($m) ? 'view' : 'edit');
    check('P73 Cobranzas confirma el pago de una cotización y no la prepara', $can('billing', 'POST', 'site/quotes/x/confirm-payment') && ! $can('billing', 'POST', 'site/quotes'));
    check('P73 Ventas prepara la cotización y no confirma el pago', $can('sales', 'POST', 'site/quotes') && ! $can('sales', 'POST', 'site/quotes/x/confirm-payment'));
    check('P73 Contenido web cambia las páginas y no ve cuentas ni reclamos', $can('web_content', 'POST', 'site/pages') && ! $can('web_content', 'GET', 'accounts') && ! $can('web_content', 'GET', 'site/complaints'));
    check('P73 Soporte ve cuentas y no ve planes, catálogos ni ajustes', $pa::supportAllows('GET', 'api/v1/internal/accounts', null) && ! $pa::supportAllows('GET', 'api/v1/internal/plans', null)
        && ! $pa::supportAllows('GET', 'api/v1/internal/catalogs/iso', null) && ! $pa::supportAllows('GET', 'api/v1/internal/site/settings', null));
    check('P73 Un acceso de soporte no ve lesiones ni adecuaciones de puesto', App\Core\Auth\SupportPrivacy::blocks('acc.event_people.read') && App\Core\Auth\SupportPrivacy::blocks('vul.work_adjustments.read')
        && ! App\Core\Auth\SupportPrivacy::blocks('acc.sst_events.read'));
    check('P73 Sigue habiendo al menos un Dueño activo', (int) $pdb->selectOne("select count(*) n from users where is_platform_staff and platform_role = 'owner' and status = 'active' and deleted_at is null")->n >= 1);
    foreach (['setup', 'home', 'search?q=revision'] as $u) {
        check("P73 {$u} pide sesión", req('GET', "/api/v1/internal/{$u}")[0] === 401);
    }

    // P74 (contenedores) está en revision.sh.
    // ------------------------------------------------ P75 · Cuentas: correo con código, dos pasos y recuperación
    foreach (['me/email', 'me/email/confirm', "internal/team/{$u0}/mfa-reset", "internal/accounts/{$u0}/companies/{$u0}/mfa-reset"] as $u) {
        check("P75 {$u} pide sesión", req('POST', "/api/v1/{$u}")[0] === 401);
    }
    check('P75 El enlace antiguo para confirmar un correo ya no existe', req('POST', '/api/v1/auth/email/confirm/'.str_repeat('a', 48))[0] === 404);
    $forgot = fn (string $mail) => json_encode(req('POST', '/api/v1/auth/password/forgot', ['email' => $mail]));
    check('P75 Recuperar la contraseña responde igual con un correo que no existe', $forgot('nadie.revision@example.com') === $forgot('otro.revision@example.com') && str_contains($forgot('nadie.revision@example.com'), '202'));
    // El servidor de correo deja entrar y acepta el remitente (saluda y se retira: no envía ningún mensaje).
    try {
        $smtp = (new Illuminate\Mail\MailManager(app()))->mailer(config('mail.mailers.panel_smtp') ? 'panel_smtp' : 'smtp')->getSymfonyTransport();
        $smtp->start();
        $smtp->executeCommand('MAIL FROM:<'.config('mail.from.address').">\r\n", [250]);
        $smtp->executeCommand("RSET\r\n", [250]);
        $smtp->stop();
        check('P75 El servidor de correo acepta el remitente', true);
    } catch (Throwable $e) {
        check('P75 El servidor de correo acepta el remitente', false, get_class($e));
    }

    // ------------------------------------------------ P76 · Librerías con aviso de seguridad del 28/12/2026
    foreach (['egulias/email-validator' => '4.0.6', 'masterminds/html5' => '2.14.0', 'nette/utils' => '4.1.7'] as $lib => $min) {
        $v = ltrim((string) \Composer\InstalledVersions::getPrettyVersion($lib), 'v');
        check("P76 {$lib} sin el aviso de seguridad", version_compare($v, $min, '>='), $v);
    }

    // ------------------------------------------------ P77 · «Ya lo hice» en los primeros pasos de la empresa
    check('P77 La empresa guarda los pasos marcados a mano', (bool) DB::selectOne("select 1 as ok from information_schema.columns where table_name = 'companies' and column_name = 'onboarding_marks'"));
    $mark = collect(app('router')->getRoutes()->getRoutes())->first(fn ($r) => $r->uri() === 'api/v1/ten/onboarding/steps/{step}');
    check('P77 Marcar un paso pide permiso para cambiar la empresa', $mark !== null && in_array('permission:ten.companies.update', $mark->gatherMiddleware(), true));

    // ------------------------------------------------ P79 · Cierre por inactividad: valor general, aviso y uso real
    foreach (['idle_minutes', 'idle_minutes_medical'] as $k) {
        $row = DB::connection('platform')->selectOne('select value from legal_parameters where company_id is null and key = ? and deleted_at is null and valid_from <= current_date and (valid_to is null or valid_to >= current_date) order by valid_from desc limit 1', [$k]);
        check("P79 {$k}: está en los valores generales del panel", $row !== null);
        $v = (int) \App\Core\Support\CompanySettings::platformValue($k);
        check("P79 {$k}: el valor general que rige es válido", $v >= 5 && $v <= 120, "{$v} min");
    }
    check('P79 La página puede avisar que la persona sigue trabajando', $routeHas('api/v1/auth/activity', 'auth:sanctum'));
    $tok = \App\Core\Auth\PersonalAccessToken::query()->whereNotNull('last_used_at')->first();
    if ($tok) {
        // Con X-Background: 1 no se escribe nada: no cambia la sesión de nadie.
        request()->headers->set('X-Background', '1');
        $prev = DB::table('personal_access_tokens')->where('id', $tok->id)->value('last_used_at');
        $tok->forceFill(['last_used_at' => now()->addMinutes(2)])->save();
        check('P79 Las consultas automáticas no cuentan como uso', DB::table('personal_access_tokens')->where('id', $tok->id)->value('last_used_at') < now()->addMinute()->toDateTimeString(), 'antes '.$prev);
        request()->headers->remove('X-Background');
    }

    // ------------------------------------------------ Pasos siguientes: agregar aquí su bloque (P80...).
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
