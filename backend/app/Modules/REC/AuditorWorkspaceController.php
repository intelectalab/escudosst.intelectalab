<?php

namespace App\Modules\REC;

use App\Core\Auth\Permissions;
use App\Core\Http\ApiProblem;
use App\Core\Tenancy\CompanyContext;
use App\Http\Controllers\Controller;
use App\Modules\DOC\FilesController;
use App\Modules\NOT\Notify;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Espacio del auditor externo (M-AUI):
 *  GET  /aui/requests                 el auditor ve los documentos que pidió; quien prepara la auditoría, todos
 *  POST /aui/requests {text}          el auditor pide un documento; se avisa a quienes preparan la auditoría
 *  POST /aui/requests/{id}/answer     {reply?, file_id?} la empresa responde (aui.audits.update); se avisa al auditor
 *  GET  /aui/requests/{id}/file       el archivo de la respuesta (el auditor que lo pidió y quien responde)
 *  GET|POST /aui/notes · PUT|DELETE /aui/notes/{id}   notas privadas del auditor
 */
class AuditorWorkspaceController extends Controller
{
    public function requests(): JsonResponse
    {
        $this->auditor() || $this->manage();

        return response()->json(['data' => AuditorWorkspace::requests($this->auditor() ? $this->me() : null)]);
    }

    public function ask(Request $request): JsonResponse
    {
        $this->onlyAuditor();
        $text = $this->text($request, 'text', 3, 300, 'Escriba qué documento necesita.');
        $company = app(CompanyContext::class)->companyId;
        $id = DB::selectOne('insert into audit_document_requests (company_id, requested_by, body) values (?, ?, ?) returning id', [$company, $this->me(), $text])->id;
        Notify::users(Notify::roles(['sst_manager', 'account_admin']), 'aui.document_requested', 'AUI', $id, 'El auditor pidió un documento', auth()->user()->full_name.": {$text}", '/m/aui#pedidos', 'normal', "aui.document_requested:{$id}");
        $this->audit('request', $id);

        return response()->json(['data' => AuditorWorkspace::requests($this->me())], 201);
    }

    public function answer(Request $request, string $id): JsonResponse
    {
        $this->manage();
        $r = $this->find($id);
        if ($r->status !== 'pending') {
            throw new ApiProblem(409, 'conflict', 'Ya se respondió', 'Este pedido ya tiene respuesta.');
        }
        $reply = mb_substr(trim(strip_tags((string) $request->input('reply'))), 0, 1000);
        $file = $request->input('file_id') ?: null;
        if ($file && (! Str::isUuid((string) $file) || ! DB::selectOne("select 1 as ok from files where id = ? and deleted_at is null and status = 'available' and not is_medical", [$file]))) {
            $this->fail('file_id', 'El archivo no existe o es de salud: no se entrega al auditor.');
        }
        if (! $file && mb_strlen($reply) < 3) {
            $this->fail('reply', 'Adjunta el documento o escribe una respuesta.');
        }
        DB::update("update audit_document_requests set status = 'answered', reply = ?, file_id = ?, answered_by = ?, answered_at = now() where id = ?", [$reply ?: null, $file, $this->me(), $id]);
        Notify::users([$r->requested_by], 'aui.document_answered', 'AUI', $id, 'La empresa respondió su pedido', (string) $r->body, '/inicio', 'normal', "aui.document_answered:{$id}");
        $this->audit('answer', $id, ['file_id' => $file]);

        return response()->json(['data' => AuditorWorkspace::requests()]);
    }

    public function file(string $id): StreamedResponse
    {
        $r = $this->find($id);
        if (! ($this->auditor() && $r->requested_by === $this->me())) {
            $this->manage();
        }
        $f = $r->file_id ? DB::selectOne("select * from files where id = ? and deleted_at is null and status = 'available' and not is_medical", [$r->file_id]) : null;
        if (! $f) {
            throw ApiProblem::notFound('Este pedido no tiene archivo.');
        }
        $this->audit('download', $id);

        return FilesController::stream($f);
    }

    public function notes(): JsonResponse
    {
        $this->onlyAuditor();

        return response()->json(['data' => DB::select('select id, body, updated_at from auditor_notes where user_id = ? and deleted_at is null order by created_at desc limit 200', [$this->me()])]);
    }

    public function saveNote(Request $request, ?string $id = null): JsonResponse
    {
        $this->onlyAuditor();
        $text = $this->text($request, 'body', 1, 4000, 'Escriba la nota.');
        if ($id === null) {
            DB::insert('insert into auditor_notes (company_id, user_id, body) values (?, ?, ?)', [app(CompanyContext::class)->companyId, $this->me(), $text]);
        } elseif (! DB::update('update auditor_notes set body = ?, updated_at = now() where id = ? and user_id = ? and deleted_at is null', [$text, $id, $this->me()])) {
            throw ApiProblem::notFound('La nota no existe.');
        }

        return $this->notes();
    }

    public function deleteNote(string $id): JsonResponse
    {
        $this->onlyAuditor();
        if (! DB::update('update auditor_notes set deleted_at = now() where id = ? and user_id = ? and deleted_at is null', [$id, $this->me()])) {
            throw ApiProblem::notFound('La nota no existe.');
        }

        return $this->notes();
    }

    private function me(): string
    {
        return (string) auth()->id();
    }

    private function auditor(): bool
    {
        return app(CompanyContext::class)->roleCode === 'external_auditor';
    }

    private function onlyAuditor(): void
    {
        if (! $this->auditor()) {
            throw ApiProblem::forbidden('Esto es solo para el auditor externo.');
        }
    }

    private function manage(): bool
    {
        if (! in_array('aui.audits.update', Permissions::effective(), true)) {
            throw ApiProblem::forbidden('Los pedidos del auditor los responde quien prepara la auditoría.');
        }

        return true;
    }

    private function find(string $id): object
    {
        return DB::selectOne('select * from audit_document_requests where id = ? and deleted_at is null', [$id]) ?? throw ApiProblem::notFound('El pedido no existe o es de otra empresa.');
    }

    private function text(Request $request, string $field, int $min, int $max, string $empty): string
    {
        $v = $request->input($field);
        $text = is_string($v) ? trim(strip_tags($v)) : '';
        if (mb_strlen($text) < $min) {
            $this->fail($field, $empty);
        }
        if (mb_strlen($text) > $max) {
            $this->fail($field, "Use como máximo {$max} letras.");
        }

        return $text;
    }

    private function fail(string $field, string $msg): never
    {
        throw new ApiProblem(422, 'validation_failed', 'Revisa los datos', $msg, ['errors' => [$field => [$msg]]]);
    }

    private function audit(string $action, string $id, array $changes = []): void
    {
        $ctx = app(CompanyContext::class);
        DB::insert("insert into audit_logs (company_id, actor_user_id, actor_role, actor_type, action, module_code, entity_type, entity_id, changes, ip, user_agent) values (?, ?, ?, 'user', ?, 'AUI', 'audit_document_requests', ?, ?::jsonb, ?::inet, ?)",
            [$ctx->companyId, $this->me(), $ctx->roleCode, $action, $id, json_encode((object) $changes), request()->ip(), mb_substr((string) request()->userAgent(), 0, 300)]);
    }
}
