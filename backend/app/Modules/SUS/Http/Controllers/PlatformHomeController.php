<?php

namespace App\Modules\SUS\Http\Controllers;

use App\Core\Auth\PlatformAccess;
use App\Core\Support\Providers;
use App\Http\Controllers\Controller;
use App\Modules\SUS\Services\AccountsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * GET /internal/home — inicio del panel: quién espera respuesta y cómo va el mes. Cada bloque viene en null si el rol no ve
 * esa sección. De las empresas solo se usa su cuenta, su suscripción y la fecha del último ingreso: nunca datos de su SST.
 */
class PlatformHomeController extends Controller
{
    /** Días sin que nadie de la empresa entre para avisar al Dueño, si el parámetro sus.idle_company_days no está. */
    private const IDLE_DAYS = 14;

    private const LIMIT = 6;

    private const CURRENT = 'select distinct on (s.company_id) s.* from subscriptions s join companies c on c.id = s.company_id and c.deleted_at is null where s.deleted_at is null order by s.company_id, s.started_at desc';

    public function __invoke(Request $request, AccountsService $accounts): JsonResponse
    {
        $sees = array_keys(PlatformAccess::permissionsFor($request->user()));
        $on = fn (string $section, callable $fn) => in_array($section, $sees, true) ? $fn() : null;

        return response()->json(['data' => [
            'setup' => $this->setup($request),
            'requests' => $on('site', fn () => $this->requests()),
            'payments' => $on('site', fn () => $this->payments()),
            'late' => $on('accounts', fn () => $this->late()),
            'idle' => $on('accounts', fn () => $this->idle($accounts)),
            'trials' => $on('accounts', fn () => $this->trials()),
            'month' => $on('metrics', fn () => $this->month()),
            'tickets' => $on('tickets', fn () => $this->tickets()),
            'topics' => $on('tickets', fn () => $this->topics()),
        ]])->header('Cache-Control', 'no-store, private');
    }

    /**
     * Lo que el equipo completa antes de salir en vivo. Cada dato llega solo a quien puede cambiarlo.
     *
     * @return list<array{key: string, done: bool, value: ?string}>
     */
    private function setup(Request $request): array
    {
        $can = fn (string $section) => PlatformAccess::canManage($request->user(), $section);
        $item = fn (string $key, bool $done, mixed $value = null) => ['key' => $key, 'done' => $done, 'value' => $value === null ? null : (string) $value];
        $out = [];
        if ($can('site')) {
            $s = (array) $this->db()->selectOne("select nullif(trim(legal_address), '') as legal_address,
                    case when nullif(trim(complaints_officer_email), '') is not null then nullif(trim(complaints_officer_name), '') end as complaints,
                    nullif(trim(privacy_email), '') as privacy, nullif(trim(sales_email), '') as sales,
                    case when nullif(trim(payment_instructions), '') is not null then 'Escritos' end as payment,
                    nullif(trim(contact_email), '') as email, nullif(trim(contact_phone), '') as phone,
                    nullif(trim(whatsapp_number), '') as whatsapp, nullif(trim(support_email), '') as support
                    from site_settings where singleton and deleted_at is null");
            $n = (int) $this->db()->selectOne("select count(*) as n from site_testimonials where status = 'published' and publication_consent and not is_example and deleted_at is null")->n;
            foreach (['legal_address', 'complaints', 'privacy', 'sales', 'payment', 'email', 'phone', 'whatsapp', 'support'] as $key) {
                $out[] = $item($key, isset($s[$key]), $s[$key] ?? null);
            }
        }
        if ($can('plans')) {
            $p = $this->db()->selectOne("select price_reference, price_confirmed_at from plans where code = 'K' and deleted_at is null");
            $out[] = $item('price', isset($p->price_reference, $p->price_confirmed_at), $p->price_reference ?? null);
        }
        if ($can('site')) {
            $out[] = $item('testimonials', $n > 0, $n);
        }
        if ($can('providers')) {
            $out[] = $item('antivirus', trim((string) config('escudo.antivirus.host')) !== '' || Providers::live('antivirus'));
            $out[] = $item('captcha', Providers::live('captcha'));
        }

        return $out;
    }

    /** Solicitudes nuevas del sitio (cotización, demostración o consulta), la que más espera primero. */
    private function requests(): array
    {
        return $this->list("select r.id, r.request_type as type, coalesce(nullif(trim(r.company_name), ''), r.full_name) as name, p.name as plan, r.headcount, r.created_at as at from demo_requests r left join plans p on p.code = r.interest_plan_code
                             where r.status = 'new' and r.deleted_at is null order by (r.request_type = 'quote') desc, r.created_at");
    }

    /** Clientes que ya enviaron su constancia y esperan que se confirme el pago. */
    private function payments(): array
    {
        return $this->list("select q.id, coalesce(d.company_name, q.contact_name) as name, q.payment_submitted_at as at from sales_quotes q left join demo_requests d on d.id = q.demo_request_id
                             where q.status = 'payment_submitted' and q.deleted_at is null order by q.payment_submitted_at");
    }

    private function late(): array
    {
        return $this->list('select x.account_id, coalesce(c.trade_name, c.legal_name) as name, p.name as plan, x.status, x.current_period_end as at from ('.self::CURRENT.") x join companies c on c.id = x.company_id join plans p on p.id = x.plan_id
                             where x.status in ('past_due', 'read_only') order by x.current_period_end nulls last");
    }

    private function idle(AccountsService $accounts): array
    {
        $limit = max(1, (int) ($this->db()->selectOne("select value from legal_parameters where key = 'sus.idle_company_days' and company_id is null and deleted_at is null
                and valid_from <= current_date and (valid_to is null or valid_to >= current_date) order by valid_from desc limit 1")->value ?? self::IDLE_DAYS));
        $rows = $this->db()->select('select x.company_id, x.account_id, x.status, coalesce(c.trade_name, c.legal_name) as name, c.phone, p.name as plan, c.created_at from ('.self::CURRENT.") x join companies c on c.id = x.company_id join plans p on p.id = x.plan_id
                                      where x.status in ('active', 'trialing', 'past_due') and c.created_at < now() - make_interval(days => ?::int)", [$limit]);
        $out = [];
        foreach ($rows as $r) {
            // El ingreso está en las membresías, que solo se leen dentro de cada empresa. Un acceso de soporte no cuenta.
            $last = $accounts->withCompany($r->company_id, fn ($db) => $db->selectOne(
                'select max(last_access_at) as at from memberships where company_id = ? and deleted_at is null and not coalesce(is_support_session, false)', [$r->company_id]))->at;
            $days = $last ? (int) floor((time() - strtotime($last)) / 86400) : null;
            if ($days === null || $days >= $limit) {
                $out[] = ['account_id' => $r->account_id, 'name' => $r->name, 'plan' => $r->plan, 'trial' => $r->status === 'trialing', 'phone' => $r->phone, 'days' => $days];
            }
        }
        usort($out, fn ($a, $b) => [$a['trial'], -($a['days'] ?? 99999)] <=> [$b['trial'], -($b['days'] ?? 99999)]);

        return ['total' => count($out), 'after_days' => $limit, 'items' => array_slice($out, 0, self::LIMIT)];
    }

    private function trials(): array
    {
        return $this->list('select x.account_id, coalesce(c.trade_name, c.legal_name) as name, (x.trial_ends_at at time zone \'America/Lima\')::date - (now() at time zone \'America/Lima\')::date as days from ('.self::CURRENT.") x join companies c on c.id = x.company_id
                             where x.status = 'trialing' and x.trial_ends_at >= now() order by x.trial_ends_at");
    }

    private function month(): array
    {
        $r = $this->db()->selectOne("with m as (select date_trunc('month', now() at time zone 'America/Lima') as d)
            select (select count(*) from (".self::CURRENT.") x where x.status in ('active', 'trialing', 'past_due')) as active,
                   (select count(*) from companies c, m where c.deleted_at is null and (c.created_at at time zone 'America/Lima') >= m.d) as new,
                   (select count(*) from subscriptions s, m where s.deleted_at is null and (s.cancelled_at at time zone 'America/Lima') >= m.d) as gone");

        return ['active' => (int) $r->active, 'new' => (int) $r->new, 'gone' => (int) $r->gone];
    }

    /** Consultas de las empresas sin respuesta, la que más espera primero. */
    private function tickets(): array
    {
        return $this->list("select t.id, t.topic, t.subject, u.full_name as person, coalesce(c.trade_name, c.legal_name) as name, t.created_at as at from support_tickets t join companies c on c.id = t.company_id join users u on u.id = t.user_id
                             where t.status = 'open' order by t.created_at");
    }

    private function topics(): array
    {
        $rows = $this->db()->select("select topic, count(*) as n from support_tickets where created_at >= now() - interval '7 days' group by topic order by 2 desc, 1");

        return ['total' => array_sum(array_map(fn ($r) => (int) $r->n, $rows)), 'top' => $rows ? ['topic' => $rows[0]->topic, 'count' => (int) $rows[0]->n] : null];
    }

    private function list(string $sql): array
    {
        $rows = $this->db()->select("select q.*, count(*) over () as total from ({$sql}) q limit ".self::LIMIT);

        return ['total' => (int) ($rows[0]->total ?? 0), 'items' => array_map(fn ($r) => array_diff_key((array) $r, ['total' => 1]), $rows)];
    }

    private function db()
    {
        return DB::connection('platform');
    }
}
