<?php

namespace App\Modules\SUS\Http\Controllers;

use App\Core\Auth\PlatformAccess;
use App\Http\Controllers\Controller;
use App\Modules\WEB\Http\Controllers\LeadsController;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Buscador de la cabecera del panel de la plataforma: empresas (razón social, nombre comercial o RUC) con su cuenta,
 * consultas de empresas (código o asunto) e interesados del sitio (nombre, empresa o correo).
 * Las secciones del menú se buscan en la pantalla, sin pasar por aquí.
 *   GET /internal/search?q=texto   (mínimo 2 caracteres; hasta 6 resultados por grupo)
 */
final class PlatformSearchController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));
        if (mb_strlen($q) < 2) {
            return response()->json(['data' => ['companies' => [], 'tickets' => [], 'leads' => []]]);
        }
        // Cada rol encuentra solo lo de sus secciones: lo demás ni se consulta.
        $sees = fn (string $section) => PlatformAccess::canView($request->user(), $section);
        $db = DB::connection('platform');
        $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q).'%';

        $companies = ! $sees('accounts') ? [] : $db->select(
            'select c.id, c.account_id, coalesce(c.trade_name, c.legal_name) as name, c.legal_name, c.ruc, a.name as account_name
               from companies c join accounts a on a.id = c.account_id
              where c.deleted_at is null and a.deleted_at is null
                and (c.legal_name ilike ? or c.trade_name ilike ? or c.ruc like ? or a.name ilike ?)
              order by coalesce(c.trade_name, c.legal_name) limit 6', [$like, $like, $like, $like]);

        $tickets = ! $sees('tickets') ? [] : $db->select(
            'select t.id, t.code, t.subject, t.status, coalesce(c.trade_name, c.legal_name) as company
               from support_tickets t join companies c on c.id = t.company_id
              where t.code ilike ? or t.subject ilike ? or c.legal_name ilike ? or c.trade_name ilike ?
              order by t.created_at desc limit 6', [$like, $like, $like, $like]);

        [$mine, $bind] = LeadsController::onlyAssigned($request, 'l');
        $leads = ! $sees('site_sales') ? [] : $db->select(
            "select l.id, l.full_name, l.company_name, l.email, l.status from marketing_leads l
              where l.deleted_at is null{$mine} and (l.full_name ilike ? or l.company_name ilike ? or l.email ilike ?)
              order by coalesce(l.last_activity_at, l.created_at) desc limit 6", [...$bind, $like, $like, $like]);

        return response()->json(['data' => compact('companies', 'tickets', 'leads')]);
    }
}
