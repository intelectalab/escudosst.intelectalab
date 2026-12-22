<?php

namespace App\Modules\TRB;

use App\Core\Auth\Permissions;
use App\Core\Tenancy\CompanyContext;
use App\Core\Tenancy\DbContext;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * M-TRB §7 y §9: la carga masiva de trabajadores se aplica en cola (validated → importing → completed / completed_with_errors /
 * failed). Corre con la empresa, la membresía y el usuario que la pidieron (los permisos, la auditoría y RLS son los mismos que
 * en la pantalla). Las filas llevan documentos de identidad: el mensaje en la cola va cifrado (ShouldBeEncrypted).
 */
class ImportWorkersJob implements ShouldBeEncrypted, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 1800;

    /**
     * @param  array<string, mixed>  $ctx  campos de CompanyContext de quien pidió la carga
     * @param  list<array<string, mixed>>  $rows  filas ya validadas por WorkerImport::parse
     */
    public function __construct(public string $importId, public string $userId, public array $ctx, public string $mode, public array $rows)
    {
        $this->onQueue('imports');   // docs/15 §2.2: carga masiva
    }

    public function handle(): void
    {
        $prevCtx = app()->bound(CompanyContext::class) ? app(CompanyContext::class) : null;
        $prevUser = Auth::user();
        $inRequest = $prevCtx && $prevCtx->companyId === $this->ctx['companyId'];
        if (! $inRequest) {
            app()->instance(CompanyContext::class, new CompanyContext($this->ctx['companyId'], $this->ctx['membershipId'], $this->ctx['roleCode'],
                $this->ctx['companyName'], $this->ctx['ruc'], $this->ctx['customRoleCode'] ?? null));
            Permissions::flush();
        }
        try {
            $run = function () use ($inRequest) {
                // En la cola el usuario es siempre el de esta carga (no el que dejó un trabajo anterior en el mismo proceso).
                if (! $inRequest || ! Auth::id()) {
                    $u = User::query()->find($this->userId);
                    if ($u) {
                        Auth::setUser($u);
                    }
                }

                app(WorkerImport::class)->apply($this->importId, $this->mode, $this->rows);
            };
            $inRequest ? $run() : DB::transaction(function () use ($run) {
                DbContext::setCompany($this->ctx['companyId'], local: true);
                DbContext::setUser($this->userId, local: true);
                $run();
            });
        } catch (\Throwable $e) {
            Log::error('No se pudo aplicar la carga de trabajadores', ['import' => $this->importId, 'error' => $e->getMessage()]);
            $fail = fn () => DB::update("update bulk_imports set status = 'failed', finished_at = now() where id = ?", [$this->importId]);
            $inRequest ? $fail() : DB::transaction(function () use ($fail) {
                DbContext::setCompany($this->ctx['companyId'], local: true);
                $fail();
            });
        } finally {
            if (! $inRequest) {
                $prevCtx ? app()->instance(CompanyContext::class, $prevCtx) : app()->forgetInstance(CompanyContext::class);
                Permissions::flush();
                if ($prevUser) {
                    Auth::setUser($prevUser);
                } else {
                    Auth::forgetUser();   // el proceso de la cola no queda con el usuario de esta carga
                }
            }
        }
    }
}
