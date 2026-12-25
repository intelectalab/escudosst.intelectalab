<?php

namespace App\Modules\WEB\Http\Controllers;

use App\Core\Http\ApiProblem;
use App\Core\Support\RichText;
use App\Core\Tenancy\CompanyContext;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * M-WEB §4 y docs/05 §3 (WEB, AC «P»): el administrador de cuenta envía un testimonio de su empresa con consentimiento
 * (web.site_testimonials.create). Queda «pendiente» para que lo apruebe el Dueño de la plataforma (RN-WEB-12); el panel ya
 * le avisa de los testimonios por aprobar. El consentimiento queda registrado con quién lo dio, por qué empresa y cuándo.
 *  GET  /me/testimonials  — los testimonios que envió este usuario y su estado.
 *  POST /me/testimonials {author_name, author_role?, quote, rating?, consent: true}
 */
class MyTestimonialController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $this->allowed();

        return response()->json(['data' => DB::connection('platform')->select(
            'select id, author_name, author_role, company_name, quote, rating, status, created_at, approved_at from site_testimonials
              where created_by = ? and deleted_at is null order by created_at desc limit 20', [$request->user()->id])]);
    }

    public function store(Request $request): JsonResponse
    {
        $ctx = $this->allowed();
        $d = $request->validate([
            'author_name' => ['required', 'string', 'min:2', 'max:80'],
            'author_role' => ['nullable', 'string', 'max:80'],
            'quote' => ['required', 'string', 'max:6000'],   // el largo se mide abajo, en texto visible
            'rating' => ['nullable', 'integer', 'between:1,5'],
            'consent' => ['accepted'],
        ], [
            'author_name.required' => 'Escribe el nombre de quien da el testimonio.',
            'quote.required' => 'Escribe el testimonio.', 'quote.max' => 'El testimonio no debe pasar de 600 caracteres.',
            'consent.accepted' => 'Marca que tienes el consentimiento para publicar el testimonio con el nombre de la persona y de la empresa.',
        ]);
        $quote = RichText::forCard($d['quote'], 10, 600, function (string $msg) {
            throw new ApiProblem(422, 'validation_failed', 'Revisa los datos', $msg, ['errors' => ['quote' => [$msg]]]);
        });
        $db = DB::connection('platform');
        $uid = (string) $request->user()->id;
        if ((int) $db->selectOne("select count(*) as n from site_testimonials where created_by = ? and status = 'pending_approval' and deleted_at is null", [$uid])->n >= 3) {
            throw new ApiProblem(409, 'conflict', 'Ya tienes testimonios por revisar', 'Espera a que revisemos los testimonios que ya enviaste.');
        }
        $company = $db->selectOne('select coalesce(trade_name, legal_name) as name, legal_name from companies where id = ?', [$ctx->companyId]);
        $evidence = mb_substr('Dado en la aplicación por '.$request->user()->full_name.', administrador de cuenta de '.($company->legal_name ?? $company->name ?? 'la empresa')
            .', el '.now('America/Lima')->format('d/m/Y H:i').' (consentimiento de la persona y de la empresa).', 0, 300);
        $id = $db->selectOne(
            "insert into site_testimonials (author_name, author_role, company_name, quote, rating, publication_consent, consent_evidence, is_example, status, created_by, updated_by, consent_given_at)
             values (?, ?, ?, ?, ?, true, ?, false, 'pending_approval', ?, ?, now()) returning id",
            [trim($d['author_name']), trim((string) ($d['author_role'] ?? '')) ?: null, $company->name ?? null, $quote, $d['rating'] ?? null, $evidence, $uid, $uid])->id;
        DB::insert("insert into audit_logs (company_id, actor_user_id, actor_role, actor_type, action, module_code, entity_type, entity_id, changes, ip, user_agent)
                    values (?, ?, ?, 'user', 'testimonial_submitted', 'WEB', 'site_testimonials', ?, ?::jsonb, ?::inet, ?)",
            [$ctx->companyId, $uid, $ctx->roleCode, $id, json_encode(['author_name' => trim($d['author_name'])], JSON_UNESCAPED_UNICODE), $request->ip(), mb_substr((string) $request->userAgent(), 0, 300)]);

        return response()->json(['data' => ['id' => $id, 'status' => 'pending_approval']], 201);
    }

    /** WEB no es un módulo de la empresa (sin feature flag): el permiso se mira directo en el rol de la membresía. */
    private function allowed(): CompanyContext
    {
        $ctx = app(CompanyContext::class);
        if (! DB::selectOne("select 1 as ok from memberships ms join role_permissions rp on rp.role_id = ms.role_id
                              join permissions p on p.id = rp.permission_id and p.deleted_at is null
                             where ms.id = ? and p.code = 'web.site_testimonials.create'", [$ctx->membershipId])) {
            throw ApiProblem::forbidden('Solo el administrador de la cuenta envía el testimonio de la empresa.');
        }

        return $ctx;
    }
}
