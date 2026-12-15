<?php

// M-VTA: cupón validado en el servidor (RN-VTA-11), pago manual con evidencia (RN-VTA-14), pedido vencido (RN-VTA-12),
// reembolso total que cancela la matrícula y anula el certificado (RN-VTA-18), cupos corporativos (RN-VTA-15),
// panel, reporte y campaña con consentimiento (RN-VTA-22).

use App\Core\Auth\Permissions;
use App\Core\Tenancy\DbContext;
use App\Models\User;
use App\Modules\AUL\VtaSales;
use App\Modules\WEB\Mail\SiteRequestMail;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
    $db = DB::connection('platform');
    $this->flags = $db->select("select id, mode, source, company_enabled from feature_flags where company_id = ? and module_code in ('VTA', 'AUL')", [HUAYLAS_ID]);
    $db->update("update feature_flags set mode = 'enabled', company_enabled = true where company_id = ? and module_code in ('VTA', 'AUL')", [HUAYLAS_ID]);
    Permissions::flush();
    DB::transaction(function () {
        DbContext::setCompany(HUAYLAS_ID);
        $this->course = DB::selectOne("insert into courses (company_id, code, title, hours, status, published_at) values (?, ?, 'Espacios confinados', 4, 'published', now()) returning id",
            [HUAYLAS_ID, 'VS-'.random_int(1000, 9999)])->id;
        $this->offer = DB::selectOne("insert into course_offers (company_id, course_id, slug, title, list_price, is_public, status, allows_company_purchase)
                                      values (?, ?, ?, 'Espacios confinados', 100, true, 'published', true) returning id", [HUAYLAS_ID, $this->course, 'conf-'.random_int(1000, 9999)])->id;
        DB::insert("insert into coupons (company_id, code, discount_type, discount_value, applies_to, max_redemptions_per_buyer, is_active)
                    values (?, 'PRUEBA20', 'percent', 20, 'all', 1, true)", [HUAYLAS_ID]);
        DbContext::setCompany(null);
    });
    $this->h = authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);
});

afterEach(function () {
    DB::connection('pgsql')->rollBack(0);
    $db = DB::connection('platform');
    foreach ($this->flags as $f) {
        $db->update('update feature_flags set mode = ?, source = ?, company_enabled = ? where id = ?', [$f->mode, $f->source, $f->company_enabled ? 'true' : 'false', $f->id]);
    }
    app('auth')->forgetGuards();
    Permissions::flush();
});

function vtaQuery(string $sql, array $b = []): array
{
    return DB::transaction(function () use ($sql, $b) {
        DbContext::setCompany(HUAYLAS_ID);
        $r = DB::select($sql, $b);
        DbContext::setCompany(null);

        return $r;
    });
}

function vtaToken(string $userId): string
{
    $plain = Str::random(40);
    $id = DB::selectOne("insert into personal_access_tokens (id, tokenable_type, tokenable_id, name, token, abilities, created_at, updated_at)
                         values (gen_random_uuid(), ?, ?, 'e2e-vp', ?, '[\"*\"]', now(), now()) returning id", [User::class, $userId, hash('sha256', $plain)])->id;

    return $id.'|'.$plain;
}

function vtaPerson(array $extra = []): array
{
    return array_merge(['buyer_type' => 'person', 'document_type' => 'DNI', 'document_number' => '72727272', 'first_name' => 'Ana', 'last_name' => 'Ríos', 'email' => 'ana.vs@example.com'], $extra);
}

it('aplica el cupón, exige la evidencia del pago, lo cuenta al pagar y lo rechaza al mismo comprador', function () {
    $this->postJson('/api/v1/vta/sell', vtaPerson(['course_offer_id' => $this->offer, 'coupon_code' => 'NOEXISTE']), $this->h)->assertStatus(422)->assertJsonValidationErrors('coupon_code');
    $o = $this->postJson('/api/v1/vta/sell', vtaPerson(['course_offer_id' => $this->offer, 'coupon_code' => 'prueba20']), $this->h)->assertCreated()->json('data');
    expect($o['total'])->toEqual(80)->and($o['discount'])->toEqual(20);

    $this->postJson("/api/v1/vta/orders/{$o['id']}/pay", ['method' => 'yape', 'reference' => 'VS-0001'], $this->h)->assertStatus(422)->assertJsonValidationErrors('evidence_file_id');
    $this->postJson("/api/v1/vta/orders/{$o['id']}/pay", ['method' => 'yape', 'reference' => 'VS-0001', 'evidence_file_id' => evidenceFile($this->h, 'VTA')], $this->h)->assertOk();
    // RN-VTA-14: el pago manual queda en la bitácora con canal manual, medio y referencia.
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    $log = DB::selectOne("select changes from audit_logs where module_code = 'VTA' and entity_type = 'orders' and entity_id = ? order by created_at desc limit 1", [$o['id']]);
    expect(json_decode($log->changes, true))->toMatchArray(['channel' => 'manual', 'method' => 'yape', 'reference' => 'VS-0001']);
    $row = vtaQuery('select o.manual_payment_method, o.manual_payment_evidence_file_id, c.redemptions_count from orders o join coupons c on c.id = o.coupon_id where o.id = ?', [$o['id']])[0];
    expect($row->manual_payment_method)->toBe('yape')->and($row->manual_payment_evidence_file_id)->not->toBeNull()->and($row->redemptions_count)->toBe(1);

    // Máximo un uso por comprador.
    $this->postJson('/api/v1/vta/sell', vtaPerson(['course_offer_id' => $this->offer, 'coupon_code' => 'PRUEBA20']), $this->h)->assertStatus(422)->assertJsonValidationErrors('coupon_code');
});

it('un pedido vencido no se cobra y el reembolso total cancela la matrícula y anula el certificado', function () {
    Mail::fake();
    $o = $this->postJson('/api/v1/vta/sell', vtaPerson(['course_offer_id' => $this->offer, 'document_number' => '73737373', 'email' => 'beto.vs@example.com']), $this->h)->json('data');
    DB::transaction(function () use ($o) {
        DbContext::setCompany(HUAYLAS_ID);
        DB::update("update orders set expires_at = now() - interval '1 minute' where id = ?", [$o['id']]);
        expect(VtaSales::expire(DB::connection()))->toBe(1);
        DbContext::setCompany(null);
    });
    $this->postJson("/api/v1/vta/orders/{$o['id']}/pay", ['method' => 'cash', 'evidence_file_id' => evidenceFile($this->h, 'VTA')], $this->h)->assertStatus(409);

    $o = $this->postJson('/api/v1/vta/sell', vtaPerson(['course_offer_id' => $this->offer, 'document_number' => '73737373', 'email' => 'beto.vs@example.com']), $this->h)->json('data');
    $this->postJson("/api/v1/vta/orders/{$o['id']}/pay", ['method' => 'transfer', 'reference' => 'VS-0002', 'evidence_file_id' => evidenceFile($this->h, 'VTA')], $this->h)->assertOk();
    $enr = vtaQuery('select e.id, e.external_learner_id from course_enrollments e join order_items i on i.id = e.order_item_id where i.order_id = ?', [$o['id']])[0];
    DB::transaction(function () use ($enr) {
        DbContext::setCompany(HUAYLAS_ID);
        DB::insert("insert into training_certificates (company_id, course_id, course_enrollment_id, external_learner_id, certificate_code, verification_code, holder_name, course_title, issued_on, status)
                    values (?, ?, ?, ?, 'VS-2026-000001', 'VSVER0000001', 'Beto', 'Espacios confinados', current_date, 'pending_validation')", [HUAYLAS_ID, $this->course, $enr->id, $enr->external_learner_id]);
        DbContext::setCompany(null);
    });

    $this->postJson("/api/v1/vta/orders/{$o['id']}/refund", ['amount' => 150, 'reason' => 'Pidió la devolución'], $this->h)->assertStatus(422)->assertJsonValidationErrors('amount');
    $this->postJson("/api/v1/vta/orders/{$o['id']}/refund", ['amount' => 30, 'reason' => 'Descuento acordado'], $this->h)->assertOk()->assertJsonPath('data.status', 'partially_refunded');
    $this->postJson("/api/v1/vta/orders/{$o['id']}/refund", ['amount' => 70, 'reason' => 'Pidió la devolución'], $this->h)->assertOk()
        ->assertJsonPath('data.status', 'refunded')->assertJsonPath('data.enrollments_cancelled', 1)->assertJsonPath('data.certificates_voided', 1);
    $r = vtaQuery('select e.status as e, c.status as c, o.refunded_total from course_enrollments e join training_certificates c on c.course_enrollment_id = e.id
                     join order_items i on i.id = e.order_item_id join orders o on o.id = i.order_id where e.id = ?', [$enr->id])[0];
    expect($r->e)->toBe('cancelled')->and($r->c)->toBe('voided')->and((float) $r->refunded_total)->toEqual(100.0);
    // M-VTA §10: el comprador recibe el aviso de cada reembolso confirmado.
    Mail::assertSent(SiteRequestMail::class, fn ($m) => $m->hasTo('beto.vs@example.com') && str_contains($m->title, 'Reembolso'));
});

it('asigna cupos hasta el máximo y solo libera a quien no inició el curso', function () {
    $o = $this->postJson('/api/v1/vta/sell', ['course_offer_id' => $this->offer, 'buyer_type' => 'company', 'document_type' => 'RUC', 'document_number' => '20545454541',
        'legal_name' => 'Cliente VS SAC', 'ruc' => '20545454541', 'email' => 'compras.vs@example.com', 'seats' => 2], $this->h)->assertCreated()->json('data');
    $this->postJson("/api/v1/vta/orders/{$o['id']}/pay", ['method' => 'transfer', 'reference' => 'VS-0003', 'evidence_file_id' => evidenceFile($this->h, 'VTA')], $this->h)->assertOk();
    $lic = vtaQuery('select course_license_id as id from order_items where order_id = ?', [$o['id']])[0]->id;
    $p = fn ($n) => ['document_type' => 'DNI', 'document_number' => "7474747{$n}", 'first_name' => "P{$n}", 'last_name' => 'Cupo', 'email' => "p{$n}.vs@example.com"];

    $a1 = $this->postJson("/api/v1/vta/licenses/{$lic}/assignments", $p(1), $this->h)->assertCreated()->json('data');
    $this->postJson("/api/v1/vta/licenses/{$lic}/assignments", $p(1), $this->h)->assertStatus(409);
    $this->postJson("/api/v1/vta/licenses/{$lic}/assignments", $p(2), $this->h)->assertCreated();
    $this->postJson("/api/v1/vta/licenses/{$lic}/assignments", $p(3), $this->h)->assertStatus(409);
    expect($this->getJson("/api/v1/vta/licenses/{$lic}/assignments", $this->h)->assertOk()->json('data.license.used'))->toBe(2);

    // Inició el curso: no se libera.
    DB::transaction(function () use ($a1) {
        DbContext::setCompany(HUAYLAS_ID);
        DB::update("update course_enrollments set started_at = now(), status = 'in_progress' where id = ?", [$a1['enrollment_id']]);
        DbContext::setCompany(null);
    });
    $this->postJson("/api/v1/vta/license-assignments/{$a1['assignment_id']}/release", ['reason' => 'Cambio de personal'], $this->h)->assertStatus(409);
    $a2 = vtaQuery('select id from license_assignments where course_license_id = ? and id <> ?', [$lic, $a1['assignment_id']])[0]->id;
    $this->postJson("/api/v1/vta/license-assignments/{$a2}/release", ['reason' => 'Cambio de personal'], $this->h)->assertOk();
    $this->postJson("/api/v1/vta/licenses/{$lic}/assignments", $p(3), $this->h)->assertCreated();
});

it('muestra el panel, exporta el reporte y la campaña excluye a quien no aceptó publicidad o ya tiene el curso', function () {
    $o = $this->postJson('/api/v1/vta/sell', vtaPerson(['course_offer_id' => $this->offer, 'document_number' => '75757575', 'email' => 'caro.vs@example.com']), $this->h)->json('data');
    $this->postJson("/api/v1/vta/orders/{$o['id']}/pay", ['method' => 'plin', 'reference' => 'VS-0004', 'evidence_file_id' => evidenceFile($this->h, 'VTA')], $this->h)->assertOk();
    $d = $this->getJson('/api/v1/vta/dashboard', $this->h)->assertOk()->json('data');
    expect($d['paid'])->toBeGreaterThanOrEqual(1)->and($d['sales'])->toBeGreaterThanOrEqual(100);
    $this->get('/api/v1/vta/reports.xlsx', $this->h)->assertOk()->assertHeader('content-type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');

    // Base: dos aprobados del curso base; uno con publicidad aceptada, otro sin ella.
    $base = vtaQuery("insert into courses (company_id, code, title, status, published_at) values (?, ?, 'Curso base', 'published', now()) returning id", [HUAYLAS_ID, 'VB-'.random_int(1000, 9999)])[0]->id;
    foreach ([['76767676', true], ['77777777', false]] as [$doc, $mk]) {
        DB::transaction(function () use ($doc, $mk, $base) {
            DbContext::setCompany(HUAYLAS_ID);
            $l = DB::selectOne("insert into external_learners (company_id, document_type, document_number, document_number_hash, document_last4, first_name, last_name, email, data_consent_at, consent_text_version, marketing_consent, marketing_consent_at, source)
                                values (?, 'DNI', 'x', decode(md5(?), 'hex'), right(?, 4), 'Base', 'Persona', ?, now(), 'v1', ?, case when ? then now() end, 'manual') returning id",
                [HUAYLAS_ID, $doc, $doc, "b{$doc}@example.com", $mk ? 'true' : 'false', $mk ? 'true' : 'false'])->id;
            DB::insert("insert into course_enrollments (company_id, course_id, external_learner_id, source, status, passed, completed_at) values (?, ?, ?, 'manual', 'completed', true, now())", [HUAYLAS_ID, $base, $l]);
            DbContext::setCompany(null);
        });
    }
    $body = ['course_offer_id' => $this->offer, 'audience' => 'passed_course', 'base_course_id' => $base];
    $this->postJson('/api/v1/vta/campaigns', $body, $this->h)->assertOk()->assertJsonPath('data.base', 2)->assertJsonPath('data.without_consent', 1)->assertJsonPath('data.reach', 1);
    $this->postJson('/api/v1/vta/campaigns', $body + ['send' => true], $this->h)->assertCreated()->assertJsonPath('data.reach', 1);
    expect(vtaQuery("select count(*) as n from course_recommendations where reason_code = 'campaign' and course_offer_id = ?", [$this->offer])[0]->n)->toBe(1);
});

it('al pagar crea el portal del comprador y del representante, que solo ve y libera sus cupos', function () {
    $n = random_int(100000, 999999);
    $o = $this->postJson('/api/v1/vta/sell', vtaPerson(['course_offer_id' => $this->offer, 'document_number' => '78787878', 'email' => "luis.vp{$n}@example.com"]), $this->h)->json('data');
    $this->postJson("/api/v1/vta/orders/{$o['id']}/pay", ['method' => 'yape', 'reference' => 'VP-0001', 'evidence_file_id' => evidenceFile($this->h, 'VTA')], $this->h)->assertOk();
    $c = $this->postJson('/api/v1/vta/sell', ['course_offer_id' => $this->offer, 'buyer_type' => 'company', 'document_type' => 'RUC', 'document_number' => '20565656561',
        'legal_name' => 'Compradora VP SAC', 'ruc' => '20565656561', 'email' => "rep.vp{$n}@example.com", 'seats' => 2], $this->h)->json('data');
    $this->postJson("/api/v1/vta/orders/{$c['id']}/pay", ['method' => 'transfer', 'reference' => 'VP-0002', 'evidence_file_id' => evidenceFile($this->h, 'VTA')], $this->h)->assertOk();

    $luis = DB::connection('platform')->selectOne('select id, status from users where email = ?', ["luis.vp{$n}@example.com"]);
    $rep = DB::connection('platform')->selectOne('select id from users where email = ?', ["rep.vp{$n}@example.com"]);
    expect($luis->status)->toBe('invited')->and($rep)->not->toBeNull();
    $enr = vtaQuery('select e.user_id from course_enrollments e join order_items i on i.id = e.order_item_id where i.order_id = ?', [$o['id']])[0];
    expect($enr->user_id)->toBe($luis->id);

    // El comprador ve su pedido y cambia su consentimiento de publicidad.
    app('auth')->forgetGuards();
    Permissions::flush();
    $hl = authHeaders(vtaToken($luis->id), HUAYLAS_ID);
    $p = $this->getJson('/api/v1/vta/portal', $hl)->assertOk()->json('data');
    expect($p['orders'])->toHaveCount(1)->and($p['licenses'])->toBe([]);
    $this->putJson('/api/v1/vta/portal/consents', ['marketing_consent' => true], $hl)->assertOk();
    expect($this->getJson('/api/v1/aul/my', $hl)->assertOk()->json('data'))->toHaveCount(1);

    // El representante asigna y libera solo sus cupos; el comprador no ve los cupos ajenos.
    app('auth')->forgetGuards();
    Permissions::flush();
    $hr = authHeaders(vtaToken($rep->id), HUAYLAS_ID);
    $lic = $this->getJson('/api/v1/vta/portal', $hr)->assertOk()->json('data.licenses.0.id');
    $a = $this->postJson("/api/v1/vta/licenses/{$lic}/assignments", ['document_type' => 'DNI', 'document_number' => '79797979', 'first_name' => 'Mia', 'last_name' => 'Cupo', 'email' => "mia.vp{$n}@example.com"], $hr)
        ->assertCreated()->json('data');
    $this->postJson("/api/v1/vta/license-assignments/{$a['assignment_id']}/release", ['reason' => 'Ya no trabaja'], $hr)->assertOk();
    app('auth')->forgetGuards();
    Permissions::flush();
    $this->getJson("/api/v1/vta/licenses/{$lic}/assignments", $hl)->assertNotFound();
    DB::delete("delete from personal_access_tokens where name = 'e2e-vp'");
});

it('asigna cupos desde un CSV: revisa primero y asigna solo las filas válidas (SCR-VTA-19)', function () {
    $o = $this->postJson('/api/v1/vta/sell', ['course_offer_id' => $this->offer, 'buyer_type' => 'company', 'document_type' => 'RUC', 'document_number' => '20545454541',
        'legal_name' => 'Cliente Excel SAC', 'ruc' => '20545454541', 'email' => 'compras.xl@example.com', 'seats' => 2], $this->h)->assertCreated()->json('data');
    $this->postJson("/api/v1/vta/orders/{$o['id']}/pay", ['method' => 'transfer', 'reference' => 'XL-0001', 'evidence_file_id' => evidenceFile($this->h, 'VTA')], $this->h)->assertOk();
    $lic = vtaQuery('select course_license_id as id from order_items where order_id = ?', [$o['id']])[0]->id;
    $csv = "Tipo de documento,Número de documento,Nombres,Apellidos,Correo\nDNI,71717171,Rosa,Cupo,rosa.xl@example.com\nDNI,71717171,Rosa,Repetida,rosa2.xl@example.com\n"
        ."DNI,71717172,Sin,Correo,no-es-correo\nDNI,71717173,Juan,Cupo,juan.xl@example.com\nDNI,71717174,Tercero,Cupo,t.xl@example.com\n";
    $file = fn () => UploadedFile::fake()->createWithContent('cupos.csv', $csv);
    $rev = $this->post("/api/v1/vta/licenses/{$lic}/assignments/import", ['file' => $file()], $this->h)->assertOk()->json('data');
    expect(array_column($rev['rows'], 'action'))->toBe(['assign', 'error', 'error', 'assign', 'error'])
        ->and($rev['rows'][4]['errors'][0])->toContain('No quedan cupos');
    expect($this->getJson("/api/v1/vta/licenses/{$lic}/assignments", $this->h)->json('data.license.used'))->toBe(0);
    $ok = $this->post("/api/v1/vta/licenses/{$lic}/assignments/import", ['file' => $file(), 'apply' => '1'], $this->h)->assertOk()->json('data');
    expect($ok['saved'])->toBe(2)->and($this->getJson("/api/v1/vta/licenses/{$lic}/assignments", $this->h)->json('data.license.used'))->toBe(2);
    $this->get("/api/v1/vta/licenses/{$lic}/assignments/template.xlsx", $this->h)->assertOk();
});

it('muestra al participante sus «Recomendados para ti» y registra el clic y el descarte (SCR-VTA-13)', function () {
    $n = random_int(100000, 999999);
    $o = $this->postJson('/api/v1/vta/sell', vtaPerson(['course_offer_id' => $this->offer, 'document_number' => '76767676', 'email' => "rec.vp{$n}@example.com"]), $this->h)->json('data');
    $this->postJson("/api/v1/vta/orders/{$o['id']}/pay", ['method' => 'yape', 'reference' => 'RC-0001', 'evidence_file_id' => evidenceFile($this->h, 'VTA')], $this->h)->assertOk();
    $user = DB::connection('platform')->selectOne('select id from users where email = ?', ["rec.vp{$n}@example.com"])->id;
    $me = DB::connection('platform')->selectOne('select id from users where email = ?', [CORPORATIVO_EMAIL])->id;
    [$r1, $r2] = DB::transaction(function () use ($user, $me) {
        DbContext::setCompany(HUAYLAS_ID);
        $l = DB::selectOne('select id from external_learners where user_id = ?', [$user])->id;
        $mk = fn ($k) => DB::selectOne("insert into course_recommendations (company_id, course_id, external_learner_id, source, recommended_by, target_scope, reason_code, message, channel, status, sent_at, dedupe_key)
                                        values (?, ?, ?, 'manual', ?, 'person', 'manual', 'Te puede servir', 'in_app', 'sent', now(), ?) returning id", [HUAYLAS_ID, $this->course, $l, $me, $k.$l])->id;
        $out = [$mk('a'), $mk('b')];
        DbContext::setCompany(null);

        return $out;
    });
    app('auth')->forgetGuards();
    Permissions::flush();
    $hl = authHeaders(vtaToken($user), HUAYLAS_ID);
    $p = $this->getJson('/api/v1/vta/portal', $hl)->assertOk()->json('data');
    expect(collect($p['recommendations'])->pluck('id'))->toContain($r1, $r2)->and($p['recommendations'][0]['offer_slug'])->not->toBeNull();
    $this->postJson("/api/v1/vta/portal/recommendations/{$r1}", ['action' => 'click'], $hl)->assertOk();
    $this->postJson("/api/v1/vta/portal/recommendations/{$r2}", ['action' => 'dismiss', 'reason' => 'Ya lo llevé'], $hl)->assertOk();
    $st = vtaQuery('select id, status from course_recommendations where id in (?, ?)', [$r1, $r2]);
    expect(collect($st)->pluck('status', 'id')->all())->toBe([$r1 => 'clicked', $r2 => 'dismissed'] + collect($st)->pluck('status', 'id')->all());
    expect(collect($this->getJson('/api/v1/vta/portal', $hl)->json('data.recommendations'))->pluck('id'))->not->toContain($r2);
    DB::delete("delete from personal_access_tokens where name = 'e2e-vp'");
});

it('no matricula de nuevo a quien ya tiene una matrícula vigente del curso: responde 409 al vender, pagar o asignar un cupo', function () {
    $person = vtaPerson(['course_offer_id' => $this->offer, 'document_number' => '75757575', 'email' => 'dup.vs@example.com']);
    $a = $this->postJson('/api/v1/vta/sell', $person, $this->h)->assertCreated()->json('data');
    $b = $this->postJson('/api/v1/vta/sell', $person, $this->h)->assertCreated()->json('data');
    $this->postJson("/api/v1/vta/orders/{$a['id']}/pay", ['method' => 'yape', 'reference' => 'DU-0001', 'evidence_file_id' => evidenceFile($this->h, 'VTA')], $this->h)->assertOk();
    // El segundo pedido no se cobra: la persona ya está matriculada (antes chocaba con el índice único y daba 500).
    $this->postJson("/api/v1/vta/orders/{$b['id']}/pay", ['method' => 'yape', 'reference' => 'DU-0002', 'evidence_file_id' => evidenceFile($this->h, 'VTA')], $this->h)
        ->assertStatus(409)->assertJsonPath('title', 'Matrícula vigente');
    expect(vtaQuery('select status from orders where id = ?', [$b['id']])[0]->status)->toBe('pending_payment');
    $this->postJson('/api/v1/vta/sell', $person, $this->h)->assertStatus(409);

    $o = $this->postJson('/api/v1/vta/sell', ['course_offer_id' => $this->offer, 'buyer_type' => 'company', 'document_type' => 'RUC', 'document_number' => '20575757571',
        'legal_name' => 'Cliente DU SAC', 'ruc' => '20575757571', 'email' => 'compras.du@example.com', 'seats' => 2], $this->h)->assertCreated()->json('data');
    $this->postJson("/api/v1/vta/orders/{$o['id']}/pay", ['method' => 'transfer', 'reference' => 'DU-0003', 'evidence_file_id' => evidenceFile($this->h, 'VTA')], $this->h)->assertOk();
    $lic = vtaQuery('select course_license_id as id from order_items where order_id = ?', [$o['id']])[0]->id;
    $this->postJson("/api/v1/vta/licenses/{$lic}/assignments", ['document_type' => 'DNI', 'document_number' => '75757575', 'first_name' => 'Ana', 'last_name' => 'Ríos',
        'email' => 'dup.vs@example.com'], $this->h)->assertStatus(409)->assertJsonPath('title', 'Matrícula vigente');
    expect($this->getJson("/api/v1/vta/licenses/{$lic}/assignments", $this->h)->assertOk()->json('data.license.used'))->toBe(0);
});

it('reporte de cupos por empresa compradora, datos del participante para ARCO y ARCO desde su portal (M-VTA §11, SCR-VTA-09, RN-VTA-19)', function () {
    $n = random_int(100000, 999999);
    $o = $this->postJson('/api/v1/vta/sell', vtaPerson(['course_offer_id' => $this->offer, 'document_number' => '76767676', 'email' => "ana.arco{$n}@example.com"]), $this->h)->json('data');
    $this->postJson("/api/v1/vta/orders/{$o['id']}/pay", ['method' => 'yape', 'reference' => 'ARCO-01', 'evidence_file_id' => evidenceFile($this->h, 'VTA')], $this->h)->assertOk();
    $c = $this->postJson('/api/v1/vta/sell', ['course_offer_id' => $this->offer, 'buyer_type' => 'company', 'document_type' => 'RUC', 'document_number' => '20577777771',
        'legal_name' => 'Cupos Arco SAC', 'ruc' => '20577777771', 'email' => "rep.arco{$n}@example.com", 'seats' => 3], $this->h)->json('data');
    $this->postJson("/api/v1/vta/orders/{$c['id']}/pay", ['method' => 'transfer', 'reference' => 'ARCO-02', 'evidence_file_id' => evidenceFile($this->h, 'VTA')], $this->h)->assertOk();

    // Cupos por empresa compradora (Excel).
    $x = $this->get('/api/v1/vta/seats.xlsx', $this->h)->assertOk();
    expect($x->headers->get('Content-Type'))->toContain('spreadsheetml');

    // Datos del participante para atender su ARCO (equipo de la empresa).
    $learner = vtaQuery('select id from external_learners where email = ?', ["ana.arco{$n}@example.com"])[0]->id;
    $this->get("/api/v1/vta/learners/{$learner}/export.xlsx", $this->h)->assertOk();

    // El participante pide una rectificación desde su portal y descarga sus datos.
    $user = DB::connection('platform')->selectOne('select id from users where email = ?', ["ana.arco{$n}@example.com"])->id;
    app('auth')->forgetGuards();
    Permissions::flush();
    $hl = authHeaders(vtaToken($user), HUAYLAS_ID);
    $this->postJson('/api/v1/vta/portal/arco', ['request_type' => 'rectification'], $hl)->assertStatus(422)->assertJsonValidationErrors('description');
    $r = $this->postJson('/api/v1/vta/portal/arco', ['request_type' => 'rectification', 'description' => 'Mi apellido está mal escrito'], $hl)->assertCreated()->json('data');
    expect($r['due_on'])->not->toBeNull();
    expect($this->getJson('/api/v1/vta/portal/arco', $hl)->assertOk()->json('data.0.status'))->toBe('received');
    $this->get('/api/v1/vta/portal/my-data.xlsx', $hl)->assertOk();
    $row = vtaQuery('select external_learner_id, worker_id, channel, request_type from arco_requests where id = ?', [$r['id']])[0];
    expect($row->external_learner_id)->toBe($learner)->and($row->worker_id)->toBeNull()->and($row->channel)->toBe('app');
    // El aviso va a los administradores de la cuenta (en la base de pruebas, Huaylas no tiene uno).
    DB::delete("delete from personal_access_tokens where name = 'e2e-vp'");
});

it('con la segunda confirmación activada, el reembolso lo confirma otra persona (docs/05 §4.10)', function () {
    Mail::fake();
    $o = $this->postJson('/api/v1/vta/sell', vtaPerson(['course_offer_id' => $this->offer, 'document_number' => '73737374', 'email' => 'cata.vs@example.com']), $this->h)->json('data');
    $this->postJson("/api/v1/vta/orders/{$o['id']}/pay", ['method' => 'transfer', 'reference' => 'VS-0009', 'evidence_file_id' => evidenceFile($this->h, 'VTA')], $this->h)->assertOk();
    $this->putJson('/api/v1/company-settings/refund_second_approval', ['value' => true], $this->h)->assertOk();
    // Otra persona de ventas en la misma empresa.
    DB::transaction(function () {
        DbContext::setCompany(HUAYLAS_ID);
        $uid = DB::selectOne('select id from app_auth_lookup_user(?)', [PROFESIONAL_EMAIL])->id;
        $role = DB::selectOne("select id from roles where account_id is null and code = 'sst_manager'")->id;
        DB::insert("insert into memberships (company_id, user_id, role_id, status, accepted_at) values (?, ?, ?, 'active', now())", [HUAYLAS_ID, $uid, $role]);
        DbContext::setCompany(null);
    });

    $r = $this->postJson("/api/v1/vta/orders/{$o['id']}/refund", ['amount' => 100, 'reason' => 'Pidió la devolución'], $this->h)->assertStatus(202)->json('data');
    expect($r['status'])->toBe('pending_confirmation');
    expect(vtaQuery('select status from orders where id = ?', [$o['id']])[0]->status)->not->toBe('refunded');
    $this->postJson("/api/v1/vta/orders/{$o['id']}/refund", ['amount' => 10, 'reason' => 'Otro reembolso'], $this->h)->assertStatus(409);
    $this->getJson("/api/v1/vta/orders/{$o['id']}/refund-request", $this->h)->assertOk()->assertJsonPath('data.mine', true)->assertJsonPath('data.amount', 100);
    // Quien lo registró no lo confirma.
    $this->postJson("/api/v1/vta/refund-requests/{$r['request_id']}/confirm", [], $this->h)->assertForbidden();

    $GLOBALS['sus_tokens'] = [];
    $h2 = authHeaders(tokenFor(PROFESIONAL_EMAIL), HUAYLAS_ID);
    $this->getJson("/api/v1/vta/orders/{$o['id']}/refund-request", $h2)->assertOk()->assertJsonPath('data.mine', false);
    $this->postJson("/api/v1/vta/refund-requests/{$r['request_id']}/confirm", [], $h2)->assertOk()->assertJsonPath('data.status', 'refunded');
    expect(vtaQuery('select status from orders where id = ?', [$o['id']])[0]->status)->toBe('refunded');
    expect(vtaQuery('select status, decided_by is not null as d from refund_requests where id = ?', [$r['request_id']])[0]->status)->toBe('confirmed');
    $this->getJson("/api/v1/vta/orders/{$o['id']}/refund-request", $h2)->assertOk()->assertJsonPath('data', null);
});
