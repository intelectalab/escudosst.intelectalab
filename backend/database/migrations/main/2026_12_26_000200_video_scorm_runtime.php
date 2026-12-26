<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * M-AUL (kit 1.10, DA-69 a DA-71): proveedor de video por empresa con sus claves cifradas, videos propios, seguimiento de los
 * paquetes SCORM por matrícula, minutos de video por plan y fecha de archivo de los foros, con sus permisos y parámetros.
 * Los valores «por_definir» no los inventa nadie: los escribe el Dueño en el panel (Proveedores y claves) o quedan apagados.
 * En una base nueva las tablas ya vienen de database/schema_main.sql: ahí solo se agregan permisos y parámetros.
 */
return new class extends Migration
{
    // Los disparadores de referencia se crean por la conexión de plataforma, que debe ver ya las tablas.
    public $withinTransaction = false;

    /** Permisos (sin «aul.») y los roles que los tienen. */
    private const GRANTS = [
        [['media_connections.create', 'media_connections.update', 'media_connections.delete', 'media_connections.verify'],
            ['account_admin', 'consultant', 'sst_manager']],
        [['media_connections.read'],
            ['account_admin', 'consultant', 'external_auditor', 'sst_manager', 'trainer']],
        [['media_assets.create', 'media_assets.update'],
            ['account_admin', 'consultant', 'hr', 'sst_manager', 'sst_supervisor', 'trainer']],
        [['media_assets.delete', 'scorm_tracking.delete'],
            ['account_admin', 'consultant', 'hr', 'sst_manager', 'sst_supervisor']],
        [['media_assets.read', 'scorm_tracking.read'],
            ['account_admin', 'area_lead', 'committee_member', 'consultant', 'contractor_admin', 'external_auditor', 'external_learner', 'hr', 'management', 'sst_manager', 'sst_supervisor', 'trainer', 'worker']],
        [['media_assets.export', 'scorm_tracking.export'],
            ['account_admin', 'area_lead', 'committee_member', 'consultant', 'contractor_admin', 'external_auditor', 'hr', 'management', 'sst_manager', 'sst_supervisor', 'trainer']],
        [['scorm_tracking.create', 'scorm_tracking.update'],
            ['account_admin', 'consultant', 'external_learner', 'hr', 'sst_manager', 'sst_supervisor', 'worker']],
    ];

    private const SPECIAL = ['media_connections.verify', 'media_assets.export', 'scorm_tracking.export'];

    private const ACTIONS = ['read' => 'Ver', 'create' => 'Crear', 'update' => 'Editar', 'delete' => 'Eliminar (lógico)', 'close' => 'Cerrar', 'approve' => 'Aprobar', 'export' => 'Exportar', 'verify' => 'Verificar'];

    private const PARAMS = [
        ['aul.video_provider_default', 'por_definir', 'text', null, 'P-108 · Proveedor de video que se propone a la empresa que aún no conectó el suyo (valor interno)'],
        ['aul.video_signed_token_ttl_seconds', '600', 'integer', 'segundos', 'P-109 · Vida del permiso para ver un video; vencido, el enlace deja de servir (valor interno)'],
        ['aul.video_upload_max_mb', 'por_definir', 'integer', 'MB', 'P-110 · Tamaño máximo de un video subido desde el aula (valor interno)'],
        ['aul.scorm_commit_token_ttl_minutes', '120', 'integer', 'minutos', 'P-116 · Vida del permiso con que un paquete guarda su avance (valor interno)'],
        ['aul.scorm_content_domain', 'por_definir', 'text', null, 'P-117 · Dominio aparte donde se abren los paquetes SCORM, sin las cookies del sistema (valor interno)'],
        ['aul.forum_retention_months', 'por_definir', 'integer', 'meses', 'P-126 · Meses que se conserva el texto de los mensajes de un foro archivado; vacío: no se quita nada (valor interno)'],
    ];

    public function up(): void
    {
        if (DB::selectOne("select to_regclass('public.media_connections') as t")->t === null) {
            DB::transaction(fn () => DB::unprepared(<<<'SQL'
CREATE TABLE IF NOT EXISTS media_connections (
  id uuid NOT NULL DEFAULT uuidv7(),
  company_id uuid NOT NULL,
  provider text NOT NULL CHECK (provider IN ('vimeo', 'bunny_stream', 'cloudflare_stream', 'mux', 's3_compatible')),
  name text NOT NULL,
  account_label text,
  api_base_url text,
  library_id text,
  credentials_secret_ref text NOT NULL,
  credentials_enc text,
  playback_hostname text,
  storage_bucket text,
  storage_region text,
  signed_playback_enabled boolean NOT NULL DEFAULT true,
  token_ttl_seconds integer NOT NULL DEFAULT 600,
  allowed_domains text,
  drm_enabled boolean NOT NULL DEFAULT false,
  captions_enabled boolean NOT NULL DEFAULT false,
  upload_max_mb integer,
  is_default boolean NOT NULL DEFAULT false,
  status text NOT NULL DEFAULT 'pending' CHECK (status IN ('pending', 'active', 'error', 'disabled')),
  last_tested_at timestamptz,
  last_error text,
  created_at timestamptz NOT NULL DEFAULT now(),
  created_by uuid,
  updated_at timestamptz NOT NULL DEFAULT now(),
  updated_by uuid,
  deleted_at timestamptz,
  PRIMARY KEY (id),
  CONSTRAINT uq_media_connections_company_id_id UNIQUE (company_id, id),
  CONSTRAINT ck_media_connections_1 CHECK (api_base_url IS NULL OR api_base_url ~ '^https://'),
  CONSTRAINT ck_media_connections_2 CHECK (credentials_secret_ref ~ '^[a-z][a-z0-9+.-]*://'),
  CONSTRAINT ck_media_connections_3 CHECK (token_ttl_seconds BETWEEN 60 AND 86400),
  CONSTRAINT ck_media_connections_4 CHECK (provider <> 's3_compatible' OR (storage_bucket IS NOT NULL AND (signed_playback_enabled OR playback_hostname IS NOT NULL))),
  CONSTRAINT ck_media_connections_5 CHECK (upload_max_mb IS NULL OR upload_max_mb > 0)
);
CREATE TABLE IF NOT EXISTS media_assets (
  id uuid NOT NULL DEFAULT uuidv7(),
  company_id uuid NOT NULL,
  media_connection_id uuid NOT NULL,
  provider text NOT NULL CHECK (provider IN ('vimeo', 'bunny_stream', 'cloudflare_stream', 'mux', 's3_compatible')),
  kind text NOT NULL DEFAULT 'video' CHECK (kind IN ('video', 'audio', 'caption')),
  title text NOT NULL,
  external_id text NOT NULL,
  playback_id text,
  duration_seconds integer,
  size_mb numeric(10,2),
  width integer,
  height integer,
  captions_language char(2),
  caption_file_id uuid,
  thumbnail_url text,
  uploaded_by uuid,
  processing_status text NOT NULL DEFAULT 'pending' CHECK (processing_status IN ('pending', 'uploading', 'processing', 'ready', 'error')),
  processing_error text,
  ready_at timestamptz,
  plays_count integer NOT NULL DEFAULT 0,
  delivered_minutes integer NOT NULL DEFAULT 0,
  last_played_at timestamptz,
  status text NOT NULL DEFAULT 'active' CHECK (status IN ('active', 'archived')),
  created_at timestamptz NOT NULL DEFAULT now(),
  created_by uuid,
  updated_at timestamptz NOT NULL DEFAULT now(),
  updated_by uuid,
  deleted_at timestamptz,
  PRIMARY KEY (id),
  CONSTRAINT uq_media_assets_company_id_id UNIQUE (company_id, id),
  CONSTRAINT ck_media_assets_1 CHECK (duration_seconds IS NULL OR duration_seconds > 0),
  CONSTRAINT ck_media_assets_2 CHECK (size_mb IS NULL OR size_mb > 0),
  CONSTRAINT ck_media_assets_3 CHECK (plays_count >= 0 AND delivered_minutes >= 0),
  CONSTRAINT ck_media_assets_4 CHECK (processing_status <> 'ready' OR ready_at IS NOT NULL),
  CONSTRAINT ck_media_assets_5 CHECK (processing_status <> 'error' OR processing_error IS NOT NULL)
);
CREATE TABLE IF NOT EXISTS scorm_tracking (
  id uuid NOT NULL DEFAULT uuidv7(),
  company_id uuid NOT NULL,
  enrollment_id uuid NOT NULL,
  lesson_id uuid NOT NULL,
  scorm_package_id uuid NOT NULL,
  sco_identifier text NOT NULL DEFAULT 'default',
  attempt_number integer NOT NULL DEFAULT 1,
  entry_mode text NOT NULL DEFAULT 'ab_initio' CHECK (entry_mode IN ('ab_initio', 'resume')),
  exit_mode text CHECK (exit_mode IN ('time_out', 'suspend', 'logout', 'normal')),
  lesson_status text CHECK (lesson_status IN ('passed', 'completed', 'failed', 'incomplete', 'browsed', 'not_attempted')),
  completion_status text CHECK (completion_status IN ('completed', 'incomplete', 'not_attempted', 'unknown')),
  success_status text CHECK (success_status IN ('passed', 'failed', 'unknown')),
  score_raw numeric(9,2),
  score_min numeric(9,2),
  score_max numeric(9,2),
  score_scaled numeric(5,4),
  progress_measure numeric(5,4),
  location text,
  suspend_data text,
  declared_total_time_seconds integer NOT NULL DEFAULT 0,
  declared_session_time_seconds integer NOT NULL DEFAULT 0,
  objectives jsonb,
  interactions jsonb,
  commits_count integer NOT NULL DEFAULT 0,
  rejected_commits_count integer NOT NULL DEFAULT 0,
  last_commit_at timestamptz,
  completed_at timestamptz,
  created_at timestamptz NOT NULL DEFAULT now(),
  created_by uuid,
  updated_at timestamptz NOT NULL DEFAULT now(),
  updated_by uuid,
  deleted_at timestamptz,
  PRIMARY KEY (id),
  CONSTRAINT uq_scorm_tracking_company_id_id UNIQUE (company_id, id),
  CONSTRAINT ck_scorm_tracking_1 CHECK (attempt_number > 0),
  CONSTRAINT ck_scorm_tracking_2 CHECK (score_scaled IS NULL OR score_scaled BETWEEN -1 AND 1),
  CONSTRAINT ck_scorm_tracking_3 CHECK (progress_measure IS NULL OR progress_measure BETWEEN 0 AND 1),
  CONSTRAINT ck_scorm_tracking_4 CHECK (declared_total_time_seconds >= 0 AND declared_session_time_seconds >= 0),
  CONSTRAINT ck_scorm_tracking_5 CHECK (commits_count >= 0 AND rejected_commits_count >= 0),
  CONSTRAINT ck_scorm_tracking_6 CHECK (length(coalesce(suspend_data, '')) <= 64000)
);
ALTER TABLE media_connections OWNER TO escudo_owner;
ALTER TABLE media_assets OWNER TO escudo_owner;
ALTER TABLE scorm_tracking OWNER TO escudo_owner;
CREATE UNIQUE INDEX IF NOT EXISTS uq_media_connections_1 ON media_connections (company_id, name) WHERE deleted_at IS NULL;
CREATE UNIQUE INDEX IF NOT EXISTS uq_media_connections_2 ON media_connections (company_id, is_default) WHERE (is_default) AND deleted_at IS NULL;
CREATE UNIQUE INDEX IF NOT EXISTS uq_media_assets_1 ON media_assets (company_id, media_connection_id, external_id) WHERE deleted_at IS NULL;
CREATE INDEX IF NOT EXISTS idx_media_assets_1 ON media_assets (company_id, processing_status);
CREATE UNIQUE INDEX IF NOT EXISTS uq_scorm_tracking_1 ON scorm_tracking (company_id, enrollment_id, lesson_id, sco_identifier, attempt_number) WHERE deleted_at IS NULL;
CREATE INDEX IF NOT EXISTS idx_scorm_tracking_1 ON scorm_tracking (company_id, enrollment_id);
CREATE INDEX IF NOT EXISTS idx_media_assets_fk_media_connection_id ON media_assets (company_id, media_connection_id);
CREATE INDEX IF NOT EXISTS idx_media_assets_fk_caption_file_id ON media_assets (company_id, caption_file_id);
CREATE INDEX IF NOT EXISTS idx_media_assets_fk_uploaded_by ON media_assets (uploaded_by);
CREATE INDEX IF NOT EXISTS idx_scorm_tracking_fk_lesson_id ON scorm_tracking (lesson_id);
CREATE INDEX IF NOT EXISTS idx_scorm_tracking_fk_scorm_package_id ON scorm_tracking (company_id, scorm_package_id);
ALTER TABLE media_connections ADD CONSTRAINT fk_media_connections_company_id FOREIGN KEY (company_id) REFERENCES companies (id);
ALTER TABLE media_connections ADD CONSTRAINT fk_media_connections_created_by FOREIGN KEY (created_by) REFERENCES users (id);
ALTER TABLE media_connections ADD CONSTRAINT fk_media_connections_updated_by FOREIGN KEY (updated_by) REFERENCES users (id);
ALTER TABLE media_assets ADD CONSTRAINT fk_media_assets_company_id FOREIGN KEY (company_id) REFERENCES companies (id);
ALTER TABLE media_assets ADD CONSTRAINT fk_media_assets_media_connection_id FOREIGN KEY (company_id, media_connection_id) REFERENCES media_connections (company_id, id);
ALTER TABLE media_assets ADD CONSTRAINT fk_media_assets_caption_file_id FOREIGN KEY (company_id, caption_file_id) REFERENCES files (company_id, id);
ALTER TABLE media_assets ADD CONSTRAINT fk_media_assets_uploaded_by FOREIGN KEY (uploaded_by) REFERENCES users (id);
ALTER TABLE media_assets ADD CONSTRAINT fk_media_assets_created_by FOREIGN KEY (created_by) REFERENCES users (id);
ALTER TABLE media_assets ADD CONSTRAINT fk_media_assets_updated_by FOREIGN KEY (updated_by) REFERENCES users (id);
ALTER TABLE scorm_tracking ADD CONSTRAINT fk_scorm_tracking_company_id FOREIGN KEY (company_id) REFERENCES companies (id);
ALTER TABLE scorm_tracking ADD CONSTRAINT fk_scorm_tracking_enrollment_id FOREIGN KEY (company_id, enrollment_id) REFERENCES course_enrollments (company_id, id);
ALTER TABLE scorm_tracking ADD CONSTRAINT fk_scorm_tracking_lesson_id FOREIGN KEY (lesson_id) REFERENCES course_lessons (id);
ALTER TABLE scorm_tracking ADD CONSTRAINT fk_scorm_tracking_scorm_package_id FOREIGN KEY (company_id, scorm_package_id) REFERENCES scorm_packages (company_id, id);
ALTER TABLE scorm_tracking ADD CONSTRAINT fk_scorm_tracking_created_by FOREIGN KEY (created_by) REFERENCES users (id);
ALTER TABLE scorm_tracking ADD CONSTRAINT fk_scorm_tracking_updated_by FOREIGN KEY (updated_by) REFERENCES users (id);
CREATE TRIGGER trg_media_connections_updated_at BEFORE UPDATE ON media_connections FOR EACH ROW EXECUTE FUNCTION trg_set_updated_at();
CREATE TRIGGER trg_media_assets_updated_at BEFORE UPDATE ON media_assets FOR EACH ROW EXECUTE FUNCTION trg_set_updated_at();
CREATE TRIGGER trg_scorm_tracking_updated_at BEFORE UPDATE ON scorm_tracking FOR EACH ROW EXECUTE FUNCTION trg_set_updated_at();
ALTER TABLE media_connections ENABLE ROW LEVEL SECURITY;
ALTER TABLE media_connections FORCE ROW LEVEL SECURITY;
CREATE POLICY rls_media_connections_company ON media_connections TO escudo_app USING (company_id = NULLIF(current_setting('app.company_id', true), '')::uuid) WITH CHECK (company_id = NULLIF(current_setting('app.company_id', true), '')::uuid);
GRANT SELECT, INSERT, UPDATE ON media_connections TO escudo_app;
ALTER TABLE media_assets ENABLE ROW LEVEL SECURITY;
ALTER TABLE media_assets FORCE ROW LEVEL SECURITY;
CREATE POLICY rls_media_assets_company ON media_assets TO escudo_app USING (company_id = NULLIF(current_setting('app.company_id', true), '')::uuid) WITH CHECK (company_id = NULLIF(current_setting('app.company_id', true), '')::uuid);
GRANT SELECT, INSERT, UPDATE ON media_assets TO escudo_app;
ALTER TABLE scorm_tracking ENABLE ROW LEVEL SECURITY;
ALTER TABLE scorm_tracking FORCE ROW LEVEL SECURITY;
CREATE POLICY rls_scorm_tracking_company ON scorm_tracking TO escudo_app USING (company_id = NULLIF(current_setting('app.company_id', true), '')::uuid) WITH CHECK (company_id = NULLIF(current_setting('app.company_id', true), '')::uuid);
GRANT SELECT, INSERT, UPDATE ON scorm_tracking TO escudo_app;
COMMENT ON TABLE media_connections IS '[AUL] Proveedor de video de la empresa (Vimeo, Bunny Stream, Cloudflare Stream, Mux o almacenamiento propio compatible con S3); credenciales solo como referencia al gestor de secretos';
COMMENT ON COLUMN media_connections.account_label IS 'cómo se identifica la cuenta ante el cliente (p. ej. «Vimeo de la empresa»)';
COMMENT ON COLUMN media_connections.library_id IS 'biblioteca de Bunny Stream, cuenta de Cloudflare Stream o entorno de Mux';
COMMENT ON COLUMN media_connections.credentials_secret_ref IS 'referencia a la clave del proveedor en el gestor de secretos (nunca el secreto en claro)';
COMMENT ON COLUMN media_connections.playback_hostname IS 'dominio de reproducción (pull zone de Bunny, dominio de Cloudflare Stream o dominio propio)';
COMMENT ON COLUMN media_connections.storage_bucket IS 'bucket del almacenamiento propio (s3_compatible)';
COMMENT ON COLUMN media_connections.signed_playback_enabled IS 'la reproducción se autoriza con token firmado de vida corta';
COMMENT ON COLUMN media_connections.allowed_domains IS 'dominios autorizados para incrustar, separados por coma (en marca blanca, el del cliente)';
COMMENT ON COLUMN media_connections.is_default IS 'proveedor con que se crean los videos nuevos de la empresa';
COMMENT ON TABLE media_assets IS '[AUL] Video de la empresa alojado en su proveedor: la base guarda el identificador, el estado del procesamiento y el consumo, nunca el archivo';
COMMENT ON COLUMN media_assets.provider IS 'proveedor con que se subió; no cambia si la empresa cambia su proveedor por defecto';
COMMENT ON COLUMN media_assets.external_id IS 'id del video en el proveedor o clave del objeto en el almacenamiento propio';
COMMENT ON COLUMN media_assets.playback_id IS 'identificador público de reproducción cuando el proveedor lo separa del id del activo';
COMMENT ON COLUMN media_assets.caption_file_id IS 'subtítulos propios cuando el proveedor no los aloja';
COMMENT ON COLUMN media_assets.delivered_minutes IS 'minutos entregados que reporta el proveedor, base del costo de video por empresa';
COMMENT ON TABLE scorm_tracking IS '[AUL] Estado de ejecución (CMI) de un SCO para una matrícula: lo que el paquete reporta por la API de SCORM';
COMMENT ON COLUMN scorm_tracking.sco_identifier IS 'identificador del SCO dentro del paquete (un paquete puede traer varios)';
COMMENT ON COLUMN scorm_tracking.lesson_status IS 'SCORM 1.2 (cmi.core.lesson_status)';
COMMENT ON COLUMN scorm_tracking.completion_status IS 'SCORM 2004';
COMMENT ON COLUMN scorm_tracking.success_status IS 'SCORM 2004';
COMMENT ON COLUMN scorm_tracking.score_scaled IS 'SCORM 2004: de -1 a 1';
COMMENT ON COLUMN scorm_tracking.location IS 'marcador para retomar (cmi.core.lesson_location o cmi.location)';
COMMENT ON COLUMN scorm_tracking.suspend_data IS 'estado interno del paquete (tope del estándar: 4 096 o 64 000 caracteres)';
COMMENT ON COLUMN scorm_tracking.declared_total_time_seconds IS 'tiempo que declara el paquete: referencial, no acredita horas por sí solo';
COMMENT ON COLUMN scorm_tracking.interactions IS 'respuestas que reporta el paquete, sin datos personales';
COMMENT ON COLUMN scorm_tracking.rejected_commits_count IS 'envíos rechazados por token vencido, matrícula cerrada o datos incoherentes';
COMMENT ON COLUMN media_connections.credentials_enc IS 'claves del proveedor cifradas por la aplicación con la llave de campos (FIELD_KEY); no salen en ninguna respuesta';
ALTER TABLE course_lessons ADD COLUMN IF NOT EXISTS media_asset_id uuid;
ALTER TABLE course_lessons DROP CONSTRAINT IF EXISTS ck_course_lessons_1;
ALTER TABLE course_lessons ADD CONSTRAINT ck_course_lessons_1 CHECK (lesson_type <> 'video' OR media_asset_id IS NOT NULL OR (video_provider IS NOT NULL AND video_external_id IS NOT NULL));
ALTER TABLE course_lessons ADD CONSTRAINT fk_course_lessons_media_asset_id FOREIGN KEY (company_id, media_asset_id) REFERENCES media_assets (company_id, id);
CREATE INDEX IF NOT EXISTS idx_course_lessons_fk_media_asset_id ON course_lessons (company_id, media_asset_id);
COMMENT ON COLUMN course_lessons.media_asset_id IS 'video propio de la empresa en su proveedor';
ALTER TABLE course_forums ADD COLUMN IF NOT EXISTS archived_at timestamptz;
COMMENT ON COLUMN course_forums.archived_at IS 'cuándo se archivó: desde aquí corre el plazo de conservación de sus mensajes';
ALTER TABLE forum_posts ADD COLUMN IF NOT EXISTS anonymized_at timestamptz;
COMMENT ON COLUMN forum_posts.anonymized_at IS 'cuándo se quitó el texto al vencer el plazo de conservación del foro';
ALTER TABLE plans ADD COLUMN IF NOT EXISTS video_minutes_month integer;
ALTER TABLE plans ADD CONSTRAINT ck_plans_video_minutes_month CHECK (video_minutes_month IS NULL OR video_minutes_month >= 0);
COMMENT ON COLUMN plans.video_minutes_month IS 'minutos de video vistos al mes que incluye el plan; vacío = no se avisa por consumo';
SQL));
        }
        $platform = DB::connection('platform');
        // trg_check_hybrid_ref solo la ejecutan la aplicación y la plataforma: el dueño de las tablas le presta el permiso de crear el disparador.
        if (! DB::selectOne("select 1 as ok from pg_trigger where tgname = 'trg_scorm_tracking_lesson_id_hybrid' and tgrelid = 'scorm_tracking'::regclass")) {
            DB::statement('grant trigger on scorm_tracking to escudo_platform');
            $platform->statement("create trigger trg_scorm_tracking_lesson_id_hybrid before insert or update of lesson_id on scorm_tracking for each row execute function trg_check_hybrid_ref('lesson_id', 'course_lessons')");
            DB::statement('revoke trigger on scorm_tracking from escudo_platform');
        }
        foreach (self::GRANTS as [$codes, $roles]) {
            foreach ($codes as $code) {
                [$resource, $action] = explode('.', $code);
                DB::statement(
                    "insert into permissions (code, module_code, resource, action, is_sensitive, is_special, description)
                     values (?, 'AUL', ?, ?, false, ?::boolean, ?) on conflict (code) do nothing",
                    ["aul.{$code}", $resource, $action, in_array($code, self::SPECIAL, true) ? 'true' : 'false', self::ACTIONS[$action]." · {$resource} (Aula virtual SST)"]);
                $platform->statement(
                    'insert into role_permissions (account_id, role_id, permission_id)
                     select null, r.id, p.id from roles r join permissions p on p.code = ?
                      where r.account_id is null and r.code = any(?::text[]) on conflict do nothing',
                    ["aul.{$code}", '{'.implode(',', $roles).'}']);
            }
        }
        foreach (self::PARAMS as [$key, $value, $type, $unit, $desc]) {
            $platform->insert(
                "insert into legal_parameters (company_id, key, value, value_type, unit, description, source, valid_from, to_confirm)
                 select null, ?, ?, ?, ?, ?, 'M-AUL', date '2012-04-25', true
                  where not exists (select 1 from legal_parameters where company_id is null and key = ?)",
                [$key, $value, $type, $unit, $desc, $key]);
        }
    }

    public function down(): void
    {
        // Los videos y el avance de los participantes no se borran al revertir. Solo se quitan permisos y parámetros.
        $codes = '{'.implode(',', array_map(fn ($c) => "aul.{$c}", array_merge(...array_column(self::GRANTS, 0)))).'}';
        $platform = DB::connection('platform');
        $platform->delete('delete from role_permissions where permission_id in (select id from permissions where code = any(?::text[]))', [$codes]);
        DB::delete('delete from permissions where code = any(?::text[])', [$codes]);
        $platform->delete('delete from legal_parameters where company_id is null and key = any(?::text[])', ['{'.implode(',', array_column(self::PARAMS, 0)).'}']);
    }
};
