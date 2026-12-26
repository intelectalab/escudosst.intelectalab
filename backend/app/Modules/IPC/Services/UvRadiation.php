<?php

namespace App\Modules\IPC\Services;

use App\Core\Support\LegalParams;
use Illuminate\Support\Facades\DB;

/**
 * Radiación ultravioleta solar en el SG-SST (Ley 30102 y D.S. 003-2026-SA; ESC-IPC-06). El peligro es el del catálogo base; las
 * franjas, la rotación y la periodicidad de los exámenes salen de parámetros por confirmar (P-68 a P-72), nunca del código.
 */
final class UvRadiation
{
    public const HAZARD = 'PEL-PHY-05';

    public const ROTATION = 'ruv_rotation';

    public const TRAINING = 'Prevención del riesgo por radiación ultravioleta solar';

    private const EXAMS = ['ruv.dermatological_exam_months' => 'Evaluación dermatológica', 'ruv.ophthalmological_exam_months' => 'Evaluación oftalmológica'];

    public static function hazardId(): ?string
    {
        return DB::selectOne('select id from hazard_catalog where company_id is null and code = ? and deleted_at is null', [self::HAZARD])?->id;
    }

    /** Lo que le falta a una fila con este peligro para enviarse o aprobarse. @return list<string> */
    public static function issues(array $row): array
    {
        $controls = array_filter($row['controls'], fn ($c) => ! in_array($c['status'], ['cancelled', 'rejected'], true));
        $out = [];
        if (! $row['uv_exposure_level']) {
            $out[] = 'indica el nivel de exposición a la radiación solar UV (D.S. 003-2026-SA).';
        }
        if (! array_filter($controls, fn ($c) => $c['hierarchy'] !== 'ppe')) {
            $out[] = 'la radiación solar UV necesita al menos un control que no sea EPP (sombra, horario, rotación u otro).';
        }
        if (! array_filter($controls, fn ($c) => $c['hierarchy'] === 'ppe' && $c['ppe_item_id'])) {
            $out[] = 'enlaza el EPP contra la radiación solar (bloqueador, sombrero, ropa) con un control de EPP del catálogo.';
        }
        if (array_filter($controls, fn ($c) => ! $c['responsible_user_id'])) {
            $out[] = 'cada control de la radiación solar UV necesita un responsable.';
        }
        if (self::rotationRequired($row['uv_exposure_level']) && ! array_filter($controls, fn ($c) => $c['requirement_key'] === self::ROTATION)) {
            $out[] = 'la exposición alta exige la rotación periódica de los trabajadores: guarda otra vez la fila para recuperarla como control.';
        }

        return $out;
    }

    public static function rotationRequired(?string $level): bool
    {
        return $level === 'high' && LegalParams::flag('ruv.rotation_required_high_risk', true);
    }

    /** Con exposición alta la rotación aparece como control exigible; si el nivel baja, se retira la que nadie llegó a asignar. */
    public static function syncRotation(string $rowId): void
    {
        $r = DB::selectOne('select id, company_id, hazard_catalog_id, uv_exposure_level from iperc_rows where id = ? and deleted_at is null', [$rowId]);
        if (! $r) {
            return;
        }
        $user = (string) auth()->id();
        if (self::rotationRequired($r->uv_exposure_level) && $r->hazard_catalog_id === self::hazardId()) {
            DB::insert(
                "insert into iperc_controls (company_id, iperc_row_id, hierarchy, description, status, requirement_key, created_by, updated_by)
                 select ?, ?, 'administrative', 'Rotación periódica de los trabajadores expuestos a la radiación solar', 'proposed', ?, ?, ?
                  where not exists (select 1 from iperc_controls where iperc_row_id = ? and requirement_key = ? and deleted_at is null and status not in ('cancelled', 'rejected'))",
                [$r->company_id, $rowId, self::ROTATION, $user, $user, $rowId, self::ROTATION]);
        } else {
            DB::update("update iperc_controls set deleted_at = now(), updated_by = ? where iperc_row_id = ? and requirement_key = ? and responsible_user_id is null
                          and status = 'proposed' and deleted_at is null", [$user, $rowId, self::ROTATION]);
        }
    }

    /** Al aprobar: los puestos con exposición alta exigen la capacitación en su matriz (se crea una vez por empresa y se reutiliza). */
    public static function requireTraining(string $versionId): void
    {
        $rows = DB::select(
            "select distinct coalesce(r.position_id, m.position_id) as position_id, r.company_id from iperc_rows r join iperc_versions v on v.id = r.iperc_version_id
               join iperc_matrices m on m.id = v.iperc_matrix_id
              where v.id = ? and r.deleted_at is null and r.uv_exposure_level = 'high' and coalesce(r.position_id, m.position_id) is not null", [$versionId]);
        if (! $rows) {
            return;
        }
        $user = (string) auth()->id();
        $training = DB::selectOne("select id from trainings where title = ? and status <> 'cancelled' and deleted_at is null order by created_at limit 1", [self::TRAINING])?->id
            ?? DB::selectOne("insert into trainings (company_id, title, training_type, topic, description, is_legal_mandatory, modality, status, created_by, updated_by)
                              values (?, ?, 'legal_mandatory', 'Radiación solar', 'La exige el IPERC para los puestos con exposición alta (Ley 30102 y D.S. 003-2026-SA).', true, 'in_person', 'draft', ?, ?) returning id",
                [$rows[0]->company_id, self::TRAINING, $user, $user])->id;
        foreach ($rows as $r) {
            DB::insert("insert into position_training_requirements (company_id, position_id, training_id, requirement_level, is_active, status, source, effective_from, notes, created_by, updated_by)
                        select ?, ?, ?, 'mandatory', true, 'active', 'iperc', (now() at time zone 'America/Lima')::date, 'Del IPERC aprobado: exposición alta a radiación solar UV.', ?, ?
                         where not exists (select 1 from position_training_requirements where position_id = ? and training_id = ? and deleted_at is null)",
                [$r->company_id, $r->position_id, $training, $user, $user, $r->position_id, $training]);
        }
    }

    /** Puestos con este peligro en su IPERC vigente. @return array<string, true> */
    public static function exposedPositions(): array
    {
        $rows = DB::select(
            "select distinct coalesce(r.position_id, m.position_id) as id from iperc_rows r join iperc_versions v on v.id = r.iperc_version_id and v.status = 'current' and v.deleted_at is null
               join iperc_matrices m on m.id = v.iperc_matrix_id and m.current_version_id = v.id and m.deleted_at is null
              where r.deleted_at is null and r.hazard_catalog_id = ? and coalesce(r.position_id, m.position_id) is not null", [self::hazardId()]);

        return array_fill_keys(array_column($rows, 'id'), true);
    }

    /** Exámenes de la vigilancia médica de los expuestos; los meses quedan en null hasta que el médico ocupacional los defina. */
    public static function exams(): array
    {
        $out = [];
        foreach (self::EXAMS as $key => $name) {
            $months = (int) LegalParams::number($key, 0);
            $out[] = ['name' => $name, 'months' => $months > 0 ? $months : null, 'parameter' => $key];
        }

        return $out;
    }

    /** Franja restringida de la sede (la de la Sierra o la general). @return array{0: string, 1: string}|null */
    public static function band(?string $siteId): ?array
    {
        $region = $siteId ? DB::selectOne('select natural_region from sites where id = ?', [$siteId])?->natural_region : null;
        $v = $region === 'highlands' ? LegalParams::text('ruv.restricted_hours_highlands', '') : '';
        $v = $v !== '' ? $v : LegalParams::text('ruv.restricted_hours_default', '');

        return preg_match('/^(\d{2}:\d{2})\s*-\s*(\d{2}:\d{2})$/', $v, $m) ? [$m[1], $m[2]] : null;
    }
}
