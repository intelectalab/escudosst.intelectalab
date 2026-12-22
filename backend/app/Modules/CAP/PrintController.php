<?php

namespace App\Modules\CAP;

use App\Core\Auth\Permissions;
use App\Core\Auth\RoleHint;
use App\Core\Contracts\FileStorage;
use App\Core\Contracts\PdfRenderer;
use App\Core\Http\ApiProblem;
use App\Core\Support\LegalParams;
use App\Core\Support\RichText;
use App\Core\Tenancy\CompanyContext;
use App\Core\Tenancy\DbContext;
use App\Http\Controllers\Controller;
use App\Modules\CTR\ContractorStatus;
use App\Modules\FIR\SignatureImages;
use App\Modules\REC\Rules\PeopleRules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Impresión y verificación pública de certificados (CAP) y fotochecks (FOT):
 *  GET /cap/certificates/{id}/print       datos para imprimir el certificado con su QR (con sesión)
 *  GET /fot/credentials/{id}/print        datos para imprimir el fotocheck con su QR (con sesión)
 *  GET /public/verify/certificate/{code}  verificación pública (sin sesión; responde igual a inexistentes y no públicos)
 *  GET /public/verify/credential/{token}  verificación pública del fotocheck en la garita (límite credential_verify_rate_limit, RN-FOT-06)
 *  GET /public/verify/company/{company}   página pública de verificación de la empresa (SCR-CAP-12/13): nombre, texto propio y si está activa
 * Cada verificación pública queda registrada (funciones public_verify_* de la base).
 */
class PrintController extends Controller
{
    public function certificate(string $id): JsonResponse
    {
        $ctx = app(CompanyContext::class);
        $isContractorAdmin = $ctx->roleCode === 'contractor_admin';
        if (! $isContractorAdmin) {
            $this->can('cap.training_certificates.read');
        }
        $c = Str::isUuid($id) ? DB::selectOne('select * from training_certificates where id = ? and deleted_at is null', [$id]) : null;
        if (! $c) {
            throw ApiProblem::notFound('El certificado no existe o es de otra empresa.');
        }
        if ($isContractorAdmin) {
            $contractorId = ContractorStatus::scopedContractorId();
            if (! $contractorId || ! $c->contractor_worker_id || ! DB::selectOne('select 1 as ok from contractor_workers where id = ? and contractor_id = ? and deleted_at is null', [$c->contractor_worker_id, $contractorId])) {
                throw ApiProblem::notFound('El certificado no existe o es de otra empresa.');
            }
        } else {
            $this->ownOnly($c->worker_id, 'El certificado no existe o es de otra empresa.');
        }
        // RN-CAP-08: un certificado por validar no se descarga hasta que el Jefe SST lo valide.
        if ($c->status === 'pending_validation') {
            throw new ApiProblem(409, 'conflict', 'Certificado por validar', 'El certificado aún no está validado por el Jefe SST: se podrá descargar cuando lo valide.');
        }
        $t = $c->training_id ? DB::selectOne('select title, instructor_name, provider_name from trainings where id = ?', [$c->training_id]) : null;

        return response()->json(['data' => [
            'certificate_code' => $c->certificate_code, 'verification_code' => CertificateCode::for($c->id), 'holder_name' => $c->holder_name,
            'holder_document_masked' => $c->holder_document_masked, 'course_title' => $c->course_title, 'hours' => $c->hours === null ? null : (float) $c->hours,
            'score' => $c->score === null ? null : (float) $c->score, 'issued_on' => $c->issued_on, 'expires_on' => $c->expires_on, 'status' => $c->status,
            'public_verification_enabled' => (bool) $c->public_verification_enabled, 'instructor' => $t?->instructor_name ?: $t?->provider_name,
            'company' => $this->company(),
            // Firma de quien validó el certificado (si guardó su firma en «Mi firma»): se pega sola en el certificado.
            'signature' => SignatureImages::userDataUrl($c->validated_by),
            'signer_name' => $c->validated_by ? DB::selectOne('select full_name from users where id = ?', [$c->validated_by])?->full_name : null,
            // SCR-CAP-12: el QR lleva a la verificación desde la página de la empresa (su texto y su límite de consultas).
            'verify_url' => rtrim((string) config('escudo.frontend_url'), '/').'/verificar/certificado/'.CertificateCode::for($c->id).'?empresa='.$c->company_id,
            // SCR-CAP-11: diseño de la plantilla del certificado (textos, firmantes, logo, QR, horas y nota).
            'template' => self::template($c->certificate_template_id),
        ]]);
    }

    /**
     * GET /public/certificates/{company}/{id}/pdf (enlace firmado temporal enviado por correo al titular o contratista):
     * devuelve el PDF con Content-Disposition: inline para abrir directamente con vista previa en el navegador.
     */
    public function publicCertificatePdf(string $company, string $id): Response
    {
        if (! Str::isUuid($company) || ! Str::isUuid($id)) {
            throw ApiProblem::notFound('El certificado no existe.');
        }
        $data = DB::transaction(function () use ($company, $id) {
            DbContext::setCompany($company);
            $c = DB::selectOne("select * from training_certificates where id = ? and deleted_at is null and status in ('validated', 'expired', 'voided')", [$id]);
            if (! $c) {
                return null;
            }
            $co = DB::selectOne('select legal_name, trade_name, ruc from companies where id = ?', [$company]);
            $t = $c->training_id ? DB::selectOne('select title, instructor_name, provider_name from trainings where id = ?', [$c->training_id]) : null;
            $signer = $c->validated_by ? DB::selectOne('select full_name from users where id = ?', [$c->validated_by])?->full_name : null;
            $tpl = self::template($c->certificate_template_id);

            return ['cert' => $c, 'company' => $co, 'training' => $t, 'signer' => $signer, 'template' => $tpl];
        });
        if (! $data) {
            throw ApiProblem::notFound('El certificado no existe o aún no está validado.');
        }
        $c = $data['cert'];
        $co = $data['company'];
        $tpl = $data['template'];
        $portrait = ($tpl['orientation'] ?? 'landscape') === 'portrait';
        $paper = ($tpl['paper_size'] ?? 'A4') === 'letter' ? 'letter' : 'A4';
        // Los colores van dentro de un <style>: solo se acepta #hex (nada de «;}» ni url()).
        $hex = fn ($v, string $def) => is_string($v) && preg_match('/^#[0-9a-f]{3}([0-9a-f]{3})?$/i', $v) ? $v : $def;
        $primary = $hex($tpl['layout']['colors']['primary'] ?? null, '#0d3b6e');
        $accent = $hex($tpl['layout']['colors']['accent'] ?? null, '#1b6fb7');
        $fmtDate = fn (?string $d) => $d ? date('d/m/Y', strtotime($d)) : 'sin vencimiento';
        $verifyUrl = rtrim((string) config('escudo.frontend_url'), '/').'/verificar/certificado/'.CertificateCode::for($c->id).'?empresa='.$c->company_id;
        $companyName = e((string) ($co?->trade_name ?: $co?->legal_name ?: 'EscudoSST'));
        $companyLegal = e((string) ($co?->legal_name ?: $companyName));
        $companyRuc = e(trim((string) ($co?->ruc ?: '')));
        $holder = e((string) $c->holder_name);
        $docMasked = $c->holder_document_masked ? '<p class="muted">Documento '.e((string) $c->holder_document_masked).'</p>' : '';
        $course = e((string) $c->course_title);
        $hours = $c->hours === null ? null : rtrim(rtrim(number_format((float) $c->hours, 2, '.', ''), '0'), '.');
        $score = $c->score === null ? null : rtrim(rtrim(number_format((float) $c->score, 2, '.', ''), '0'), '.');
        $signerName = e((string) ($tpl['signatory_name'] ?? $data['signer'] ?? $data['training']?->instructor_name ?? $data['training']?->provider_name ?? 'Responsable SST'));
        $signerTitle = e((string) ($tpl['signatory_title'] ?? ''));
        $voidBanner = $c->status === 'voided' ? '<p style="color:#b91c1c;font-size:22px;font-weight:700;margin:8px 0;">ANULADO</p>' : '';

        if (! empty($tpl['body_template'])) {
            $vars = [
                'holder_name' => (string) $c->holder_name,
                'holder_document_masked' => (string) ($c->holder_document_masked ?? '—'),
                'course_title' => (string) $c->course_title,
                'hours' => $hours ?? '—',
                'score' => $score ?? '—',
                'grade_label' => $score ?? '—',
                'issued_on' => $fmtDate($c->issued_on),
                'expires_on' => $fmtDate($c->expires_on),
                'certificate_number' => (string) $c->certificate_code,
                'verification_url' => $verifyUrl,
            ];
            $filled = preg_replace_callback('/\{\{\s*([a-z_]+)\s*\}\}/', fn ($m) => e($vars[$m[1]] ?? $m[0]), (string) $tpl['body_template']);
            $bodyHtml = RichText::isHtml($filled)
                ? '<div style="font-size:16px;line-height:1.5;max-width:680px;margin:18px auto;text-align:center;">'.RichText::clean($filled).'</div>'
                : '<p style="font-size:17px;line-height:1.5;max-width:680px;margin:20px auto;white-space:pre-line;">'.e(preg_replace_callback('/\{\{\s*([a-z_]+)\s*\}\}/', fn ($m) => $vars[$m[1]] ?? $m[0], (string) $tpl['body_template'])).'</p>';
        } else {
            $extra = [];
            if ($hours !== null) {
                $extra[] = 'con una duración de <b>'.$hours.' horas</b>';
            }
            if ($score !== null) {
                $extra[] = 'nota <b>'.$score.'</b>';
            }
            $bodyHtml = '<p style="margin-top:20px;font-size:16px;">Se certifica que</p>'
                .'<p style="margin:8px 0;font-size:28px;font-weight:700;">'.$holder.'</p>'.$docMasked
                .'<p style="margin-top:16px;font-size:16px;">participó y aprobó la capacitación</p>'
                .'<p style="margin:8px 0;font-size:22px;font-weight:600;color:'.$primary.';">«'.$course.'»</p>'
                .($extra ? '<p style="margin-top:10px;font-size:15px;">'.implode(' y ', $extra).'.</p>' : '');
        }

        $logoTag = '';
        $logoId = $tpl['logo_file_id'] ?? $company['logo_file_id'] ?? null;
        if ($logoId) {
            $lf = DB::selectOne('select bucket, object_key, mime_type from files where id = ? and deleted_at is null', [$logoId]);
            $store = app(FileStorage::class);
            if ($lf && $lf->object_key && $store->exists((string) $lf->bucket, (string) $lf->object_key)) {
                $logoTag = '<div style="margin-bottom:8px;"><img src="data:'.($lf->mime_type ?: 'image/png').';base64,'.base64_encode((string) $store->get((string) $lf->bucket, (string) $lf->object_key)).'" alt="Logo" style="max-height:52px;max-width:190px;object-fit:contain;"></div>';
            }
        }
        $html = '<!doctype html><html lang="es"><head><meta charset="utf-8"><style>'
            .'body{font-family:DejaVu Sans,Arial,sans-serif;color:#111827;margin:0;padding:18px;}'
            .'.frame{border:5px double '.$primary.';border-radius:14px;padding:32px;text-align:center;}'
            .'.muted{color:#4b5563;font-size:13px;}'
            .'.footer{margin-top:36px;width:100%;border-collapse:collapse;text-align:left;font-size:12px;}'
            .'.footer td{vertical-align:bottom;padding:4px 8px;}'
            .'</style></head><body><div class="frame">'
            .$logoTag
            .'<p style="color:'.$accent.';font-size:12px;font-weight:700;letter-spacing:3px;text-transform:uppercase;margin:0;">'.$companyName.'</p>'
            .'<h1 style="color:'.$primary.';font-size:34px;margin:10px 0 6px;">CERTIFICADO</h1>'
            .$voidBanner.$bodyHtml
            .'<table class="footer"><tr>'
            .'<td><b>Emitido:</b> '.e($fmtDate($c->issued_on)).'<br><b>Vigente hasta:</b> '.e($fmtDate($c->expires_on))
            .'<br><b>Código:</b> '.e((string) $c->certificate_code).'<br><span class="muted">'.$companyLegal.($companyRuc ? ' · RUC '.$companyRuc : '').'</span></td>'
            .'<td style="text-align:center;"><div style="border-top:1px solid #1f2937;width:210px;margin:0 auto 4px;"></div><b>'.$signerName.'</b>'
            .($signerTitle ? '<br><span class="muted">'.$signerTitle.'</span>' : '').'</td>'
            .'<td style="text-align:right;"><span class="muted">Verificación en línea:<br>'.e($verifyUrl).'</span></td>'
            .'</tr></table></div></body></html>';

        $pdf = app(PdfRenderer::class)->render($html, ['paper' => $paper, 'orientation' => $portrait ? 'portrait' : 'landscape']);
        $safeCode = preg_replace('/[^A-Za-z0-9_-]/', '-', (string) $c->certificate_code) ?: 'certificado';

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="certificado-'.$safeCode.'.pdf"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function credential(Request $request, string $id): JsonResponse
    {
        $this->can('fot.credentials.read');
        $c = Str::isUuid($id) ? DB::selectOne('select * from credentials where id = ? and deleted_at is null', [$id]) : null;
        if (! $c) {
            throw ApiProblem::notFound('El fotocheck no existe o es de otra empresa.');
        }
        $this->ownOnly($c->worker_id, 'El fotocheck no existe o es de otra empresa.');
        $p = $c->worker_id
            ? DB::selectOne('select w.full_name, w.document_last4, w.photo_file_id, p.name as position, s.name as site from workers w
                               left join positions p on p.id = w.current_position_id left join sites s on s.id = w.current_site_id where w.id = ?', [$c->worker_id])
            : DB::selectOne("select first_name || ' ' || paternal_last_name as full_name, document_last4, photo_file_id, position_text as position, null as site
                               from contractor_workers where id = ?", [$c->contractor_worker_id]);
        $type = DB::selectOne('select name from credential_types where id = ?', [$c->credential_type_id]);
        // RN-FOT-08: el token depende de las rotaciones; tras rotar, solo el QR nuevo vale.
        $token = PeopleRules::credentialToken($c->company_id, $c->credential_number, (int) $c->token_rotation);
        // SCR-FOT-03: la vista previa (anverso/reverso) de la ficha no cuenta como impresión.
        if (! $request->boolean('preview')) {
            // Al imprimir, el QR vale con este token (los fotochecks emitidos antes de este cambio quedan al día al reimprimirlos).
            DB::update("update credentials set printed_at = now(), token_hash = decode(?, 'hex'), token_last4 = ? where id = ?", [hash('sha256', $token), substr($token, -4), $id]);
        }

        return response()->json(['data' => [
            'credential_number' => $c->credential_number, 'type' => $type?->name, 'status' => $c->status, 'valid_from' => $c->valid_from, 'expires_on' => $c->expires_on,
            'observations' => json_decode((string) ($c->observations ?? '[]'), true) ?: [], 'printed_at' => $c->printed_at, 'token_rotation' => (int) $c->token_rotation,
            'holder_name' => $p?->full_name, 'document_masked' => $p?->document_last4 ? '****'.$p->document_last4 : null, 'position' => $p?->position, 'site' => $p?->site,
            'photo_file_id' => $p?->photo_file_id, 'company' => $this->company(),
            'verify_url' => rtrim((string) config('escudo.frontend_url'), '/').'/verificar/fotocheck/'.$token,
        ]]);
    }

    public function verifyCertificate(Request $request, string $code): JsonResponse
    {
        $ip = hash_hmac('sha256', (string) $request->ip(), (string) config('app.key'));
        $ua = mb_substr((string) $request->userAgent(), 0, 300);
        $data = json_decode(DB::selectOne("select public_verify_certificate(?, ?, decode(?, 'hex'), ?) as r", [$code, 'public_web', $ip, $ua])->r, true);
        // RN-CAP-14: la misma respuesta para un código inexistente y uno no verificable (no revela que el código existe)…
        if (in_array($data['result'] ?? null, ['invalid', 'not_public'], true)) {
            // …y la consulta del código inexistente también queda registrada (la del no verificable ya la registró la función).
            if (($data['result'] ?? null) === 'invalid') {
                DB::insert("insert into certificate_verifications (company_id, certificate_id, queried_code, channel, result, response_snapshot, ip_hash, user_agent)
                            values (null, null, ?, 'public_web', 'invalid', '{\"result\":\"invalid\"}'::jsonb, decode(?, 'hex'), ?)",
                    [mb_substr(strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $code)), 0, 64), $ip, $ua]);
            }
            $data = ['result' => 'invalid'];
        }

        return response()->json(['data' => $data]);
    }

    /** SCR-CAP-12/13: datos de la página pública de verificación de una empresa (sin datos de personas). */
    public function verifyPage(string $company): JsonResponse
    {
        $c = DB::transaction(function () use ($company) {
            DbContext::setCompany($company);

            return DB::selectOne("select coalesce(trade_name, legal_name) as name from companies where id = ? and deleted_at is null and status = 'active'", [$company]);
        });
        if (! $c) {
            return response()->json(['data' => ['result' => 'invalid']]);
        }
        $on = filter_var(LegalParams::forCompany($company, 'certificate_public_verification'), FILTER_VALIDATE_BOOLEAN);

        return response()->json(['data' => ['result' => 'ok', 'company' => $c->name, 'enabled' => $on,
            'text' => $on ? trim((string) LegalParams::forCompany($company, 'certificate_verification_page_text')) : '']]);
    }

    /** Campos de diseño de la plantilla del certificado; null si el certificado no tiene plantilla (diseño estándar). */
    public static function template(?string $id): ?array
    {
        $t = $id ? DB::selectOne('select orientation, paper_size, body_template, logo_file_id, background_file_id, signatory_name, signatory_title, signature_file_id,
                                         second_signatory_name, second_signatory_title, second_signature_file_id, shows_qr, shows_hours, shows_score, layout
                                    from certificate_templates where id = ?', [$id]) : null;
        if (! $t) {
            return null;
        }
        $a = (array) $t;
        $a['layout'] = json_decode((string) $t->layout, true) ?: [];
        foreach (['shows_qr', 'shows_hours', 'shows_score'] as $k) {
            $a[$k] = (bool) $t->{$k};
        }

        return $a;
    }

    public function verifyCredential(Request $request, string $token): JsonResponse
    {
        $r = DB::selectOne("select public_verify_credential(?, ?, decode(?, 'hex'), ?) as r",
            [strtoupper($token), 'public_qr', hash_hmac('sha256', (string) $request->ip(), (string) config('app.key')), mb_substr((string) $request->userAgent(), 0, 300)]);
        $data = json_decode($r->r, true);
        // M-FOT §9: el fotocheck se guarda «enabled» o «expiring» (habilitado). La función pública (SECURITY DEFINER, del rol
        // escudo_definer, que las migraciones no pueden reemplazar) aún reconoce el nombre anterior: aquí se lee el estado real
        // dentro de la empresa del fotocheck. La bitácora de verificaciones la corrige trg_credential_verifications_result.
        if (($data['result'] ?? '') === 'not_enabled' && ! empty($data['name'])
            && ($st = self::credentialExtras($token, $data)) && in_array($st['status'], ['enabled', 'expiring'], true)) {
            $data['result'] = ($st['expires_on'] && $st['expires_on'] < now('America/Lima')->toDateString()) ? 'expired' : 'enabled';
        }
        // RN-FOT-06 / criterio 4: un token inexistente y uno revocado dan la MISMA respuesta (no se puede enumerar ni saber si existió),
        // y el intento con token inexistente queda registrado (la tabla de verificaciones exige un fotocheck, así que va a la bitácora técnica).
        if (in_array($data['result'] ?? 'invalid', ['invalid', 'revoked'], true)) {
            if (($data['result'] ?? 'invalid') === 'invalid') {
                Log::notice('fot.verify_unknown_token', ['ip_hash' => hash_hmac('sha256', (string) $request->ip(), (string) config('app.key')),
                    'token_prefix' => mb_substr(strtoupper($token), 0, 4)]);
            }

            return response()->json(['data' => ['result' => 'not_enabled', 'checked_at' => now()->toIso8601String()]]);
        }
        // SCR-FOT-06: el estado público es solo «HABILITADO / NO HABILITADO» (vencido también es no habilitado).
        if (($data['result'] ?? '') === 'expired') {
            $data['result'] = 'not_enabled';
        }
        // Los motivos de bloqueo (p. ej. «aptitud médica») no se muestran a cualquiera que escanee el QR.
        unset($data['blocking_reasons']);
        // RN-FOT-05 / SCR-FOT-06: también el tipo de fotocheck y la foto (solo si el tipo la muestra). La función pública no los
        // devuelve; se leen aquí dentro de la empresa del fotocheck.
        if (($data['result'] ?? 'invalid') !== 'invalid' && ! empty($data['name']) && ($extra = self::credentialExtras($token, $data))) {
            $data['credential_type'] = $extra['type'];
            if ($extra['photo']) {
                $data['photo_url'] = URL::temporarySignedRoute('public.credential.photo', now()->addMinutes(10), ['token' => strtoupper($token)]);
            }
        }

        return response()->json(['data' => $data]);
    }

    /** Foto del titular del fotocheck para la verificación pública (enlace firmado de 10 minutos; solo si el tipo muestra foto). */
    public function credentialPhoto(string $token): Response
    {
        $extra = self::credentialExtras($token, null);
        if (! $extra || ! $extra['photo']) {
            throw ApiProblem::notFound('No hay foto.');
        }
        $f = $extra['photo'];

        return app(FileStorage::class)->response($f->bucket, $f->object_key, 'foto', [
            'Content-Type' => $f->mime_type, 'Content-Disposition' => 'inline; filename="foto"', 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, max-age=600',
        ]);
    }

    /**
     * Tipo y foto del fotocheck a partir del token del QR. El token es la huella de empresa + número (PeopleRules::credentialToken),
     * así que se confirma la empresa comparando la huella antes de usar nada de ella.
     *
     * @return array{type: ?string, photo: ?object, status: string, expires_on: ?string}|null
     */
    private static function credentialExtras(string $token, ?array $verified): ?array
    {
        $token = strtoupper($token);
        $find = DB::connection('platform')->select('select id from companies where deleted_at is null'.($verified ? ' and coalesce(trade_name, legal_name) = ?' : ''),
            $verified ? [$verified['company'] ?? ''] : []);
        foreach ($find as $c) {
            $out = DB::transaction(function () use ($c, $token) {
                DbContext::setCompany($c->id);
                $cr = DB::selectOne("select c.credential_number, c.token_rotation, c.status, c.expires_on, t.name as type, t.shows_photo, w.photo_file_id from credentials c join credential_types t on t.id = c.credential_type_id
                                       left join workers w on w.id = c.worker_id
                                      where c.deleted_at is null and c.token_hash = sha256(convert_to(?, 'UTF8'))", [$token]);
                if (! $cr || PeopleRules::credentialToken($c->id, $cr->credential_number, (int) $cr->token_rotation) !== $token) {
                    return null;
                }
                $photo = $cr->shows_photo && $cr->photo_file_id
                    ? DB::selectOne('select bucket, object_key, mime_type from files where id = ? and deleted_at is null and not is_medical', [$cr->photo_file_id]) : null;

                return ['type' => $cr->type, 'photo' => $photo, 'status' => $cr->status, 'expires_on' => $cr->expires_on];
            });
            if ($out) {
                return $out;
            }
        }

        return null;
    }

    /** Rol trabajador: solo imprime su propio certificado o fotocheck (docs/05 §4.3). */
    private function ownOnly(?string $workerId, string $msg): void
    {
        $ctx = app(CompanyContext::class);
        if ($ctx->roleCode === 'worker' && (! $workerId || DB::selectOne('select worker_id from memberships where id = ?', [$ctx->membershipId])?->worker_id !== $workerId)) {
            throw ApiProblem::notFound($msg);
        }
    }

    private function company(): array
    {
        $c = DB::selectOne('select legal_name, trade_name, ruc, logo_file_id from companies where id = ?', [app(CompanyContext::class)->companyId]);

        return ['name' => $c->trade_name ?: $c->legal_name, 'legal_name' => $c->legal_name, 'ruc' => trim($c->ruc), 'logo_file_id' => $c->logo_file_id];
    }

    private function can(string $p): void
    {
        if (! in_array($p, Permissions::effective(), true)) {
            RoleHint::remember($p);
            throw ApiProblem::forbidden();
        }
    }
}
