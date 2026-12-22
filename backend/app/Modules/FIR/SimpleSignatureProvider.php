<?php

namespace App\Modules\FIR;

use App\Core\Contracts\SignatureProvider;
use Illuminate\Http\Request;

/**
 * Firma electrónica simple con evidencias (docs/09 §5, V1): la que usa EscudoSST hoy. Deja la solicitud, la firma y su
 * evidencia (método, hash del documento, IP, navegador y hora) en signature_requests y signatures.
 */
final class SimpleSignatureProvider implements SignatureProvider
{
    public function signNow(string $table, string $id, string $module, string $role, string $userId, string $method = 'pin'): array
    {
        return SignatureService::signNow($table, $id, $module, $role, $userId, $method);
    }

    public function signAssisted(Request $request, string $table, string $subjectId, string $workerId, string $role): string
    {
        return AssistedSignature::sign($request, $table, $subjectId, $workerId, $role);
    }

    public function signAssistedContractor(Request $request, string $table, string $subjectId, string $contractorWorkerId, string $role): string
    {
        return AssistedSignature::signContractor($request, $table, $subjectId, $contractorWorkerId, $role);
    }

    public function name(): string
    {
        return 'simple';
    }
}
