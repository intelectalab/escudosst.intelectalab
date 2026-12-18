<?php

namespace App\Modules\AUL;

use App\Core\Http\ApiProblem;
use App\Core\Support\FieldCipher;
use App\Core\Support\LegalParams;
use App\Core\Support\Soles;
use App\Core\Tenancy\CompanyContext;
use App\Modules\USR\Services\AccountSecurityService;
use Brick\Money\Money;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Reglas compartidas de la venta de cursos (M-VTA), dentro del contexto de la empresa vendedora:
 *  - cupón validado en el servidor (RN-VTA-11): activo, vigente, oferta incluida, monto mínimo, usos totales y por comprador;
 *    el uso se cuenta solo al pagarse el pedido.
 *  - precio del pedido con descuento e IGV (RN-VTA-10) y vencimiento del pedido pendiente (RN-VTA-12, order_payment_ttl_minutes).
 *  - participante externo por documento (se reutiliza si ya existe).
 */
final class VtaSales
{
    /** Estados del pedido (M-VTA §9) con su nombre para reportes y pantallas. */
    public const ORDER_STATUS = ['draft' => 'Borrador', 'pending_payment' => 'Pendiente de pago', 'paid' => 'Pagado', 'fulfilled' => 'Entregado', 'expired' => 'Vencido',
        'cancelled' => 'Anulado', 'failed' => 'Pago rechazado', 'partially_refunded' => 'Reembolso parcial', 'refunded' => 'Reembolsado'];

    /** Pedidos cobrados: pagados, entregados o con reembolso. */
    public const SOLD = ['paid', 'fulfilled', 'partially_refunded', 'refunded'];

    /** @return array{coupon_id: ?string, discount: Money} */
    public static function coupon(?string $code, object $offer, Money $gross, string $email, ?string $document): array
    {
        $code = trim((string) $code);
        if ($code === '') {
            return ['coupon_id' => null, 'discount' => Soles::zero()];
        }
        $c = DB::selectOne('select * from coupons where lower(code) = lower(?) and deleted_at is null', [$code]);
        $bad = fn (string $m) => throw new ApiProblem(422, 'validation_failed', 'Revisa el cupón', $m, ['errors' => ['coupon_code' => [$m]]]);
        if (! $c || ! $c->is_active) {
            $bad('Ese cupón no existe o no está activo.');
        }
        if (($c->valid_from && strtotime($c->valid_from) > time()) || ($c->valid_until && strtotime($c->valid_until) <= time())) {
            $bad('Ese cupón no está vigente.');
        }
        if ($c->applies_to === 'offers' && ! in_array($offer->id, self::uuids($c->course_offer_ids), true)) {
            $bad('Ese cupón no aplica a este curso.');
        }
        if ($c->min_order_total !== null && $gross->isLessThan(Soles::of($c->min_order_total))) {
            $bad('Ese cupón es para compras desde '.Soles::format(Soles::of($c->min_order_total)).'.');
        }
        if ($c->max_redemptions !== null && (int) $c->redemptions_count >= (int) $c->max_redemptions) {
            $bad('Ese cupón ya se usó el máximo de veces.');
        }
        if ($c->max_redemptions_per_buyer !== null) {
            $used = (int) DB::selectOne(
                "select count(*) as n from orders where coupon_id = ? and deleted_at is null and status in ('paid', 'fulfilled', 'partially_refunded')
                    and (lower(buyer_email) = lower(?) or (?::text is not null and buyer_document_number = ?::text))",
                [$c->id, $email, $document, $document]
            )->n;
            if ($used >= (int) $c->max_redemptions_per_buyer) {
                $bad('Ya usaste este cupón el máximo de veces permitido.');
            }
        }
        $discount = $c->discount_type === 'percent' ? Soles::percent($gross, (string) $c->discount_value) : Soles::min(Soles::of($c->discount_value), $gross);

        return ['coupon_id' => $c->id, 'discount' => Soles::max(Soles::zero(), $discount)];
    }

    /** @return array{total: Money, subtotal: Money, igv: Money} sobre el monto ya descontado */
    public static function amounts(object $offer, Money $net): array
    {
        $sub = $offer->price_includes_igv && $offer->igv_affectation === 'taxed' ? Soles::withoutIgv($net) : $net;

        return ['total' => $net, 'subtotal' => $sub, 'igv' => $net->minus($sub)];
    }

    public static function ttlMinutes(): int
    {
        return max(15, (int) LegalParams::number('order_payment_ttl_minutes', 4320));
    }

    /** Participante externo por su documento (se reutiliza si ya existe). */
    public static function learner(string $company, array $d, ?string $actor = null, ?string $buyerRuc = null, ?string $buyerName = null): string
    {
        $doc = strtoupper(trim((string) $d['document_number']));
        $hash = hash_hmac('sha256', $doc, (string) config('app.key'));
        $found = DB::selectOne("select id from external_learners where document_number_hash = decode(?, 'hex') and deleted_at is null", [$hash]);
        if ($found) {
            if ($buyerRuc) {
                DB::update('update external_learners set buyer_company_ruc = coalesce(buyer_company_ruc, ?), buyer_company_name = coalesce(buyer_company_name, ?), updated_at = now() where id = ?',
                    [$buyerRuc, $buyerName, $found->id]);
            }

            return $found->id;
        }

        return DB::selectOne(
            "insert into external_learners (company_id, document_type, document_number, document_number_hash, document_last4, first_name, last_name, email,
                buyer_company_ruc, buyer_company_name, data_consent_at, consent_text_version, source, created_by, updated_by)
             values (?, ?, ?, decode(?, 'hex'), ?, ?, ?, ?, ?, ?, now(), 'v1', ?, ?, ?) returning id",
            [$company, in_array($d['document_type'] ?? 'DNI', ['DNI', 'CE', 'PTP', 'PASSPORT'], true) ? ($d['document_type'] ?? 'DNI') : 'OTHER', FieldCipher::encrypt($doc),
                $hash, substr($doc, -4), $d['first_name'], $d['last_name'], mb_strtolower((string) $d['email']), $buyerRuc, $buyerName,
                $buyerRuc ? 'license' : 'purchase', $actor, $actor]
        )->id;
    }

    /**
     * docs/04 «una matrícula vigente por persona y curso»: si el participante ya está matriculado o cursando el curso,
     * se responde 409 con un mensaje claro antes de insertar (antes chocaba con uq_course_enrollments_3 y daba error 500).
     */
    public static function assertNoActiveEnrollment(?string $learnerId, string $courseId, string $who = 'Esa persona'): void
    {
        if (! $learnerId) {
            return;
        }
        $e = DB::selectOne("select e.status, c.title from course_enrollments e join courses c on c.id = e.course_id
                             where e.course_id = ? and e.external_learner_id = ? and e.status in ('enrolled', 'in_progress') and e.deleted_at is null limit 1",
            [$courseId, $learnerId]);
        if ($e) {
            $state = $e->status === 'in_progress' ? 'está cursando' : 'ya está matriculada en';
            throw new ApiProblem(409, 'conflict', 'Matrícula vigente', "{$who} {$state} «{$e->title}»: no se puede matricular de nuevo hasta que termine o se anule esa matrícula.");
        }
    }

    /**
     * Revisión periódica de los estados de la ficha (M-VTA §9), con la empresa como contexto:
     *  - pedido pending_payment cuyo plazo venció → expired y libera el aforo (RN-VTA-12); devuelve cuántos vencieron;
     *  - oferta published o paused → closed al vencer sale_ends_at o agotarse el aforo;
     *  - cupos active → expired al pasar su fecha límite de asignación;
     *  - asignación de cupo assigned → started → completed según la matrícula que generó.
     */
    public static function expire(ConnectionInterface $db): int
    {
        $n = $db->update("update orders set status = 'expired', updated_at = now() where status = 'pending_payment' and expires_at is not null and expires_at <= now() and deleted_at is null");
        self::closeOffers($db);
        $db->update("update course_licenses set status = 'expired', updated_at = now() where status = 'active' and expires_at is not null and expires_at <= now() and deleted_at is null");
        self::syncAssignments($db);

        return $n;
    }

    /** Oferta published o paused → closed al vencer sale_ends_at o agotarse el aforo (M-VTA §9). */
    public static function closeOffers(ConnectionInterface $db, ?string $offerId = null): int
    {
        return $db->update("update course_offers set status = 'closed', updated_at = now()
                             where status in ('published', 'paused') and deleted_at is null and (?::uuid is null or id = ?::uuid)
                               and ((sale_ends_at is not null and sale_ends_at <= now()) or (seats_total is not null and seats_sold >= seats_total))", [$offerId, $offerId]);
    }

    /**
     * Asignación de cupo assigned → started (el asignado inició el curso) → completed (lo terminó), según su matrícula
     * (M-VTA §9). Una asignación liberada no cambia.
     */
    public static function syncAssignments(ConnectionInterface $db, ?string $licenseId = null): int
    {
        $n = $db->update("update license_assignments a set status = 'completed', updated_at = now() from course_enrollments e
                           where e.id = a.enrollment_id and a.status in ('assigned', 'started') and a.deleted_at is null and e.completed_at is not null
                             and (?::uuid is null or a.course_license_id = ?::uuid)", [$licenseId, $licenseId]);

        return $n + $db->update("update license_assignments a set status = 'started', updated_at = now() from course_enrollments e
                                  where e.id = a.enrollment_id and a.status = 'assigned' and a.deleted_at is null
                                    and (e.started_at is not null or coalesce(e.progress_pct, 0) > 0)
                                    and (?::uuid is null or a.course_license_id = ?::uuid)", [$licenseId, $licenseId]);
    }

    /**
     * Pedido paid → fulfilled cuando todas sus líneas generaron matrícula o cupos (M-VTA §9). Devuelve true si quedó
     * entregado.
     */
    public static function fulfill(string $orderId): bool
    {
        return DB::update("update orders o set status = 'fulfilled', updated_at = now() where o.id = ? and o.status = 'paid'
                             and not exists (select 1 from order_items i where i.order_id = o.id and i.deleted_at is null
                                               and ((i.item_type = 'license' and i.course_license_id is null)
                                                 or (i.item_type <> 'license' and not exists (select 1 from course_enrollments e where e.order_item_id = i.id and e.deleted_at is null))))",
            [$orderId]) > 0;
    }

    /**
     * Entrega lo comprado al quedar pagado el pedido (RN-VTA-13), con el pago manual o con la pasarela: cuenta el uso del
     * cupón (RN-VTA-11), suma lo vendido a la oferta y crea la matrícula (persona) o los cupos (empresa). Con $tolerant
     * (pago en línea) una línea que no se puede entregar no deshace el pago: el pedido queda pagado y el aviso «Pago
     * confirmado sin matrícula creada» lo detecta.
     *
     * @return list<array<string, mixed>>
     */
    public static function deliver(object $order, ?string $actor, bool $tolerant = false): array
    {
        $actor = $actor ?: null;
        if ($order->coupon_id) {
            DB::update('update coupons set redemptions_count = redemptions_count + 1, updated_at = now() where id = ?', [$order->coupon_id]);
        }
        $out = [];
        foreach (DB::select('select i.*, o.access_days from order_items i join course_offers o on o.id = i.course_offer_id where i.order_id = ? and i.deleted_at is null', [$order->id]) as $it) {
            $one = function () use ($order, $it, $actor) {
                DB::update('update course_offers set seats_sold = seats_sold + ? where id = ?', [$it->quantity, $it->course_offer_id]);
                if ($it->item_type === 'license') {
                    $code = 'LIC-'.strtoupper(Str::random(8));
                    $lic = DB::selectOne(
                        "insert into course_licenses (company_id, order_item_id, course_id, course_offer_id, buyer_ruc, buyer_legal_name, buyer_contact_email, license_code, seats_purchased,
                            access_days, expires_at, status, created_by, updated_by)
                         values (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, case when ?::int is null then null else now() + make_interval(days => ?::int) end, 'active', ?, ?) returning id",
                        [$order->company_id, $it->id, $it->course_id, $it->course_offer_id, $order->buyer_ruc, $order->buyer_legal_name, $order->buyer_email, $code, $it->quantity,
                            $it->access_days, $it->access_days, $it->access_days, $actor, $actor]
                    )->id;
                    DB::update('update order_items set course_license_id = ? where id = ?', [$lic, $it->id]);

                    return ['type' => 'license', 'code' => $code, 'seats' => (int) $it->quantity];
                }
                DB::insert(
                    "insert into course_enrollments (company_id, course_id, external_learner_id, source, order_item_id, enrolled_by, access_until, status, created_by, updated_by)
                     values (?, ?, ?, 'purchase', ?, ?, case when ?::int is null then null else now() + make_interval(days => ?::int) end, 'enrolled', ?, ?)",
                    [$order->company_id, $it->course_id, $order->external_learner_id, $it->id, $actor, $it->access_days, $it->access_days, $actor, $actor]
                );

                return ['type' => 'enrollment', 'learner' => $order->buyer_name];
            };
            if (! $tolerant) {
                $out[] = $one();

                continue;
            }
            try {
                $out[] = DB::transaction($one);   // punto de guardado: si falla, el pago sigue registrado
            } catch (\Throwable $e) {
                report($e);
                $out[] = ['type' => 'failed', 'item' => $it->id];
            }
        }
        foreach (array_unique(array_column(DB::select('select course_offer_id from order_items where order_id = ? and deleted_at is null', [$order->id]), 'course_offer_id')) as $offer) {
            self::closeOffers(DB::connection(), $offer);   // aforo agotado → closed
        }
        self::fulfill($order->id);

        return $out;
    }

    /**
     * Después de pagarse el pedido: avisos de matrícula y de pedido pagado, cuenta del portal y comprobante de la empresa
     * vendedora (RN-VTA-17). Nada de esto interrumpe el pago.
     *
     * @return array{document: ?object, note: ?string}
     */
    public static function afterPaid(object $order): array
    {
        try {
            AulAlerts::enrolled(array_column(DB::select('select e.id from course_enrollments e join order_items i on i.id = e.order_item_id where i.order_id = ? and e.deleted_at is null', [$order->id]), 'id'));
        } catch (\Throwable $e) {
            report($e);
        }
        AulAlerts::orderPaid($order->id);
        try {
            if ($order->external_learner_id) {
                self::ensureAccount($order->external_learner_id);
            }
            foreach (DB::select('select course_license_id from order_items where order_id = ? and course_license_id is not null', [$order->id]) as $it) {
                self::ensureManager($it->course_license_id);
            }
        } catch (\Throwable $e) {
            report($e);
        }
        try {
            return DB::transaction(fn () => Invoicing\Invoicing::issueForOrder($order->id));
        } catch (\Throwable $e) {
            report($e);

            return ['document' => null, 'note' => 'No se pudo pedir el comprobante: inténtalo desde Comprobantes.'];
        }
    }

    /**
     * Ejecuta con la empresa como contexto de la aplicación cuando no hay sesión (webhook de la pasarela, conciliación):
     * los avisos, parámetros y comprobantes leen la empresa de CompanyContext.
     */
    public static function asCompany(string $company, callable $fn): mixed
    {
        if (app()->bound(CompanyContext::class) && app(CompanyContext::class)->companyId === $company) {
            return $fn();
        }
        $prev = app()->bound(CompanyContext::class) ? app(CompanyContext::class) : null;
        $c = DB::selectOne('select coalesce(trade_name, legal_name) as name, ruc from companies where id = ?', [$company]);
        app()->instance(CompanyContext::class, new CompanyContext($company, '', 'system', (string) ($c->name ?? ''), (string) ($c->ruc ?? '')));
        try {
            return $fn();
        } finally {
            $prev ? app()->instance(CompanyContext::class, $prev) : app()->forgetInstance(CompanyContext::class);
        }
    }

    /** @return list<string> */
    private static function uuids(mixed $v): array
    {
        if (is_array($v)) {
            return $v;
        }

        return array_values(array_filter(explode(',', trim((string) $v, '{}'))));
    }

    /**
     * SCR-VTA-18: cuenta del participante externo para su portal (rol external_learner en la empresa vendedora) y sus
     * matrículas ligadas a la cuenta; la primera vez recibe el enlace para crear su contraseña. Devuelve el usuario.
     */
    public static function ensureAccount(string $learnerId): ?string
    {
        $l = DB::selectOne('select id, company_id, user_id, first_name, last_name, email from external_learners where id = ?', [$learnerId]);
        if (! $l || ! filter_var($l->email, FILTER_VALIDATE_EMAIL)) {
            return null;
        }
        $user = $l->user_id ?: self::account($l->company_id, $l->email, trim($l->first_name.' '.$l->last_name));
        if (! $user) {
            return null;
        }
        DB::update('update external_learners set user_id = ?, updated_at = now() where id = ? and user_id is null', [$user, $l->id]);
        DB::update('update course_enrollments set user_id = ? where external_learner_id = ? and user_id is null and deleted_at is null', [$user, $l->id]);

        return $user;
    }

    /** Representante de la empresa compradora: cuenta del portal ligada a sus cupos (RN-VTA-16: solo ve a quienes asignó). */
    public static function ensureManager(string $licenseId): ?string
    {
        $lic = DB::selectOne('select id, company_id, manager_user_id, buyer_contact_email, buyer_legal_name from course_licenses where id = ?', [$licenseId]);
        if (! $lic || $lic->manager_user_id || ! filter_var($lic->buyer_contact_email, FILTER_VALIDATE_EMAIL)) {
            return $lic?->manager_user_id;
        }
        $user = self::account($lic->company_id, $lic->buyer_contact_email, (string) $lic->buyer_legal_name);
        if ($user) {
            DB::update('update course_licenses set manager_user_id = ?, updated_at = now() where id = ?', [$user, $lic->id]);
        }

        return $user;
    }

    private static function account(string $company, string $email, string $name): ?string
    {
        $email = mb_strtolower(trim($email));
        $p = DB::connection('platform');
        $u = $p->selectOne('select id, is_platform_staff from users where lower(email) = ? and deleted_at is null', [$email]);
        if ($u?->is_platform_staff) {
            return null;
        }
        $id = $u?->id ?? $p->selectOne("insert into users (email, full_name, status) values (?, ?, 'invited') returning id", [$email, mb_substr($name ?: $email, 0, 160)])->id;
        if (! DB::selectOne('select 1 as ok from memberships where user_id = ? and company_id = ? and deleted_at is null', [$id, $company])) {
            $role = DB::selectOne("select id from roles where code = 'external_learner' and account_id is null")?->id;
            if (! $role) {
                return null;
            }
            DB::insert("insert into memberships (company_id, user_id, role_id, status, invited_at, accepted_at) values (?, ?, ?, 'active', now(), now())", [$company, $id, $role]);
        }
        $companyName = DB::selectOne('select coalesce(trade_name, legal_name) as n from companies where id = ?', [$company])?->n ?? 'EscudoSST';
        app(AccountSecurityService::class)->inviteLearner($id, $companyName);

        return $id;
    }
}
