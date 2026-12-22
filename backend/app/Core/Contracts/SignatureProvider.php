<?php

namespace App\Core\Contracts;

use Illuminate\Http\Request;

/**
 * Firma de documentos (docs/01 §2.1 y docs/09 §5, módulo FIR). V1: firma electrónica simple con evidencias
 * (App\Modules\FIR\SimpleSignatureProvider). La firma digital con certificado (DA-04) será otra implementación.
 */
interface SignatureProvider
{
    /**
     * Firma en el acto del usuario autenticado (ya confirmó su identidad): deja la solicitud cumplida y la evidencia.
     *
     * @return array{0: string, 1: string} [signature_request_id, signature_id]
     */
    public function signNow(string $table, string $id, string $module, string $role, string $userId, string $method = 'pin'): array;

    /** Firma asistida de un trabajador en el equipo del supervisor (trazo y evidencia). Devuelve el id de la firma. */
    public function signAssisted(Request $request, string $table, string $subjectId, string $workerId, string $role): string;

    /** Firma asistida de un trabajador de contratista (su documento y su trazo; quien asiste es testigo). Devuelve el id de la firma. */
    public function signAssistedContractor(Request $request, string $table, string $subjectId, string $contractorWorkerId, string $role): string;

    /** Nombre del método (para la evidencia y la salud del sistema). */
    public function name(): string;
}
