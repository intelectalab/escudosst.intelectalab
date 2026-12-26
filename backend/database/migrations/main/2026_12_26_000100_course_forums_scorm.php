<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * M-AUL (kit 1.10): foros del curso (foros, temas, mensajes, suscripciones y reportes) y biblioteca de paquetes SCORM, con los
 * tipos de lección «foro» y «scorm», sus permisos por rol y sus parámetros. Los reportes de mensajes son inalterables.
 * En una base nueva las tablas ya vienen de database/schema_main.sql: ahí solo se agregan permisos y parámetros.
 */
return new class extends Migration
{
    // Los disparadores de referencia se crean por la conexión de plataforma, que debe ver ya las tablas.
    public $withinTransaction = false;

    /** Permisos (sin «aul.») y los roles que los tienen. */
    private const GRANTS = [
        [['course_forums.close', 'course_forums.create', 'course_forums.update', 'forum_posts.delete', 'forum_threads.close', 'scorm_packages.create', 'scorm_packages.update', 'scorm_packages.verify'],
            ['account_admin', 'consultant', 'hr', 'sst_manager', 'sst_supervisor', 'trainer']],
        [['course_forums.delete', 'forum_subscriptions.delete', 'forum_threads.delete', 'scorm_packages.delete'],
            ['account_admin', 'consultant', 'hr', 'sst_manager', 'sst_supervisor']],
        [['course_forums.read', 'forum_posts.read', 'forum_subscriptions.read', 'forum_threads.read', 'scorm_packages.read'],
            ['account_admin', 'area_lead', 'committee_member', 'consultant', 'contractor_admin', 'external_auditor', 'external_learner', 'hr', 'management', 'sst_manager', 'sst_supervisor', 'trainer', 'worker']],
        [['forum_posts.approve'],
            ['account_admin', 'sst_manager', 'trainer']],
        [['forum_posts.create', 'forum_posts.update', 'forum_subscriptions.create', 'forum_subscriptions.update', 'forum_threads.create'],
            ['account_admin', 'consultant', 'external_learner', 'hr', 'sst_manager', 'sst_supervisor', 'trainer', 'worker']],
        [['forum_posts.export'],
            ['account_admin', 'area_lead', 'committee_member', 'consultant', 'contractor_admin', 'external_auditor', 'hr', 'management', 'sst_manager', 'sst_supervisor', 'trainer']],
        [['forum_reports.create'],
            ['account_admin', 'consultant', 'external_learner', 'hr', 'sst_manager', 'sst_supervisor', 'worker']],
        [['forum_reports.read'],
            ['account_admin', 'area_lead', 'committee_member', 'consultant', 'contractor_admin', 'external_auditor', 'hr', 'management', 'sst_manager', 'sst_supervisor', 'trainer', 'worker']],
        [['forum_threads.update'],
            ['account_admin', 'consultant', 'hr', 'sst_manager', 'sst_supervisor', 'trainer', 'worker']],
    ];

    private const SPECIAL = ['course_forums.close', 'forum_posts.approve', 'forum_posts.export', 'forum_threads.close', 'scorm_packages.verify'];

    private const ACTIONS = ['read' => 'Ver', 'create' => 'Crear', 'update' => 'Editar', 'delete' => 'Eliminar (lógico)', 'close' => 'Cerrar', 'approve' => 'Aprobar', 'export' => 'Exportar', 'verify' => 'Verificar'];

    private const PARAMS = [
        ['aul.forum_default_on_new_course', 'false', 'boolean', null, 'P-120 · Crear un foro de consultas en cada curso nuevo del aula virtual (valor interno)'],
        ['aul.forum_moderation_default', 'after', 'text', null, 'P-121 · Moderación con la que nace un foro: before (antes de publicar), after (después) o none (valor interno)'],
        ['aul.forum_answer_sla_hours', '48', 'integer', 'horas', 'P-122 · Horas para responder una consulta del foro (valor interno)'],
        ['aul.forum_edit_window_minutes', '15', 'integer', 'minutos', 'P-123 · Minutos para editar el propio mensaje del foro; después queda fijo (valor interno)'],
        ['aul.forum_attachment_max_mb', 'por_definir', 'integer', 'MB', 'P-124 · Tamaño máximo del adjunto de un mensaje del foro (valor interno)'],
        ['aul.forum_reports_to_hide', '3', 'integer', 'reportes', 'P-125 · Reportes de distintas personas que ocultan un mensaje del foro hasta moderarlo (valor interno)'],
        ['aul.forum_daily_digest_hour', '8', 'integer', 'hora', 'P-127 · Hora de Lima del resumen diario de los foros (valor interno)'],
        ['aul.scorm_package_max_mb', 'por_definir', 'integer', 'MB', 'P-113 · Tamaño máximo de un paquete SCORM (valor interno)'],
        ['aul.scorm_completion_source_default', 'both', 'text', null, 'P-114 · Qué da por hecha una lección SCORM: package, activity_time o both (valor interno)'],
    ];

    public function up(): void
    {
        if (DB::selectOne("select to_regclass('public.course_forums') as t")->t === null) {
            DB::transaction(fn () => DB::unprepared(<<<'SQL'
CREATE TABLE IF NOT EXISTS course_forums (
  id uuid NOT NULL DEFAULT uuidv7(),
  company_id uuid NOT NULL,
  course_id uuid NOT NULL,
  lesson_id uuid,
  code text NOT NULL,
  title text NOT NULL,
  description text,
  forum_type text NOT NULL DEFAULT 'questions' CHECK (forum_type IN ('questions', 'general', 'announcements', 'activity')),
  who_can_post text NOT NULL DEFAULT 'all' CHECK (who_can_post IN ('all', 'trainers_only')),
  moderation text NOT NULL DEFAULT 'after' CHECK (moderation IN ('none', 'after', 'before')),
  allow_attachments boolean NOT NULL DEFAULT true,
  allow_replies boolean NOT NULL DEFAULT true,
  subscribed_by_default boolean NOT NULL DEFAULT true,
  counts_for_completion boolean NOT NULL DEFAULT false,
  min_posts_for_completion integer,
  min_replies_for_completion integer,
  answer_sla_hours integer,
  opens_at timestamptz,
  closes_at timestamptz,
  threads_count integer NOT NULL DEFAULT 0,
  posts_count integer NOT NULL DEFAULT 0,
  last_post_at timestamptz,
  status text NOT NULL DEFAULT 'open' CHECK (status IN ('draft', 'open', 'closed', 'archived')),
  created_at timestamptz NOT NULL DEFAULT now(),
  created_by uuid,
  updated_at timestamptz NOT NULL DEFAULT now(),
  updated_by uuid,
  deleted_at timestamptz,
  PRIMARY KEY (id),
  CONSTRAINT uq_course_forums_company_id_id UNIQUE (company_id, id),
  CONSTRAINT ck_course_forums_1 CHECK (min_posts_for_completion IS NULL OR min_posts_for_completion > 0),
  CONSTRAINT ck_course_forums_2 CHECK (min_replies_for_completion IS NULL OR min_replies_for_completion > 0),
  CONSTRAINT ck_course_forums_3 CHECK (counts_for_completion = false OR min_posts_for_completion IS NOT NULL),
  CONSTRAINT ck_course_forums_4 CHECK (answer_sla_hours IS NULL OR answer_sla_hours > 0),
  CONSTRAINT ck_course_forums_5 CHECK (closes_at IS NULL OR opens_at IS NULL OR closes_at > opens_at),
  CONSTRAINT ck_course_forums_6 CHECK (threads_count >= 0 AND posts_count >= 0)
);
CREATE TABLE IF NOT EXISTS forum_threads (
  id uuid NOT NULL DEFAULT uuidv7(),
  company_id uuid NOT NULL,
  forum_id uuid NOT NULL,
  thread_number integer NOT NULL,
  title text NOT NULL,
  author_user_id uuid NOT NULL,
  author_enrollment_id uuid,
  is_pinned boolean NOT NULL DEFAULT false,
  is_locked boolean NOT NULL DEFAULT false,
  posts_count integer NOT NULL DEFAULT 0,
  views_count integer NOT NULL DEFAULT 0,
  last_post_at timestamptz,
  last_post_user_id uuid,
  first_answer_at timestamptz,
  moderation_status text NOT NULL DEFAULT 'published' CHECK (moderation_status IN ('published', 'pending', 'hidden', 'rejected')),
  status text NOT NULL DEFAULT 'open' CHECK (status IN ('open', 'closed')),
  created_at timestamptz NOT NULL DEFAULT now(),
  created_by uuid,
  updated_at timestamptz NOT NULL DEFAULT now(),
  updated_by uuid,
  deleted_at timestamptz,
  PRIMARY KEY (id),
  CONSTRAINT uq_forum_threads_company_id_id UNIQUE (company_id, id),
  CONSTRAINT ck_forum_threads_1 CHECK (posts_count >= 0 AND views_count >= 0)
);
CREATE TABLE IF NOT EXISTS forum_posts (
  id uuid NOT NULL DEFAULT uuidv7(),
  company_id uuid NOT NULL,
  thread_id uuid NOT NULL,
  forum_id uuid NOT NULL,
  parent_post_id uuid,
  author_user_id uuid NOT NULL,
  author_kind text NOT NULL DEFAULT 'worker' CHECK (author_kind IN ('worker', 'contractor_worker', 'external_learner', 'trainer', 'sst_manager', 'other')),
  body text NOT NULL,
  attachment_file_id uuid,
  is_trainer_answer boolean NOT NULL DEFAULT false,
  marked_as_answer_at timestamptz,
  marked_as_answer_by uuid,
  edited_at timestamptz,
  edit_count integer NOT NULL DEFAULT 0,
  original_body text,
  moderation_status text NOT NULL DEFAULT 'published' CHECK (moderation_status IN ('published', 'pending', 'hidden', 'rejected')),
  moderated_by uuid,
  moderated_at timestamptz,
  moderation_reason text,
  reports_count integer NOT NULL DEFAULT 0,
  created_at timestamptz NOT NULL DEFAULT now(),
  created_by uuid,
  updated_at timestamptz NOT NULL DEFAULT now(),
  updated_by uuid,
  deleted_at timestamptz,
  PRIMARY KEY (id),
  CONSTRAINT uq_forum_posts_company_id_id UNIQUE (company_id, id),
  CONSTRAINT ck_forum_posts_1 CHECK (edit_count >= 0 AND reports_count >= 0),
  CONSTRAINT ck_forum_posts_2 CHECK (moderation_status NOT IN ('hidden', 'rejected') OR (moderated_by IS NOT NULL AND moderated_at IS NOT NULL AND moderation_reason IS NOT NULL)),
  CONSTRAINT ck_forum_posts_3 CHECK (marked_as_answer_at IS NULL OR marked_as_answer_by IS NOT NULL),
  CONSTRAINT ck_forum_posts_4 CHECK (edit_count = 0 OR (edited_at IS NOT NULL AND original_body IS NOT NULL))
);
CREATE TABLE IF NOT EXISTS forum_subscriptions (
  id uuid NOT NULL DEFAULT uuidv7(),
  company_id uuid NOT NULL,
  forum_id uuid NOT NULL,
  thread_id uuid,
  user_id uuid NOT NULL,
  scope text NOT NULL DEFAULT 'forum' CHECK (scope IN ('forum', 'thread')),
  frequency text NOT NULL DEFAULT 'instant' CHECK (frequency IN ('instant', 'daily', 'none')),
  muted boolean NOT NULL DEFAULT false,
  last_notified_at timestamptz,
  created_at timestamptz NOT NULL DEFAULT now(),
  created_by uuid,
  updated_at timestamptz NOT NULL DEFAULT now(),
  updated_by uuid,
  deleted_at timestamptz,
  PRIMARY KEY (id),
  CONSTRAINT uq_forum_subscriptions_company_id_id UNIQUE (company_id, id),
  CONSTRAINT ck_forum_subscriptions_1 CHECK (scope <> 'thread' OR thread_id IS NOT NULL),
  CONSTRAINT ck_forum_subscriptions_2 CHECK (scope <> 'forum' OR thread_id IS NULL)
);
CREATE TABLE IF NOT EXISTS forum_reports (
  id uuid NOT NULL DEFAULT uuidv7(),
  company_id uuid NOT NULL,
  post_id uuid NOT NULL,
  thread_id uuid NOT NULL,
  reported_by uuid NOT NULL,
  reason text NOT NULL CHECK (reason IN ('offensive', 'personal_data', 'off_topic', 'spam', 'other')),
  detail text,
  reported_at timestamptz NOT NULL DEFAULT now(),
  created_at timestamptz NOT NULL DEFAULT now(),
  created_by uuid,
  PRIMARY KEY (id),
  CONSTRAINT uq_forum_reports_company_id_id UNIQUE (company_id, id)
);
CREATE TABLE IF NOT EXISTS scorm_packages (
  id uuid NOT NULL DEFAULT uuidv7(),
  company_id uuid NOT NULL,
  title text NOT NULL,
  standard text NOT NULL CHECK (standard IN ('scorm_12', 'scorm_2004', 'aicc', 'cmi5', 'xapi')),
  scorm_edition text CHECK (scorm_edition IN ('2nd', '3rd', '4th')),
  package_file_id uuid NOT NULL,
  package_hash text NOT NULL,
  extracted_prefix text,
  manifest_identifier text,
  entry_href text,
  sco_count integer NOT NULL DEFAULT 1,
  mastery_score numeric(6,2),
  max_time_allowed_seconds integer,
  size_mb numeric(10,2),
  package_version integer NOT NULL DEFAULT 1,
  replaces_package_id uuid,
  uploaded_by uuid,
  validated_at timestamptz,
  validation_report jsonb,
  status text NOT NULL DEFAULT 'uploaded' CHECK (status IN ('uploaded', 'validating', 'ready', 'error', 'archived')),
  created_at timestamptz NOT NULL DEFAULT now(),
  created_by uuid,
  updated_at timestamptz NOT NULL DEFAULT now(),
  updated_by uuid,
  deleted_at timestamptz,
  PRIMARY KEY (id),
  CONSTRAINT uq_scorm_packages_company_id_id UNIQUE (company_id, id),
  CONSTRAINT ck_scorm_packages_1 CHECK (sco_count > 0),
  CONSTRAINT ck_scorm_packages_2 CHECK (package_version > 0),
  CONSTRAINT ck_scorm_packages_3 CHECK (size_mb IS NULL OR size_mb > 0),
  CONSTRAINT ck_scorm_packages_4 CHECK (max_time_allowed_seconds IS NULL OR max_time_allowed_seconds > 0),
  CONSTRAINT ck_scorm_packages_5 CHECK (standard <> 'scorm_2004' OR scorm_edition IS NOT NULL),
  CONSTRAINT ck_scorm_packages_6 CHECK (status <> 'ready' OR (entry_href IS NOT NULL AND validated_at IS NOT NULL))
);
ALTER TABLE course_forums OWNER TO escudo_owner;
ALTER TABLE forum_threads OWNER TO escudo_owner;
ALTER TABLE forum_posts OWNER TO escudo_owner;
ALTER TABLE forum_subscriptions OWNER TO escudo_owner;
ALTER TABLE forum_reports OWNER TO escudo_owner;
ALTER TABLE scorm_packages OWNER TO escudo_owner;
CREATE UNIQUE INDEX IF NOT EXISTS uq_scorm_packages_1 ON scorm_packages (company_id, package_hash, package_version) WHERE deleted_at IS NULL;
CREATE INDEX IF NOT EXISTS idx_scorm_packages_1 ON scorm_packages (company_id, status);
CREATE UNIQUE INDEX IF NOT EXISTS uq_course_forums_1 ON course_forums (company_id, course_id, code) WHERE deleted_at IS NULL;
CREATE INDEX IF NOT EXISTS idx_course_forums_1 ON course_forums (company_id, course_id, status);
CREATE UNIQUE INDEX IF NOT EXISTS uq_forum_threads_1 ON forum_threads (company_id, forum_id, thread_number) WHERE deleted_at IS NULL;
CREATE INDEX IF NOT EXISTS idx_forum_threads_1 ON forum_threads (company_id, forum_id, last_post_at);
CREATE INDEX IF NOT EXISTS idx_forum_posts_1 ON forum_posts (company_id, thread_id, created_at);
CREATE INDEX IF NOT EXISTS idx_forum_posts_2 ON forum_posts (company_id, moderation_status);
CREATE UNIQUE INDEX IF NOT EXISTS uq_forum_subscriptions_1 ON forum_subscriptions (company_id, user_id, forum_id, thread_id) NULLS NOT DISTINCT WHERE deleted_at IS NULL;
CREATE UNIQUE INDEX IF NOT EXISTS uq_forum_reports_1 ON forum_reports (company_id, post_id, reported_by);
CREATE INDEX IF NOT EXISTS idx_forum_reports_1 ON forum_reports (company_id, post_id);
CREATE INDEX IF NOT EXISTS idx_scorm_packages_fk_package_file_id ON scorm_packages (company_id, package_file_id);
CREATE INDEX IF NOT EXISTS idx_scorm_packages_fk_replaces_package_id ON scorm_packages (company_id, replaces_package_id);
CREATE INDEX IF NOT EXISTS idx_scorm_packages_fk_uploaded_by ON scorm_packages (uploaded_by);
CREATE INDEX IF NOT EXISTS idx_course_forums_fk_course_id ON course_forums (course_id);
CREATE INDEX IF NOT EXISTS idx_course_forums_fk_lesson_id ON course_forums (lesson_id);
CREATE INDEX IF NOT EXISTS idx_forum_threads_fk_forum_id ON forum_threads (company_id, forum_id);
CREATE INDEX IF NOT EXISTS idx_forum_threads_fk_author_user_id ON forum_threads (author_user_id);
CREATE INDEX IF NOT EXISTS idx_forum_threads_fk_author_enrollment_id ON forum_threads (company_id, author_enrollment_id);
CREATE INDEX IF NOT EXISTS idx_forum_threads_fk_last_post_user_id ON forum_threads (last_post_user_id);
CREATE INDEX IF NOT EXISTS idx_forum_posts_fk_thread_id ON forum_posts (company_id, thread_id);
CREATE INDEX IF NOT EXISTS idx_forum_posts_fk_forum_id ON forum_posts (company_id, forum_id);
CREATE INDEX IF NOT EXISTS idx_forum_posts_fk_parent_post_id ON forum_posts (company_id, parent_post_id);
CREATE INDEX IF NOT EXISTS idx_forum_posts_fk_author_user_id ON forum_posts (author_user_id);
CREATE INDEX IF NOT EXISTS idx_forum_posts_fk_attachment_file_id ON forum_posts (company_id, attachment_file_id);
CREATE INDEX IF NOT EXISTS idx_forum_posts_fk_marked_as_answer_by ON forum_posts (marked_as_answer_by);
CREATE INDEX IF NOT EXISTS idx_forum_posts_fk_moderated_by ON forum_posts (moderated_by);
CREATE INDEX IF NOT EXISTS idx_forum_subscriptions_fk_forum_id ON forum_subscriptions (company_id, forum_id);
CREATE INDEX IF NOT EXISTS idx_forum_subscriptions_fk_thread_id ON forum_subscriptions (company_id, thread_id);
CREATE INDEX IF NOT EXISTS idx_forum_subscriptions_fk_user_id ON forum_subscriptions (user_id);
CREATE INDEX IF NOT EXISTS idx_forum_reports_fk_thread_id ON forum_reports (company_id, thread_id);
CREATE INDEX IF NOT EXISTS idx_forum_reports_fk_reported_by ON forum_reports (reported_by);
ALTER TABLE scorm_packages ADD CONSTRAINT fk_scorm_packages_company_id FOREIGN KEY (company_id) REFERENCES companies (id);
ALTER TABLE scorm_packages ADD CONSTRAINT fk_scorm_packages_package_file_id FOREIGN KEY (company_id, package_file_id) REFERENCES files (company_id, id);
ALTER TABLE scorm_packages ADD CONSTRAINT fk_scorm_packages_replaces_package_id FOREIGN KEY (company_id, replaces_package_id) REFERENCES scorm_packages (company_id, id);
ALTER TABLE scorm_packages ADD CONSTRAINT fk_scorm_packages_uploaded_by FOREIGN KEY (uploaded_by) REFERENCES users (id);
ALTER TABLE scorm_packages ADD CONSTRAINT fk_scorm_packages_created_by FOREIGN KEY (created_by) REFERENCES users (id);
ALTER TABLE scorm_packages ADD CONSTRAINT fk_scorm_packages_updated_by FOREIGN KEY (updated_by) REFERENCES users (id);
ALTER TABLE course_forums ADD CONSTRAINT fk_course_forums_company_id FOREIGN KEY (company_id) REFERENCES companies (id);
ALTER TABLE course_forums ADD CONSTRAINT fk_course_forums_course_id FOREIGN KEY (course_id) REFERENCES courses (id) ON DELETE CASCADE;
ALTER TABLE course_forums ADD CONSTRAINT fk_course_forums_lesson_id FOREIGN KEY (lesson_id) REFERENCES course_lessons (id);
ALTER TABLE course_forums ADD CONSTRAINT fk_course_forums_created_by FOREIGN KEY (created_by) REFERENCES users (id);
ALTER TABLE course_forums ADD CONSTRAINT fk_course_forums_updated_by FOREIGN KEY (updated_by) REFERENCES users (id);
ALTER TABLE forum_threads ADD CONSTRAINT fk_forum_threads_company_id FOREIGN KEY (company_id) REFERENCES companies (id);
ALTER TABLE forum_threads ADD CONSTRAINT fk_forum_threads_forum_id FOREIGN KEY (company_id, forum_id) REFERENCES course_forums (company_id, id) ON DELETE CASCADE;
ALTER TABLE forum_threads ADD CONSTRAINT fk_forum_threads_author_user_id FOREIGN KEY (author_user_id) REFERENCES users (id);
ALTER TABLE forum_threads ADD CONSTRAINT fk_forum_threads_author_enrollment_id FOREIGN KEY (company_id, author_enrollment_id) REFERENCES course_enrollments (company_id, id);
ALTER TABLE forum_threads ADD CONSTRAINT fk_forum_threads_last_post_user_id FOREIGN KEY (last_post_user_id) REFERENCES users (id);
ALTER TABLE forum_threads ADD CONSTRAINT fk_forum_threads_created_by FOREIGN KEY (created_by) REFERENCES users (id);
ALTER TABLE forum_threads ADD CONSTRAINT fk_forum_threads_updated_by FOREIGN KEY (updated_by) REFERENCES users (id);
ALTER TABLE forum_posts ADD CONSTRAINT fk_forum_posts_company_id FOREIGN KEY (company_id) REFERENCES companies (id);
ALTER TABLE forum_posts ADD CONSTRAINT fk_forum_posts_thread_id FOREIGN KEY (company_id, thread_id) REFERENCES forum_threads (company_id, id) ON DELETE CASCADE;
ALTER TABLE forum_posts ADD CONSTRAINT fk_forum_posts_forum_id FOREIGN KEY (company_id, forum_id) REFERENCES course_forums (company_id, id);
ALTER TABLE forum_posts ADD CONSTRAINT fk_forum_posts_parent_post_id FOREIGN KEY (company_id, parent_post_id) REFERENCES forum_posts (company_id, id);
ALTER TABLE forum_posts ADD CONSTRAINT fk_forum_posts_author_user_id FOREIGN KEY (author_user_id) REFERENCES users (id);
ALTER TABLE forum_posts ADD CONSTRAINT fk_forum_posts_attachment_file_id FOREIGN KEY (company_id, attachment_file_id) REFERENCES files (company_id, id);
ALTER TABLE forum_posts ADD CONSTRAINT fk_forum_posts_marked_as_answer_by FOREIGN KEY (marked_as_answer_by) REFERENCES users (id);
ALTER TABLE forum_posts ADD CONSTRAINT fk_forum_posts_moderated_by FOREIGN KEY (moderated_by) REFERENCES users (id);
ALTER TABLE forum_posts ADD CONSTRAINT fk_forum_posts_created_by FOREIGN KEY (created_by) REFERENCES users (id);
ALTER TABLE forum_posts ADD CONSTRAINT fk_forum_posts_updated_by FOREIGN KEY (updated_by) REFERENCES users (id);
ALTER TABLE forum_subscriptions ADD CONSTRAINT fk_forum_subscriptions_company_id FOREIGN KEY (company_id) REFERENCES companies (id);
ALTER TABLE forum_subscriptions ADD CONSTRAINT fk_forum_subscriptions_forum_id FOREIGN KEY (company_id, forum_id) REFERENCES course_forums (company_id, id) ON DELETE CASCADE;
ALTER TABLE forum_subscriptions ADD CONSTRAINT fk_forum_subscriptions_thread_id FOREIGN KEY (company_id, thread_id) REFERENCES forum_threads (company_id, id);
ALTER TABLE forum_subscriptions ADD CONSTRAINT fk_forum_subscriptions_user_id FOREIGN KEY (user_id) REFERENCES users (id);
ALTER TABLE forum_subscriptions ADD CONSTRAINT fk_forum_subscriptions_created_by FOREIGN KEY (created_by) REFERENCES users (id);
ALTER TABLE forum_subscriptions ADD CONSTRAINT fk_forum_subscriptions_updated_by FOREIGN KEY (updated_by) REFERENCES users (id);
ALTER TABLE forum_reports ADD CONSTRAINT fk_forum_reports_company_id FOREIGN KEY (company_id) REFERENCES companies (id);
ALTER TABLE forum_reports ADD CONSTRAINT fk_forum_reports_post_id FOREIGN KEY (company_id, post_id) REFERENCES forum_posts (company_id, id);
ALTER TABLE forum_reports ADD CONSTRAINT fk_forum_reports_thread_id FOREIGN KEY (company_id, thread_id) REFERENCES forum_threads (company_id, id);
ALTER TABLE forum_reports ADD CONSTRAINT fk_forum_reports_reported_by FOREIGN KEY (reported_by) REFERENCES users (id);
ALTER TABLE forum_reports ADD CONSTRAINT fk_forum_reports_created_by FOREIGN KEY (created_by) REFERENCES users (id);
CREATE TRIGGER trg_scorm_packages_updated_at BEFORE UPDATE ON scorm_packages FOR EACH ROW EXECUTE FUNCTION trg_set_updated_at();
CREATE TRIGGER trg_course_forums_updated_at BEFORE UPDATE ON course_forums FOR EACH ROW EXECUTE FUNCTION trg_set_updated_at();
CREATE TRIGGER trg_forum_threads_updated_at BEFORE UPDATE ON forum_threads FOR EACH ROW EXECUTE FUNCTION trg_set_updated_at();
CREATE TRIGGER trg_forum_posts_updated_at BEFORE UPDATE ON forum_posts FOR EACH ROW EXECUTE FUNCTION trg_set_updated_at();
CREATE TRIGGER trg_forum_subscriptions_updated_at BEFORE UPDATE ON forum_subscriptions FOR EACH ROW EXECUTE FUNCTION trg_set_updated_at();
CREATE TRIGGER trg_forum_reports_immutable BEFORE UPDATE OR DELETE ON forum_reports FOR EACH STATEMENT EXECUTE FUNCTION trg_forbid_mutation();
CREATE TRIGGER trg_forum_reports_no_truncate BEFORE TRUNCATE ON forum_reports FOR EACH STATEMENT EXECUTE FUNCTION trg_forbid_mutation();
ALTER TABLE scorm_packages ENABLE ROW LEVEL SECURITY;
ALTER TABLE scorm_packages FORCE ROW LEVEL SECURITY;
CREATE POLICY rls_scorm_packages_company ON scorm_packages TO escudo_app USING (company_id = NULLIF(current_setting('app.company_id', true), '')::uuid) WITH CHECK (company_id = NULLIF(current_setting('app.company_id', true), '')::uuid);
GRANT SELECT, INSERT, UPDATE ON scorm_packages TO escudo_app;
ALTER TABLE course_forums ENABLE ROW LEVEL SECURITY;
ALTER TABLE course_forums FORCE ROW LEVEL SECURITY;
CREATE POLICY rls_course_forums_company ON course_forums TO escudo_app USING (company_id = NULLIF(current_setting('app.company_id', true), '')::uuid) WITH CHECK (company_id = NULLIF(current_setting('app.company_id', true), '')::uuid);
GRANT SELECT, INSERT, UPDATE ON course_forums TO escudo_app;
ALTER TABLE forum_threads ENABLE ROW LEVEL SECURITY;
ALTER TABLE forum_threads FORCE ROW LEVEL SECURITY;
CREATE POLICY rls_forum_threads_company ON forum_threads TO escudo_app USING (company_id = NULLIF(current_setting('app.company_id', true), '')::uuid) WITH CHECK (company_id = NULLIF(current_setting('app.company_id', true), '')::uuid);
GRANT SELECT, INSERT, UPDATE ON forum_threads TO escudo_app;
ALTER TABLE forum_posts ENABLE ROW LEVEL SECURITY;
ALTER TABLE forum_posts FORCE ROW LEVEL SECURITY;
CREATE POLICY rls_forum_posts_company ON forum_posts TO escudo_app USING (company_id = NULLIF(current_setting('app.company_id', true), '')::uuid) WITH CHECK (company_id = NULLIF(current_setting('app.company_id', true), '')::uuid);
GRANT SELECT, INSERT, UPDATE ON forum_posts TO escudo_app;
ALTER TABLE forum_subscriptions ENABLE ROW LEVEL SECURITY;
ALTER TABLE forum_subscriptions FORCE ROW LEVEL SECURITY;
CREATE POLICY rls_forum_subscriptions_company ON forum_subscriptions TO escudo_app USING (company_id = NULLIF(current_setting('app.company_id', true), '')::uuid) WITH CHECK (company_id = NULLIF(current_setting('app.company_id', true), '')::uuid);
GRANT SELECT, INSERT, UPDATE ON forum_subscriptions TO escudo_app;
ALTER TABLE forum_reports ENABLE ROW LEVEL SECURITY;
ALTER TABLE forum_reports FORCE ROW LEVEL SECURITY;
CREATE POLICY rls_forum_reports_company ON forum_reports FOR SELECT TO escudo_app USING (company_id = NULLIF(current_setting('app.company_id', true), '')::uuid);
CREATE POLICY rls_forum_reports_company_insert ON forum_reports FOR INSERT TO escudo_app WITH CHECK (company_id = NULLIF(current_setting('app.company_id', true), '')::uuid);
GRANT SELECT, INSERT ON forum_reports TO escudo_app;
REVOKE UPDATE, DELETE, TRUNCATE ON forum_reports FROM escudo_app, escudo_platform;
COMMENT ON TABLE scorm_packages IS '[AUL] Paquete de contenido normalizado (SCORM 1.2 o 2004, AICC, cmi5 o xAPI) subido por la empresa, validado y servido desde el dominio aislado de contenido';
COMMENT ON COLUMN scorm_packages.scorm_edition IS 'edición de SCORM 2004';
COMMENT ON COLUMN scorm_packages.package_file_id IS 'el .zip original en el almacenamiento de objetos';
COMMENT ON COLUMN scorm_packages.package_hash IS 'sha256 del paquete: detecta la subida repetida del mismo contenido';
COMMENT ON COLUMN scorm_packages.extracted_prefix IS 'prefijo del paquete descomprimido en el almacenamiento, servido solo desde el dominio aislado';
COMMENT ON COLUMN scorm_packages.entry_href IS 'recurso de lanzamiento declarado en el manifiesto';
COMMENT ON COLUMN scorm_packages.mastery_score IS 'nota de dominio que declara el paquete (referencial: manda la del curso)';
COMMENT ON COLUMN scorm_packages.package_version IS 'una subida nueva no altera los intentos en curso';
COMMENT ON COLUMN scorm_packages.validation_report IS 'hallazgos de la validación del manifiesto, de los recursos y del tamaño';
COMMENT ON TABLE course_forums IS '[AUL] Foro del curso: consultas, anuncios o actividad calificable; mensajes asíncronos con moderación';
COMMENT ON COLUMN course_forums.lesson_id IS 'cuando el foro es la actividad de una lección (lesson_type = forum)';
COMMENT ON COLUMN course_forums.moderation IS 'sin moderación, revisión posterior o aprobación previa a publicar';
COMMENT ON COLUMN course_forums.counts_for_completion IS 'la participación cuenta para completar la lección';
COMMENT ON COLUMN course_forums.answer_sla_hours IS 'plazo en que el capacitador se compromete a responder';
COMMENT ON TABLE forum_threads IS '[AUL] Tema (hilo) abierto en un foro del curso';
COMMENT ON COLUMN forum_threads.author_enrollment_id IS 'matrícula desde la que participa (trabajador o participante externo)';
COMMENT ON COLUMN forum_threads.first_answer_at IS 'primera respuesta del capacitador, para el cumplimiento del plazo de respuesta';
COMMENT ON TABLE forum_posts IS '[AUL] Mensaje de un hilo del foro, con moderación y edición registradas';
COMMENT ON COLUMN forum_posts.body IS 'texto saneado, sin HTML ejecutable';
COMMENT ON COLUMN forum_posts.original_body IS 'copia del texto original cuando el autor lo edita';
COMMENT ON TABLE forum_subscriptions IS '[AUL] Suscripción de una persona a un foro o a un hilo, con la frecuencia de aviso';
COMMENT ON TABLE forum_reports IS '[AUL] Reporte de un mensaje del foro por contenido indebido; inalterable, con la decisión de moderación en el mensaje · INALTERABLE: solo INSERT.';
ALTER TABLE course_lessons ADD COLUMN IF NOT EXISTS scorm_package_id uuid;
ALTER TABLE course_lessons ADD COLUMN IF NOT EXISTS scorm_completion_source text;
ALTER TABLE course_lessons DROP CONSTRAINT IF EXISTS course_lessons_lesson_type_check;
ALTER TABLE course_lessons ADD CONSTRAINT course_lessons_lesson_type_check CHECK (lesson_type IN ('text', 'video', 'document', 'link', 'exam', 'scorm', 'forum'));
ALTER TABLE course_lessons ADD CONSTRAINT course_lessons_scorm_completion_source_check CHECK (scorm_completion_source IN ('package', 'activity_time', 'both'));
ALTER TABLE course_lessons ADD CONSTRAINT ck_course_lessons_8 CHECK (lesson_type <> 'scorm' OR scorm_package_id IS NOT NULL);
ALTER TABLE course_lessons ADD CONSTRAINT ck_course_lessons_9 CHECK (lesson_type = 'scorm' OR scorm_completion_source IS NULL);
ALTER TABLE course_lessons ADD CONSTRAINT fk_course_lessons_scorm_package_id FOREIGN KEY (company_id, scorm_package_id) REFERENCES scorm_packages (company_id, id);
CREATE INDEX IF NOT EXISTS idx_course_lessons_fk_scorm_package_id ON course_lessons (company_id, scorm_package_id);
COMMENT ON COLUMN course_lessons.scorm_package_id IS 'paquete SCORM de la lección (lesson_type = scorm)';
COMMENT ON COLUMN course_lessons.scorm_completion_source IS 'qué da por hecha la lección SCORM: el paquete, el tiempo de actividad propio o ambos';
SQL));
        }
        $platform = DB::connection('platform');
        // trg_check_hybrid_ref solo la ejecutan la aplicación y la plataforma: el dueño de las tablas le presta el permiso de crear el disparador.
        foreach (['course_id' => 'courses', 'lesson_id' => 'course_lessons'] as $col => $ref) {
            $name = "trg_course_forums_{$col}_hybrid";
            if (! DB::selectOne("select 1 as ok from pg_trigger where tgname = ? and tgrelid = 'course_forums'::regclass", [$name])) {
                DB::statement('grant trigger on course_forums to escudo_platform');
                $platform->statement("create trigger {$name} before insert or update of {$col} on course_forums for each row execute function trg_check_hybrid_ref('{$col}', '{$ref}')");
                DB::statement('revoke trigger on course_forums from escudo_platform');
            }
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
        // Los foros guardan conversaciones de las personas: no se borran al revertir. Solo se quitan permisos y parámetros.
        $codes = '{'.implode(',', array_map(fn ($c) => "aul.{$c}", array_merge(...array_column(self::GRANTS, 0)))).'}';
        $platform = DB::connection('platform');
        $platform->delete('delete from role_permissions where permission_id in (select id from permissions where code = any(?::text[]))', [$codes]);
        DB::delete('delete from permissions where code = any(?::text[])', [$codes]);
        $platform->delete('delete from legal_parameters where company_id is null and key = any(?::text[])', ['{'.implode(',', array_column(self::PARAMS, 0)).'}']);
    }
};
