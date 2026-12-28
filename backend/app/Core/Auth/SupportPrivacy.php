<?php

namespace App\Core\Auth;

/**
 * Qué no ve una sesión de soporte autorizada por la empresa (docs/05 §4.6: «Sin datos médicos, nunca»). Además de los módulos
 * médicos, no ve la salud de una persona concreta en otros módulos: las lesiones de los accidentados, las adecuaciones de
 * puesto de trabajadores vulnerables, las enfermedades ocupacionales y la aptitud. Lo demás del accidente (fecha, sede,
 * descripción, investigación y medidas) sí lo ve, para poder ayudar. No cambia lo que ve nadie de la empresa.
 */
final class SupportPrivacy
{
    /** Módulos cerrados a soporte. */
    public const MODULES = [...Permissions::MEDICAL_MODULES, 'VUL'];

    /** Tablas de otros módulos con la salud de una persona concreta. */
    public const TABLES = ['event_people', 'work_adjustments', 'vulnerability_records'];

    /** Registros obligatorios que muestran la aptitud o la enfermedad de cada persona. */
    public const REGISTERS = ['emo', 'occupational_diseases'];

    /** Campos de salud en tablas que soporte sí puede abrir. */
    private const FIELDS = ['sst_events' => ['disability_type', 'diagnosed_on'], 'contractor_workers' => ['emo_fitness', 'emo_valid_until']];

    public static function active(): bool
    {
        return Scope::current()['support'];
    }

    /** ¿El permiso abre una tabla con la salud de una persona? («acc.event_people.read»). */
    public static function blocks(string $permission): bool
    {
        return in_array(explode('.', $permission)[1] ?? '', self::TABLES, true);
    }

    /** Filas que no ve, para la consulta de una tabla. */
    public static function condition(string $table, string $alias): ?string
    {
        return $table === 'sst_events' && self::active() ? "{$alias}.event_type <> 'occupational_disease'" : null;
    }

    /** Campos que no ve de una tabla que sí abre (tampoco los filtra ni los busca). */
    public static function hiddenFields(string $table): array
    {
        return isset(self::FIELDS[$table]) && self::active() ? self::FIELDS[$table] : [];
    }

    /** Condición para la bitácora de la empresa: sin los cambios de los registros de salud. */
    public static function auditCondition(string $alias): ?string
    {
        return self::active() ? "coalesce({$alias}.module_code, '') not in ('".implode("','", self::MODULES)."') and {$alias}.entity_type not in ('".implode("','", self::TABLES)."')" : null;
    }

    /**
     * Quita las columnas que dicen quién se lesionó y cómo quedó de un registro obligatorio ya armado.
     *
     * @param  list<string>  $header
     * @param  list<list<mixed>>  $rows
     * @return list<list<mixed>>
     */
    public static function maskRegister(array $header, array $rows): array
    {
        if (! self::active()) {
            return $rows;
        }
        $cols = array_keys(array_filter($header, fn ($h) => str_starts_with((string) $h, 'Trabajador(es) afectado(s)') || $h === 'Personas involucradas'));
        foreach ($rows as &$r) {
            foreach ($cols as $c) {
                $r[$c] = 'No visible para soporte';
            }
        }

        return $rows;
    }
}
