<?php

use App\Core\Contracts\MailChannel;
use App\Modules\USR\Services\MfaService;
use Illuminate\Contracts\Mail\Mailable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

pest()->extend(TestCase::class)
    ->use(DatabaseTransactions::class)
    ->in('Feature');

// Unitarias: lógica pura con la aplicación cargada (configuración, fachadas), sin migraciones ni base de datos; lo que
// consulta la base se simula con DB::shouldReceive.
pest()->extend(Illuminate\Foundation\Testing\TestCase::class)
    ->in('Unit');

/*
| Datos de docker/postgres/dev-seed.sql usados en las pruebas.
| Un usuario Jefe SST por plan, cada uno solo en su empresa.
*/
const AGRO_ID = '01900000-0000-7000-8000-000000000103';      // plan Esencial
const ANDINAS_ID = '01900000-0000-7000-8000-000000000101';   // plan Profesional
const HUAYLAS_ID = '01900000-0000-7000-8000-000000000102';   // plan Corporativo
const ESENCIAL_EMAIL = 'esencial@escudo.test';
const PROFESIONAL_EMAIL = 'profesional@escudo.test';
const CORPORATIVO_EMAIL = 'corporativo@escudo.test';
const DEMO_PASSWORD = 'EscudoDemo2026';
const ADMIN_EMAIL = 'admin@escudo.test';                      // equipo de la plataforma

/** Motivo de quien aprueba lo que él mismo preparó por ser la única persona con el permiso (Approvers::secondPerson). */
const SOLE = ['sole_reason' => 'Soy la única persona del área SST'];

/** Una sesión por usuario dentro de cada prueba (el mismo código TOTP no se acepta dos veces). */
function tokenFor(string $email): string
{
    return $GLOBALS['sus_tokens'][$email] ??= loginAs($email);
}

/** Secretos TOTP de los usuarios de prueba que ya configuraron MFA en esta prueba. */
function mfaSecrets(): ArrayObject
{
    static $secrets;

    return $secrets ??= new ArrayObject;
}

/**
 * Código TOTP válido y no usado todavía: si el código actual ya se usó (protección contra
 * repetición), genera el de la siguiente ventana de 30 s, que también se acepta.
 */
function totpFor(string $userId, string $secret): string
{
    $g = new Google2FA;
    $step = max($g->getTimestamp(), (int) Cache::get('mfa_last_ts:'.$userId, 0) + 1);

    return $g->oathTotp($secret, $step);
}

/**
 * Clave médica (M-EMO §7): contraseña + código TOTP de la app + motivo contra /{módulo}/reauth. El usuario debe haber
 * configurado el segundo factor al ingresar (tokenFor). Se olvida el último paso usado para simular que pasó el tiempo
 * (el mismo código no se acepta dos veces).
 */
function medReauth(string $endpoint, array $headers, string $email, array $extra = []): TestResponse
{
    $userId = DB::selectOne('select id from app_auth_lookup_user(?)', [$email])->id;
    Cache::forget('mfa_last_ts:'.$userId);
    $secret = mfaSecrets()[$email] ?? null;

    return test()->postJson($endpoint, $extra + ['password' => DEMO_PASSWORD, 'code' => $secret ? totpFor($userId, $secret) : '000000', 'purpose' => 'Control ocupacional'], $headers);
}

/**
 * Inicia sesión por la API, pasando el segundo factor si hace falta (lo configura la primera vez),
 * y devuelve el token.
 */
/** Código del correo para activar el 2FA durante el ingreso (lo que llegaría por correo): se fija uno conocido. */
function mfaEmailCodeForTests(string $challengeId): string
{
    $mfa = app(MfaService::class);
    $c = $mfa->challenge($challengeId);
    $c['email_code_hash'] = hash('sha256', $challengeId.'|123456');
    $mfa->updateChallenge($challengeId, $c);

    return '123456';
}

/** Canal de correo que siempre falla (servidor de correo caído o que rechaza el remitente). */
function brokenMail(): MailChannel
{
    return new class implements MailChannel
    {
        public function send(mixed $to, Mailable $mail): void
        {
            throw new RuntimeException('correo caído');
        }

        public function name(): string
        {
            return 'roto';
        }
    };
}

function loginAs(string $email): string
{
    app('auth')->forgetGuards();

    $res = test()->postJson('/api/v1/auth/login', ['email' => $email, 'password' => DEMO_PASSWORD])->assertOk();

    if (! $res->json('mfa_required')) {
        return $res->json('token');
    }

    $challenge = $res->json('mfa_challenge_id');
    $userId = DB::selectOne('select id from app_auth_lookup_user(?)', [$email])->id;

    if ($res->json('mfa_setup_required')) {
        $secret = test()->postJson('/api/v1/auth/mfa/setup', ['mfa_challenge_id' => $challenge])->assertOk()->json('secret');
        mfaSecrets()[$email] = $secret;

        return test()->postJson('/api/v1/auth/mfa/confirm', ['mfa_challenge_id' => $challenge, 'code' => totpFor($userId, $secret), 'email_code' => mfaEmailCodeForTests($challenge)])
            ->assertOk()->json('token');
    }

    return test()->postJson('/api/v1/auth/mfa/verify', ['mfa_challenge_id' => $challenge, 'code' => totpFor($userId, mfaSecrets()[$email])])
        ->assertOk()->json('token');
}

/** @return array<string, string> */
function authHeaders(string $token, ?string $companyId = null): array
{
    app('auth')->forgetGuards();

    return array_filter([
        'Authorization' => "Bearer {$token}",
        'X-Company-Id' => $companyId,
    ]);
}

// ---------------------------------------------------------------- Agenda de demos (varias pruebas)

/** Un anfitrión que atiende todos los días de 09:00 a 12:00 y la agenda pública activa. */
function demoSetup(): string
{
    $h = authHeaders(tokenFor(ADMIN_EMAIL));
    $rules = array_map(fn ($d) => ['weekday' => $d, 'start_time' => '09:00', 'end_time' => '12:00'], range(1, 7));
    $me = DB::connection('platform')->selectOne('select id from users where email = ?', [ADMIN_EMAIL])->id;
    $host = test()->postJson('/api/v1/internal/site/demos/hosts', ['user_id' => $me, 'display_name' => 'Asesora Comercial', 'email' => 'asesora@escudo.test', 'rules' => $rules, 'max_per_day' => 5], $h)->assertCreated()->json('data.id');
    test()->patchJson('/api/v1/internal/site/demos/settings', [
        'public_booking_enabled' => true, 'duration_minutes' => 30, 'buffer_minutes' => 15, 'min_notice_hours' => 24, 'max_days_ahead' => 30,
        'default_meeting_provider' => 'meet', 'reminder_24h' => true, 'reminder_1h' => true,
    ], $h)->assertNoContent();

    return $host;
}

/** Día para las pruebas de demo: desde dentro de 3 días, el primero que no es feriado nacional (los horarios saltan feriados). */
function demoDay(): string
{
    $day = now('America/Lima')->addDays(3);
    while (DB::connection('platform')->selectOne("select 1 as x from holidays where holiday_on = ? and scope = 'national' and is_non_working and deleted_at is null", [$day->toDateString()])) {
        $day = $day->addDay();
    }

    return $day->toDateString();
}

function bookingForm(string $startsAt, array $extra = []): array
{
    return $extra + ['starts_at' => $startsAt, 'full_name' => 'Ana Visitante', 'email' => 'ana@visita.test', 'company_name' => 'Obras Ejemplo SAC',
        'meeting_provider' => 'meet', 'privacy_consent' => true, 'recording_consent' => false];
}

/** RN-PAS-06: liga las actividades de un PASST a un objetivo SST (creado aquí) para poder aprobarlo en las pruebas. */
function linkProgramObjective(string $programId, string $companyId): string
{
    DB::select("select set_config('app.company_id', ?, false)", [$companyId]);
    $year = (int) DB::selectOne('select year from annual_programs where id = ?', [$programId])->year;
    $obj = DB::selectOne("insert into sst_objectives (company_id, year, code, title, status) values (?, ?, ?, 'Objetivo de prueba', 'active') returning id",
        [$companyId, $year, 'OBJ-'.substr(uniqid(), -6)])->id;
    DB::update('update program_activities set objective_id = ? where program_id = ? and objective_id is null', [$obj, $programId]);

    return $obj;
}

/** Política vigente de la empresa para las pruebas (RN-POL-05: los objetivos se ligan a ella). */
function currentPolicy(string $companyId): string
{
    DB::select("select set_config('app.company_id', ?, false)", [$companyId]);

    return DB::selectOne("select id from sst_policies where company_id = ? and status = 'current' and deleted_at is null limit 1", [$companyId])?->id
        ?? DB::selectOne("insert into sst_policies (company_id, version_number, title, status, approved_at) values (?, 90, 'Política de prueba', 'current', now()) returning id", [$companyId])->id;
}

/** Archivo de evidencia subido por la API (RN-PAS-04: la ejecución lleva su evidencia). */
function evidenceFile(array $headers, string $module = 'PAS'): string
{
    return test()->post('/api/v1/files', ['file' => UploadedFile::fake()->create('evidencia.pdf', 20, 'application/pdf'), 'module' => $module],
        $headers + ['Accept' => 'application/json'])->assertCreated()->json('data.id');
}

/** RN-SUN-09: todo enlace del inspector queda por aprobar; en las pruebas lo aprueba «gerencia» directamente en la base. */
function approveShareLink(string $linkId, string $companyId): void
{
    DB::select("select set_config('app.company_id', ?, false)", [$companyId]);
    DB::update("update dossier_share_links set status = 'active', approved_at = now(), expires_at = now() + make_interval(days => greatest(coalesce(valid_days, 1), 1))
                 where id = ? and status = 'pending_approval'", [$linkId]);
}

/**
 * M-PRE: el Jefe SST envía el presupuesto (total = suma de líneas) y la gerencia lo aprueba. Para las pruebas que solo necesitan un
 * presupuesto aprobado, se envía por la API y la aprobación de gerencia se simula en la base.
 */
function approveBudgetForTests(TestCase $t, string $id, array $h, string $companyId = HUAYLAS_ID): void
{
    DB::select("select set_config('app.company_id', ?, false)", [$companyId]);
    $sum = (float) DB::selectOne('select coalesce(sum(planned_amount), 0) as s from budget_lines where budget_id = ? and deleted_at is null', [$id])->s;
    $t->patchJson("/api/v1/records/PRE/budgets/{$id}", ['total_approved' => $sum, 'status' => 'in_review'], $h)->assertOk();
    DB::select("select set_config('app.company_id', ?, false)", [$companyId]);
    DB::update("update budgets set status = 'approved', approved_at = now() where id = ?", [$id]);
}

/**
 * M-PCA RN-PCA-05: sin comité, el programa de capacitación se aprueba con la firma del Supervisor SST. Para las pruebas que solo
 * necesitan aprobarlo, un usuario con rol de supervisor en esa empresa deja su firma en el registro.
 */
function supervisorSignsForTests(string $companyId, string $table, string $id): void
{
    $prev = (string) DB::selectOne("select current_setting('app.company_id', true) as c")->c;
    DB::select("select set_config('app.company_id', ?, false)", [$companyId]);
    $uid = DB::selectOne('select id from app_auth_lookup_user(?)', [ESENCIAL_EMAIL])->id;
    $role = DB::selectOne("select id from roles where code = 'sst_supervisor' and account_id is null")->id;
    if (! DB::selectOne("select 1 as ok from memberships where company_id = ? and user_id = ? and role_id = ? and status = 'active' and deleted_at is null", [$companyId, $uid, $role])) {
        DB::insert("insert into memberships (company_id, user_id, role_id, status, accepted_at) values (?, ?, ?, 'active', now())", [$companyId, $uid, $role]);
    }
    DB::insert("insert into signatures (company_id, subject_type, subject_id, signer_user_id, signer_name, method, document_hash, evidence_hash, signed_at)
                values (?, ?, ?, ?, 'Supervisor SST', 'pin', 'x', 'x', now())", [$companyId, $table, $id, $uid]);
    DB::select("select set_config('app.company_id', ?, false)", [$prev]);
}

/** M-IPC RN-IPC-07: sesión realizada del comité (para aprobar el IPERC con su acta en empresas con comité). */
function heldMeetingForTests(string $companyId): string
{
    $prev = (string) DB::selectOne("select current_setting('app.company_id', true) as c")->c;
    DB::select("select set_config('app.company_id', ?, false)", [$companyId]);
    $c = DB::selectOne('select id from committees where deleted_at is null order by created_at limit 1')?->id
        ?? DB::selectOne("insert into committees (company_id, committee_type, name, period_start_on, period_end_on, status) values (?, 'committee', 'Comité de prueba', current_date - 30, current_date + 700, 'active') returning id", [$companyId])->id;
    $m = DB::selectOne("insert into committee_meetings (company_id, committee_id, meeting_type, scheduled_at, held_at, status) values (?, ?, 'ordinary', now(), now(), 'held') returning id", [$companyId, $c])->id;
    DB::select("select set_config('app.company_id', ?, false)", [$prev]);

    return $m;
}

/** RN-AUL-04/09: la lección se da por vista con permanencia registrada; en las pruebas se registra una sesión de 10 minutos. */
function seenLessonForTests(string $companyId, string $enrollmentId, string $lessonId): void
{
    DB::transaction(function () use ($companyId, $enrollmentId, $lessonId) {
        DB::select("select set_config('app.company_id', ?, true)", [$companyId]);
        DB::insert("insert into learning_activity_sessions (company_id, enrollment_id, lesson_id, client_session_id, started_at, last_heartbeat_at, active_seconds, video_seconds, video_max_position_seconds)
                    values (?, ?, ?, ?, now() - interval '1 hour', now(), 600, 3000, 3000)", [$companyId, $enrollmentId, $lessonId, 'seen-'.substr($lessonId, -8)]);
    });
}

/** Parámetro propio de la empresa para una prueba (vigente desde hoy); se borra con deleted_at en el afterEach de la prueba. */
function companyParamForTests(string $companyId, string $key, string $value, string $type = 'text'): void
{
    $p = DB::connection();
    $p->select("select set_config('app.company_id', ?, false)", [$companyId]);
    $p->update('update legal_parameters set deleted_at = now() where company_id = ? and key = ? and deleted_at is null', [$companyId, $key]);
    $p->insert("insert into legal_parameters (company_id, key, value, value_type, description, source, valid_from, to_confirm) values (?, ?, ?, ?, ?, 'Prueba', current_date - 1, false)",
        [$companyId, $key, $value, $type, $key]);
    Cache::flush();
}

/**
 * Arma el expediente SUNAFIL (docs/08 §12): la petición responde 202 con su status_url y el armado corre en la cola
 * (en las pruebas, la cola es síncrona: ya terminó). Devuelve el estado con los ítems armados.
 */
function sunBuild(string $dossier, array $body, array $headers): TestResponse
{
    $res = test()->postJson("/api/v1/sun/dossiers/{$dossier}/build", $body, $headers)->assertStatus(202)
        ->assertJsonPath('data.id', $dossier)->assertJsonPath('data.status', 'collecting');
    expect($res->headers->get('Location'))->toEndWith("/api/v1/sun/dossiers/{$dossier}/status");

    return test()->getJson("/api/v1/sun/dossiers/{$dossier}/status", $headers)->assertOk();
}

/** PDF real y pequeño (los archivos médicos se descargan con marca de agua y qpdf necesita un PDF válido). */
function samplePdfForTests(string $text = 'Informe de prueba'): string
{
    $d = new Dompdf\Dompdf;
    $d->loadHtml('<p>'.htmlspecialchars($text).'</p>');
    $d->render();

    return (string) $d->output();
}

/** Texto de un PDF (pdftotext -raw), para revisar que el contenido siga legible. */
function pdfTextForTests(string $pdf): string
{
    $f = tempnam(sys_get_temp_dir(), 'pdf');
    file_put_contents($f, $pdf);
    $txt = (string) shell_exec('pdftotext -raw -q '.escapeshellarg($f).' - 2>/dev/null');
    @unlink($f);

    return $txt;
}

/** Formularios superpuestos (/Fx) que dibuja el PDF: qpdf --overlay los agrega con la marca de agua; un PDF sin marca no tiene. */
function pdfOverlaidPagesForTests(string $pdf): int
{
    $f = tempnam(sys_get_temp_dir(), 'pdf');
    file_put_contents($f, $pdf);
    $q = $f.'.qdf';
    shell_exec('qpdf --qdf --object-streams=disable '.escapeshellarg($f).' '.escapeshellarg($q).' 2>/dev/null');
    $n = preg_match_all('#/Fx\d+ Do#', (string) @file_get_contents($q));
    @unlink($f);
    @unlink($q);

    return (int) $n;
}

/** RUC válido (dígito verificador correcto) a partir de sus 10 primeros dígitos; sin ellos, uno al azar de persona jurídica (20…). */
function rucForTests(?string $first10 = null): string
{
    $b = $first10 ?? '20'.random_int(10000000, 99999999);
    $sum = 0;
    foreach ([5, 4, 3, 2, 7, 6, 5, 4, 3, 2] as $i => $w) {
        $sum += (int) $b[$i] * $w;
    }
    $c = 11 - ($sum % 11);

    return $b.($c === 10 ? 0 : ($c === 11 ? 1 : $c));
}

/** RN-CTR-08: cobertura SCTR vigente (salud y pensión) registrada en SCT para un trabajador contratista. */
function sctrForContractorWorkerTests(string $companyId, string $contractorWorkerId): void
{
    DB::select("select set_config('app.company_id', ?, false)", [$companyId]);
    foreach (['health', 'pension'] as $kind) {
        $pol = DB::selectOne("insert into sctr_policies (company_id, coverage_kind, insurer_type, insurer_name, policy_number, starts_on, ends_on, status)
                               values (?, ?, 'private_insurer', 'Aseguradora Prueba', ?, current_date - 30, current_date + 300, 'active') returning id", [$companyId, $kind, 'POL-'.$kind.'-'.random_int(1000, 999999)])->id;
        DB::insert("insert into sctr_coverages (company_id, sctr_policy_id, contractor_worker_id, covered_from, covered_until, status, source)
                    values (?, ?, ?, current_date - 30, current_date + 300, 'covered', 'certificate')", [$companyId, $pol, $contractorWorkerId]);
    }
    DB::select("select set_config('app.company_id', '', false)");
}
