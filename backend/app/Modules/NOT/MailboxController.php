<?php

namespace App\Modules\NOT;

use App\Core\Http\ApiProblem;
use App\Core\Support\BusinessDays;
use App\Core\Tenancy\CompanyContext;
use App\Http\Controllers\Controller;
use App\Modules\ACR\AutoAction;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Revisión de las casillas electrónicas (ESC-NOT-03):
 *  GET  /not/mailbox            casillas, responsable, si hoy ya se revisó y las últimas 30 revisiones
 *  POST /not/mailbox/reviews    {received, mailbox?, document?, due_on?, note?} registra la revisión con fecha, hora y usuario;
 *                               si llegó un documento con plazo, crea el pendiente (acción correctiva) para quien revisó
 */
class MailboxController extends Controller
{
    private const VIEWERS = ['account_admin', 'sst_manager', 'sst_supervisor', 'management', 'consultant'];

    private const REVIEWERS = ['account_admin', 'sst_manager'];

    public function show(): JsonResponse
    {
        $ctx = $this->guard(self::VIEWERS);
        $today = now('America/Lima')->format('Y-m-d');
        $r = Mailboxes::reviewOf($ctx->companyId, $today);
        $names = array_column(DB::select('select full_name from users where id = any(?::uuid[]) order by full_name', ['{'.implode(',', Mailboxes::responsibles($ctx->companyId)).'}']), 'full_name');

        return response()->json(['data' => [
            'mailboxes' => Mailboxes::names(), 'responsibles' => $names, 'business_day' => BusinessDays::is(now('America/Lima')),
            'today' => $r ? ['at' => $r->occurred_at, 'user' => $r->user_name] : null, 'missed' => Mailboxes::missed($ctx->companyId),
            'can_review' => $this->allowed($ctx, self::REVIEWERS), 'can_create_action' => $this->acr(),
            'history' => array_map(fn ($a) => ['at' => $a->occurred_at, 'user' => $a->user_name] + (json_decode($a->changes, true) ?: []), DB::select(
                "select a.occurred_at, a.changes, u.full_name as user_name from audit_logs a left join users u on u.id = a.actor_user_id
                  where a.company_id = ? and a.entity_type = 'electronic_mailboxes' and a.action = 'mailbox_reviewed' order by a.occurred_at desc limit 30", [$ctx->companyId])),
        ]]);
    }

    public function review(Request $request): JsonResponse
    {
        $ctx = $this->guard(self::REVIEWERS);
        $names = Mailboxes::names();
        if ($names === []) {
            throw new ApiProblem(409, 'conflict', 'Faltan las casillas', 'Primero indica qué casillas tiene la empresa, en Ajustes.');
        }
        $d = $request->validate(['received' => ['required', 'boolean'], 'mailbox' => ['required_if:received,true', 'nullable', 'string', 'in:'.implode(',', array_map(fn ($n) => '"'.str_replace('"', '""', $n).'"', $names))],
            'document' => ['required_if:received,true', 'nullable', 'string', 'max:200'], 'due_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:'.now('America/Lima')->format('Y-m-d')], 'note' => ['nullable', 'string', 'max:500']],
            ['received.required' => 'Indica si llegó algún documento.', 'mailbox.required_if' => 'Elige en qué casilla llegó.', 'mailbox.in' => 'Elige una de las casillas de la empresa.',
                'document.required_if' => 'Escribe qué documento llegó.', 'due_on.after_or_equal' => 'El plazo no puede ser una fecha pasada.']);
        $received = (bool) $d['received'];
        $changes = ['mailboxes' => $names, 'received' => $received, 'note' => trim((string) ($d['note'] ?? '')) ?: null];
        $uid = (string) auth()->id();
        if ($received) {
            $changes += ['mailbox' => $d['mailbox'], 'document' => trim($d['document']), 'due_on' => $d['due_on'] ?? null];
        }
        DB::transaction(function () use (&$changes, $ctx, $uid, $request, $received) {
            if ($received && $changes['due_on'] && $this->acr()) {
                $title = mb_substr("Atender documento de la casilla {$changes['mailbox']}: {$changes['document']}", 0, 300);
                AutoAction::create($ctx->companyId, 'other', null, $title, $changes['note'] ?? 'Documento recibido en la casilla electrónica. El plazo corre desde el día en que ingresó.', $uid, $changes['due_on']);
                $changes['action_id'] = DB::selectOne("select id from corrective_actions where source_type = 'other' and title = ? and responsible_user_id = ? and deleted_at is null order by created_at desc limit 1", [$title, $uid])?->id;
            }
            DB::insert("insert into audit_logs (company_id, actor_user_id, actor_role, actor_type, action, module_code, entity_type, changes, ip, user_agent)
                        values (?, ?, ?, 'user', 'mailbox_reviewed', 'NOT', 'electronic_mailboxes', ?::jsonb, ?::inet, ?)",
                [$ctx->companyId, $uid, $ctx->roleCode, json_encode($changes, JSON_UNESCAPED_UNICODE), $request->ip(), mb_substr((string) $request->userAgent(), 0, 300)]);
            // Los recordatorios de las casillas ya cumplieron: salen de la bandeja.
            DB::update('update notifications set read_at = coalesce(read_at, now()), dismissed_at = now() where company_id = ? and event_code in (?, ?) and dismissed_at is null', [$ctx->companyId, Mailboxes::REVIEW, Mailboxes::MISSED]);
        });

        return response()->json(['data' => ['action_id' => $changes['action_id'] ?? null]], 201);
    }

    private function acr(): bool
    {
        return (bool) DB::selectOne("select 1 as ok from feature_flags where module_code = 'ACR' and mode = 'enabled' and deleted_at is null");
    }

    private function guard(array $roles): CompanyContext
    {
        $ctx = app(CompanyContext::class);
        if (! $this->allowed($ctx, $roles)) {
            throw ApiProblem::forbidden('Tu rol no revisa las casillas electrónicas de la empresa.');
        }

        return $ctx;
    }

    private function allowed(CompanyContext $ctx, array $roles): bool
    {
        $support = (bool) DB::selectOne('select is_support_session as s from memberships where id = ?', [$ctx->membershipId])?->s;

        return ! $support && (in_array($ctx->roleCode, $roles, true) || in_array((string) auth()->id(), Mailboxes::responsibles($ctx->companyId), true));
    }
}
