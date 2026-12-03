<?php

namespace App\Modules\SUN;

use Illuminate\Support\Facades\DB;

/**
 * M-EQE RN-EQE-08: cada sede debe tener el número mínimo de extintores de su tipo de riesgo (configurado por la empresa en
 * extinguisher_minimums) y, si la sede fija uno propio (sites.min_extinguishers), el mayor de ambos. Cuentan los extintores
 * operativos de la sede. Lo usan el autodiagnóstico y el expediente SUNAFIL.
 */
final class ExtinguisherGap
{
    /** @return list<object{name: string, risk_type: ?string, required: int, have: int}> sedes activas con un mínimo configurado */
    public static function sites(): array
    {
        return DB::select(
            "select s.name, m.risk_type, greatest(coalesce(s.min_extinguishers, 0), coalesce(m.min_extinguishers, 0)) as required,
                    (select count(*) from emergency_equipment e where e.site_id = s.id and e.deleted_at is null and e.equipment_type = 'fire_extinguisher' and e.status = 'operational') as have
               from sites s left join extinguisher_minimums m on m.id = s.extinguisher_minimum_id and m.deleted_at is null
              where s.deleted_at is null and s.status = 'active' and (s.min_extinguishers is not null or m.id is not null)
              order by s.name");
    }

    /** @return list<object> sedes bajo su mínimo */
    public static function below(): array
    {
        return array_values(array_filter(self::sites(), fn ($s) => (int) $s->have < (int) $s->required));
    }

    public static function label(object $s): string
    {
        return "{$s->name} ({$s->have} de {$s->required}".($s->risk_type ? ", riesgo {$s->risk_type}" : '').')';
    }
}
