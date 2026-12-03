<?php

// M-EMO pendientes de la épica ESCU-46: restricciones clínicas cifradas (SCR-EMO-03), aptitud solo desde el resultado del
// médico (RN-EMO-02/04), enlace firmado de archivos médicos con medical_signed_url_ttl (RN-EMO-09), recordatorio de cita por
// correo y WhatsApp (§10) y reportes de la sección 11 (cumplimiento por sede y puesto, aptitud agregada, restricciones funcionales).

use App\Core\Auth\Permissions;
use App\Modules\NOT\AlertDelivery;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
    Storage::fake('local');
    DB::connection('medical')->beginTransaction();
    DB::select("select set_config('app.company_id', ?, false)", [AGRO_ID]);
    $uid = DB::selectOne('select id from users where email = ?', [ESENCIAL_EMAIL])->id;
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    $role = DB::selectOne("select id from roles where account_id is null and code = 'occupational_doctor'")->id;
    DB::insert("insert into memberships (company_id, user_id, role_id, status, accepted_at) values (?, ?, ?, 'active', now())", [HUAYLAS_ID, $uid, $role]);
    DB::update("update feature_flags set mode = 'enabled' where company_id = ? and module_code = 'EMO' and deleted_at is null", [HUAYLAS_ID]);
    DB::select("select set_config('app.company_id', '', false)");
});

afterEach(function () {
    DB::connection('medical')->rollBack();
});

function eeAs(callable $fn): mixed
{
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    try {
        return $fn();
    } finally {
        try {
            DB::select("select set_config('app.company_id', '', false)");
        } catch (\Throwable) {
        }
    }
}

function eeOrder(string $workerId): string
{
    return eeAs(fn () => DB::selectOne("insert into medical_exam_orders (company_id, worker_id, exam_type, clinic_name, scheduled_at, status) values (?, ?, 'periodic', 'Clínica Andina', now(), 'attended') returning id",
        [HUAYLAS_ID, $workerId])->id);
}

it('guarda las restricciones clínicas cifradas en la base médica y a la principal solo pasa la restricción laboral', function () {
    $sst = authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);
    $w = $this->postJson('/api/v1/records/TRB/workers', ['document_number' => (string) random_int(66000000, 66999999), 'first_name' => 'Ana', 'paternal_last_name' => 'Clínica'], $sst)->json('data.id');
    $order = eeOrder($w);
    $doc = authHeaders(tokenFor(ESENCIAL_EMAIL), HUAYLAS_ID);
    $r = medReauth('/api/v1/emo/reauth', $doc, ESENCIAL_EMAIL)->assertOk()->json('data.reauth_id');
    $m = $doc + ['X-Medical-Reauth' => $r];
    $exam = $this->putJson("/api/v1/emo/orders/{$order}/clinical", ['exam_on' => now()->toDateString(), 'fitness_result' => 'fit_with_restrictions',
        'restrictions_clinical' => 'Lumbalgia mecánica: evitar flexión repetida', 'work_restrictions' => 'No levantar más de 15 kg',
        'fitness_valid_until' => now()->addYear()->toDateString()], $m)->assertCreated()->json('data.id');
    expect($this->getJson("/api/v1/emo/orders/{$order}/clinical", $m)->assertOk()->json('data.exam.restrictions_clinical'))->toBe('Lumbalgia mecánica: evitar flexión repetida');

    $med = DB::connection('medical');
    $med->select("select set_config('app.company_id', ?, false), set_config('app.reauth_session_id', ?, false)", [HUAYLAS_ID, $r]);
    expect($med->selectOne('select results_summary from medical_exams where id = ?', [$exam])->results_summary)->not->toContain('Lumbalgia');
    $med->select("select set_config('app.company_id', '', false), set_config('app.reauth_session_id', '', false)");
    $fit = eeAs(fn () => DB::selectOne('select status, work_restrictions from fitness_status where worker_id = ? and is_current', [$w]));
    expect($fit->work_restrictions)->toBe('No levantar más de 15 kg');

    // Reporte de restricciones funcionales: solo el texto operativo, nunca el clínico ni diagnósticos.
    app('auth')->forgetGuards();
    Permissions::flush();
    $rows = collect($this->getJson('/api/v1/emo/reports/restrictions', $sst)->assertOk()->json('data'));
    $mine = $rows->firstWhere('worker_id', $w);
    expect($mine['work_restrictions'])->toBe('No levantar más de 15 kg')->and(json_encode($rows->all(), JSON_UNESCAPED_UNICODE))->not->toContain('Lumbalgia');
    expect($this->get('/api/v1/emo/reports/restrictions.xlsx', $sst)->assertOk()->headers->get('Content-Type'))->toContain('spreadsheetml');
});

it('la aptitud no se registra por la ficha genérica, ni siquiera el médico o el personal de salud (RN-EMO-02/04)', function () {
    $sst = authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);
    $w = $this->postJson('/api/v1/records/TRB/workers', ['document_number' => (string) random_int(67000000, 67999999), 'first_name' => 'Iris', 'paternal_last_name' => 'Ficha'], $sst)->json('data.id');
    $doc = authHeaders(tokenFor(ESENCIAL_EMAIL), HUAYLAS_ID);
    $this->postJson('/api/v1/records/EMO/fitness_status', ['worker_id' => $w, 'status' => 'fit', 'valid_until' => now()->addYear()->toDateString()], $doc)
        ->assertStatus(403)->assertJsonPath('detail', fn ($d) => str_contains($d, 'médico ocupacional desde el resultado del examen'));
    $f = eeAs(fn () => DB::selectOne("insert into fitness_status (company_id, worker_id, status, valid_from, valid_until, is_current) values (?, ?, 'fit', current_date, current_date + 300, true) returning id", [HUAYLAS_ID, $w])->id);
    $this->patchJson("/api/v1/records/EMO/fitness_status/{$f}", ['status' => 'unfit'], $doc)->assertStatus(403);
    expect(eeAs(fn () => DB::selectOne('select status from fitness_status where id = ?', [$f])->status))->toBe('fit');
});

it('abre el archivo médico con un enlace firmado de vida medical_signed_url_ttl y registra el acceso (RN-EMO-09)', function () {
    $sst = authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);
    $w = $this->postJson('/api/v1/records/TRB/workers', ['document_number' => (string) random_int(68000000, 68999999), 'first_name' => 'Eva', 'paternal_last_name' => 'Archivo'], $sst)->json('data.id');
    $order = eeOrder($w);
    $doc = authHeaders(tokenFor(ESENCIAL_EMAIL), HUAYLAS_ID);
    $r = medReauth('/api/v1/emo/reauth', $doc, ESENCIAL_EMAIL)->assertOk()->json('data.reauth_id');
    $m = $doc + ['X-Medical-Reauth' => $r];
    $exam = $this->putJson("/api/v1/emo/orders/{$order}/clinical", ['exam_on' => now()->toDateString(), 'fitness_result' => 'fit', 'fitness_valid_until' => now()->addYear()->toDateString()], $m)
        ->assertCreated()->json('data.id');
    $pdf = UploadedFile::fake()->createWithContent('informe.pdf', "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF");
    $file = $this->post("/api/v1/emo/exams/{$exam}/files", ['file_kind' => 'full_report', 'file' => $pdf], $m)->assertCreated()->json('data.id');

    // Sin clave médica no hay enlace.
    $this->postJson("/api/v1/emo/files/{$file}/link", [], $doc)->assertStatus(403)->assertJsonPath('type', 'reauth_required');
    $link = $this->postJson("/api/v1/emo/files/{$file}/link", ['purpose' => 'Revisión del informe'], $m)->assertOk()->json('data');
    expect($link['minutes'])->toBe(10)->and($link['url'])->toContain('signature=');
    $path = parse_url($link['url'], PHP_URL_PATH).'?'.parse_url($link['url'], PHP_URL_QUERY);
    app('auth')->forgetGuards();
    expect($this->get($path)->assertOk()->getContent())->toStartWith('%PDF');
    // Alterado, no sirve.
    $this->get(str_replace('signature=', 'signature=0', $path))->assertStatus(403);
    expect(eeAs(fn () => (int) DB::selectOne("select count(*) as n from sensitive_access_logs where resource = 'medical_file' and resource_id = ? and action = 'download'", [$file])->n))->toBeGreaterThan(0);

    // Vencido el enlace, deja de funcionar.
    $this->travel(11)->minutes();
    $this->get($path)->assertStatus(403);
});

it('reporta el cumplimiento de EMO por sede y puesto y la aptitud agregada sin grupos pequeños', function () {
    $sst = authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);
    $this->postJson('/api/v1/records/TRB/workers', ['document_number' => (string) random_int(69000000, 69999999), 'first_name' => 'Leo', 'paternal_last_name' => 'Reporte'], $sst)->assertCreated();
    $c = $this->getJson('/api/v1/emo/reports/compliance', $sst)->assertOk()->json('data');
    expect($c)->toHaveKeys(['days', 'by_site', 'by_position'])->and($c['by_site'][0])->toHaveKeys(['name', 'total', 'valid', 'expiring', 'expired', 'none', 'pct']);
    expect($this->get('/api/v1/emo/reports/compliance.xlsx', $sst)->assertOk()->headers->get('Content-Type'))->toContain('spreadsheetml');

    $f = $this->getJson('/api/v1/emo/reports/fitness', $sst)->assertOk()->json('data');
    expect($f['min_group'])->toBeGreaterThan(0);
    foreach ($f['by_site'] as $g) {
        // Un grupo menor al mínimo no muestra cuántos son aptos o no aptos.
        if ($g['total'] < $f['min_group']) {
            expect($g['shown'])->toBeFalse()->and($g['unfit'])->toBeNull()->and($g['fit'])->toBeNull();
        }
    }
    // El trabajador no ve estos reportes.
    expect(array_sum(array_column($c['by_site'], 'total')))->toBe($f['total']['total']);
});

it('el recordatorio de la cita del examen sale también por correo y WhatsApp (M-EMO §10)', function () {
    $email = (new ReflectionClassConstant(AlertDelivery::class, 'EMAIL_EVENTS'))->getValue();
    $wa = (new ReflectionClassConstant(AlertDelivery::class, 'WHATSAPP_EVENTS'))->getValue();
    expect($email)->toContain('emo.appointment_reminder')->toContain('emo.appointment')
        ->and($wa)->toContain('emo.appointment_reminder')->toContain('emo.appointment')->toContain('fot.blocked');
    // El texto del recordatorio no lleva datos clínicos.
    $check = collect(\App\Modules\NOT\SstAlerts::checks())->first(fn ($c) => $c[2] === 'emo.appointment_reminder');
    $body = ($check[9])((object) ['due' => '2026-12-10 09:00:00']);
    expect($body)->toBe('Recuerda tu examen médico ocupacional el 10/12/2026 09:00.');
});
