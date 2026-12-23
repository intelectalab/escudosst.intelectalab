<?php

// M-VTA SCR-VTA-03 (imagen, política de reembolso y vista previa), SCR-VTA-13 (recomendados en el catálogo y complementarios),
// SCR-VTA-14 / RN-VTA-22 (campañas: perfil similar, WhatsApp, límite de envíos y baja), SCR-VTA-16 / RN-VTA-19 (términos),
// RN-VTA-12 (venta manual con reservas), RN-VTA-13 (reintento por línea), RN-VTA-21 (solo lectura), RN-VTA-23 (recompra de
// cupos) y avisos por correo; M-AUL RN-AUL-29/30 (recomendaciones por correo y WhatsApp con baja) y compromiso pendiente.

use App\Core\Auth\Permissions;
use App\Models\User;
use App\Modules\AUL\RecommendationDelivery;
use App\Modules\AUL\RecommendationEngine;
use App\Modules\AUL\RecommendationMail;
use App\Modules\AUL\RecommendationOptOut;
use App\Modules\AUL\VtaOfferPreview;
use App\Modules\AUL\VtaSales;
use App\Modules\NOT\AlertDelivery;
use App\Modules\NOT\AlertMail;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
    $db = DB::connection('platform');
    $this->flags = $db->select("select id, mode, source, company_enabled from feature_flags where company_id = ? and module_code in ('VTA', 'AUL')", [HUAYLAS_ID]);
    $db->update("update feature_flags set mode = 'enabled', company_enabled = true where company_id = ? and module_code in ('VTA', 'AUL')", [HUAYLAS_ID]);
    // WhatsApp sin configurar (en «prueba»): las recomendaciones no salen por ese canal.
    $this->wa = $db->select("select code, mode from platform_providers where code = 'whatsapp'");
    $db->update("update platform_providers set mode = 'test' where code = 'whatsapp'");
    Permissions::flush();
    $this->h = authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);
    $this->me = $db->selectOne('select id from users where email = ?', [CORPORATIVO_EMAIL])->id;
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    $n = random_int(1000, 9999);
    $this->course = DB::selectOne("insert into courses (company_id, code, title, hours, status, published_at) values (?, ?, 'Trabajo en caliente', 4, 'published', now()) returning id", [HUAYLAS_ID, "VR-{$n}"])->id;
    $this->offer = DB::selectOne("insert into course_offers (company_id, course_id, slug, title, list_price, is_public, status, allows_company_purchase, seats_total, refund_policy)
                                  values (?, ?, ?, 'Trabajo en caliente', 100, true, 'published', true, 3, 'Devolución total hasta 7 días después de la compra.') returning id, slug",
        [HUAYLAS_ID, $this->course, "caliente-{$n}"]);
});

afterEach(function () {
    DB::connection('pgsql')->rollBack(0);
    $db = DB::connection('platform');
    foreach ($this->flags as $f) {
        $db->update('update feature_flags set mode = ?, source = ?, company_enabled = ? where id = ?', [$f->mode, $f->source, $f->company_enabled ? 'true' : 'false', $f->id]);
    }
    foreach ($this->wa as $p) {
        $db->update('update platform_providers set mode = ? where code = ?', [$p->mode, $p->code]);
    }
    app('auth')->forgetGuards();
    Permissions::flush();
});

function vrLearner(string $email, bool $consent = true, ?string $phone = null): string
{
    $doc = (string) random_int(40000000, 49999999);

    return DB::selectOne("insert into external_learners (company_id, document_type, document_number, document_number_hash, document_last4, first_name, last_name, email, phone_e164,
                            data_consent_at, consent_text_version, marketing_consent, marketing_consent_at, source)
                          values (?, 'DNI', ?, decode(?, 'hex'), ?, 'Lucía', 'Prueba', ?, ?, now(), 'v1', ?, case when ? then now() end, 'purchase') returning id",
        [HUAYLAS_ID, Crypt::encryptString($doc), hash('sha256', $doc.random_int(1, 999999)), substr($doc, -4), $email,
            $phone ? Crypt::encryptString($phone) : null, $consent ? 'true' : 'false', $consent ? 'true' : 'false'])->id;
}

function vrEnroll(string $course, string $learner, string $status = 'completed'): void
{
    DB::insert("insert into course_enrollments (company_id, course_id, external_learner_id, source, status, completed_at) values (?, ?, ?, 'manual', ?, case when ? = 'completed' then now() end)",
        [HUAYLAS_ID, $course, $learner, $status, $status]);
}

function vrBuyer(array $extra = []): array
{
    return array_merge(['buyer_type' => 'person', 'document_type' => 'DNI', 'document_number' => (string) random_int(50000000, 59999999), 'first_name' => 'Rosa', 'last_name' => 'Vera',
        'email' => 'rosa'.random_int(1, 99999).'@example.com', 'privacy_consent' => true, 'terms_accepted' => true], $extra);
}

it('exige aceptar los términos en el carrito, guarda la aceptación y la venta manual cuenta los cupos reservados', function () {
    $url = '/api/v1/public/courses/'.HUAYLAS_ID.'/'.$this->offer->slug.'/order';
    $this->postJson($url, vrBuyer(['terms_accepted' => false]))->assertStatus(422)->assertJsonValidationErrors('terms_accepted');
    $num = $this->postJson($url, vrBuyer(['buyer_type' => 'company', 'legal_name' => 'Cliente VR SAC', 'ruc' => '20512345671', 'seats' => 3]))->assertCreated()->json('data.order_number');
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    expect(DB::selectOne('select terms_accepted_at from orders where order_number = ?', [$num])->terms_accepted_at)->not->toBeNull();

    // RN-VTA-12: los 3 cupos están reservados por el pedido pendiente: la venta manual no los vuelve a vender.
    $this->postJson('/api/v1/vta/sell', ['course_offer_id' => $this->offer->id, 'buyer_type' => 'person', 'document_type' => 'DNI', 'document_number' => '71717171',
        'first_name' => 'Ana', 'last_name' => 'Ríos', 'email' => 'ana.vr@example.com'], $this->h)
        ->assertStatus(422)->assertJsonValidationErrors('seats')->assertJsonPath('errors.seats.0', fn ($m) => str_contains($m, 'reservados'));
});

it('muestra imagen y política de reembolso, solo acepta imágenes y abre la vista previa de una oferta en borrador', function () {
    $pdf = evidenceFile($this->h, 'VTA');
    $this->patchJson("/api/v1/records/VTA/course_offers/{$this->offer->id}", ['image_file_id' => $pdf], $this->h)->assertStatus(422)->assertJsonValidationErrors('image_file_id');
    $img = $this->post('/api/v1/files', ['file' => UploadedFile::fake()->image('curso.png', 64, 36), 'module' => 'VTA'], $this->h + ['Accept' => 'application/json'])->assertCreated()->json('data.id');
    $this->patchJson("/api/v1/records/VTA/course_offers/{$this->offer->id}", ['image_file_id' => $img], $this->h)->assertOk();

    $base = '/api/v1/public/courses/'.HUAYLAS_ID.'/'.$this->offer->slug;
    $this->getJson($base)->assertOk()->assertJsonPath('data.offer.has_image', true)->assertJsonPath('data.offer.refund_policy', 'Devolución total hasta 7 días después de la compra.')
        ->assertJsonPath('data.preview', false);
    $this->get($base.'/image')->assertOk()->assertHeader('Content-Type', 'image/png');

    // Borrador: no se ve en el catálogo, salvo con el enlace de vista previa (y con él no se compra).
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    DB::update("update course_offers set status = 'draft' where id = ?", [$this->offer->id]);
    $this->getJson($base)->assertNotFound();
    $link = $this->getJson("/api/v1/vta/offers/{$this->offer->id}/preview-link", $this->h)->assertOk()->json('data.url');
    parse_str((string) parse_url($link, PHP_URL_QUERY), $q);
    $this->getJson($base.'?vista_previa='.$q['vista_previa'])->assertOk()->assertJsonPath('data.preview', true);
    $this->getJson($base.'?vista_previa='.VtaOfferPreview::token($this->offer->id, time() - 10))->assertNotFound();
    $this->postJson($base.'/order', vrBuyer(['vista_previa' => $q['vista_previa']]))->assertNotFound();
});

it('pone primero los cursos complementarios en «También te puede interesar» y muestra los recomendados al participante con sesión', function () {
    $n = random_int(1000, 9999);
    $other = DB::selectOne("insert into courses (company_id, code, title, status, published_at, category) values (?, ?, 'Primeros auxilios', 'published', now(), 'Zeta') returning id", [HUAYLAS_ID, "VRB-{$n}"])->id;
    DB::insert("insert into course_offers (company_id, course_id, slug, title, list_price, is_public, status) values (?, ?, ?, 'Primeros auxilios', 50, true, 'published')", [HUAYLAS_ID, $other, "aux-{$n}"]);
    DB::insert("insert into recommendation_rules (company_id, code, name, rule_type, audience, course_ids, parameters, is_active)
                values (?, ?, 'Complementa', 'complementary', 'external_learners', array[?]::uuid[], ?::jsonb, true)", [HUAYLAS_ID, "RC-{$n}", $other, json_encode(['after_course_ids' => [$this->course]])]);
    $others = $this->getJson('/api/v1/public/courses/'.HUAYLAS_ID.'/'.$this->offer->slug)->assertOk()->json('data.others');
    expect($others[0]['slug'])->toBe("aux-{$n}");

    // Participante con cuenta y una recomendación de esa oferta.
    $learner = vrLearner('lucia.rec@example.com');
    $uid = VtaSales::ensureAccount($learner);
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    $rec = DB::selectOne("insert into course_recommendations (company_id, course_id, course_offer_id, external_learner_id, source, recommended_by, reason_code, message, channel, status, sent_at, dedupe_key)
                          values (?, ?, ?, ?, 'manual', ?, 'manual', 'Te va a servir.', 'in_app', 'sent', now(), ?) returning id",
        [HUAYLAS_ID, $other, null, $learner, $this->me, "vr-rec-{$n}"])->id;
    $hl = authHeaders(vtaRecToken($uid), HUAYLAS_ID);
    $d = $this->getJson('/api/v1/vta/catalog/recommended', $hl)->assertOk()->json('data');
    expect($d['offers'])->toHaveCount(1)->and($d['offers'][0]['slug'])->toBe("aux-{$n}")->and($d['offers'][0]['reason'])->toBe('Te va a servir.');
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    expect(DB::selectOne('select status from course_recommendations where id = ?', [$rec])->status)->toBe('viewed');
});

function vtaRecToken(string $userId): string
{
    $plain = Str::random(40);
    $id = DB::selectOne("insert into personal_access_tokens (id, tokenable_type, tokenable_id, name, token, abilities, created_at, updated_at)
                         values (gen_random_uuid(), ?, ?, 'vr', ?, '[\"*\"]', now(), now()) returning id", [User::class, $userId, hash('sha256', $plain)])->id;

    return $id.'|'.$plain;
}

it('campaña por perfil similar: excluye sin consentimiento o sin contacto, respeta el límite, no sale por WhatsApp sin configurar y manda el correo con la baja', function () {
    Mail::fake();
    $n = random_int(1000, 9999);
    $shared = DB::selectOne("insert into courses (company_id, code, title, status, published_at) values (?, ?, 'Inducción general', 'published', now()) returning id", [HUAYLAS_ID, "VRS-{$n}"])->id;
    // Quien ya tomó el curso de la oferta comparte «Inducción general» con tres participantes.
    $took = vrLearner('ya.tomo@example.com');
    vrEnroll($this->course, $took);
    vrEnroll($shared, $took);
    $ok = vrLearner('ok.camp@example.com');
    $noConsent = vrLearner('sin.consent@example.com', false);
    $limited = vrLearner('limite.camp@example.com');
    foreach ([$ok, $noConsent, $limited] as $l) {
        vrEnroll($shared, $l);
    }
    // $limited ya recibió un correo de recomendación este mes (límite 1 cada 30 días).
    DB::insert("insert into course_recommendations (company_id, course_id, external_learner_id, source, recommended_by, reason_code, channel, status, sent_at, dedupe_key, channels_sent, delivery_attempted_at)
                values (?, ?, ?, 'manual', ?, 'manual', 'email', 'sent', now() - interval '3 days', ?, '{email}', now())", [HUAYLAS_ID, $shared, $limited, $this->me, "vr-prev-{$n}"]);

    $body = ['course_offer_id' => $this->offer->id, 'audience' => 'similar_profile'];
    $p = $this->postJson('/api/v1/vta/campaigns', $body, $this->h)->assertOk()->json('data');
    expect($p)->toMatchArray(['base' => 3, 'without_consent' => 1, 'already_have' => 0, 'over_limit' => 1, 'reach' => 1, 'whatsapp_ready' => false]);
    $this->postJson('/api/v1/vta/campaigns', $body + ['channel' => 'whatsapp', 'send' => true], $this->h)->assertStatus(422)->assertJsonValidationErrors('channel');
    $this->postJson('/api/v1/vta/campaigns', $body + ['channel' => 'whatsapp'], $this->h)->assertOk()->assertJsonPath('data.without_contact', 2);

    $r = $this->postJson('/api/v1/vta/campaigns', $body + ['send' => true], $this->h)->assertCreated()->json('data');
    expect($r['created'])->toBe(2)->and($r['sent'])->toBe(1);
    Mail::assertSent(RecommendationMail::class, fn ($m) => $m->hasTo('ok.camp@example.com') && str_contains((string) $m->unsubscribeUrl, '/recomendaciones/baja/'));
    Mail::assertNotSent(RecommendationMail::class, fn ($m) => $m->hasTo('limite.camp@example.com') || $m->hasTo('sin.consent@example.com'));
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    expect(DB::selectOne("select channel from course_recommendations where external_learner_id = ? and reason_code = 'campaign'", [$limited])->channel)->toBe('in_app');
});

it('la baja por enlace retira el consentimiento de publicidad y el siguiente envío ya no sale', function () {
    Mail::fake();
    $l = vrLearner('baja.vr@example.com');
    $mk = fn (string $key) => DB::selectOne("insert into course_recommendations (company_id, course_id, external_learner_id, source, recommended_by, reason_code, message, channel, status, sent_at, dedupe_key)
                          values (?, ?, ?, 'manual', ?, 'manual', 'Para ti.', 'email', 'sent', now(), ?) returning id", [HUAYLAS_ID, $this->course, $l, $this->me, $key])->id;
    $rec = $mk('vr-baja-1');
    $token = RecommendationOptOut::token(HUAYLAS_ID, $rec);
    $this->getJson('/api/v1/public/recommendations/unsubscribe/'.substr($token, 0, -1).(str_ends_with($token, '0') ? '1' : '0'))->assertNotFound();
    $this->getJson("/api/v1/public/recommendations/unsubscribe/{$token}")->assertOk()->assertJsonPath('data.kind', 'external')->assertJsonPath('data.done', false);
    $this->postJson("/api/v1/public/recommendations/unsubscribe/{$token}")->assertOk()->assertJsonPath('data.done', true);
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    expect(DB::selectOne('select marketing_consent from external_learners where id = ?', [$l])->marketing_consent)->toBeFalse();

    $rec2 = $mk('vr-baja-2');
    $n = app(RecommendationDelivery::class)->forCompany(DB::connection(), HUAYLAS_ID);
    expect($n['email'])->toBe(0);
    Mail::assertNothingSent();
    expect(DB::selectOne('select delivery_note, channels_sent from course_recommendations where id = ?', [$rec2]))
        ->delivery_note->toContain('Sin consentimiento')->channels_sent->toBeNull();
});

it('al trabajador le llega la capacitación obligatoria aunque se haya dado de baja, pero no las demás (RN-AUL-30)', function () {
    Mail::fake();
    $doc = (string) random_int(60000000, 69999999);
    $w = DB::selectOne("insert into workers (company_id, document_type, document_number, document_number_hash, first_name, paternal_last_name, user_id, status, recommendation_opt_out_at)
                        values (?, 'DNI', ?, decode(?, 'hex'), 'Mario', 'Prueba', ?, 'active', now()) returning id",
        [HUAYLAS_ID, Crypt::encryptString($doc), hash('sha256', $doc.random_int(1, 999999)), $this->me])->id;
    $mk = fn (string $reason, string $key) => DB::selectOne("insert into course_recommendations (company_id, course_id, worker_id, source, recommended_by, reason_code, message, channel, status, sent_at, dedupe_key)
                          values (?, ?, ?, 'manual', ?, ?, 'Curso del puesto.', 'email', 'sent', now(), ?) returning id", [HUAYLAS_ID, $this->course, $w, $this->me, $reason, $key])->id;
    $mandatory = $mk('matrix_gap', 'vr-w-1');
    $optional = $mk('manual', 'vr-w-2');
    app(RecommendationDelivery::class)->forCompany(DB::connection(), HUAYLAS_ID);
    Mail::assertSent(RecommendationMail::class, fn ($m) => $m->hasTo(CORPORATIVO_EMAIL) && $m->unsubscribeUrl === null);
    Mail::assertSentCount(1);
    expect(DB::selectOne('select channels_sent from course_recommendations where id = ?', [$mandatory])->channels_sent)->toBe('{email}')
        ->and(DB::selectOne('select delivery_note from course_recommendations where id = ?', [$optional])->delivery_note)->toContain('baja');
});

it('reintenta la matrícula de un pedido pagado sin entregar, una sola vez por línea (RN-VTA-13)', function () {
    $l = vrLearner('reintento.vr@example.com');
    $o = DB::selectOne("insert into orders (company_id, order_number, external_learner_id, buyer_type, buyer_document_type, buyer_document_number, buyer_name, buyer_email, subtotal, total,
                            idempotency_key, source, status, paid_at)
                        values (?, ?, ?, 'person', 'DNI', '40404040', 'Lucía Prueba', 'reintento.vr@example.com', 100, 100, ?, 'admin', 'paid', now()) returning id",
        [HUAYLAS_ID, 'PED-2026-9'.random_int(1000, 9999), $l, (string) Str::uuid()])->id;
    $item = DB::selectOne("insert into order_items (company_id, order_id, course_offer_id, course_id, description, unit_price, subtotal, total) values (?, ?, ?, ?, 'Trabajo en caliente', 100, 100, 100) returning id",
        [HUAYLAS_ID, $o, $this->offer->id, $this->course])->id;
    $this->postJson("/api/v1/vta/orders/{$o}/retry-delivery", [], $this->h)->assertOk()->assertJsonPath('data.created', 1);
    $this->postJson("/api/v1/vta/orders/{$o}/retry-delivery", [], $this->h)->assertOk()->assertJsonPath('data.created', 0)->assertJsonPath('data.items.0.result', 'already_delivered');
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    expect((int) DB::selectOne('select count(*) as n from course_enrollments where order_item_id = ? and deleted_at is null', [$item])->n)->toBe(1);
});

it('con la venta desactivada por la empresa todo queda en solo lectura y el catálogo deja de mostrarse (RN-VTA-21)', function () {
    DB::connection('platform')->update("update feature_flags set mode = 'disabled_by_company', company_enabled = false where company_id = ? and module_code = 'VTA'", [HUAYLAS_ID]);
    Permissions::flush();
    $this->getJson('/api/v1/vta/dashboard', $this->h)->assertOk();
    $this->getJson('/api/v1/records/VTA/orders', $this->h)->assertOk();
    $this->postJson('/api/v1/vta/sell', ['course_offer_id' => $this->offer->id], $this->h)->assertStatus(403)->assertJsonPath('type', 'module_read_only');
    $this->getJson('/api/v1/public/courses/'.HUAYLAS_ID)->assertNotFound()->assertJsonPath('type', 'catalog_unavailable');
    $vta = collect($this->getJson('/api/v1/me/modules', $this->h)->assertOk()->json('data'))->firstWhere('code', 'VTA');
    expect($vta['mode'])->toBe('read_only');
});

it('recomienda a la empresa compradora recomprar cupos cuando los certificados de sus asignados vencen (RN-VTA-23)', function () {
    $n = random_int(1000, 9999);
    $lic = DB::selectOne("insert into course_licenses (company_id, course_id, course_offer_id, buyer_ruc, buyer_legal_name, license_code, seats_purchased, seats_used, status)
                          values (?, ?, ?, '20512345671', 'Cliente VR SAC', ?, 2, 2, 'exhausted') returning id", [HUAYLAS_ID, $this->course, $this->offer->id, "LIC-VR{$n}"])->id;
    foreach (['a.vr@example.com', 'b.vr@example.com'] as $i => $email) {
        $l = vrLearner($email);
        DB::insert('insert into license_assignments (company_id, course_license_id, external_learner_id) values (?, ?, ?)', [HUAYLAS_ID, $lic, $l]);
        DB::insert("insert into training_certificates (company_id, course_id, external_learner_id, certificate_code, verification_code, holder_name, course_title, issued_on, expires_on, status, validated_at, validated_by)
                    values (?, ?, ?, ?, ?, 'Persona', 'Trabajo en caliente', current_date - 300, current_date + ?::int, 'validated', now(), ?)",
            [HUAYLAS_ID, $this->course, $l, 'CERTV-2026-'.random_int(100000, 999999), strtoupper(bin2hex(random_bytes(16))), 10 + $i, $this->me]);
    }
    $rule = DB::selectOne("insert into recommendation_rules (company_id, code, name, rule_type, audience, course_ids, channels, is_active)
                           values (?, ?, 'Recompra', 'certificate_expiring', 'buyer_companies', array[?]::uuid[], '{in_app}', true) returning *", [HUAYLAS_ID, "RV-{$n}", $this->course]);
    $engine = app(RecommendationEngine::class);
    expect($engine->runRule(DB::connection(), HUAYLAS_ID, $rule, false)['created'])->toBe(1)
        ->and($engine->runRule(DB::connection(), HUAYLAS_ID, $rule, false)['created'])->toBe(0);
    $r = DB::selectOne('select target_scope, buyer_company_ruc, course_offer_id, reason_code, message, status from course_recommendations where rule_id = ?', [$rule->id]);
    expect($r->target_scope)->toBe('buyer_company')->and($r->buyer_company_ruc)->toBe('20512345671')->and($r->course_offer_id)->toBe($this->offer->id)
        ->and($r->message)->toContain('2 personas')->and($r->status)->toBe('sent');
});

it('el compromiso pendiente y los cupos sin asignar por vencer también salen por correo', function () {
    Mail::fake();
    // Sin registro de origen: con uno inventado, «se resolvió antes del envío» cancelaría el aviso de cupos.
    foreach (['aul.commitment_pending', 'vta.license_unassigned'] as $ev) {
        DB::insert("insert into notifications (company_id, event_code, subject_type, subject_id, recipient_user_id, title, body, link, priority, dedupe_key)
                    values (?, ?, 'AUL', null, ?, 'Aviso', 'Detalle', '/m/aul', 'normal', ?)", [HUAYLAS_ID, $ev, $this->me, 'vr-'.$ev.random_int(1, 99999)]);
    }
    $n = app(AlertDelivery::class)->forCompany(DB::connection(), HUAYLAS_ID);
    expect($n['email'])->toBeGreaterThanOrEqual(2);
    Mail::assertSent(AlertMail::class, fn ($m) => $m->hasTo(CORPORATIVO_EMAIL));
});
