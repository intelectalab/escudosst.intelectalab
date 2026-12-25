<?php

// Preguntas frecuentes, testimonios, otros productos (SCR-WEB-11 y 23) e interesados (SCR-WEB-39 y 40).

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
    DB::connection('platform')->beginTransaction();
});

afterEach(function () {
    DB::connection('pgsql')->rollBack(0);
    DB::connection('platform')->rollBack(0);
});

function site(string $method, string $uri, array $data = [])
{
    return test()->json($method, '/api/v1/internal/site/'.$uri, $data, authHeaders(tokenFor(ADMIN_EMAIL)));
}

it('las preguntas frecuentes se ven en el sitio solo cuando están publicadas', function () {
    $id = site('POST', 'faqs', ['topic' => 'product', 'question' => '¿Necesito instalar algo?', 'answer' => 'No, funciona en el navegador.', 'status' => 'draft'])
        ->assertCreated()->json('data.id');
    expect(collect($this->getJson('/api/v1/public/faqs')->json('data'))->pluck('question'))->not->toContain('¿Necesito instalar algo?');

    site('PATCH', "faqs/{$id}", ['topic' => 'product', 'question' => '¿Necesito instalar algo?', 'answer' => 'No, funciona en el navegador.', 'status' => 'published'])->assertNoContent();
    expect(collect($this->getJson('/api/v1/public/faqs')->json('data'))->pluck('question'))->toContain('¿Necesito instalar algo?');

    site('DELETE', "faqs/{$id}")->assertNoContent();
    expect(collect($this->getJson('/api/v1/public/faqs')->json('data'))->pluck('question'))->not->toContain('¿Necesito instalar algo?');
});

it('un testimonio solo se publica con consentimiento o como ejemplo', function () {
    // M-WEB §9: borrador → por aprobar (con el consentimiento adjunto) → aprobado → publicado → retirado.
    $base = ['author_name' => 'Rosa P.', 'author_role' => 'Jefa SST', 'company_name' => 'Agro Sur', 'quote' => 'Ahora tenemos todo ordenado para SUNAFIL.', 'rating' => 5];
    site('POST', 'testimonials', $base + ['status' => 'approved'])->assertStatus(422)->assertJsonValidationErrors('status');
    $id = site('POST', 'testimonials', $base + ['status' => 'draft'])->assertCreated()->json('data.id');

    site('PATCH', "testimonials/{$id}", $base + ['status' => 'pending_approval'])->assertStatus(422)->assertJsonValidationErrors('status');
    $pdf = UploadedFile::fake()->createWithContent('permiso.pdf', "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF");
    $this->post("/api/v1/internal/site/testimonials/{$id}/consent", ['file' => $pdf], authHeaders(tokenFor(ADMIN_EMAIL)))->assertCreated();
    $t = DB::connection('platform')->selectOne('select publication_consent, consent_file_id, consent_given_at from site_testimonials where id = ?', [$id]);
    expect($t->publication_consent)->toBeTrue()->and($t->consent_file_id)->not->toBeNull()->and($t->consent_given_at)->not->toBeNull();
    $this->get("/api/v1/internal/site/testimonials/{$id}/consent", authHeaders(tokenFor(ADMIN_EMAIL)))->assertOk();

    site('PATCH', "testimonials/{$id}", $base + ['status' => 'pending_approval', 'publication_consent' => true])->assertNoContent();
    // Con logo de la empresa hace falta también su consentimiento (RN-WEB-12).
    $png = UploadedFile::fake()->image('logo.png', 120, 60);
    $this->post("/api/v1/internal/site/testimonials/{$id}/logo", ['file' => $png], authHeaders(tokenFor(ADMIN_EMAIL)))->assertCreated();
    site('PATCH', "testimonials/{$id}", $base + ['status' => 'approved', 'publication_consent' => true])->assertStatus(422)->assertJsonValidationErrors('status');
    $this->delete("/api/v1/internal/site/testimonials/{$id}/logo", [], authHeaders(tokenFor(ADMIN_EMAIL)))->assertNoContent();
    site('PATCH', "testimonials/{$id}", $base + ['status' => 'approved', 'publication_consent' => true])->assertNoContent();
    expect(collect($this->getJson('/api/v1/public/testimonials')->json('data'))->pluck('author_name'))->not->toContain('Rosa P.');   // aprobado aún no se ve

    site('PATCH', "testimonials/{$id}", $base + ['status' => 'published', 'publication_consent' => true])->assertNoContent();
    expect(collect($this->getJson('/api/v1/public/testimonials')->json('data'))->pluck('author_name'))->toContain('Rosa P.')
        ->and(DB::connection('platform')->selectOne('select published_at from site_testimonials where id = ?', [$id])->published_at)->not->toBeNull();

    // Retira el consentimiento: deja de publicarse al momento.
    site('PATCH', "testimonials/{$id}", $base + ['status' => 'published', 'publication_consent' => false])->assertNoContent();
    expect(DB::connection('platform')->selectOne('select status from site_testimonials where id = ?', [$id])->status)->toBe('withdrawn')
        ->and(collect($this->getJson('/api/v1/public/testimonials')->json('data'))->pluck('author_name'))->not->toContain('Rosa P.');
});

it('un testimonio rechazado lleva motivo y uno de ejemplo no pide consentimiento', function () {
    $base = ['author_name' => 'Luis Q.', 'quote' => 'Muy práctico en campo.', 'is_example' => true];
    $id = site('POST', 'testimonials', $base + ['status' => 'pending_approval'])->assertCreated()->json('data.id');
    site('PATCH', "testimonials/{$id}", $base + ['status' => 'rejected'])->assertStatus(422);
    site('PATCH', "testimonials/{$id}", $base + ['status' => 'rejected', 'rejected_reason' => 'Texto poco claro'])->assertNoContent();
    expect(DB::connection('platform')->selectOne('select status, rejected_reason from site_testimonials where id = ?', [$id]))
        ->status->toBe('rejected')->rejected_reason->toBe('Texto poco claro');
    // Desde rechazado no se publica directo: vuelve a borrador.
    site('PATCH', "testimonials/{$id}", $base + ['status' => 'published'])->assertStatus(422)->assertJsonValidationErrors('status');
    site('PATCH', "testimonials/{$id}", $base + ['status' => 'draft'])->assertNoContent();
});

it('el testimonio guarda el formato del editor, sin código ni imágenes, y mide solo el texto visible', function () {
    $base = ['author_name' => 'Marta R.', 'is_example' => true, 'status' => 'draft'];
    site('POST', 'testimonials', $base + ['quote' => '<p><strong>Corto</strong></p>'])->assertStatus(422)->assertJsonValidationErrors('quote');
    site('POST', 'testimonials', $base + ['quote' => '<p>'.str_repeat('a', 601).'</p>'])->assertStatus(422)->assertJsonValidationErrors('quote');
    $id = site('POST', 'testimonials', $base + ['quote' => '<p>Nos ayuda <strong>cada día</strong><script>alert(1)</script><img src="https://x.test/a.png" onerror="alert(1)"></p>'])->assertCreated()->json('data.id');
    expect(DB::connection('platform')->selectOne('select quote from site_testimonials where id = ?', [$id])->quote)->toBe('<p>Nos ayuda <strong>cada día</strong></p>');
    // El texto simple de antes sigue igual.
    site('PATCH', "testimonials/{$id}", $base + ['quote' => 'Muy práctico en campo.'])->assertNoContent();
    expect(DB::connection('platform')->selectOne('select quote from site_testimonials where id = ?', [$id])->quote)->toBe('Muy práctico en campo.');
});

it('otros productos: enlace https y visibles en el sitio', function () {
    site('POST', 'products', ['name' => 'Producto QA', 'url' => 'http://inseguro.test'])->assertStatus(422)->assertJsonValidationErrors('url');
    $id = site('POST', 'products', ['name' => 'Producto QA', 'description' => 'Prueba', 'url' => 'https://qa.test', 'is_visible' => true])->assertCreated()->json('data.id');
    expect(collect($this->getJson('/api/v1/public/site')->json('data.products'))->pluck('name'))->toContain('Producto QA');

    site('PATCH', "products/{$id}", ['name' => 'Producto QA', 'is_visible' => false])->assertNoContent();
    expect(collect($this->getJson('/api/v1/public/site')->json('data.products'))->pluck('name'))->not->toContain('Producto QA');
});

it('la bandeja de interesados agrupa por correo, cambia estado y registra el retiro del consentimiento', function () {
    $db = DB::connection('platform');
    $lead = $db->selectOne(
        "insert into marketing_leads (email, full_name, company_name, source, privacy_consent, marketing_consent, marketing_consent_at)
         values ('lead.qa@prueba.test', 'Lead QA', 'Empresa QA', 'demo', true, true, now()) returning id"
    )->id;
    $db->insert("insert into demo_requests (request_type, full_name, company_name, email, privacy_consent) values ('quote', 'Lead QA', 'Empresa QA', 'lead.qa@prueba.test', true)");

    $row = collect(site('GET', 'leads')->assertOk()->json('data'))->firstWhere('id', $lead);
    expect($row['requests'])->toBe(1);
    expect(site('GET', "leads/{$lead}")->json('data.timeline.0.detail'))->toBe('quote');

    $csv = $this->get('/api/v1/internal/site/leads/export', authHeaders(tokenFor(ADMIN_EMAIL)))->streamedContent();
    expect($csv)->toContain('lead.qa@prueba.test');

    site('PATCH', "leads/{$lead}", ['status' => 'discarded'])->assertStatus(422)->assertJsonValidationErrors('discard_reason');
    site('PATCH', "leads/{$lead}", ['status' => 'contacted', 'notes' => 'Llamar el lunes', 'withdraw_marketing' => true])->assertNoContent();
    $l = $db->selectOne('select status, marketing_consent, marketing_consent_withdrawn_at from marketing_leads where id = ?', [$lead]);
    expect($l->status)->toBe('contacted')->and($l->marketing_consent)->toBeFalse()->and($l->marketing_consent_withdrawn_at)->not->toBeNull();
    // Tras retirar el consentimiento ya no sale en la lista para el boletín; la descarga completa lo trae con «No» (RN-WEB-33).
    expect($this->get('/api/v1/internal/site/leads/export?consent=1', authHeaders(tokenFor(ADMIN_EMAIL)))->streamedContent())->not->toContain('lead.qa@prueba.test');
    expect($this->get('/api/v1/internal/site/leads/export', authHeaders(tokenFor(ADMIN_EMAIL)))->streamedContent())->toContain('lead.qa@prueba.test')->toContain('Consentimiento comercial');
});
