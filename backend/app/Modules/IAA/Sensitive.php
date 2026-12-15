<?php

namespace App\Modules\IAA;

use App\Core\Http\ApiProblem;
use App\Core\Http\Middleware\SetTenantContext;
use App\Core\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;

/**
 * RN-IAA-03 y §9: si la entrada trae datos de salud (o es un archivo médico) la solicitud se rechaza y queda registrada como
 * ai_requests «rejected_sensitive», sin guardar el texto ni el archivo. El registro se escribe al cerrar la petición (la
 * respuesta es un error y su transacción se revierte).
 */
final class Sensitive
{
    /** RN-IAA-03: diagnósticos, enfermedades, embarazo y resultados de EMO (aptitud con restricciones, pruebas de laboratorio y funcionales). */
    public const PATTERN = '/\b(diagn[oó]stico|hipertensi[oó]n|diabetes|embarazo|gestante|VIH|c[aá]ncer|depresi[oó]n|ansiedad|tuberculosis|epilepsia|hepatitis|asma'
        .'|esquizofrenia|bipolar|apto con restricci[oó]n(es)?|no apto|audiometr[ií]a|espirometr[ií]a|colesterol|triglic[eé]ridos|glucosa|presi[oó]n arterial'
        .'|enfermedad cr[oó]nica|resultados? (del?|de la) (EMO|examen m[eé]dico))\b/iu';

    public static function has(string $text, ?string $pattern = null): bool
    {
        return (bool) preg_match($pattern ?? self::PATTERN, $text);
    }

    /** Registra la solicitud rechazada y corta con el mensaje de siempre. */
    public static function reject(string $feature, ?string $module, string $field, string $message, string $title = 'Revisa el texto', ?string $detail = null): never
    {
        $ctx = app()->bound(CompanyContext::class) ? app(CompanyContext::class) : null;
        $user = (string) auth()->id();
        if ($ctx?->companyId && $user !== '') {
            $company = $ctx->companyId;
            SetTenantContext::afterRequest(function () use ($company, $user, $feature, $module) {
                DB::insert(
                    "insert into ai_requests (company_id, user_id, feature, module_code, provider, model, prompt_template_code, prompt_version, input_redacted,
                        contains_medical_data, input_summary, status, error_code, completed_at, created_by, updated_by)
                     values (?, ?, ?, ?, 'escudosst_library', 'biblioteca', ?, '1', true, false, 'Solicitud rechazada: traía datos de salud (no se guardó el texto)',
                        'rejected_sensitive', 'sensitive_data', now(), ?, ?)",
                    [$company, $user, $feature, $module, $feature, $user, $user]);
            });
        }

        throw new ApiProblem(422, 'validation_failed', $title, $message, ['errors' => [$field => [$detail ?? $message]]]);
    }
}
