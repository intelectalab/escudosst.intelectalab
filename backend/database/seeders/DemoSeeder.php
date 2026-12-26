<?php

namespace Database\Seeders;

use App\Core\Auth\FeatureFlags;
use App\Core\Tenancy\DbContext;
use App\Models\User;
use App\Modules\SUS\Services\AccountsService;
use App\Modules\SUS\Services\SubscriptionService;
use Illuminate\Database\Seeder;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use RuntimeException;

/**
 * Datos de demostración (docs/12 §8), solo para desarrollo y pruebas: nunca datos reales, solo personas y empresas
 * inventadas con correos @escudo.test o @minera.test. Se puede correr varias veces (no duplica).
 *
 *   php artisan db:seed --class=DemoSeeder
 *
 * Se apoya en los datos de desarrollo (docker/postgres/dev-seed.sql: Constructora Huaylas, Industrias Andinas, AgroExport)
 * y agrega:
 *   - Los usuarios que usan las pruebas de punta a punta (frontend/e2e), con su rol en cada empresa.
 *   - Empresa Esencial: 15 trabajadores, Supervisor SST, comercio.
 *   - Empresa Profesional: 120 trabajadores, comité, manufactura, dos sedes.
 *   - Consultora con dos empresas cliente y marca blanca.
 *   - Instituto de seguridad con aula y venta de cursos activos: cursos a la venta, cupones, una empresa compradora con
 *     cupos y participantes externos.
 *   - Minera Los Andes (empresa sin consultora, la que invita la prueba E2E-10).
 *
 * Las empresas se crean con el mismo servicio del alta (AccountsService) y los registros por la API, con las mismas
 * reglas que las pantallas. Necesita la API en DEMO_API_URL (por defecto la del mismo contenedor, http://127.0.0.1:8000).
 * Los correos de las pantallas salen por el servidor de correo configurado: solo corre con Mailpit o el registro (log).
 */
class DemoSeeder extends Seeder
{
    public const HUAYLAS = '01900000-0000-7000-8000-000000000102';

    public const ANDINAS = '01900000-0000-7000-8000-000000000101';

    private string $api;

    /** @var array<string, string> token por usuario y empresa */
    private array $tokens = [];

    /** @var list<string> */
    private array $errors = [];

    /** @var array<string, int> */
    private array $made = [];

    public function run(AccountsService $accounts): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('Los datos de demostración son solo para desarrollo o pruebas (APP_ENV local o testing).');
        }
        // Los módulos de las empresas de demostración cambian directo en la base: el caché por empresa se recalcula.
        FeatureFlags::forgetAll();
        $mailer = (string) config('mail.default');
        $host = (string) config("mail.mailers.$mailer.host", '');
        if (! in_array($mailer, ['log', 'array'], true) && ! in_array($host, ['mailpit', 'localhost', '127.0.0.1'], true)) {
            throw new RuntimeException("El correo va a «{$host}»: los datos de demostración solo se cargan con Mailpit o MAIL_MAILER=log, para no enviar correos reales.");
        }
        Mail::fake();
        $this->api = rtrim((string) (getenv('DEMO_API_URL') ?: 'http://127.0.0.1:8000'), '/').'/api/v1/';

        $this->e2eUsers($accounts);
        $this->allModules(self::HUAYLAS);
        $this->fill(self::HUAYLAS, 'corporativo@escudo.test', 'HUA', ['workers' => 25, 'second_site' => true, 'committee' => true]);
        $this->risst(self::HUAYLAS, 'corporativo@escudo.test');   // después del comité: se aprueba con una de sus sesiones
        $this->fill(self::ANDINAS, 'profesional@escudo.test', 'AND', ['workers' => 20, 'second_site' => false, 'committee' => false]);
        $this->linkWorkerUser();

        $esencial = $this->company($accounts, ['ruc' => self::ruc('2061234560'), 'legal_name' => 'Bodega Comercial Demo S.A.C.', 'plan' => 'E',
            'economic_sector' => 'retail', 'headcount' => 15, 'email' => 'demo.esencial@escudo.test', 'name' => 'Rosa Demo Esencial']);
        $this->fill($esencial, 'demo.esencial@escudo.test', 'ESE', ['workers' => 15, 'second_site' => false, 'committee' => false]);

        $profesional = $this->company($accounts, ['ruc' => self::ruc('2061234561'), 'legal_name' => 'Manufacturas Demo del Perú S.A.C.', 'plan' => 'P',
            'economic_sector' => 'manufacturing', 'headcount' => 120, 'email' => 'demo.profesional@escudo.test', 'name' => 'Jorge Demo Profesional']);
        $this->fill($profesional, 'demo.profesional@escudo.test', 'PRO', ['workers' => 120, 'second_site' => true, 'committee' => true]);

        $this->consultancy($accounts);
        $this->institute($accounts);

        $minera = $this->company($accounts, ['ruc' => self::ruc('2061234566'), 'legal_name' => 'Minera Los Andes S.A.C.', 'plan' => 'C',
            'economic_sector' => 'mining', 'headcount' => 60, 'email' => 'lucia@minera.test', 'name' => 'Lucía Andes (demo)']);
        $this->fill($minera, 'lucia@minera.test', 'MIN', ['workers' => 10, 'second_site' => false, 'committee' => false]);

        $this->command?->info('Datos de demostración: '.json_encode($this->made, JSON_UNESCAPED_UNICODE));
        if ($this->errors) {
            $this->command?->warn(count($this->errors).' registro(s) no se pudieron crear:');
            foreach (array_slice($this->errors, 0, 40) as $e) {
                $this->command?->line(' - '.$e);
            }
        }
    }

    // ── Usuarios de las pruebas de punta a punta ─────────────────────────────────────────────────────────────────

    private function e2eUsers(AccountsService $accounts): void
    {
        foreach ([
            ['revb.aprobador@escudo.test', 'Patricia Salazar Vega', 'sst_manager', self::HUAYLAS],
            ['rev-c-medico@escudo.test', 'Dra. Verónica Palomino Sotelo', 'occupational_doctor', self::HUAYLAS],
            ['rev-c-salud@escudo.test', 'Enfermera', 'health_staff', self::HUAYLAS],
            ['rev-c-jefearea@escudo.test', 'Jefe de Área', 'area_lead', self::HUAYLAS],
            ['rev-c-trabajador@escudo.test', 'Mario Huamán Quispe', 'worker', self::HUAYLAS],
            ['rev-a-comite@escudo.test', 'Miembro Comite', 'committee_member', self::ANDINAS],
            ['rev-a-gerencia@escudo.test', 'Gerente General', 'management', self::ANDINAS],
        ] as [$email, $name, $role, $company]) {
            $this->user($accounts, $email, $name, $role, $company);
        }
    }

    /** Usuario activo con la contraseña de los usuarios de desarrollo y su rol en la empresa (sin correo de invitación). */
    private function user(AccountsService $accounts, string $email, string $name, string $role, string $company): string
    {
        $pdb = DB::connection('platform');
        $hash = $pdb->selectOne("select password_hash from users where email = 'corporativo@escudo.test'")?->password_hash;
        $id = $pdb->selectOne('select id from users where lower(email) = ? and deleted_at is null', [$email])?->id
            ?? $pdb->selectOne("insert into users (email, full_name, password_hash, status, email_verified_at) values (?, ?, ?, 'active', now()) returning id",
                [$email, $name, $hash])->id;
        $pdb->update("update users set status = 'active', password_hash = coalesce(password_hash, ?), email_verified_at = coalesce(email_verified_at, now()) where id = ?", [$hash, $id]);
        $accounts->withCompany($company, fn ($db) => $db->insert(
            "insert into memberships (company_id, user_id, role_id, status, accepted_at)
             select ?, ?, r.id, 'active', now() from roles r where r.code = ? and r.account_id is null
              and not exists (select 1 from memberships m where m.company_id = ? and m.user_id = ? and m.deleted_at is null)",
            [$company, $id, $role, $company, $id]));
        $accounts->withCompany($company, fn ($db) => $db->update(
            "update memberships set status = 'active', accepted_at = coalesce(accepted_at, now()) where company_id = ? and user_id = ? and deleted_at is null", [$company, $id]));
        $this->made['usuarios'] = ($this->made['usuarios'] ?? 0) + 1;

        return $id;
    }

    /** El usuario trabajador de las pruebas queda ligado a una ficha de trabajador de Huaylas (su «Mi SST»). */
    private function linkWorkerUser(): void
    {
        $w = $this->get(self::HUAYLAS, 'corporativo@escudo.test', 'records/TRB/workers?per_page=1')[0]['id'] ?? null;
        if ($w) {
            app(AccountsService::class)->withCompany(self::HUAYLAS, fn ($db) => $db->update(
                "update memberships set worker_id = ? where company_id = ? and worker_id is null and deleted_at is null
                   and user_id = (select id from users where email = 'rev-c-trabajador@escudo.test')", [$w, self::HUAYLAS]));
        }
    }

    /**
     * La empresa de los recorridos de punta a punta (Constructora Huaylas, plan Corporativo) con los complementos
     * contratados y todos sus módulos activos por excepción de la plataforma, igual que en el entorno de desarrollo:
     * los recorridos pasan por el asistente IA, el trabajo sin señal, la venta de cursos y la homologación.
     */
    private function allModules(string $company): void
    {
        $pdb = DB::connection('platform');
        $sub = $pdb->selectOne("select id from subscriptions where company_id = ? and deleted_at is null and status = 'active' order by created_at desc limit 1", [$company])?->id;
        $actor = $pdb->selectOne('select id from users where platform_role is not null and deleted_at is null order by created_at limit 1')?->id;
        $have = array_column($pdb->select("select a.code from subscription_addons sa join addons a on a.id = sa.addon_id
                                            where sa.subscription_id = ? and sa.deleted_at is null and sa.status = 'active'", [$sub]), 'code');
        $want = array_values(array_diff(['AMB', 'API', 'CTR', 'HOM', 'IAA', 'ING', 'ISO', 'MOC', 'PSE'], $have));
        if ($sub && $actor && $want) {
            try {
                app(SubscriptionService::class)->addAddons($sub, $want, $actor);
            } catch (\Throwable $e) {
                $this->errors[] = 'complementos de Huaylas: '.$e->getMessage();
            }
        }
        $n = $pdb->update("update feature_flags set mode = 'enabled', source = 'override', company_enabled = true, updated_at = now(),
                                  reason = 'Empresa de los recorridos de punta a punta: todos los módulos (DemoSeeder)'
                            where company_id = ? and deleted_at is null and (mode <> 'enabled' or source <> 'override')", [$company]);
        $this->made['modulos'] = ($this->made['modulos'] ?? 0) + $n;
    }

    /**
     * Reglamento Interno de SST vigente (lo usa el expediente SUNAFIL de los recorridos), por el flujo real de M-RIS:
     * borrador con las secciones mínimas del art. 74 → enviado → aprobado por otra persona con la sesión del comité → vigente.
     */
    private function risst(string $company, string $email): void
    {
        $row = $this->get($company, $email, 'records/RIS/risst_versions?per_page=5')[0] ?? null;
        if (($row['status'] ?? null) === 'effective') {
            return;
        }
        $id = $row['id'] ?? null;
        $sections = json_decode((string) (DB::connection('platform')->selectOne(
            "select value from legal_parameters where key = 'ris_risst_sections' and company_id is null and deleted_at is null order by valid_from desc limit 1")?->value ?? '[]'), true) ?: [];
        $sections[] = \App\Modules\PSI\StandingRest::CLAUSE;   // Ley 32721 (P-76)
        if (! $id) {
            $id = $this->post($company, $email, 'RIS', 'risst_versions', ['version_number' => 1, 'title' => 'Reglamento Interno de SST '.now()->year,
                'effective_on' => now()->startOfYear()->format('Y-m-d'), 'content_outline' => $sections,
                'content_html' => '<p>Texto de demostración (ficticio) del Reglamento Interno de Seguridad y Salud en el Trabajo.</p>']);
        }
        $meeting = collect($this->get($company, $email, 'records/COM/committee_meetings?per_page=20'))->where('status', 'held')->sortBy('held_at')->first()['id'] ?? null;
        if (! $id || ! $meeting) {
            $this->errors[] = 'RISST: falta la versión o la sesión del comité';

            return;
        }
        $path = "records/RIS/risst_versions/{$id}";
        if (($row['status'] ?? 'draft') === 'draft') {
            $this->send($company, $email, 'PATCH', $path, ['status' => 'submitted', 'content_outline' => $sections]);
        }
        $this->send($company, 'revb.aprobador@escudo.test', 'PATCH', $path, ['status' => 'approved', 'committee_meeting_id' => $meeting]);
        $this->send($company, $email, 'PATCH', $path, ['status' => 'effective']);
    }

    // ── Empresas ─────────────────────────────────────────────────────────────────────────────────────────────────

    /** Empresa con su cuenta y suscripción (mismo servicio del alta); su administradora queda activa. Devuelve su id. */
    private function company(AccountsService $accounts, array $c, string $accountType = 'direct', ?string $managedBy = null): string
    {
        $id = DB::connection('platform')->selectOne('select id from companies where ruc = ? and deleted_at is null', [$c['ruc']])?->id;
        if (! $id) {
            $r = $accounts->create([
                'account_type' => $accountType, 'ruc' => $c['ruc'], 'legal_name' => $c['legal_name'], 'trade_name' => $c['legal_name'],
                'economic_sector' => $c['economic_sector'], 'headcount' => $c['headcount'], 'start' => 'active', 'plan' => $c['plan'],
                'billing_period' => 'annual', 'admin_email' => $c['email'], 'admin_name' => $c['name'],
                'notes' => 'Empresa de demostración con datos ficticios (DemoSeeder, docs/12 §8).',
            ], null);
            $id = $r['company_id'];
            $this->made['empresas'] = ($this->made['empresas'] ?? 0) + 1;
        }
        if ($managedBy) {
            DB::connection('platform')->update('update companies set managed_by_account_id = ? where id = ? and managed_by_account_id is null', [$managedBy, $id]);
        }
        $this->user($accounts, $c['email'], $c['name'], AccountsService::ADMIN_ROLE, $id);

        return $id;
    }

    /** Consultora (plan Consultora) con marca blanca y dos empresas cliente que administra. */
    private function consultancy(AccountsService $accounts): void
    {
        $email = 'demo.consultora@escudo.test';
        $pdb = DB::connection('platform');
        $ruc = self::ruc('2061234562');
        // El plan Consultora no se ofrece en el alta (AccountsService::create): cuenta, empresa y suscripción como las arma el panel.
        $id = $pdb->selectOne('select id from companies where ruc = ? and deleted_at is null', [$ruc])?->id ?? $pdb->transaction(function () use ($pdb, $ruc) {
            $acc = $pdb->selectOne("insert into accounts (name, account_type, tax_id_type, tax_id, legal_name, billing_email, notes)
                values ('Consultora Demo SST', 'consultancy', 'RUC', ?, 'Consultora Demo SST S.A.C.', 'demo.consultora@escudo.test', 'Consultora de demostración (DemoSeeder)') returning id", [$ruc])->id;
            $co = $pdb->selectOne("insert into companies (account_id, ruc, legal_name, trade_name, economic_sector, headcount_declared, sst_model)
                values (?, ?, 'Consultora Demo SST S.A.C.', 'Consultora Demo SST', 'services', 6, 'supervisor') returning id", [$acc, $ruc])->id;
            $pdb->insert("insert into subscriptions (account_id, company_id, plan_id, status, billing_period, period_months, started_at, current_period_start, current_period_end)
                select ?, ?, id, 'active', 'annual', 12, now(), now(), now() + interval '12 months' from plans where code = 'K'", [$acc, $co]);
            $pdb->select('select seed_company_defaults(?)', [$co]);
            $this->made['empresas'] = ($this->made['empresas'] ?? 0) + 1;

            return $co;
        });
        $this->user($accounts, $email, 'Carla Demo Consultora', AccountsService::ADMIN_ROLE, $id);
        $account = $pdb->selectOne('select account_id from companies where id = ?', [$id])->account_id;
        $pdb->update('update accounts set white_label_enabled = true where id = ?', [$account]);
        $pdb->insert("insert into white_label_settings (account_id, brand_name, primary_color, show_powered_by, pdf_footer_text, status)
                      select ?, 'Prevencia Demo', '#0f6e56', true, 'Informe preparado por Prevencia Demo (datos ficticios)', 'active'
                       where not exists (select 1 from white_label_settings where account_id = ? and deleted_at is null)", [$account, $account]);
        $consultant = $pdb->selectOne('select id from users where email = ?', [$email])->id;
        foreach ([['2061234563', 'Cliente Uno Demo S.A.C.', 'construction', 35], ['2061234564', 'Cliente Dos Demo S.A.C.', 'services', 18]] as $i => [$base, $name, $sector, $n]) {
            $client = $this->company($accounts, ['ruc' => self::ruc($base), 'legal_name' => $name, 'plan' => 'P', 'economic_sector' => $sector,
                'headcount' => $n, 'email' => 'demo.cliente'.($i + 1).'@escudo.test', 'name' => 'Administración '.$name], 'direct', $account);
            $this->user($accounts, $email, 'Carla Demo Consultora', 'consultant', $client);
            $accounts->withCompany($client, fn ($db) => $db->insert(
                "insert into consultant_assignments (company_id, consultancy_account_id, consultant_user_id, membership_id, is_lead, role_code)
                 select ?, ?, ?, m.id, true, 'consultant' from memberships m
                  where m.company_id = ? and m.user_id = ? and m.deleted_at is null
                    and not exists (select 1 from consultant_assignments a where a.company_id = ? and a.consultant_user_id = ? and a.deleted_at is null)",
                [$client, $account, $consultant, $client, $consultant, $client, $consultant]));
            $this->fill($client, 'demo.cliente'.($i + 1).'@escudo.test', 'CL'.($i + 1), ['workers' => min($n, 12), 'second_site' => false, 'committee' => false]);
        }
    }

    /** Instituto con aula (AUL) y venta (VTA): cursos a la venta, cupones, empresa compradora con cupos y participantes externos. */
    private function institute(AccountsService $accounts): void
    {
        $email = 'demo.instituto@escudo.test';
        $id = $this->company($accounts, ['ruc' => self::ruc('2061234565'), 'legal_name' => 'Instituto Demo de Seguridad S.A.C.', 'plan' => 'C',
            'economic_sector' => 'education', 'headcount' => 12, 'email' => $email, 'name' => 'Inés Demo Instituto']);
        $this->send($id, $email, 'PUT', 'aul/settings', ['aul' => true, 'reason' => 'Instituto de demostración: aula activa (DemoSeeder)']);
        $this->send($id, $email, 'PUT', 'aul/settings', ['vta' => true, 'reason' => 'Instituto de demostración: venta de cursos activa (DemoSeeder)']);
        if ($this->get($id, $email, 'records/VTA/course_offers?per_page=5')) {
            return;   // ya tiene sus cursos a la venta
        }
        $offers = [];
        foreach ([['Trabajos en altura', 'Alto riesgo', 8, 180], ['Espacios confinados', 'Alto riesgo', 6, 150], ['Primeros auxilios', 'Emergencias', 4, 90]] as $k => [$title, $cat, $hours, $price]) {
            $course = $this->send($id, $email, 'POST', 'aul/admin/courses', ['title' => $title, 'summary' => "Curso de demostración: {$title} (contenido ficticio).",
                'category' => $cat, 'hours' => $hours, 'passing_score' => 70, 'certificate_enabled' => true, 'public_verification_enabled' => true])['data']['id'] ?? null;
            if (! $course) {
                continue;
            }
            $section = $this->send($id, $email, 'POST', "aul/admin/courses/{$course}/sections", ['title' => 'Unidad 1'])['data']['id'] ?? null;
            $this->send($id, $email, 'POST', "aul/admin/courses/{$course}/lessons", ['section_id' => $section, 'lesson_type' => 'text', 'title' => 'Conceptos básicos',
                'is_required' => true, 'duration_minutes' => 30, 'content_html' => '<p>Contenido de demostración (ficticio).</p>']);
            $this->send($id, $email, 'POST', "aul/admin/courses/{$course}/publish", ['publish' => true]);
            $offers[] = $this->post($id, $email, 'VTA', 'course_offers', ['course_id' => $course, 'slug' => 'demo-'.($k + 1), 'title' => $title,
                'list_price' => $price, 'is_public' => true, 'status' => 'published', 'allows_company_purchase' => true]);
        }
        $this->post($id, $email, 'VTA', 'coupons', ['code' => 'DEMO20', 'discount_type' => 'percent', 'discount_value' => 20, 'applies_to' => 'all', 'max_redemptions_per_buyer' => 1, 'is_active' => true]);
        $this->post($id, $email, 'VTA', 'coupons', ['code' => 'EMPRESA10', 'discount_type' => 'percent', 'discount_value' => 10, 'applies_to' => 'all', 'is_active' => true]);
        $offers = array_values(array_filter($offers));
        if (! $offers) {
            return;
        }
        // Empresa compradora con 5 cupos del primer curso y dos participantes externos que compran por su cuenta.
        $this->sell($id, $email, ['course_offer_id' => $offers[0], 'buyer_type' => 'company', 'document_type' => 'RUC', 'document_number' => self::ruc('2061234567'),
            'ruc' => self::ruc('2061234567'), 'legal_name' => 'Compradora Demo S.A.C.', 'email' => 'compras@compradora.escudo.test', 'seats' => 5]);
        foreach ([['Pablo', 'Externo Demo', '70000001'], ['Lidia', 'Participante Demo', '70000002']] as [$first, $last, $dni]) {
            $this->sell($id, $email, ['course_offer_id' => $offers[count($offers) > 1 ? 1 : 0], 'buyer_type' => 'person', 'document_type' => 'DNI', 'document_number' => $dni,
                'first_name' => $first, 'last_name' => $last, 'email' => strtolower($first).'.demo@escudo.test']);
        }
    }

    /** Pedido creado y pagado por la empresa vendedora («Registrar pago» con constancia), como en la pantalla de ventas. */
    private function sell(string $company, string $email, array $order): void
    {
        $o = $this->send($company, $email, 'POST', 'vta/sell', $order)['data']['id'] ?? null;
        if (! $o) {
            return;
        }
        $file = $this->upload($company, $email, 'VTA');
        $this->send($company, $email, 'POST', "vta/orders/{$o}/pay", ['method' => 'yape', 'reference' => 'DEMO-'.substr($o, -6), 'evidence_file_id' => $file]);
        $this->made['ventas'] = ($this->made['ventas'] ?? 0) + 1;
    }

    // ── Datos de cada empresa (por la API) ──────────────────────────────────────────────────────────────────────

    /**
     * Sedes, áreas, puestos, trabajadores, EPP, capacitaciones, charlas, eventos, hallazgos, acciones, política, comité,
     * simulacros y programa anual, con datos ficticios. Si la empresa ya tiene los trabajadores pedidos, no hace nada.
     *
     * @param  array{workers: int, second_site: bool, committee: bool}  $o
     */
    private function fill(string $co, string $email, string $prefix, array $o): void
    {
        mt_srand(crc32($co));
        $existing = $this->total($co, $email, 'TRB', 'workers');
        if ($existing >= $o['workers']) {
            return;
        }
        $sede = $this->get($co, $email, 'records/TEN/sites?per_page=1')[0]['id'] ?? null;
        if (! $sede) {
            $this->errors[] = "{$prefix}: la empresa no tiene sede principal";

            return;
        }
        $obra = $o['second_site'] ? $this->once($co, $email, 'TEN', 'sites', ['code' => $prefix.'-S2', 'name' => 'Sede 2 '.$prefix, 'site_type' => 'plant',
            'address' => 'Av. Demo 230, Ate', 'district' => 'Ate', 'province' => 'Lima', 'department' => 'Lima', 'headcount_estimated' => intdiv($o['workers'], 3), 'status' => 'active']) : null;
        $areas = [];
        foreach ([['OPE', 'Operaciones', $sede], ['ALM', 'Almacén', $sede], ['MAN', 'Mantenimiento', $sede], ['ADM', 'Administración', $sede], ['PL2', 'Producción sede 2', $obra ?? $sede]] as [$code, $name, $s]) {
            $areas[$code] = $this->once($co, $email, 'TEN', 'areas', ['site_id' => $s, 'code' => $prefix.$code, 'name' => $name, 'status' => 'active']);
        }
        $positions = [];
        foreach ([['OPM', 'Operario', 'OPE', false], ['SUP', 'Supervisor de operaciones', 'OPE', true], ['ALM', 'Almacenero', 'ALM', false],
            ['TEC', 'Técnico de mantenimiento', 'MAN', true], ['ASI', 'Asistente administrativo', 'ADM', false], ['OP2', 'Operario de sede 2', 'PL2', true]] as [$code, $name, $area, $crit]) {
            $positions[$code] = $this->once($co, $email, 'TEN', 'positions', ['area_id' => $areas[$area], 'code' => $prefix.$code, 'name' => $name,
                'is_critical' => $crit, 'requires_emo' => true, 'status' => 'active']);
        }
        $first = ['Luis', 'Carmen', 'Jorge', 'Rosa', 'Miguel', 'Ana', 'Pedro', 'Lucía', 'Carlos', 'Elena', 'José', 'Patricia', 'Raúl', 'Sofía', 'Diego',
            'Milagros', 'Óscar', 'Gabriela', 'Víctor', 'Daniela', 'Héctor', 'Silvia', 'Manuel', 'Paola', 'Andrés'];
        $last = ['Quispe', 'Huamán', 'Flores', 'Mendoza', 'Rojas', 'Torres', 'Vargas', 'Castillo', 'Ramos', 'Chávez', 'Gutiérrez', 'Salazar', 'Paredes', 'Cárdenas', 'Medina'];
        $women = ['Carmen', 'Rosa', 'Ana', 'Lucía', 'Elena', 'Patricia', 'Sofía', 'Milagros', 'Gabriela', 'Daniela', 'Silvia', 'Paola'];
        $kinds = ['OPM', 'OPM', 'OPM', 'SUP', 'ALM', 'TEC', 'ASI', 'OP2'];
        $areaOf = ['OPM' => 'OPE', 'SUP' => 'OPE', 'ALM' => 'ALM', 'TEC' => 'MAN', 'ASI' => 'ADM', 'OP2' => 'PL2'];
        $base = (crc32($co) % 800) * 1000;
        $workers = [];
        for ($i = $existing; $i < $o['workers']; $i++) {
            $p = $kinds[$i % count($kinds)];
            $name = $first[$i % count($first)];
            $workers[] = $this->post($co, $email, 'TRB', 'workers', [
                'document_type' => 'DNI', 'document_number' => sprintf('9%07d', 1000000 + $base + $i), 'first_name' => $name,
                'paternal_last_name' => $last[mt_rand(0, count($last) - 1)], 'maternal_last_name' => $last[mt_rand(0, count($last) - 1)],
                'sex' => in_array($name, $women, true) ? 'F' : 'M', 'birth_on' => now()->subDays(mt_rand(22 * 365, 55 * 365))->toDateString(),
                'hire_on' => now()->subDays(mt_rand(30, 2000))->toDateString(), 'employee_code' => $prefix.'-'.(100 + $i),
                'employment_type' => 'own', 'nationality' => 'PE', 'status' => 'active',
                'current_site_id' => $p === 'OP2' && $obra ? $obra : $sede, 'current_area_id' => $areas[$areaOf[$p]], 'current_position_id' => $positions[$p],
            ]);
        }
        $workers = array_values(array_filter($workers));
        if (! $workers) {
            return;
        }
        $pick = fn (int $n) => array_slice($workers, 0, min($n, count($workers)));
        $day = fn (int $d) => now()->addDays($d)->toDateString();
        $at = fn (int $d, int $h = 9) => now()->addDays($d)->setTime($h, 0)->format('Y-m-d\TH:i:s');

        $epp = [];
        foreach ([['CAS', 'Casco de seguridad', 'head', 730], ['LEN', 'Lentes de seguridad', 'eye_face', 180], ['GUA', 'Guantes de nitrilo', 'hand', 30], ['ZAP', 'Zapatos de seguridad', 'foot', 365]] as [$code, $name, $cat, $life]) {
            $item = $this->post($co, $email, 'EPP', 'ppe_items', ['code' => $prefix.$code, 'name' => $name, 'category' => $cat, 'useful_life_days' => $life, 'unit' => 'unidad', 'min_stock' => 5, 'is_active' => true]);
            if ($item) {
                $epp[] = $item;
                $this->post($co, $email, 'EPP', 'ppe_stock_movements', ['ppe_item_id' => $item, 'site_id' => $sede, 'movement_type' => 'in', 'quantity' => 40 + 2 * count($workers),
                    'unit_cost' => 15, 'supplier_name' => 'Proveedor Demo S.A.C. (ficticio)', 'reference' => 'GR-'.$prefix]);
            }
        }
        foreach ($pick(10) as $w) {
            foreach (array_slice($epp, 0, 2) as $item) {
                $this->post($co, $email, 'EPP', 'ppe_deliveries', ['worker_id' => $w, 'ppe_item_id' => $item, 'site_id' => $sede, 'quantity' => 1, 'delivered_at' => $at(-mt_rand(5, 90)), 'delivery_reason' => 'initial']);
            }
        }
        foreach ([['Inducción en seguridad y salud en el trabajo', 'induction', -45], ['Uso correcto de EPP', 'specific', -20], ['Primeros auxilios básicos', 'awareness', 12]] as [$title, $type, $d]) {
            $t = $this->post($co, $email, 'CAP', 'trainings', ['title' => $title, 'training_type' => $type, 'modality' => 'in_person', 'duration_minutes' => 120, 'provider_type' => 'internal',
                'instructor_name' => 'Ing. Mariela Ríos (ficticia)', 'passing_score' => 14, 'is_legal_mandatory' => $type === 'induction', 'status' => 'scheduled']);
            $s = $t ? $this->post($co, $email, 'CAP', 'training_sessions', ['training_id' => $t, 'session_number' => 1, 'starts_at' => $at($d), 'ends_at' => $at($d, 11), 'site_id' => $sede,
                'location' => 'Sala de capacitación', 'capacity' => 30, 'status' => 'scheduled']) : null;
            if ($s && $d < 0) {
                foreach ($pick(8) as $w) {
                    $this->post($co, $email, 'CAP', 'training_attendances', ['session_id' => $s, 'worker_id' => $w, 'attended' => true, 'check_in_method' => 'list', 'hours' => 2]);
                }
                $this->send($co, $email, 'PATCH', "records/CAP/training_sessions/{$s}", ['status' => 'held']);
                $this->send($co, $email, 'PATCH', "records/CAP/trainings/{$t}", ['status' => 'completed']);
            }
        }
        foreach (['Orden y limpieza', 'Manipulación manual de cargas'] as $k => $topic) {
            $talk = $this->post($co, $email, 'CH5', 'safety_talks', ['topic' => $topic, 'talk_on' => $day(-3 - 7 * $k), 'site_id' => $sede, 'area_id' => $areas['OPE'], 'duration_minutes' => 5, 'status' => 'draft']);
            foreach ($talk ? $pick(6) : [] as $w) {
                $this->post($co, $email, 'CH5', 'talk_attendances', ['safety_talk_id' => $talk, 'worker_id' => $w, 'attended_at' => $at(-3 - 7 * $k, 7), 'method' => 'list']);
            }
        }
        foreach ([['incident', 'Caída de una caja desde el segundo nivel del rack, sin personas en la zona.', -25, 'ALM'], ['minor_accident', 'Corte leve en la mano al retirar rebabas; se atendió en el tópico.', -12, 'OPE']] as [$type, $desc, $d, $area]) {
            $this->post($co, $email, 'ACC', 'sst_events', ['event_type' => $type, 'occurred_at' => $at($d, 10), 'site_id' => $sede, 'area_id' => $areas[$area], 'description' => $desc,
                'injured_count' => $type === 'minor_accident' ? 1 : 0, 'immediate_actions' => 'Se aisló la zona y se informó al supervisor.']);
        }
        $finding = $this->post($co, $email, 'INS', 'findings', ['source_type' => 'observation', 'finding_type' => 'unsafe_condition', 'description' => 'Extintor sin tarjeta de inspección mensual.', 'severity' => 'medium', 'site_id' => $sede]);
        foreach ([['Colocar topes en los racks del almacén', 10, 'high', 'ALM'], ['Señalizar la ruta de evacuación', 20, 'medium', 'OPE']] as $k => [$title, $d, $prio, $area]) {
            $this->post($co, $email, 'ACR', 'corrective_actions', ['source_type' => $k === 0 && $finding ? 'finding' : 'other', 'source_id' => $k === 0 ? $finding : null,
                'description' => 'Acción de demostración (datos ficticios).', 'action_type' => 'corrective', 'title' => $title, 'site_id' => $sede, 'area_id' => $areas[$area],
                'due_on' => $day($d), 'priority' => $prio, 'responsible_worker_id' => $workers[0]]);
        }
        $this->post($co, $email, 'POL', 'sst_policies', ['version_number' => 1, 'title' => 'Política de Seguridad y Salud en el Trabajo', 'status' => 'draft', 'effective_on' => $day(0),
            'content_html' => '<p>Texto de demostración (ficticio): la empresa se compromete a proteger la seguridad y salud de sus trabajadores, cumplir la normativa, consultar y hacer participar a los trabajadores y mejorar continuamente.</p>']);
        if ($o['committee'] && count($workers) >= 4) {
            $com = $this->post($co, $email, 'COM', 'committees', ['committee_type' => 'committee', 'site_id' => $sede, 'name' => 'Comité de SST '.$prefix, 'period_start_on' => $day(-120),
                'period_end_on' => $day(610), 'installation_on' => $day(-118), 'members_required' => 4, 'status' => 'forming']);
            foreach ($com ? array_map(null, $pick(4), ['employer', 'employer', 'workers', 'workers'], ['president', 'member', 'secretary', 'member']) : [] as [$w, $rep, $role]) {
                $this->post($co, $email, 'COM', 'committee_members', ['committee_id' => $com, 'worker_id' => $w, 'representation' => $rep, 'member_type' => 'titular',
                    'role_in_committee' => $role, 'starts_on' => $day(-118), 'status' => 'active']);
            }
            // Mismo camino que en la pantalla: en conformación → instalado (con sus titulares completos) → activo.
            foreach ($com ? ['installed', 'active'] : [] as $status) {
                $this->send($co, $email, 'PATCH', "records/COM/committees/{$com}", ['status' => $status]);
            }
            // Sesiones realizadas (instalación y una ordinaria): con ellas se aprueban el IPERC y otros documentos «con el acta del comité».
            foreach ($com ? [[1, 'installation', -118], [2, 'ordinary', -30]] : [] as [$n, $type, $d]) {
                $this->post($co, $email, 'COM', 'committee_meetings', ['committee_id' => $com, 'number' => $n, 'meeting_type' => $type, 'scheduled_at' => $at($d, 9),
                    'held_at' => $at($d, 9), 'location' => 'Sala de reuniones', 'modality' => 'in_person', 'quorum_reached' => true,
                    'agenda' => $type === 'installation' ? 'Instalación del comité y elección de cargos.' : 'Revisión de incidentes, inspecciones y avance del programa anual.',
                    'status' => 'held']);
            }
        }
        $this->post($co, $email, 'SIM', 'drills', ['title' => 'Simulacro de sismo', 'drill_type' => 'earthquake', 'site_id' => $sede, 'scheduled_at' => $at(-30, 10), 'executed_at' => $at(-30, 10),
            'is_announced' => true, 'evacuation_time_seconds' => 185, 'participants_count' => count($workers), 'result' => 'satisfactory', 'status' => 'executed']);
        $prog = $this->post($co, $email, 'PAS', 'annual_programs', ['year' => (int) now()->year, 'title' => 'Programa Anual de SST '.now()->year, 'status' => 'draft']);
        foreach ($prog ? [['Capacitaciones obligatorias', 'training', ['3', '6', '9', '12']], ['Inspecciones planeadas mensuales', 'inspection', array_map('strval', range(1, 12))],
            ['Simulacros de sismo e incendio', 'drill', ['5', '10']]] : [] as [$title, $type, $months]) {
            $this->post($co, $email, 'PAS', 'program_activities', ['program_id' => $prog, 'title' => $title, 'activity_type' => $type, 'planned_months' => $months, 'goal_quantity' => count($months), 'status' => 'planned']);
        }
    }

    // ── API ──────────────────────────────────────────────────────────────────────────────────────────────────────

    private function token(string $email, string $company): string
    {
        $key = $email.'|'.$company;
        if (isset($this->tokens[$key])) {
            return $this->tokens[$key];
        }
        $found = DB::selectOne('select id from app_auth_lookup_user(?)', [$email]) ?? throw new RuntimeException("No existe el usuario {$email}");
        DbContext::setUser($found->id);
        try {
            $token = User::findOrFail($found->id)->createToken(name: 'demo-seeder', expiresAt: now()->addHours(2));
            $token->accessToken->forceFill(['last_used_at' => now()])->save();
        } finally {
            DbContext::setUser(null);
        }

        return $this->tokens[$key] = $token->plainTextToken;
    }

    private function http(string $company, string $email)
    {
        return Http::withToken($this->token($email, $company))->withHeaders(['X-Company-Id' => $company])->acceptJson()->timeout(120);
    }

    /** @return array<string, mixed> */
    private function send(string $company, string $email, string $method, string $path, array $body = []): array
    {
        /** @var Response $r */
        $r = $this->http($company, $email)->send($method, $this->api.$path, ['json' => $body]);
        if ($r->failed()) {
            $this->errors[] = "{$method} {$path} {$r->status()}: ".mb_substr((string) $r->body(), 0, 300);

            return [];
        }

        return $r->json() ?? [];
    }

    /** @return list<array<string, mixed>> */
    private function get(string $company, string $email, string $path): array
    {
        $r = $this->http($company, $email)->get($this->api.$path);

        return $r->successful() ? ($r->json('data') ?? []) : [];
    }

    private function post(string $company, string $email, string $module, string $table, array $body): ?string
    {
        $id = $this->send($company, $email, 'POST', "records/{$module}/{$table}", $body)['data']['id'] ?? null;
        if ($id) {
            $this->made[$table] = ($this->made[$table] ?? 0) + 1;
        }

        return $id;
    }

    /** Cuántos registros tiene la tabla (el total de la lista, no solo la primera página). */
    private function total(string $company, string $email, string $module, string $table): int
    {
        $r = $this->http($company, $email)->get($this->api."records/{$module}/{$table}?per_page=5");

        return $r->successful() ? (int) $r->json('meta.total', 0) : 0;
    }

    /** Registro con ese código: el que ya existe o uno nuevo (así se puede volver a correr sin duplicar). */
    private function once(string $company, string $email, string $module, string $table, array $body): ?string
    {
        $q = http_build_query(['f' => ['code' => $body['code']], 'per_page' => 5]);
        foreach ($this->get($company, $email, "records/{$module}/{$table}?{$q}") as $row) {
            if (($row['code'] ?? null) === $body['code']) {
                return $row['id'];
            }
        }

        return $this->post($company, $email, $module, $table, $body);
    }

    private function upload(string $company, string $email, string $module): ?string
    {
        $pdf = "%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n2 0 obj<</Type/Pages/Kids[3 0 R]/Count 1>>endobj\n3 0 obj<</Type/Page/Parent 2 0 R/MediaBox[0 0 200 200]>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n";
        $r = $this->http($company, $email)->attach('file', $pdf, 'constancia-demo.pdf', ['Content-Type' => 'application/pdf'])
            ->post($this->api.'files', ['module' => $module]);
        if ($r->failed()) {
            $this->errors[] = "POST files {$r->status()}: ".mb_substr((string) $r->body(), 0, 200);
        }

        return $r->json('data.id');
    }

    /** RUC con su dígito verificador a partir de los 10 primeros dígitos. */
    public static function ruc(string $base): string
    {
        $w = [5, 4, 3, 2, 7, 6, 5, 4, 3, 2];
        $s = 0;
        foreach (str_split($base) as $i => $d) {
            $s += (int) $d * $w[$i];
        }
        $c = 11 - ($s % 11);

        return $base.($c === 10 ? '0' : ($c === 11 ? '1' : (string) $c));
    }
}
