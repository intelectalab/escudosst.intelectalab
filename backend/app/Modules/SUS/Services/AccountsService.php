<?php

namespace App\Modules\SUS\Services;

use App\Core\Auth\FeatureFlags;
use App\Core\Contracts\MailChannel;
use App\Core\Http\ApiProblem;
use App\Core\Support\LegalParams;
use App\Core\Support\Ruc;
use App\Modules\SUS\Mail\SubscriptionNoticeMail;
use App\Modules\SUS\Support\BillingPeriods;
use App\Modules\SUS\Support\Pricing;
use App\Modules\USR\Services\InvitationService;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * SCR-SUS-02 / SCR-SUS-03 · Cuentas y suscripciones (panel del dueño de la plataforma).
 *
 * - Corre con la conexión 'platform' (rol escudo_platform), que ve todas las cuentas, empresas y
 *   suscripciones, pero no datos de negocio. Las membresías son datos de la empresa: se leen y escriben
 *   con la conexión de la app fijando app.company_id solo dentro de la transacción.
 * - Todo cambio queda en audit_logs como evento de plataforma (company_id NULL) con el account_id en
 *   changes, para armar la línea de tiempo de la cuenta.
 */
class AccountsService
{
    public const ADMIN_ROLE = 'account_admin';

    private ?float $annualDiscount = null;

    public function __construct(private readonly InvitationService $invitations) {}

    private function db(): ConnectionInterface
    {
        return DB::connection('platform');
    }

    /** Lista de cuentas con sus empresas y la suscripción vigente de cada una. */
    public function list(): array
    {
        $rows = $this->db()->select(
            "select a.id, a.name, a.account_type, a.tax_id, a.status, a.created_at,
                    -- CON-05: empresas cliente que la consultora gestiona por invitación aceptada (las propias van en «companies»).
                    (select count(distinct ci.company_id) from client_invitations ci
                      where ci.consultancy_account_id = a.id and ci.status = 'accepted' and ci.deleted_at is null and ci.company_id is not null) as invited_clients,
                    coalesce(json_agg(to_jsonb(cs) order by cs.legal_name) filter (where cs.company_id is not null), '[]') as companies
               from accounts a
               left join ({$this->companySubscriptionsSql()}) cs on cs.account_id = a.id
              where a.deleted_at is null
              group by a.id
              order by a.created_at desc"
        );

        return array_map(fn ($r) => [
            'id' => $r->id,
            'name' => $r->name,
            'account_type' => $r->account_type,
            'tax_id' => $r->tax_id,
            'status' => $r->status,
            'created_at' => $r->created_at,
            'invited_clients' => (int) $r->invited_clients,
            'companies' => array_map($this->companyRow(...), json_decode($r->companies, true)),
        ], $rows);
    }

    /** Detalle: datos de la cuenta, empresas con suscripción, complementos, módulos y administradores. */
    public function show(string $accountId): array
    {
        $a = $this->findAccount($accountId);

        $companies = array_map(
            fn ($r) => $this->companyRow((array) $r),
            $this->db()->select("select * from ({$this->companySubscriptionsSql()}) cs where cs.account_id = ? order by cs.legal_name", [$accountId])
        );

        foreach ($companies as &$c) {
            $c['addons'] = $c['subscription'] ? $this->subscriptionAddons($c['subscription']['id']) : [];
            $c['modules'] = $this->moduleSummary($c['id']);
            $c['admins'] = $this->companyAdmins($c['id']);
            $c['payments'] = $c['subscription'] ? $this->subscriptionPayments($c['subscription']['id']) : [];
        }

        return [
            'id' => $a->id,
            'name' => $a->name,
            'account_type' => $a->account_type,
            'tax_id_type' => $a->tax_id_type,
            'tax_id' => $a->tax_id,
            'legal_name' => $a->legal_name,
            'billing_email' => $a->billing_email,
            'billing_phone' => $a->billing_phone,
            'status' => $a->status,
            'trial_used_at' => $a->trial_used_at,
            'notes' => $a->notes,
            'created_at' => $a->created_at,
            'companies' => $companies,
            'timeline' => $this->timeline($accountId),
        ];
    }

    /**
     * Revisiones del RUC antes de un alta: válido, sin otra empresa activa con él y, si es prueba, sin prueba ya usada.
     * El registro público «Prueba gratis» también las hace cuando el correo ya tiene cuenta, para que el RUC dé el mismo
     * resultado con un correo nuevo o uno existente y la respuesta no revele cuál es.
     */
    public function assertRucAvailable(array $data, ?string $actorUserId): void
    {
        $ruc = $data['ruc'];
        if (! Ruc::isValid($ruc)) {
            throw $this->validation('ruc', 'El RUC no es válido: revisa los 11 dígitos.');
        }
        if ($this->db()->selectOne('select 1 from companies where ruc = ? and deleted_at is null', [$ruc])) {
            throw $this->validation('ruc', $actorUserId ? 'Ya existe una empresa con este RUC.' : 'Esta empresa ya está registrada en EscudoSST. Si eres parte de ella, pide acceso a su administrador o inicia sesión.');
        }
        // Una sola prueba por RUC (docs/03 §9), aunque la empresa anterior se haya dado de baja.
        if ($data['start'] === 'trial' && $this->db()->selectOne('select 1 from accounts where tax_id = ? and trial_used_at is not null', [$ruc])) {
            throw $this->validation('ruc', 'Este RUC ya usó su prueba gratuita. Escríbenos para contratar un plan.');
        }
    }

    /**
     * Alta de cuenta con su primera empresa, la suscripción y el administrador de cuenta (invitado por correo).
     *
     * @param  array<string, mixed>  $data  validado en el controlador
     * @return array{account_id: string, company_id: string, subscription_id: string, invitation: string}
     */
    /**
     * Alta de cuenta + empresa + suscripción + administrador invitado.
     * $actorUserId es null cuando la crea el propio cliente desde «Prueba gratis» del sitio (registro autoservicio).
     */
    public function create(array $data, ?string $actorUserId): array
    {
        $this->assertRucAvailable($data, $actorUserId);
        $ruc = $data['ruc'];

        $trial = $data['start'] === 'trial';
        $planCode = $trial ? 'P' : $data['plan'];   // docs/03 §9: la prueba es Profesional completo, sin complementos
        $plan = $this->db()->selectOne("select id, code, name, billing_periods, extra_periods, default_period_months from plans where code = ? and is_active and deleted_at is null and code <> 'K'", [$planCode]);
        if (! $plan) {
            throw $this->validation('plan', 'Ese plan no está activo.');
        }
        $months = $this->periodMonths($plan, $data);

        $email = Str::lower(trim($data['admin_email']));
        // Dos altas simultáneas con el mismo RUC: la revisión de arriba no las ve, el índice único sí (422, no 500).
        $result = $this->rucTaken(fn () => $this->db()->transaction(function () use ($data, $ruc, $trial, $plan, $email, $actorUserId, $months) {
            $this->db()->select("select set_config('app.user_id', ?, true)", [$actorUserId ?? '']);

            $accountId = $this->db()->selectOne(
                "insert into accounts (name, account_type, tax_id_type, tax_id, legal_name, billing_email, billing_phone, notes, trial_used_at, created_by)
                 values (?, ?, 'RUC', ?, ?, ?, ?, ?, ?, ?) returning id",
                [
                    ($data['account_name'] ?? null) ?: $data['legal_name'], $data['account_type'], $ruc, $data['legal_name'],
                    $data['billing_email'] ?? $email, $data['billing_phone'] ?? null, $data['notes'] ?? null,
                    $trial ? now() : null, $actorUserId,
                ]
            )->id;

            $headcount = (int) $data['headcount'];
            $companyId = $this->db()->selectOne(
                'insert into companies (account_id, ruc, legal_name, trade_name, economic_sector, headcount_declared, sst_model, created_by)
                 values (?, ?, ?, ?, ?, ?, ?, ?) returning id',
                [
                    $accountId, $ruc, $data['legal_name'], $data['trade_name'] ?? null, $data['economic_sector'] ?? null,
                    $headcount, $headcount >= $this->committeeThreshold() ? 'committee' : 'supervisor', $actorUserId,
                ]
            )->id;

            $period = BillingPeriods::periodFor($months);
            $start = now();
            $end = $trial ? $start->copy()->addDays(config('escudo.subscriptions.trial_days'))
                : (! empty($data['prepaid']) ? $start->copy()   // alta desde una cotización: el periodo lo abre el pago que se registra enseguida
                    : $start->copy()->addMonthsNoOverflow($months));

            $subscriptionId = $this->db()->selectOne(
                'insert into subscriptions (account_id, company_id, plan_id, status, billing_period, period_months, started_at, trial_ends_at,
                                            current_period_start, current_period_end, created_by)
                 values (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?) returning id',
                [$accountId, $companyId, $plan->id, $trial ? 'trialing' : 'active', $period, $months, $start, $trial ? $end : null, $start, $end, $actorUserId]
            )->id;

            // Sede principal, área General, criterios, tableros y feature flags desde la suscripción.
            $this->db()->select('select seed_company_defaults(?)', [$companyId]);
            FeatureFlags::forget($companyId);

            $user = $this->db()->selectOne('select id, full_name, status from users where lower(email) = ? and deleted_at is null', [$email]);
            if ($user?->status === 'disabled') {
                throw $this->validation('admin_email', 'Ese correo pertenece a un usuario deshabilitado.');
            }
            $newUser = $user === null;
            $userId = $user->id ?? $this->db()->selectOne(
                "insert into users (email, full_name, status, created_by) values (?, ?, 'invited', ?) returning id",
                [$email, trim($data['admin_name']), $actorUserId]
            )->id;

            $this->audit($actorUserId, 'account_created', 'accounts', $accountId, [
                'account_id' => $accountId,
                'source' => $actorUserId ? 'panel' : 'self_signup',
                'company' => ['id' => $companyId, 'ruc' => $ruc, 'legal_name' => $data['legal_name']],
                'plan' => $plan->code,
                'status' => $trial ? 'trialing' : 'active',
                'billing_period' => $period,
                'period_months' => $months,
                'admin' => $email,
            ]);

            // Registro autoservicio: queda la prueba de qué versión de Términos y Privacidad aceptó (si ya hay versión vigente).
            if (! empty($data['accepted_legal'])) {
                $this->db()->insert(
                    "insert into legal_acceptances (legal_document_version_id, legal_document_id, doc_type, version_label, user_id, account_id, company_id, context, ip_hash, user_agent)
                     select v.id, d.id, d.doc_type, v.version_label, ?, ?, ?, 'signup', decode(?, 'hex'), ?
                       from legal_documents d join legal_document_versions v on v.id = d.current_version_id
                      where d.doc_type in ('terms', 'privacy') and d.deleted_at is null",
                    [$userId, $accountId, $companyId, $data['ip_hash'] ?? null, $data['user_agent'] ?? null]
                );
            }

            return compact('accountId', 'companyId', 'subscriptionId', 'userId', 'newUser') + ['adminName' => $user->full_name ?? trim($data['admin_name']), 'userActive' => $user?->status === 'active'];
        }), $ruc, $actorUserId);

        // La membresía es dato de la empresa: va por la conexión de la app con app.company_id.
        // Un usuario que ya existe y está activo entra directo; uno nuevo queda invitado hasta crear su contraseña.
        try {
            $membershipId = $this->withCompany($result['companyId'], fn (ConnectionInterface $db) => $db->selectOne(
                'insert into memberships (company_id, user_id, role_id, status, invited_by, invited_at, accepted_at, created_by)
                 select ?, ?, r.id, ?, ?, now(), ?, ? from roles r where r.account_id is null and r.code = ? returning id',
                [
                    $result['companyId'], $result['userId'], $result['userActive'] ? 'active' : 'invited', $actorUserId,
                    $result['userActive'] ? now() : null, $actorUserId, self::ADMIN_ROLE,
                ]
            )->id);
        } catch (\Throwable $e) {
            // Sin administrador la cuenta no sirve: se da de baja lo creado (libera el RUC y la prueba gratuita) y se avisa del error.
            $this->db()->transaction(function () use ($result) {
                $this->db()->update('update subscriptions set deleted_at = now() where id = ?', [$result['subscriptionId']]);
                $this->db()->update('update companies set deleted_at = now() where id = ?', [$result['companyId']]);
                $this->db()->update('update accounts set deleted_at = now(), trial_used_at = null where id = ?', [$result['accountId']]);
            });
            throw $e;
        }

        $this->invitations->send(
            userId: $result['userId'],
            email: $email,
            name: $result['adminName'],
            companyId: $result['companyId'],
            companyName: ($data['trade_name'] ?? null) ?: $data['legal_name'],
            membershipId: $membershipId,
            needsPassword: ! $result['userActive'],
        );

        return [
            'account_id' => $result['accountId'],
            'company_id' => $result['companyId'],
            'subscription_id' => $result['subscriptionId'],
            'invitation' => $result['userActive'] ? 'access_granted' : 'invited',
            'admin_user_id' => $result['userId'],
        ];
    }

    /**
     * Agrega otra empresa (otro RUC) a una cuenta que ya existe: grupo de empresas, cada una con su propia
     * suscripción (docs/03 §1). Los administradores indicados entran también a esta empresa.
     * Con «prepaid» el periodo queda en cero: lo abre el pago que se registra enseguida (alta desde cotización).
     *
     * @param  array{ruc: string, legal_name: string, trade_name?: ?string, economic_sector?: ?string, headcount: int, plan: string, billing_period: string, prepaid?: bool}  $data
     * @param  list<string>  $adminUserIds
     * @return array{company_id: string, subscription_id: string}
     */
    public function addCompany(string $accountId, array $data, array $adminUserIds, string $actorUserId): array
    {
        $ruc = $data['ruc'];
        if (! Ruc::isValid($ruc)) {
            throw $this->validation('ruc', "El RUC {$ruc} no es válido.");
        }
        if ($this->db()->selectOne('select 1 from companies where ruc = ? and deleted_at is null', [$ruc])) {
            throw $this->validation('ruc', "Ya existe una empresa con el RUC {$ruc}.");
        }
        $plan = $this->db()->selectOne("select id, code, billing_periods, extra_periods, default_period_months from plans where code = ? and is_active and deleted_at is null and code <> 'K'", [$data['plan']]);
        if (! $plan) {
            throw $this->validation('plan', 'Ese plan no está activo.');
        }
        $months = $this->periodMonths($plan, $data);
        $account = $this->findAccount($accountId);
        // RN-TEN-02: la cuenta no supera el número de empresas activas que permite su plan vigente (si el plan lo limita).
        $limit = $this->db()->selectOne(
            "select max(p.max_companies) as m, count(*) filter (where p.max_companies is null) as unlimited from companies c
               join subscriptions s on s.company_id = c.id and s.deleted_at is null and s.status in ('trialing', 'active', 'past_due', 'grace')
               join plans p on p.id = s.plan_id
              where c.account_id = ? and c.deleted_at is null and c.status = 'active'", [$accountId]);
        if ($limit && (int) $limit->unlimited === 0 && $limit->m !== null) {
            $active = (int) $this->db()->selectOne("select count(*) as n from companies where account_id = ? and deleted_at is null and status = 'active'", [$accountId])->n;
            if ($active >= (int) $limit->m) {
                throw $this->validation('plan', "El plan de la cuenta permite hasta {$limit->m} empresa(s) activa(s): mejora el plan para agregar otra.");
            }
            $pct = (int) LegalParams::number('companies_limit_alert_pct', 90);
            if (($active + 1) * 100 >= $pct * (int) $limit->m) {
                try {
                    // Los accesos se leen empresa por empresa (la conexión del panel no los ve); cada persona recibe un solo aviso.
                    $admins = [];
                    foreach ($this->db()->select("select id from companies where account_id = ? and deleted_at is null and status = 'active'", [$accountId]) as $c) {
                        foreach ($this->withCompany($c->id, fn (ConnectionInterface $db) => $db->select("select u.email, u.full_name from memberships m join roles r on r.id = m.role_id join users u on u.id = m.user_id
                                 where m.company_id = ? and coalesce(r.base_role_code, r.code) = 'account_admin' and m.status = 'active' and m.deleted_at is null and u.deleted_at is null", [$c->id])) as $a) {
                            $admins[Str::lower($a->email)] = $a;
                        }
                    }
                    foreach ($admins as $a) {
                        app(MailChannel::class)->send($a->email, new SubscriptionNoticeMail($a->full_name, 'Llegas al límite de empresas de tu plan',
                            'Con esta empresa tu cuenta usa '.($active + 1)." de {$limit->m} empresas que permite el plan.", 'info', rtrim((string) config('escudo.frontend_url'), '/').'/cuenta'));
                    }
                } catch (\Throwable $e) {
                    Log::warning('No se pudo avisar del límite de empresas del plan', ['account_id' => $accountId, 'error' => $e->getMessage()]);
                }
            }
        }

        $ids = $this->rucTaken(fn () => $this->db()->transaction(function () use ($accountId, $account, $data, $ruc, $plan, $actorUserId, $months, $limit) {
            $this->db()->select("select set_config('app.user_id', ?, true)", [$actorUserId]);
            // Dos altas a la vez en la misma cuenta: se atienden una tras otra y se vuelve a contar contra el límite del plan.
            $this->db()->selectOne('select id from accounts where id = ? for update', [$accountId]);
            if ($limit && (int) $limit->unlimited === 0 && $limit->m !== null
                && (int) $this->db()->selectOne("select count(*) as n from companies where account_id = ? and deleted_at is null and status = 'active'", [$accountId])->n >= (int) $limit->m) {
                throw $this->validation('plan', "El plan de la cuenta permite hasta {$limit->m} empresa(s) activa(s): mejora el plan para agregar otra.");
            }
            $headcount = (int) $data['headcount'];
            $companyId = $this->db()->selectOne(
                'insert into companies (account_id, ruc, legal_name, trade_name, economic_sector, headcount_declared, sst_model, created_by)
                 values (?, ?, ?, ?, ?, ?, ?, ?) returning id',
                [
                    $accountId, $ruc, $data['legal_name'], $data['trade_name'] ?? null, $data['economic_sector'] ?? null,
                    $headcount, $headcount >= $this->committeeThreshold() ? 'committee' : 'supervisor', $actorUserId,
                ]
            )->id;
            $start = now();
            $end = ! empty($data['prepaid']) ? $start->copy() : $start->copy()->addMonthsNoOverflow($months);
            $subscriptionId = $this->db()->selectOne(
                "insert into subscriptions (account_id, company_id, plan_id, status, billing_period, period_months, started_at, current_period_start, current_period_end, created_by)
                 values (?, ?, ?, 'active', ?, ?, ?, ?, ?, ?) returning id",
                [$accountId, $companyId, $plan->id, BillingPeriods::periodFor($months), $months, $start, $start, $end, $actorUserId]
            )->id;
            $this->db()->select('select seed_company_defaults(?)', [$companyId]);
            FeatureFlags::forget($companyId);
            if ($account->account_type === 'direct') {
                $this->db()->update("update accounts set account_type = 'group', updated_by = ? where id = ?", [$actorUserId, $accountId]);
            }
            $this->audit($actorUserId, 'account_company_added', 'accounts', $accountId, [
                'account_id' => $accountId,
                'company' => ['id' => $companyId, 'ruc' => $ruc, 'legal_name' => $data['legal_name']],
                'plan' => $plan->code,
                'billing_period' => BillingPeriods::periodFor($months),
                'period_months' => $months,
            ]);

            return compact('companyId', 'subscriptionId');
        }), $ruc, $actorUserId);

        // Los administradores de la cuenta entran también a esta empresa. Si aún no crean su contraseña, no pueden
        // iniciar sesión: al aceptar la invitación de la primera empresa ya ven todas.
        foreach (array_unique($adminUserIds) as $userId) {
            $this->withCompany($ids['companyId'], fn (ConnectionInterface $db) => $db->insert(
                "insert into memberships (company_id, user_id, role_id, status, invited_by, invited_at, accepted_at, created_by)
                 select ?, ?, r.id, 'active', ?, now(), now(), ? from roles r where r.account_id is null and r.code = ?",
                [$ids['companyId'], $userId, $actorUserId, $actorUserId, self::ADMIN_ROLE]
            ));
        }

        return ['company_id' => $ids['companyId'], 'subscription_id' => $ids['subscriptionId']];
    }

    /** Reenvía la invitación al administrador de cuenta que aún no crea su contraseña. */
    public function resendInvitation(string $accountId, string $companyId, string $userId, string $actorUserId): void
    {
        $company = $this->db()->selectOne('select id, legal_name, trade_name from companies where id = ? and account_id = ? and deleted_at is null', [$companyId, $accountId]);
        if (! $company) {
            throw ApiProblem::notFound('La empresa no pertenece a esta cuenta.');
        }
        $admin = collect($this->companyAdmins($companyId))->firstWhere('user_id', $userId);
        if (! $admin) {
            throw ApiProblem::notFound('Esa persona no es administradora de la empresa.');
        }
        if ($admin['status'] !== 'invited') {
            throw new ApiProblem(409, 'conflict', 'Invitación ya aceptada', 'Esta persona ya activó su acceso.');
        }

        $this->invitations->send($userId, $admin['email'], $admin['full_name'], $companyId, $company->trade_name ?: $company->legal_name, $admin['membership_id'], true);
        $this->audit($actorUserId, 'invitation_resent', 'memberships', $admin['membership_id'], ['account_id' => $accountId, 'company_id' => $companyId, 'admin' => $admin['email']]);
    }

    /**
     * Corrige los datos de la cuenta (ten.accounts.update del Dueño): nombre, correo y teléfono de facturación y notas.
     *
     * @param  array<string, mixed>  $data  validado en el controlador; solo trae los campos que cambian
     */
    public function updateAccount(string $accountId, array $data, string $actorUserId): void
    {
        $a = $this->findAccount($accountId);
        if (array_key_exists('billing_email', $data) && $data['billing_email'] !== null) {
            $data['billing_email'] = Str::lower(trim($data['billing_email']));
        }
        $changes = $this->diff((array) $a, $data);
        if ($changes === []) {
            return;
        }
        $this->db()->transaction(function () use ($accountId, $changes, $actorUserId) {
            $this->db()->select("select set_config('app.user_id', ?, true)", [$actorUserId]);
            $this->updateRow('accounts', $accountId, array_map(fn ($c) => $c['to'], $changes), $actorUserId);
            $this->audit($actorUserId, 'account_updated', 'accounts', $accountId, ['account_id' => $accountId, 'fields' => $changes]);
        });
    }

    /**
     * Corrige los datos de una empresa de la cuenta: RUC, razón social, nombre comercial, sector y trabajadores declarados.
     * El RUC se valida como en el alta (dígito verificador, sin repetir) y no cambia si ya hay un comprobante emitido a SUNAT
     * con el anterior; los comprobantes por emitir toman el nuevo. Si la cuenta llevaba el RUC o la razón social de esta
     * empresa, se corrigen también en la cuenta.
     *
     * @param  array<string, mixed>  $data  validado en el controlador; solo trae los campos que cambian
     */
    public function updateCompany(string $accountId, string $companyId, array $data, string $actorUserId): void
    {
        $account = $this->findAccount($accountId);
        $company = $this->findCompany($accountId, $companyId);
        $ruc = $data['ruc'] ?? null;
        if ($ruc !== null && $ruc !== trim($company->ruc)) {
            if (! Ruc::isValid($ruc)) {
                throw $this->validation('ruc', 'El RUC no es válido: revisa los 11 dígitos.');
            }
            if ($this->db()->selectOne('select 1 from companies where ruc = ? and id <> ? and deleted_at is null', [$ruc, $companyId])) {
                throw $this->validation('ruc', 'Ya existe otra empresa con este RUC.');
            }
            if ($this->db()->selectOne("select 1 from invoices i join subscriptions s on s.id = i.subscription_id
                                         where s.company_id = ? and i.sunat_status not in ('pending', 'draft') and i.deleted_at is null", [$companyId])) {
                throw $this->validation('ruc', 'Ya hay comprobantes emitidos a SUNAT con el RUC anterior: corrígelos con una nota de crédito antes de cambiarlo.');
            }
            if ($account->trial_used_at !== null && $this->db()->selectOne('select 1 from accounts where tax_id = ? and id <> ? and trial_used_at is not null', [$ruc, $accountId])) {
                throw $this->validation('ruc', 'Ese RUC ya usó su prueba gratuita en otra cuenta.');
            }
        }

        $row = (array) $company;
        $row['ruc'] = trim($company->ruc);
        $changes = $this->diff($row, $data);
        if ($changes === []) {
            return;
        }
        $this->db()->transaction(function () use ($account, $accountId, $companyId, $company, $changes, $actorUserId) {
            $this->db()->select("select set_config('app.user_id', ?, true)", [$actorUserId]);
            $this->updateRow('companies', $companyId, array_map(fn ($c) => $c['to'], $changes), $actorUserId);

            // La cuenta nació con el RUC y la razón social de su primera empresa: si los tiene, se corrigen con ella.
            $accountSet = [];
            if (isset($changes['ruc']) && trim((string) $account->tax_id) === trim($company->ruc)) {
                $accountSet['tax_id'] = $changes['ruc']['to'];
            }
            if (isset($changes['legal_name']) && $account->legal_name === $company->legal_name) {
                $accountSet['legal_name'] = $changes['legal_name']['to'];
                if ($account->name === $company->legal_name) {
                    $accountSet['name'] = $changes['legal_name']['to'];
                }
            }
            if ($accountSet !== []) {
                $this->updateRow('accounts', $accountId, $accountSet, $actorUserId);
            }
            // Los comprobantes aún no emitidos salen con los datos corregidos.
            if (isset($changes['ruc']) || isset($changes['legal_name'])) {
                $this->db()->update(
                    "update invoices i set customer_tax_id = coalesce(?, i.customer_tax_id), customer_name = coalesce(?, i.customer_name), updated_at = now()
                       from subscriptions s where s.id = i.subscription_id and s.company_id = ? and i.sunat_status in ('pending', 'draft') and i.deleted_at is null",
                    [$changes['ruc']['to'] ?? null, $changes['legal_name']['to'] ?? null, $companyId]
                );
            }
            FeatureFlags::forget($companyId);
            $this->audit($actorUserId, 'company_updated', 'companies', $companyId, [
                'account_id' => $accountId,
                'company' => $company->trade_name ?: $company->legal_name,
                'fields' => $changes,
            ]);
        });
    }

    /**
     * Corrige el nombre o el correo del administrador que aún no crea su contraseña (por ejemplo, un correo mal escrito)
     * y le reenvía la invitación: el enlace que salió al correo anterior deja de servir. Si la cuenta tomó ese mismo correo
     * para la facturación (se deja vacío en el alta), se corrige también.
     *
     * @param  array{full_name?: string, email?: string}  $data
     */
    public function correctAdmin(string $accountId, string $companyId, string $userId, array $data, string $actorUserId): void
    {
        $company = $this->findCompany($accountId, $companyId);
        $admin = collect($this->companyAdmins($companyId))->firstWhere('user_id', $userId);
        if (! $admin) {
            throw ApiProblem::notFound('Esa persona no es administradora de la empresa.');
        }
        $user = $this->db()->selectOne('select id, email, full_name, status from users where id = ? and deleted_at is null', [$userId]);
        if ($admin['status'] !== 'invited' || $user?->status !== 'invited') {
            throw new ApiProblem(409, 'conflict', 'Acceso ya activado',
                'Esta persona ya creó su contraseña: el correo y el nombre los cambia ella desde «Mi cuenta».');
        }
        if (isset($data['email'])) {
            $data['email'] = Str::lower(trim($data['email']));
            if ($this->db()->selectOne('select 1 from users where lower(email) = ? and id <> ? and deleted_at is null', [$data['email'], $userId])) {
                throw $this->validation('email', 'Ese correo ya pertenece a otro usuario de EscudoSST.');
            }
        }
        if (isset($data['full_name'])) {
            $data['full_name'] = trim($data['full_name']);
        }
        $changes = $this->diff((array) $user, $data);
        if ($changes === []) {
            return;
        }
        $this->db()->transaction(function () use ($userId, &$changes, $actorUserId, $accountId, $companyId) {
            $this->db()->select("select set_config('app.user_id', ?, true)", [$actorUserId]);
            $this->updateRow('users', $userId, array_map(fn ($c) => $c['to'], $changes), $actorUserId);
            $billing = $this->findAccount($accountId)->billing_email;
            if (isset($changes['email']) && $billing !== null && Str::lower($billing) === Str::lower((string) $changes['email']['from'])) {
                $this->updateRow('accounts', $accountId, ['billing_email' => $changes['email']['to']], $actorUserId);
                $changes['billing_email'] = ['from' => $billing, 'to' => $changes['email']['to']];
            }
            $this->audit($actorUserId, 'admin_corrected', 'users', $userId, ['account_id' => $accountId, 'company_id' => $companyId, 'fields' => $changes]);
        });

        $this->invitations->send($userId, $changes['email']['to'] ?? $user->email, $changes['full_name']['to'] ?? $user->full_name, $companyId,
            $company->trade_name ?: $company->legal_name, $admin['membership_id'], true);
        $this->audit($actorUserId, 'invitation_resent', 'memberships', $admin['membership_id'],
            ['account_id' => $accountId, 'company_id' => $companyId, 'admin' => $changes['email']['to'] ?? $user->email]);
    }

    private function findCompany(string $accountId, string $companyId): object
    {
        $c = Str::isUuid($companyId)
            ? $this->db()->selectOne('select id, ruc, legal_name, trade_name, economic_sector, headcount_declared from companies where id = ? and account_id = ? and deleted_at is null', [$companyId, $accountId])
            : null;

        return $c ?? throw ApiProblem::notFound('La empresa no pertenece a esta cuenta.');
    }

    /**
     * Campos que cambian: {campo: {from, to}}.
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $data
     * @return array<string, array{from: mixed, to: mixed}>
     */
    private function diff(array $before, array $data): array
    {
        $changes = [];
        foreach ($data as $k => $v) {
            $from = $before[$k] ?? null;
            if ((string) $from !== (string) $v || ($from === null) !== ($v === null)) {
                $changes[$k] = ['from' => $from, 'to' => $v];
            }
        }

        return $changes;
    }

    /** @param  array<string, mixed>  $set  columnas fijas del código (nunca nombres que vengan de la petición sin validar) */
    private function updateRow(string $table, string $id, array $set, string $actorUserId): void
    {
        $cols = implode(', ', array_map(fn ($k) => "{$k} = ?", array_keys($set)));
        $this->db()->update("update {$table} set {$cols}, updated_at = now(), updated_by = ? where id = ?", [...array_values($set), $actorUserId, $id]);
    }

    public function findAccount(string $accountId): object
    {
        $a = Str::isUuid($accountId)
            ? $this->db()->selectOne('select * from accounts where id = ? and deleted_at is null', [$accountId])
            : null;

        return $a ?? throw ApiProblem::notFound('La cuenta no existe.');
    }

    /** Línea de tiempo: eventos de plataforma de la cuenta, del más reciente al más antiguo. */
    public function timeline(string $accountId): array
    {
        return array_map(fn ($r) => [
            'id' => $r->id,
            'occurred_at' => $r->occurred_at,
            'action' => $r->action,
            'actor' => $r->actor,
            'reason' => $r->reason,
            'changes' => json_decode($r->changes ?? 'null', true),
        ], $this->db()->select(
            "select l.id, l.occurred_at, l.action, l.reason, l.changes, u.full_name as actor
               from audit_logs l left join users u on u.id = l.actor_user_id
              where l.company_id is null and (l.entity_id = ?::uuid or l.changes->>'account_id' = ?)
              order by l.occurred_at desc limit 100",
            [$accountId, $accountId]
        ));
    }

    /**
     * Evento de plataforma en audit_logs. Sin actor = acción automática del sistema (proceso diario).
     * $actorRole: rol de quien actúa cuando no es el Dueño de la plataforma (p. ej. el account_admin que programa su baja).
     */
    public function audit(?string $actorUserId, string $action, string $entity, ?string $entityId, array $changes, ?string $reason = null, ?string $actorRole = null): void
    {
        $this->db()->insert(
            "insert into audit_logs (company_id, actor_user_id, actor_role, actor_type, action, module_code, entity_type, entity_id, changes, reason)
             values (null, ?, ?, ?, ?, 'SUS', ?, ?, ?::jsonb, ?)",
            [
                $actorUserId, $actorUserId ? ($actorRole ?? 'platform_owner') : null, $actorUserId ? 'user' : 'system',
                $action, $entity, $entityId, json_encode($changes, JSON_UNESCAPED_UNICODE), $reason,
            ]
        );
    }

    /** Administradores de cuenta de la empresa (lectura con app.company_id de esa empresa). */
    public function companyAdmins(string $companyId): array
    {
        return $this->withCompany($companyId, fn (ConnectionInterface $db) => array_map(fn ($r) => (array) $r, $db->select(
            'select m.id as membership_id, u.id as user_id, u.full_name, u.email, m.status, u.mfa_enabled, u.last_login_at, m.invited_at
               from memberships m join roles r on r.id = m.role_id join users u on u.id = m.user_id
              where m.company_id = ? and r.code = ? and m.deleted_at is null and u.deleted_at is null
              order by u.full_name',
            [$companyId, self::ADMIN_ROLE]
        )));
    }

    /**
     * @template T
     *
     * @param  callable(ConnectionInterface): T  $fn
     * @return T
     */
    public function withCompany(string $companyId, callable $fn): mixed
    {
        $db = DB::connection('pgsql');

        return $db->transaction(function () use ($db, $companyId, $fn) {
            // Si ya hay una transacción abierta (pruebas), SET LOCAL duraría hasta su fin: se restaura el valor previo.
            $previous = $db->selectOne("select current_setting('app.company_id', true) as v")->v ?? '';
            $db->select("select set_config('app.company_id', ?, true)", [$companyId]);
            try {
                return $fn($db);
            } finally {
                $db->select("select set_config('app.company_id', ?, true)", [$previous]);
            }
        });
    }

    private function subscriptionAddons(string $subscriptionId): array
    {
        return array_map(fn ($r) => (array) $r, $this->db()->select(
            "select a.code, a.name, a.module_code, sa.status, sa.started_at, sa.ended_at
               from subscription_addons sa join addons a on a.id = sa.addon_id
              where sa.subscription_id = ? and sa.deleted_at is null and sa.status = 'active'
              order by a.name",
            [$subscriptionId]
        ));
    }

    /** Pagos registrados de la suscripción, del más reciente al más antiguo. */
    private function subscriptionPayments(string $subscriptionId): array
    {
        return array_map(fn ($r) => array_merge((array) $r, ['amount' => (float) $r->amount]), $this->db()->select(
            "select pa.id, pa.amount, pa.currency, pa.method, pa.reference, pa.paid_at, pa.status, i.lines->0->>'description' as concept,
                    i.sunat_status, u.full_name as registered_by
               from payments pa join invoices i on i.id = pa.invoice_id left join users u on u.id = pa.created_by
              where i.subscription_id = ? and pa.deleted_at is null
              order by pa.paid_at desc, pa.created_at desc limit 50",
            [$subscriptionId]
        ));
    }

    /** Feature flags resultantes de la empresa: conteo por modo y módulos no bloqueados. */
    private function moduleSummary(string $companyId): array
    {
        $rows = $this->db()->select(
            'select f.module_code as code, m.name, f.mode, f.source, f.reason, f.valid_until
               from feature_flags f join modules m on m.code = f.module_code
              where f.company_id = ? and f.deleted_at is null and m.deleted_at is null
              order by m.name',
            [$companyId]
        );
        $counts = ['enabled' => 0, 'read_only' => 0, 'locked' => 0, 'disabled_by_company' => 0];
        foreach ($rows as $r) {
            $counts[$r->mode] = ($counts[$r->mode] ?? 0) + 1;
        }

        return [
            'counts' => $counts,
            'items' => array_values(array_map(fn ($r) => (array) $r, array_filter($rows, fn ($r) => $r->mode !== 'locked'))),
            // RN-SUS-02: todos los módulos (también los bloqueados) para dar o quitar una excepción.
            'all' => array_map(fn ($r) => (array) $r, $rows),
        ];
    }

    /**
     * Meses del periodo con que nace la suscripción: los que se eligieron (period_months, o billing_period mensual/anual
     * de las cotizaciones) o, si no se eligió, el periodo predeterminado del plan. Elegido a mano, debe ofrecerlo el plan.
     */
    private function periodMonths(object $plan, array $data): int
    {
        $offered = BillingPeriods::offered($this->pgArray($plan->billing_periods), $plan->extra_periods);
        if (isset($data['period_months']) && $data['period_months'] !== null && $data['period_months'] !== '') {
            $months = (int) $data['period_months'];
            if (! in_array($months, $offered, true)) {
                throw $this->validation('period_months', 'El plan elegido no se cobra con ese periodo.');
            }

            return $months;
        }
        if (in_array($data['billing_period'] ?? null, ['monthly', 'annual'], true)) {
            return $data['billing_period'] === 'annual' ? 12 : 1;
        }
        $default = (int) $plan->default_period_months;

        return in_array($default, $offered, true) ? $default : ($offered[0] ?? 1);
    }

    /** @return list<string> Arreglo de Postgres (texto «{a,b}» o, desde to_jsonb, una lista). */
    private function pgArray(mixed $v): array
    {
        if (is_array($v)) {
            return array_values($v);
        }

        return $v === null || $v === '{}' ? [] : array_map(fn ($x) => trim($x, '"'), explode(',', trim($v, '{}')));
    }

    private function companySubscriptionsSql(): string
    {
        return "select c.id as company_id, c.account_id, c.ruc, c.legal_name, c.trade_name, c.economic_sector, c.headcount_declared, c.sst_model,
                       c.status as company_status, c.created_at as company_created_at,
                       s.id as subscription_id, s.status, s.billing_period, s.period_months, s.started_at, s.trial_ends_at,
                       s.current_period_end, s.grace_until, s.cancel_reason, p.code as plan_code, p.name as plan_name,
                       p.price_reference as plan_price, p.billing_periods as plan_billing_periods, p.extra_periods as plan_extra_periods,
                       (select count(*) from subscription_addons sa
                         where sa.subscription_id = s.id and sa.status = 'active' and sa.deleted_at is null) as addons_count,
                       (select sum(ad.price_reference * sa.quantity) from subscription_addons sa join addons ad on ad.id = sa.addon_id
                         where sa.subscription_id = s.id and sa.status = 'active' and sa.deleted_at is null) as addons_price,
                       (select count(*) from subscription_addons sa join addons ad on ad.id = sa.addon_id
                         where sa.subscription_id = s.id and sa.status = 'active' and sa.deleted_at is null and ad.price_reference is null) as addons_unpriced
                  from companies c
                  left join lateral (
                       select * from subscriptions s
                        where s.company_id = c.id and s.deleted_at is null
                        order by (s.status not in ('cancelled', 'trial_expired')) desc, s.started_at desc
                        limit 1) s on true
                  left join plans p on p.id = s.plan_id
                 where c.deleted_at is null";
    }

    private function companyRow(array $r): array
    {
        $months = 1;
        $priced = $r['plan_price'] !== null && (int) ($r['addons_unpriced'] ?? 0) === 0;

        return [
            'id' => $r['company_id'],
            'ruc' => trim($r['ruc']),
            'legal_name' => $r['legal_name'],
            'trade_name' => $r['trade_name'],
            'economic_sector' => $r['economic_sector'] ?? null,
            'headcount_declared' => $r['headcount_declared'] !== null ? (int) $r['headcount_declared'] : null,
            'sst_model' => $r['sst_model'],
            'status' => $r['company_status'],
            'subscription' => $r['subscription_id'] ? [
                'id' => $r['subscription_id'],
                'status' => $r['status'],
                'plan_code' => $r['plan_code'],
                'plan_name' => $r['plan_name'],
                'billing_period' => $r['billing_period'],
                'period_months' => $months = BillingPeriods::monthsFor($r['billing_period'], $r['period_months'] === null ? null : (int) $r['period_months']),
                'period_label' => BillingPeriods::label($months),
                'started_at' => $r['started_at'],
                'trial_ends_at' => $r['trial_ends_at'],
                'current_period_end' => $r['current_period_end'],
                'grace_until' => $r['grace_until'],
                'cancel_reason' => $r['cancel_reason'],
                'addons_count' => (int) $r['addons_count'],
                // Monto de un periodo (plan + complementos activos). Null si algún precio está «por definir».
                'period_price' => $priced ? BillingPeriods::price((string) $r['plan_price'], (string) ($r['addons_price'] ?? '0'), $months, $r['plan_extra_periods'], $this->annualDiscount ??= Pricing::annualDiscountPct('platform')) : null,
                // Periodos que ofrece el plan, con su monto: el registro de pago propone el actual y permite cambiarlo.
                'period_options' => BillingPeriods::options($this->pgArray($r['plan_billing_periods']), $r['plan_extra_periods'], $priced ? (string) $r['plan_price'] : null,
                    (string) ($r['addons_price'] ?? '0'), $this->annualDiscount ??= Pricing::annualDiscountPct('platform'), $priced),
            ] : null,
        ];
    }

    /** Parámetro legal committee_threshold_workers (Ley 29783, art. 29) vigente a hoy. */
    public function committeeThreshold(): int
    {
        $v = $this->db()->selectOne(
            "select value from legal_parameters
              where company_id is null and key = 'committee_threshold_workers' and valid_from <= current_date and (valid_to is null or valid_to >= current_date) and deleted_at is null
              order by valid_from desc limit 1"
        );

        return (int) ($v->value ?? 20);
    }

    /** El índice único del RUC (uq_companies_1) atrapa la carrera entre dos altas: responde como la revisión previa. */
    private function rucTaken(callable $fn, string $ruc, ?string $actorUserId): mixed
    {
        try {
            return $fn();
        } catch (UniqueConstraintViolationException $e) {
            if (! str_contains($e->getMessage(), 'uq_companies_1')) {
                throw $e;
            }
            throw $this->validation('ruc', $actorUserId ? "Ya existe una empresa con el RUC {$ruc}." : 'Esta empresa ya está registrada en EscudoSST. Si eres parte de ella, pide acceso a su administrador o inicia sesión.');
        }
    }

    private function validation(string $field, string $message): ApiProblem
    {
        return new ApiProblem(422, 'validation_failed', 'Revisa los datos ingresados', $message, ['errors' => [$field => [$message]]]);
    }
}
