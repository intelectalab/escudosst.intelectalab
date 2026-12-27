<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * M-AUL (kit 1.10): cuenta de video y descarga por curso (RN-AUL-44, P-112), motivo de cada guardado rechazado de un paquete (ESC-AUL-30)
 * y valores generales de atribución de recomendaciones (P-106) y del aviso por rechazos.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private const PARAMS = [
        ['recommendation_attribution_days', '30', 'integer', 'días', 'P-106 · Días desde que se vio o se abrió una recomendación en que una matrícula o compra se le atribuye (valor interno)'],
        ['aul.video_download_allowed', 'false', 'boolean', null, 'P-112 · Permitir descargar el video del curso (valor interno)'],
        ['aul.scorm_rejected_alert_count', '5', 'integer', 'rechazos', 'Guardados rechazados de un paquete en un curso que generan un aviso (valor interno, por confirmar)'],
    ];

    public function up(): void
    {
        DB::statement('alter table courses add column if not exists media_connection_id uuid, add column if not exists video_download_allowed boolean');
        DB::statement('alter table courses drop constraint if exists fk_courses_media_connection_id');
        DB::statement('alter table courses add constraint fk_courses_media_connection_id foreign key (company_id, media_connection_id) references media_connections (company_id, id)');
        DB::statement('create index if not exists idx_courses_fk_media_connection_id on courses (company_id, media_connection_id)');
        DB::statement("comment on column courses.media_connection_id is 'cuenta de video para los videos nuevos del curso; NULL = la cuenta por defecto de la empresa'");
        DB::statement("comment on column courses.video_download_allowed is 'permite descargar sus videos; NULL = lo que diga la empresa'");
        DB::statement("alter table scorm_tracking add column if not exists rejected_reasons jsonb not null default '{}'::jsonb");
        DB::statement("comment on column scorm_tracking.rejected_reasons is 'guardados rechazados por motivo: expired, closed, replaced, locked, invalid'");
        foreach (self::PARAMS as [$key, $value, $type, $unit, $desc]) {
            DB::connection('platform')->insert(
                "insert into legal_parameters (company_id, key, value, value_type, unit, description, source, valid_from, to_confirm)
                 select null, ?, ?, ?, ?, ?, 'M-AUL', date '2012-04-25', true
                  where not exists (select 1 from legal_parameters where company_id is null and key = ?)",
                [$key, $value, $type, $unit, $desc, $key]);
        }
    }

    public function down(): void
    {
        DB::connection('platform')->delete('delete from legal_parameters where company_id is null and key = any(?::text[])', ['{'.implode(',', array_column(self::PARAMS, 0)).'}']);
        DB::statement('alter table scorm_tracking drop column if exists rejected_reasons');
        DB::statement('alter table courses drop column if exists media_connection_id, drop column if exists video_download_allowed');
    }
};
