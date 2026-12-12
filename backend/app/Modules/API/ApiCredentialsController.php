<?php

namespace App\Modules\API;

use App\Core\Auth\Permissions;
use App\Core\Auth\RoleHint;
use App\Core\Http\ApiProblem;
use App\Core\Support\Xlsx;
use App\Core\Tenancy\CompanyContext;
use App\Http\Controllers\Controller;
use App\Modules\REC\Rules\ApiRules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * Secretos de la API (M-API RN-API-03, SCR-API-01 y SCR-API-02): se muestran una sola vez.
 *  - POST api-clients/{id}/rotate-secret: nuevo secreto del cliente; el anterior deja de servir.
 *  - POST webhooks/{id}/rotate-secret: nuevo secreto de firma del webhook.
 *  - POST webhooks/{id}/test: envía un evento de prueba a la URL y registra la entrega.
 */
class ApiCredentialsController extends Controller
{
    public function rotateClient(string $id): JsonResponse
    {
        $this->can('api.api_clients.update');
        $c = DB::selectOne('select id, status from api_clients where id = ? and deleted_at is null', [$id])
            ?? throw ApiProblem::notFound('El cliente no existe o es de otra empresa.');
        if ($c->status === 'revoked') {
            throw new ApiProblem(409, 'conflict', 'No se puede hacer este cambio', 'El cliente está revocado: crea uno nuevo.');
        }
        $secret = ApiRules::newClientSecret();
        DB::update('update api_clients set secret_hash = ?, updated_at = now(), updated_by = ? where id = ?',
            [ApiRules::hashClientSecret($secret), (string) auth()->id(), $id]);
        $this->audit('rotate_secret', 'api_clients', $id);

        return response()->json(['data' => ['secret' => $secret]]);
    }

    /**
     * RN-API-01: aprobar que el cliente lea la aptitud por la API (alcance «fitness.read»: estado, restricciones laborales y
     * vigencia; nunca datos médicos). La aprueba el administrador de la cuenta o el médico ocupacional (api.api_clients.approve).
     *  POST   api-clients/{id}/fitness-approval   aprobar
     *  DELETE api-clients/{id}/fitness-approval   retirar la aprobación (el cliente deja de leer la aptitud al instante)
     */
    public function approveFitness(string $id): JsonResponse
    {
        $this->can('api.api_clients.approve');
        $c = DB::selectOne('select id, status, scopes, fitness_approved_at from api_clients where id = ? and deleted_at is null', [$id])
            ?? throw ApiProblem::notFound('El cliente no existe o es de otra empresa.');
        if ($c->status === 'revoked') {
            throw new ApiProblem(409, 'conflict', 'No se puede hacer este cambio', 'El cliente está revocado: crea uno nuevo.');
        }
        if (! in_array('fitness.read', array_map('trim', explode(',', trim((string) $c->scopes, '{}'))), true)) {
            throw new ApiProblem(409, 'conflict', 'Falta el permiso', 'Primero agrega el permiso «fitness.read» al cliente; luego apruébalo.');
        }
        DB::update('update api_clients set fitness_approved_by = ?, fitness_approved_at = now(), updated_by = ? where id = ?', [(string) auth()->id(), (string) auth()->id(), $id]);
        $this->audit('approve_fitness_read', 'api_clients', $id);

        return response()->json(['data' => DB::selectOne('select id, fitness_approved_by, fitness_approved_at from api_clients where id = ?', [$id])]);
    }

    public function withdrawFitness(string $id): JsonResponse
    {
        $this->can('api.api_clients.approve');
        DB::selectOne('select id from api_clients where id = ? and deleted_at is null', [$id]) ?? throw ApiProblem::notFound('El cliente no existe o es de otra empresa.');
        DB::update('update api_clients set fitness_approved_by = null, fitness_approved_at = null, updated_by = ? where id = ?', [(string) auth()->id(), $id]);
        $this->audit('withdraw_fitness_read', 'api_clients', $id);

        return response()->json(['data' => ['id' => $id, 'fitness_approved_at' => null]]);
    }

    /** M-API §11: uso de la API por cliente (consultas por recurso y rechazadas) entre dos fechas, en Excel. */
    public function usage(Request $request): Response
    {
        $this->can('api.api_clients.read');
        $from = (string) ($request->query('from') ?: now('America/Lima')->startOfMonth()->toDateString());
        $to = (string) ($request->query('to') ?: now('America/Lima')->toDateString());
        if (! strtotime($from) || ! strtotime($to)) {
            throw ApiProblem::badRequest('Las fechas no son válidas.');
        }
        $rows = DB::select('select c.name, c.client_key, u.resource, sum(u.calls) as calls, sum(u.denied) as denied, max(u.updated_at) as last_at
                              from api_usage u join api_clients c on c.id = u.api_client_id where u.day between ? and ?
                             group by 1, 2, 3 order by 1, 3', [$from, $to]);
        $failed = DB::select("select w.name, count(*) as n from webhook_deliveries d join webhooks w on w.id = d.webhook_id
                               where d.status in ('failed', 'abandoned') and (d.created_at at time zone 'America/Lima')::date between ? and ? group by 1 order by 2 desc", [$from, $to]);
        $out = [['Uso de la API por cliente'], ["Del {$from} al {$to}."], [], ['Cliente', 'Clave', 'Recurso', 'Consultas', 'Rechazadas por permiso', 'Última consulta']];
        foreach ($rows as $r) {
            $out[] = [$r->name, $r->client_key, $r->resource, (int) $r->calls, (int) $r->denied, date('d/m/Y H:i', strtotime($r->last_at))];
        }
        $out[] = [];
        $out[] = ['Entregas de webhooks fallidas'];
        foreach ($failed ?: [] as $f) {
            $out[] = [$f->name, '', '', (int) $f->n];
        }

        return response(Xlsx::build('Uso API', $out, 4), 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => "attachment; filename=\"uso-api-{$from}-{$to}.xlsx\"",
        ]);
    }

    public function rotateWebhook(string $id): JsonResponse
    {
        $this->can('api.webhooks.update');
        $this->webhook($id);
        $secret = ApiRules::newWebhookSecret();
        DB::update('update webhooks set secret = ?, updated_at = now(), updated_by = ? where id = ?',
            [Crypt::encryptString($secret), (string) auth()->id(), $id]);
        $this->audit('rotate_secret', 'webhooks', $id);

        return response()->json(['data' => ['secret' => $secret]]);
    }

    public function testWebhook(string $id): JsonResponse
    {
        $this->can('api.webhooks.update');

        return response()->json(['data' => Webhooks::test($this->webhook($id))]);
    }

    private function webhook(string $id): object
    {
        return DB::selectOne('select id, company_id from webhooks where id = ? and deleted_at is null', [$id])
            ?? throw ApiProblem::notFound('El webhook no existe o es de otra empresa.');
    }

    private function can(string $permission): void
    {
        if (! in_array($permission, Permissions::effective(), true)) {
            RoleHint::remember($permission);
            throw ApiProblem::forbidden();
        }
    }

    private function audit(string $action, string $table, string $id): void
    {
        $ctx = app(CompanyContext::class);
        DB::insert(
            "insert into audit_logs (company_id, actor_user_id, actor_role, actor_type, action, module_code, entity_type, entity_id, changes)
             values (?, ?, ?, 'user', ?, 'API', ?, ?, '{}'::jsonb)",
            [$ctx->companyId, (string) auth()->id(), $ctx->roleCode, $action, $table, $id]
        );
    }
}
