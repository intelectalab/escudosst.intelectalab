<?php

namespace App\Modules\SUS\Http\Controllers;

use App\Core\Http\ApiProblem;
use App\Modules\SUS\Services\AccountsService;
use App\Modules\SUS\Services\CompanyAnonymizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;

/**
 * Panel › Cuentas › (empresa): conservación de datos de una empresa cancelada. Muestra hasta cuándo se conservan, si ya
 * se avisó y qué se borraría (sin cambiar nada); el Dueño puede postergar la fecha (queda en la bitácora y se vuelve a avisar
 * 30 días antes de la nueva fecha).
 */
class CompanyRetentionController extends Controller
{
    public function show(string $company, CompanyAnonymizer $anonymizer): JsonResponse
    {
        $c = DB::connection('platform')->selectOne('select id, data_retention_until, retention_notice_at, anonymized_at from companies where id = ? and deleted_at is null', [$company])
            ?? throw ApiProblem::notFound();
        $preview = $c->data_retention_until && ! $c->anonymized_at ? $anonymizer->run($company, true) : null;

        return response()->json(['data' => ['until' => $c->data_retention_until, 'notice_at' => $c->retention_notice_at, 'anonymized_at' => $c->anonymized_at, 'preview' => $preview]]);
    }

    public function postpone(Request $request, string $company, AccountsService $accounts): JsonResponse
    {
        $d = $request->validate([
            'until' => ['required', 'date_format:Y-m-d', 'after:today'],
            'reason' => ['required', 'string', 'min:5', 'max:300'],
        ], [
            'until.after' => 'La nueva fecha debe ser posterior a hoy.',
            'until.required' => 'Elige la nueva fecha.',
            'reason.required' => 'Escribe el motivo.',
            'reason.min' => 'Escribe el motivo.',
        ]);
        $before = DB::connection('platform')->selectOne('select data_retention_until from companies where id = ? and deleted_at is null and anonymized_at is null and data_retention_until is not null', [$company])
            ?? throw new ApiProblem(409, 'not_in_retention', 'No se puede postergar', 'La empresa no está en conservación o ya se anonimizó.');
        DB::connection('platform')->update('update companies set data_retention_until = ?::date, retention_notice_at = null where id = ?', [$d['until'], $company]);
        $accounts->audit($request->user()->id, 'company_retention_postponed', 'companies', $company,
            ['before' => $before->data_retention_until, 'after' => $d['until']], $d['reason']);

        return response()->json(['data' => ['until' => $d['until']]]);
    }
}
