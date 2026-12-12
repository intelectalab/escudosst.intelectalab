<?php

namespace App\Modules\AUL;

use App\Core\Auth\Permissions;
use App\Core\Auth\RoleHint;
use App\Core\Http\ApiProblem;
use App\Core\Tenancy\CompanyContext;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Venta de cursos (M-VTA), con sesión:
 *  GET  /vta/offers/{id}/preview-link       SCR-VTA-03: enlace a la ficha pública de la oferta tal como se verá, aunque esté en
 *                                           borrador o no visible (código firmado de VtaOfferPreview, 2 horas, sin poder comprar)
 *  GET  /vta/catalog/recommended            SCR-VTA-13: «Recomendados para ti» en el catálogo público al iniciar sesión: las ofertas
 *                                           recomendadas al participante o a la empresa compradora que representa (quedan vistas)
 *  POST /vta/orders/{id}/retry-delivery     RN-VTA-13: reintento de la matrícula o los cupos de un pedido pagado sin entregar;
 *                                           idempotente por order_item_id (una línea ya entregada no se repite)
 */
class VtaExtrasController extends Controller
{
    public function previewLink(string $id): JsonResponse
    {
        $this->can('vta.course_offers.read');
        $o = Str::isUuid($id) ? DB::selectOne('select id, slug from course_offers where id = ? and deleted_at is null', [$id]) : null;
        if (! $o) {
            throw ApiProblem::notFound('La oferta no existe o es de otra empresa.');
        }
        $company = app(CompanyContext::class)->companyId;
        $slug = DB::selectOne('select catalog_slug from companies where id = ?', [$company])?->catalog_slug ?: $company;
        $token = VtaOfferPreview::token($o->id);

        return response()->json(['data' => [
            'url' => rtrim((string) config('escudo.frontend_url'), '/')."/cursos/{$slug}/{$o->slug}?vista_previa={$token}",
            'expires_at' => now()->addHours(VtaOfferPreview::HOURS)->toIso8601String(),
        ]]);
    }

    public function recommended(): JsonResponse
    {
        $me = (string) auth()->id();
        $l = DB::selectOne('select id from external_learners where user_id = ? and deleted_at is null', [$me]);
        $company = app(CompanyContext::class)->companyId;
        $catalog = DB::selectOne('select coalesce(catalog_slug, id::text) as slug from companies where id = ?', [$company])?->slug;
        $rows = DB::select(
            "select distinct on (o.id) r.id as recommendation_id, r.message, o.slug, o.title, o.short_description, o.list_price, o.sale_price, o.price_includes_igv,
                    o.access_days, o.allows_company_purchase, o.image_file_id, c.category, c.hours, c.delivery_mode, c.certificate_enabled
               from course_recommendations r
               join courses c on c.id = r.course_id and c.deleted_at is null and c.status = 'published'
               join course_offers o on o.deleted_at is null and o.status = 'published' and o.is_public
                    and (o.id = r.course_offer_id or (r.course_offer_id is null and o.course_id = r.course_id))
                    and (o.sale_starts_at is null or o.sale_starts_at <= now()) and (o.sale_ends_at is null or o.sale_ends_at > now())
              where r.deleted_at is null and r.status in ('sent', 'viewed', 'clicked') and (r.expires_at is null or r.expires_at > now())
                and (r.external_learner_id = ?::uuid
                     or (r.buyer_company_ruc is not null and r.buyer_company_ruc in (select cl.buyer_ruc from course_licenses cl where cl.manager_user_id = ? and cl.deleted_at is null)))
              order by o.id, r.created_at desc", [$l?->id, $me]);
        if ($rows) {
            DB::update("update course_recommendations set status = 'viewed', viewed_at = coalesce(viewed_at, now()), updated_at = now() where id = any(?::uuid[]) and status = 'sent'",
                ['{'.implode(',', array_column($rows, 'recommendation_id')).'}']);
        }

        return response()->json(['data' => ['catalog' => $catalog, 'offers' => array_map(fn ($o) => [
            'recommendation_id' => $o->recommendation_id, 'reason' => $o->message,
            'slug' => $o->slug, 'title' => $o->title, 'short_description' => $o->short_description,
            'list_price' => (float) $o->list_price, 'sale_price' => $o->sale_price !== null ? (float) $o->sale_price : null,
            'price' => (float) ($o->sale_price ?? $o->list_price), 'price_includes_igv' => (bool) $o->price_includes_igv, 'currency' => 'PEN',
            'access_days' => $o->access_days ? (int) $o->access_days : null, 'seats_left' => null, 'allows_company_purchase' => (bool) $o->allows_company_purchase,
            'category' => $o->category, 'hours' => $o->hours !== null ? (float) $o->hours : null, 'delivery_mode' => $o->delivery_mode,
            'certificate' => (bool) $o->certificate_enabled, 'has_image' => ! empty($o->image_file_id),
        ], array_slice($rows, 0, 6))]]);
    }

    public function retryDelivery(string $id): JsonResponse
    {
        $this->can('vta.orders.update');
        $order = Str::isUuid($id) ? DB::selectOne('select * from orders where id = ? and deleted_at is null', [$id]) : null;
        if (! $order) {
            throw ApiProblem::notFound('El pedido no existe o es de otra empresa.');
        }
        if (! in_array($order->status, ['paid', 'fulfilled'], true)) {   // fulfilled: idempotente, responde «ya entregado»
            throw new ApiProblem(409, 'conflict', 'Pedido sin pago', 'Solo se reintenta la entrega de un pedido pagado.');
        }
        $actor = (string) auth()->id();
        $out = [];
        foreach (DB::select('select id from order_items where order_id = ? and deleted_at is null order by created_at', [$order->id]) as $it) {
            $out[] = DB::transaction(fn () => self::deliverItem($order, $it->id, $actor));
        }
        $fulfilled = VtaSales::fulfill($order->id);   // paid → fulfilled con todas las líneas entregadas
        $enrolled = array_values(array_filter(array_column($out, 'enrollment_id')));
        if ($enrolled) {
            try {
                AulAlerts::enrolled($enrolled);
            } catch (\Throwable $e) {
                report($e);
            }
        }
        try {
            if ($order->external_learner_id && $enrolled) {
                VtaSales::ensureAccount($order->external_learner_id);
            }
            foreach (array_filter(array_column($out, 'license_id')) as $lic) {
                VtaSales::ensureManager($lic);
            }
        } catch (\Throwable $e) {
            report($e);
        }
        DB::insert("insert into audit_logs (company_id, actor_user_id, actor_role, actor_type, action, module_code, entity_type, entity_id, changes) values (?, ?, ?, 'user', 'update', 'VTA', 'orders', ?, ?::jsonb)",
            [$order->company_id, $actor, app(CompanyContext::class)->roleCode, $order->id, json_encode(['retry_delivery' => array_map(fn ($r) => ['item' => $r['item'], 'result' => $r['result']], $out)])]);

        return response()->json(['data' => ['items' => $out, 'created' => count(array_filter($out, fn ($r) => $r['result'] === 'created')),
            'status' => $fulfilled ? 'fulfilled' : DB::selectOne('select status from orders where id = ?', [$order->id])->status]]);

    }

    /**
     * Entrega una línea pagada si aún no se entregó (idempotente por order_item_id): la matrícula del comprador o los cupos de la
     * empresa. No toca el aforo vendido ni el cupón: se contaron al pagarse el pedido.
     *
     * @return array{item: string, result: string, enrollment_id?: string, license_id?: string}
     */
    public static function deliverItem(object $order, string $itemId, ?string $actor): array
    {
        $it = DB::selectOne('select i.*, o.access_days from order_items i join course_offers o on o.id = i.course_offer_id where i.id = ? and i.order_id = ? and i.deleted_at is null for update of i',
            [$itemId, $order->id]);
        if (! $it) {
            return ['item' => $itemId, 'result' => 'not_found'];
        }
        if ($it->item_type === 'license') {
            if ($it->course_license_id) {
                return ['item' => $itemId, 'result' => 'already_delivered', 'license_id' => $it->course_license_id];
            }
            $lic = DB::selectOne(
                "insert into course_licenses (company_id, order_item_id, course_id, course_offer_id, buyer_ruc, buyer_legal_name, buyer_contact_email, license_code, seats_purchased,
                    access_days, expires_at, status, created_by, updated_by)
                 values (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, case when ?::int is null then null else now() + make_interval(days => ?::int) end, 'active', ?, ?) returning id",
                [$order->company_id, $it->id, $it->course_id, $it->course_offer_id, $order->buyer_ruc, $order->buyer_legal_name, $order->buyer_email, 'LIC-'.strtoupper(Str::random(8)),
                    $it->quantity, $it->access_days, $it->access_days, $it->access_days, $actor, $actor])->id;
            DB::update('update order_items set course_license_id = ? where id = ?', [$lic, $it->id]);

            return ['item' => $itemId, 'result' => 'created', 'license_id' => $lic];
        }
        if ($e = DB::selectOne('select id from course_enrollments where order_item_id = ? and deleted_at is null', [$it->id])) {
            return ['item' => $itemId, 'result' => 'already_delivered', 'enrollment_id' => $e->id];
        }
        VtaSales::assertNoActiveEnrollment($order->external_learner_id, $it->course_id, 'El comprador');
        $e = DB::selectOne(
            "insert into course_enrollments (company_id, course_id, external_learner_id, source, order_item_id, enrolled_by, access_until, status, created_by, updated_by)
             values (?, ?, ?, 'purchase', ?, ?, case when ?::int is null then null else now() + make_interval(days => ?::int) end, 'enrolled', ?, ?) returning id",
            [$order->company_id, $it->course_id, $order->external_learner_id, $it->id, $actor, $it->access_days, $it->access_days, $actor, $actor]);

        return ['item' => $itemId, 'result' => 'created', 'enrollment_id' => $e->id];
    }

    private function can(string $p): void
    {
        if (! in_array($p, Permissions::effective(), true)) {
            RoleHint::remember($p);
            throw ApiProblem::forbidden('Tu rol no gestiona ventas.');
        }
    }
}
