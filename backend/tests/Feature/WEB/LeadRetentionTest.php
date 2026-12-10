<?php

// M-WEB: los datos personales de los contactos de la web se borran al pasar su plazo; los convertidos se conservan.

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

it('anonimiza el contacto vencido y conserva el vigente', function () {
    $db = DB::connection('platform');
    $n = random_int(100000, 999999);
    $old = $db->selectOne("insert into marketing_leads (email, full_name, phone, source, last_source, status, last_activity_at, created_at)
                           values (?, 'Viejo Contacto', '999111222', 'contact', 'contact', 'new', now() - interval '5 years', now() - interval '5 years') returning id", ["viejo{$n}@example.com"])->id;
    $new = $db->selectOne("insert into marketing_leads (email, full_name, source, last_source, status, last_activity_at) values (?, 'Nuevo Contacto', 'contact', 'contact', 'new', now()) returning id", ["nuevo{$n}@example.com"])->id;
    Artisan::call('escudo:web-retention');
    $o = $db->selectOne('select email, full_name, phone, deleted_at from marketing_leads where id = ?', [$old]);
    expect($o->full_name)->toBeNull()->and($o->phone)->toBeNull()->and($o->email)->toEndWith('@anonimo.invalid')->and($o->deleted_at)->not->toBeNull();
    expect($db->selectOne('select full_name from marketing_leads where id = ?', [$new])->full_name)->toBe('Nuevo Contacto');
    $this->getJson('/api/v1/public/blog-posts')->assertOk()->assertJsonStructure(['data']);
});

it('al anonimizar el contacto limpia sus solicitudes de socio, cálculos y autodiagnósticos y borra el PDF (docs/10 §9)', function () {
    Storage::fake('local');
    config(['escudo.site_assets_disk' => 'local']);
    $db = DB::connection('platform');
    $n = random_int(100000, 999999);
    $lead = $db->selectOne("insert into marketing_leads (email, full_name, source, last_source, status, last_activity_at, created_at)
                            values (?, 'Contacto Viejo', 'self_assessment', 'self_assessment', 'new', now() - interval '5 years', now() - interval '5 years') returning id", ["old{$n}@example.com"])->id;
    $partner = $db->selectOne("insert into partner_applications (lead_id, partner_type, company_name, ruc, website, message, ip_hash)
                               values (?, 'consultancy', 'Consultora Vieja SAC', '20123456789', 'https://vieja.pe', 'Quiero ser socio', decode('01', 'hex')) returning id", [$lead])->id;
    $calc = $db->selectOne("insert into fine_calculations (lead_id, company_size, affected_workers, severity, uit_value, result_min_uit, result_max_uit, result_min_pen, result_max_pen, parameters_snapshot_json, ip_hash)
                            values (?, 'micro', 5, 'minor', 5350, 0.1, 0.2, 535, 1070, '{}', decode('02', 'hex')) returning id", [$lead])->id;
    Storage::disk('local')->put("reports/autodiag-{$n}.pdf", '%PDF-1.4 prueba');
    $file = $db->selectOne("insert into site_assets (kind, disk, path, mime_type, size_bytes, original_name) values ('report', 'local', ?, 'application/pdf', 15, 'autodiagnostico-ley-29783.pdf') returning id", ["reports/autodiag-{$n}.pdf"])->id;
    $q = $db->selectOne('select id from assessment_questionnaires limit 1')->id;
    $sub = $db->selectOne("insert into assessment_submissions (questionnaire_id, lead_id, answers_json, score_by_section_json, score_total, level, report_file_id, ip_hash)
                           values (?, ?, '{}', '{}', 50, 'medium', ?, decode('03', 'hex')) returning id", [$q, $lead, $file])->id;

    Artisan::call('escudo:web-retention');

    $p = $db->selectOne('select company_name, ruc, website, message, ip_hash, deleted_at from partner_applications where id = ?', [$partner]);
    expect($p->company_name)->toBeNull()->and($p->ruc)->toBeNull()->and($p->website)->toBeNull()->and($p->message)->toBeNull()
        ->and($p->ip_hash)->toBeNull()->and($p->deleted_at)->not->toBeNull();
    expect($db->selectOne('select ip_hash from fine_calculations where id = ?', [$calc])->ip_hash)->toBeNull();
    $s = $db->selectOne('select report_file_id, ip_hash, score_total from assessment_submissions where id = ?', [$sub]);
    expect($s->report_file_id)->toBeNull()->and($s->ip_hash)->toBeNull()->and((float) $s->score_total)->toBe(50.0);
    Storage::disk('local')->assertMissing("reports/autodiag-{$n}.pdf");
    expect($db->selectOne("select count(*) as n from audit_logs where action = 'lead_retention_anonymized' and created_at > now() - interval '1 minute'")->n)->toBeGreaterThan(0);
})->skip(fn () => ! DB::connection('platform')->selectOne('select 1 as ok from assessment_questionnaires limit 1'), 'sin cuestionario de autodiagnóstico sembrado');

it('el socio aprobado se conserva aunque su contacto haya vencido', function () {
    $db = DB::connection('platform');
    $n = random_int(100000, 999999);
    $owner = $db->selectOne("select id from users where is_platform_staff and platform_role = 'owner' limit 1")->id;
    $lead = $db->selectOne("insert into marketing_leads (email, full_name, source, last_source, status, last_activity_at, created_at)
                            values (?, 'Socio Aprobado', 'partner', 'partner', 'qualified', now() - interval '5 years', now() - interval '5 years') returning id", ["socio{$n}@example.com"])->id;
    $db->insert("insert into partner_applications (lead_id, partner_type, company_name, status, reviewed_by, reviewed_at) values (?, 'consultancy', 'Socio SAC', 'approved', ?, now())", [$lead, $owner]);

    Artisan::call('escudo:web-retention');

    expect($db->selectOne('select full_name, deleted_at from marketing_leads where id = ?', [$lead]))
        ->full_name->toBe('Socio Aprobado')->deleted_at->toBeNull();
    expect($db->selectOne('select company_name from partner_applications where lead_id = ?', [$lead])->company_name)->toBe('Socio SAC');
});

it('la purga diaria borra las copias de reseñas vencidas y deja las vigentes (docs/10 §9)', function () {
    $db = DB::connection('platform');
    $src = $db->selectOne("insert into review_sources (provider, place_id, status, cache_ttl_hours) values ('google', ?, 'paused', 24) returning id", ['place-'.random_int(1, 999999)])->id;
    $db->insert("insert into review_snapshots (review_source_id, author_name, rating, body, fetched_at, expires_at) values
                 (?, 'Vencida', 5, 'x', now() - interval '3 days', now() - interval '1 day'),
                 (?, 'Vigente', 5, 'y', now(), now() + interval '1 day')", [$src, $src]);

    Artisan::call('escudo:retention');

    expect(array_column($db->select('select author_name from review_snapshots where review_source_id = ?', [$src]), 'author_name'))->toBe(['Vigente']);
});
