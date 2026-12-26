<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * M-AUL (kit 1.10, ESC-AUL-28, 31 y T06): declaraciones de los paquetes xAPI y cmi5, inalterables y con el participante seudonimizado, y
 * conexión con el LRS de la empresa. Agrega al modelo del kit la columna forward_error (por qué el LRS rechazó una declaración).
 * En una base nueva la tabla ya viene de database/schema_main.sql: ahí solo se agregan permisos y parámetros.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private const GRANTS = [
        'read' => ['Ver', ['account_admin', 'area_lead', 'committee_member', 'consultant', 'contractor_admin', 'external_auditor', 'hr', 'management', 'sst_manager', 'sst_supervisor', 'trainer', 'worker']],
        'create' => ['Crear', ['account_admin', 'consultant', 'external_learner', 'hr', 'sst_manager', 'sst_supervisor', 'worker']],
        'export' => ['Exportar', ['account_admin', 'area_lead', 'committee_member', 'consultant', 'contractor_admin', 'external_auditor', 'hr', 'management', 'sst_manager', 'sst_supervisor']],
    ];

    private const PARAMS = [
        ['aul.xapi_statement_retention_months', 'por_definir', 'integer', 'meses', 'P-118 · Meses que se conservan las declaraciones xAPI desde que se cierra la matrícula; vacío: no se borra nada (valor interno)'],
        ['aul.xapi_forward_to_lrs', 'false', 'boolean', null, 'P-119 · Si una conexión nueva con un LRS nace con el envío de declaraciones activo (valor interno)'],
    ];

    public function up(): void
    {
        if (DB::selectOne("select to_regclass('public.xapi_statements') as t")->t === null) {
            DB::transaction(fn () => DB::unprepared(<<<'SQL'
CREATE TABLE IF NOT EXISTS xapi_statements (
  id uuid NOT NULL DEFAULT uuidv7(),
  company_id uuid NOT NULL,
  statement_uuid uuid NOT NULL,
  enrollment_id uuid,
  lesson_id uuid,
  scorm_package_id uuid,
  lrs_connection_id uuid,
  actor_account_name text NOT NULL,
  verb_id text NOT NULL,
  verb_display text,
  object_id text NOT NULL,
  object_name text,
  result_score_scaled numeric(5,4),
  result_score_raw numeric(9,2),
  result_success boolean,
  result_completion boolean,
  result_duration_seconds integer,
  context_registration uuid,
  statement_timestamp timestamptz NOT NULL,
  voided_statement_uuid uuid,
  forwarded_at timestamptz,
  forward_error text,
  raw_statement jsonb NOT NULL,
  created_at timestamptz NOT NULL DEFAULT now(),
  created_by uuid,
  PRIMARY KEY (id),
  CONSTRAINT uq_xapi_statements_company_id_id UNIQUE (company_id, id),
  CONSTRAINT ck_xapi_statements_1 CHECK (verb_id ~ '^https?://'),
  CONSTRAINT ck_xapi_statements_2 CHECK (result_score_scaled IS NULL OR result_score_scaled BETWEEN -1 AND 1),
  CONSTRAINT ck_xapi_statements_3 CHECK (result_duration_seconds IS NULL OR result_duration_seconds >= 0),
  CONSTRAINT ck_xapi_statements_4 CHECK (actor_account_name !~ '@')
);
ALTER TABLE xapi_statements OWNER TO escudo_owner;
CREATE UNIQUE INDEX IF NOT EXISTS uq_xapi_statements_1 ON xapi_statements (company_id, statement_uuid);
CREATE INDEX IF NOT EXISTS idx_xapi_statements_1 ON xapi_statements (company_id, enrollment_id, statement_timestamp);
CREATE INDEX IF NOT EXISTS idx_xapi_statements_2 ON xapi_statements (company_id, voided_statement_uuid) WHERE voided_statement_uuid IS NOT NULL;
CREATE INDEX IF NOT EXISTS idx_xapi_statements_3 ON xapi_statements (company_id, created_at) WHERE forwarded_at IS NULL AND forward_error IS NULL;
CREATE INDEX IF NOT EXISTS idx_xapi_statements_fk_lesson_id ON xapi_statements (lesson_id);
CREATE INDEX IF NOT EXISTS idx_xapi_statements_fk_scorm_package_id ON xapi_statements (company_id, scorm_package_id);
CREATE INDEX IF NOT EXISTS idx_xapi_statements_fk_lrs_connection_id ON xapi_statements (company_id, lrs_connection_id);
ALTER TABLE xapi_statements ADD CONSTRAINT fk_xapi_statements_company_id FOREIGN KEY (company_id) REFERENCES companies (id);
ALTER TABLE xapi_statements ADD CONSTRAINT fk_xapi_statements_enrollment_id FOREIGN KEY (company_id, enrollment_id) REFERENCES course_enrollments (company_id, id);
ALTER TABLE xapi_statements ADD CONSTRAINT fk_xapi_statements_lesson_id FOREIGN KEY (lesson_id) REFERENCES course_lessons (id);
ALTER TABLE xapi_statements ADD CONSTRAINT fk_xapi_statements_scorm_package_id FOREIGN KEY (company_id, scorm_package_id) REFERENCES scorm_packages (company_id, id);
ALTER TABLE xapi_statements ADD CONSTRAINT fk_xapi_statements_lrs_connection_id FOREIGN KEY (company_id, lrs_connection_id) REFERENCES lms_connections (company_id, id);
ALTER TABLE xapi_statements ADD CONSTRAINT fk_xapi_statements_created_by FOREIGN KEY (created_by) REFERENCES users (id);
-- Inalterable: lo único que se anota después es su envío al LRS; solo la tarea de conservación (rol dueño) borra lo vencido.
CREATE OR REPLACE FUNCTION trg_xapi_statements_only_forward() RETURNS trigger LANGUAGE plpgsql SET search_path = public, pg_temp AS $f$
BEGIN
  IF OLD.forwarded_at IS NOT NULL
     OR (to_jsonb(NEW) - ARRAY['lrs_connection_id', 'forwarded_at', 'forward_error']) IS DISTINCT FROM (to_jsonb(OLD) - ARRAY['lrs_connection_id', 'forwarded_at', 'forward_error']) THEN
    RAISE EXCEPTION 'La tabla xapi_statements es inalterable: solo admite INSERT' USING ERRCODE = '42501';
  END IF;
  RETURN NEW;
END $f$;
ALTER FUNCTION trg_xapi_statements_only_forward() OWNER TO escudo_owner;
CREATE TRIGGER trg_xapi_statements_immutable BEFORE UPDATE ON xapi_statements FOR EACH ROW EXECUTE FUNCTION trg_xapi_statements_only_forward();
CREATE TRIGGER trg_xapi_statements_no_delete BEFORE DELETE ON xapi_statements FOR EACH STATEMENT
  WHEN (current_setting('app.retention_purge', true) IS DISTINCT FROM 'xapi_statements') EXECUTE FUNCTION trg_forbid_mutation();
CREATE TRIGGER trg_xapi_statements_no_truncate BEFORE TRUNCATE ON xapi_statements FOR EACH STATEMENT EXECUTE FUNCTION trg_forbid_mutation();
ALTER TABLE xapi_statements ENABLE ROW LEVEL SECURITY;
ALTER TABLE xapi_statements FORCE ROW LEVEL SECURITY;
CREATE POLICY rls_xapi_statements_company ON xapi_statements FOR SELECT TO escudo_app USING (company_id = NULLIF(current_setting('app.company_id', true), '')::uuid);
CREATE POLICY rls_xapi_statements_company_insert ON xapi_statements FOR INSERT TO escudo_app WITH CHECK (company_id = NULLIF(current_setting('app.company_id', true), '')::uuid);
CREATE POLICY rls_xapi_statements_company_forward ON xapi_statements FOR UPDATE TO escudo_app USING (company_id = NULLIF(current_setting('app.company_id', true), '')::uuid) WITH CHECK (company_id = NULLIF(current_setting('app.company_id', true), '')::uuid);
CREATE POLICY rls_xapi_statements_owner_purge_read ON xapi_statements FOR SELECT TO escudo_owner USING (company_id = NULLIF(current_setting('app.company_id', true), '')::uuid);
CREATE POLICY rls_xapi_statements_owner_purge ON xapi_statements FOR DELETE TO escudo_owner USING (company_id = NULLIF(current_setting('app.company_id', true), '')::uuid AND current_setting('app.retention_purge', true) = 'xapi_statements');
GRANT SELECT, INSERT ON xapi_statements TO escudo_app;
REVOKE UPDATE, DELETE, TRUNCATE ON xapi_statements FROM escudo_app, escudo_platform;
GRANT UPDATE (lrs_connection_id, forwarded_at, forward_error) ON xapi_statements TO escudo_app;
COMMENT ON TABLE xapi_statements IS '[AUL] Declaración xAPI del contenido o reenviada al LRS; inalterable como exige el estándar (anular se hace con otra declaración)';
COMMENT ON COLUMN xapi_statements.statement_uuid IS 'id de la declaración, generado por el contenido';
COMMENT ON COLUMN xapi_statements.lrs_connection_id IS 'LRS externo al que se reenvió, si la empresa lo configuró';
COMMENT ON COLUMN xapi_statements.actor_account_name IS 'identificador seudónimo del actor: nunca el correo, el documento ni el nombre';
COMMENT ON COLUMN xapi_statements.voided_statement_uuid IS 'declaración que esta anula (verbo voided)';
COMMENT ON COLUMN xapi_statements.forward_error IS 'por qué el LRS la rechazó; no se vuelve a enviar';
ALTER TABLE lms_connections DROP CONSTRAINT IF EXISTS lms_connections_provider_check;
ALTER TABLE lms_connections ADD CONSTRAINT lms_connections_provider_check CHECK (provider IN ('moodle', 'lrs_xapi'));
ALTER TABLE lms_connections ADD COLUMN IF NOT EXISTS lrs_statements_endpoint text;
ALTER TABLE lms_connections ADD COLUMN IF NOT EXISTS xapi_version text;
ALTER TABLE lms_connections ADD COLUMN IF NOT EXISTS forward_statements boolean NOT NULL DEFAULT false;
ALTER TABLE lms_connections ADD CONSTRAINT ck_lms_connections_3 CHECK (provider <> 'lrs_xapi' OR lrs_statements_endpoint IS NOT NULL);
ALTER TABLE lms_connections ADD CONSTRAINT ck_lms_connections_4 CHECK (provider <> 'moodle' OR forward_statements = false);
COMMENT ON TABLE lms_connections IS '[AUL] Conexión opcional con el Moodle del cliente (LmsProvider) o con su LRS xAPI; credenciales solo como referencia al gestor de secretos';
COMMENT ON COLUMN lms_connections.lrs_statements_endpoint IS 'ruta de declaraciones del LRS (xAPI 1.0.3: /statements)';
COMMENT ON COLUMN lms_connections.xapi_version IS 'versión declarada en el encabezado X-Experience-API-Version';
COMMENT ON COLUMN lms_connections.forward_statements IS 'reenviar al LRS las declaraciones que recibe el aula';
SQL));
        }
        $platform = DB::connection('platform');
        // trg_check_hybrid_ref solo la ejecutan la aplicación y la plataforma: el dueño de la tabla le presta el permiso de crear el disparador.
        if (! DB::selectOne("select 1 as ok from pg_trigger where tgname = 'trg_xapi_statements_lesson_id_hybrid' and tgrelid = 'xapi_statements'::regclass")) {
            DB::statement('grant trigger on xapi_statements to escudo_platform');
            $platform->statement("create trigger trg_xapi_statements_lesson_id_hybrid before insert or update of lesson_id on xapi_statements for each row execute function trg_check_hybrid_ref('lesson_id', 'course_lessons')");
            DB::statement('revoke trigger on xapi_statements from escudo_platform');
        }
        foreach (self::GRANTS as $action => [$label, $roles]) {
            DB::statement("insert into permissions (code, module_code, resource, action, is_sensitive, is_special, description) values (?, 'AUL', 'xapi_statements', ?, false, ?::boolean, ?) on conflict (code) do nothing",
                ["aul.xapi_statements.{$action}", $action, $action === 'export' ? 'true' : 'false', "{$label} · xapi_statements (Aula virtual SST)"]);
            $platform->statement(
                'insert into role_permissions (account_id, role_id, permission_id)
                 select null, r.id, p.id from roles r join permissions p on p.code = ? where r.account_id is null and r.code = any(?::text[]) on conflict do nothing',
                ["aul.xapi_statements.{$action}", '{'.implode(',', $roles).'}']);
        }
        foreach (self::PARAMS as [$key, $value, $type, $unit, $desc]) {
            $platform->insert(
                "insert into legal_parameters (company_id, key, value, value_type, unit, description, source, valid_from, to_confirm)
                 select null, ?, ?, ?, ?, ?, 'M-AUL', date '2012-04-25', true where not exists (select 1 from legal_parameters where company_id is null and key = ?)",
                [$key, $value, $type, $unit, $desc, $key]);
        }
    }

    public function down(): void
    {
        // Las declaraciones no se borran al revertir. Solo se quitan permisos y parámetros.
        $platform = DB::connection('platform');
        $platform->delete("delete from role_permissions where permission_id in (select id from permissions where resource = 'xapi_statements' and module_code = 'AUL')");
        DB::delete("delete from permissions where resource = 'xapi_statements' and module_code = 'AUL'");
        $platform->delete('delete from legal_parameters where company_id is null and key = any(?::text[])', ['{'.implode(',', array_column(self::PARAMS, 0)).'}']);
    }
};
