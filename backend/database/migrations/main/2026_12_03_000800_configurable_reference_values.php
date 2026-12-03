<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Datos que las fichas no dan (entregables/Pendientes-vs-Fichas-2026-12-02 §3): quedan como campos configurables, sin
 * valores inventados.
 *
 * De la plataforma (los cambia solo el Dueño, con auditoría):
 * - M-TEN: catálogo de ubigeo del INEI (ubigeo_districts). Vacío: el Dueño lo importa del archivo oficial del INEI.
 * - M-VUL RN-VUL-03: lista oficial de trabajos prohibidos para menores (minor_prohibited_jobs). Vacía y «por confirmar».
 * - Parámetros (legal_parameters, «por definir» y por confirmar): escala de miembros del comité por trabajadores (M-COM
 *   RN-COM-01), plazo de la acción reabierta (M-ACR RN-ACR-05), vencimiento de la solicitud de firma (M-FIR RN-FIR-06),
 *   tamaño máximo de archivo (M-DOC RN-DOC-07), columnas obligatorias de cada registro (M-REG RN-REG-02), saltos máximos
 *   de redirección, reintentos del CRM y peso máximo del logo (M-WEB RN-WEB-09, §10 y RN-WEB-05). Días perdidos del
 *   descanso médico (M-DES RN-DES-01, lost_days_mode): la ficha da «calendario» como referencia; queda por confirmar.
 *
 * De cada empresa (RLS):
 * - M-VUL: puestos con trabajos prohibidos para menores (position_minor_prohibitions).
 * - M-AMB §5: categoría del residuo (waste_records.category); la lista la fija la empresa (parámetro propio).
 * - Lo demás (acción por actividad vencida del PASST, cuándo queda obsoleta una evidencia ISO de registro, indicadores de
 *   la revisión por la dirección, meta del indicador de OBS) va en legal_parameters o kpi_definitions de la empresa.
 *
 * M-OBS RN-OBS-02: indicador «% de comportamiento seguro» del tablero, sin meta (la fija la empresa).
 * M-FIR RN-FIR-06: la solicitud de firma sin vencimiento toma signature_request_ttl_days al crearse, si tiene valor.
 * Se corre con el rol dueño: php artisan migrate --database=pgsql_owner
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        // Las llaves foráneas piden bloqueo sobre users, companies y positions: si hay pruebas con transacciones abiertas, mejor
        // fallar pronto y reintentar que quedar en cola trabando a las demás conexiones.
        DB::statement("set lock_timeout = '5s'");
        $roles = array_column(DB::select("select rolname from pg_roles where rolname in ('escudo_app', 'escudo_platform', 'escudo_definer')"), 'rolname');
        $grant = function (string $table, string $role, string $privs) use ($roles) {
            if (in_array($role, $roles, true)) {
                DB::statement("grant {$privs} on {$table} to {$role}");
            }
        };

        // ---- TEN · ubigeo del INEI (global, sin datos)
        DB::statement(<<<'SQL'
create table if not exists ubigeo_districts (
    code char(6) not null check (code ~ '^[0-9]{6}$'),
    department text not null,
    province text not null,
    district text not null,
    source text,
    loaded_at timestamptz not null default now(),
    loaded_by uuid references users (id),
    primary key (code)
)
SQL);
        DB::statement("comment on table ubigeo_districts is '[TEN] Catálogo de ubigeo del INEI (departamento, provincia, distrito); lo importa el Dueño del archivo oficial'");
        $grant('ubigeo_districts', 'escudo_app', 'select');
        $grant('ubigeo_districts', 'escudo_definer', 'select');
        $grant('ubigeo_districts', 'escudo_platform', 'select, insert, update, delete');

        // ---- VUL · trabajos prohibidos para menores (global, vacío) y su marca en los puestos de la empresa
        DB::statement(<<<'SQL'
create table if not exists minor_prohibited_jobs (
    id uuid not null default uuidv7(),
    description text not null,
    legal_reference text,
    to_confirm boolean not null default true,
    is_active boolean not null default true,
    created_at timestamptz not null default now(),
    created_by uuid references users (id),
    updated_at timestamptz not null default now(),
    updated_by uuid references users (id),
    deleted_at timestamptz,
    primary key (id)
)
SQL);
        DB::statement("comment on table minor_prohibited_jobs is '[VUL] Lista oficial de trabajos prohibidos para menores (RN-VUL-03); la mantiene el Dueño, a confirmar por especialista'");
        DB::statement('drop trigger if exists trg_minor_prohibited_jobs_updated_at on minor_prohibited_jobs');
        DB::statement('create trigger trg_minor_prohibited_jobs_updated_at before update on minor_prohibited_jobs for each row execute function trg_set_updated_at()');
        $grant('minor_prohibited_jobs', 'escudo_app', 'select');
        $grant('minor_prohibited_jobs', 'escudo_definer', 'select');
        $grant('minor_prohibited_jobs', 'escudo_platform', 'select, insert, update');

        DB::statement(<<<'SQL'
create table if not exists position_minor_prohibitions (
    id uuid not null default uuidv7(),
    company_id uuid not null references companies (id),
    position_id uuid not null,
    job_id uuid not null references minor_prohibited_jobs (id),
    notes text,
    created_at timestamptz not null default now(),
    created_by uuid references users (id),
    updated_at timestamptz not null default now(),
    updated_by uuid references users (id),
    deleted_at timestamptz,
    primary key (id),
    constraint uq_position_minor_prohibitions_company_id_id unique (company_id, id),
    constraint fk_position_minor_prohibitions_position foreign key (company_id, position_id) references positions (company_id, id)
)
SQL);
        DB::statement("comment on table position_minor_prohibitions is '[VUL] Puesto con un trabajo prohibido para menores (RN-VUL-03): un menor no se asigna a ese puesto'");
        DB::statement('create unique index if not exists uq_position_minor_prohibitions_job on position_minor_prohibitions (company_id, position_id, job_id) where deleted_at is null');
        DB::statement('alter table position_minor_prohibitions enable row level security');
        DB::statement('alter table position_minor_prohibitions force row level security');
        $co = "NULLIF(current_setting('app.company_id', true), '')::uuid";
        DB::statement('drop policy if exists rls_position_minor_prohibitions_company on position_minor_prohibitions');
        DB::statement("create policy rls_position_minor_prohibitions_company on position_minor_prohibitions using (company_id = {$co}) with check (company_id = {$co})");
        $grant('position_minor_prohibitions', 'escudo_app', 'select, insert, update');
        $grant('position_minor_prohibitions', 'escudo_definer', 'select, insert, update');
        DB::statement('drop trigger if exists trg_position_minor_prohibitions_updated_at on position_minor_prohibitions');
        DB::statement('create trigger trg_position_minor_prohibitions_updated_at before update on position_minor_prohibitions for each row execute function trg_set_updated_at()');

        // ---- AMB · categoría del residuo (M-AMB §5)
        DB::statement('alter table waste_records add column if not exists category text');
        DB::statement("comment on column waste_records.category is '[AMB] Categoría del residuo (de la lista de la empresa, si la definió)'");

        // ---- FIR · vencimiento por defecto de la solicitud de firma (RN-FIR-06)
        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION public.trg_signature_requests_default_ttl() RETURNS trigger
LANGUAGE plpgsql AS $$
DECLARE v text;
BEGIN
  IF NEW.expires_at IS NULL THEN
    SELECT p.value INTO v FROM legal_parameters p
     WHERE p.key = 'signature_request_ttl_days' AND (p.company_id IS NULL OR p.company_id = NEW.company_id)
       AND p.valid_from <= current_date AND (p.valid_to IS NULL OR p.valid_to >= current_date) AND p.deleted_at IS NULL
     ORDER BY p.company_id NULLS LAST, p.valid_from DESC LIMIT 1;
    IF v ~ '^[0-9]{1,4}$' AND v::int > 0 THEN
      NEW.expires_at := now() + make_interval(days => v::int);
    END IF;
  END IF;
  RETURN NEW;
END $$;
SQL);
        DB::statement('drop trigger if exists trg_signature_requests_default_ttl on signature_requests');
        DB::statement('create trigger trg_signature_requests_default_ttl before insert on signature_requests for each row execute function trg_signature_requests_default_ttl()');

        // ---- Parámetros de la plataforma sin valor en la ficha: «por definir» y por confirmar.
        $params = [
            ['committee_members_scale', 'por_definir', 'json', null, 'M-COM', 'D.S. 005-2012-TR art. 43 (a confirmar)',
                'Escala de miembros titulares del Comité SST según trabajadores activos. Lista JSON de tramos: [{"desde": 20, "hasta": 49, "miembros": 4}, …]; «hasta» vacío = sin tope'],
            ['lost_days_mode', 'calendar', 'text', null, 'M-DES', 'M-DES RN-DES-01',
                'Cómo se cuentan los días perdidos del ausentismo: «calendar» (días calendario, valor de referencia de la ficha) o «business» (días hábiles, sin sábados, domingos ni feriados nacionales)'],
            ['acr_reopen_due_days', 'por_definir', 'integer', 'días', 'M-ACR', 'M-ACR RN-ACR-05',
                'Días de plazo de la acción que se genera cuando una acción se verifica «no eficaz». Sin valor, la nueva acción toma el mismo plazo que tuvo la original'],
            ['signature_request_ttl_days', 'por_definir', 'integer', 'días', 'M-FIR', 'M-FIR RN-FIR-06',
                'Días que dura una solicitud de firma si quien la pide no indica otro plazo; vencida no se puede firmar. Sin valor, la solicitud no vence sola'],
            ['file_max_size_mb', 'por_definir', 'integer', 'MB', 'M-DOC', 'M-DOC RN-DOC-07',
                'Parámetro de plataforma: tamaño máximo de un archivo subido (MB). Sin valor rige el tope técnico de 15 MB'],
            ['reg_required_columns', 'por_definir', 'json', null, 'M-REG', 'R.M. 050-2013-TR (a confirmar)',
                'Columnas obligatorias de cada registro (RN-REG-02): {"accidents": ["Descripción", …], "inspections": […], …}. Sin valor, solo se exigen los datos de la lesión de los accidentes'],
            ['web.max_redirect_hops', 'por_definir', 'integer', 'saltos', 'M-WEB', 'M-WEB RN-WEB-09',
                'Parámetro de plataforma: saltos máximos de una cadena de redirecciones del sitio. Sin valor solo se impiden los bucles'],
            ['web.crm_max_attempts', 'por_definir', 'integer', 'intentos', 'M-WEB', 'M-WEB §10',
                'Parámetro de plataforma: intentos de envío al CRM antes de quedar «fallido» con aviso. Sin valor rige el tope técnico de 6'],
            ['web.logo_max_kb', 'por_definir', 'integer', 'KB', 'M-WEB', 'M-WEB RN-WEB-05',
                'Parámetro de plataforma: peso máximo del logo del sitio (KB). Sin valor rige el tope técnico de 1024 KB'],
        ];
        foreach ($params as [$key, $value, $type, $unit, $source, $ref, $desc]) {
            DB::connection('platform')->insert(
                "insert into legal_parameters (company_id, key, value, value_type, unit, description, legal_reference, source, valid_from, to_confirm)
                 select null, ?, ?, ?, ?, ?, ?, ?, date '2026-01-01', true
                  where not exists (select 1 from legal_parameters where company_id is null and key = ? and deleted_at is null)",
                [$key, $value, $type, $unit, $desc, $ref, $source, $key]);
        }

        // ---- OBS · indicador del tablero (RN-OBS-02), sin meta: la fija cada empresa.
        DB::connection('platform')->insert(
            "insert into kpi_definitions (company_id, code, name, description, module_code, formula_key, unit, direction, granularity, is_active)
             select null, 'safe_behavior', '% de comportamiento seguro', 'Comportamientos seguros sobre el total de comportamientos observados en el año (RN-OBS-02)',
                    'OBS', 'bbs_safe_pct', '%', 'higher_better', 'monthly', true
              where not exists (select 1 from kpi_definitions where company_id is null and code = 'safe_behavior')");
    }

    public function down(): void
    {
        DB::statement('drop trigger if exists trg_signature_requests_default_ttl on signature_requests');
        DB::statement('drop function if exists trg_signature_requests_default_ttl()');
        DB::statement('drop table if exists position_minor_prohibitions');
        DB::statement('drop table if exists minor_prohibited_jobs');
        DB::statement('drop table if exists ubigeo_districts');
        DB::statement('alter table waste_records drop column if exists category');
    }
};
