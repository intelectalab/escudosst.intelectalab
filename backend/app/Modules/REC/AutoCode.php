<?php

namespace App\Modules\REC;

use App\Core\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;

/**
 * Código automático de los registros: si la empresa no escribe uno propio (en el formulario o en la plantilla de Excel),
 * el sistema pone el siguiente de su serie (SEDE-001, AREA-002…). Los módulos con correlativo por año (AC-2026-0001,
 * INS-2026-0001…) lo siguen generando en sus reglas.
 */
final class AutoCode
{
    /** Tabla → prefijo de la serie. */
    public const PREFIX = [
        'sites' => 'SEDE', 'areas' => 'AREA', 'positions' => 'PUESTO', 'work_shifts' => 'TURNO',
        'document_categories' => 'CAT', 'documents' => 'DOC', 'kpi_definitions' => 'IND', 'sst_objectives' => 'OBJ',
        'hazard_catalog' => 'PEL', 'risk_criteria' => 'CRIT', 'iperc_matrices' => 'IPERC', 'monitoring_points' => 'PM',
        'procedures' => 'PET', 'inspection_templates' => 'PLI', 'report_points' => 'PR', 'permit_types' => 'TP',
        'ppe_items' => 'EPP', 'emergency_equipment' => 'EQ', 'first_aid_kits' => 'BOT', 'certificate_templates' => 'CERT',
        'courses' => 'CUR', 'question_banks' => 'BP', 'grading_scales' => 'ESC', 'recommendation_rules' => 'RR',
        'credential_types' => 'TC', 'access_points' => 'PA', 'vendor_evaluation_templates' => 'PEV',
        'contractor_requirements' => 'REQ',
    ];

    /** Campo que el sistema completa en esta tabla, o null si no genera código. */
    public static function field(array $res): ?string
    {
        if (! isset(self::PREFIX[$res['table']])) {
            return null;
        }
        $name = $res['table'] === 'contractor_requirements' ? 'requirement_code' : 'code';
        $f = Registry::field($res, $name);

        return $f && empty($f['readonly']) ? $name : null;
    }

    /** Completa el código si no vino. El bloqueo dura hasta el fin de la transacción: dos altas a la vez no repiten número. */
    public static function fill(array $res, array $input): array
    {
        $field = self::field($res);
        $given = $field ? ($input[$field] ?? null) : null;
        if (! $field || (is_string($given) ? trim($given) !== '' : $given !== null)) {
            return $input;
        }
        $input[$field] = self::next($res['table'], $field);

        return $input;
    }

    private static function next(string $table, string $field): string
    {
        $prefix = self::PREFIX[$table];
        $company = app(CompanyContext::class)->companyId;
        DB::select('select pg_advisory_xact_lock(hashtext(?))', ["serie:{$company}:{$table}.{$field}"]);
        // También cuenta lo archivado: un código que ya se usó no se vuelve a dar a otro registro.
        $n = (int) DB::selectOne(
            "select coalesce(max(substring(\"{$field}\" from '^{$prefix}-([0-9]{1,8})\$')::int), 0) as n from \"{$table}\" where \"{$field}\" ~ '^{$prefix}-[0-9]{1,8}\$'"
        )->n;

        return sprintf('%s-%03d', $prefix, $n + 1);
    }
}
