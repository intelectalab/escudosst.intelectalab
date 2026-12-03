<?php

namespace App\Modules\SUS\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\SUS\Services\PlanCatalogService;
use App\Modules\SUS\Support\BillingPeriods;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

/**
 * Panel interno · datos de planes y complementos (SCR-SUS-01; permisos sus.plans.update, sus.addons.update).
 *
 *  PATCH /internal/plans/{plan}     nombre, descripción, límites, precio, periodos (mensual, anual y otros), periodo predeterminado, visible, activo
 *  PATCH /internal/addons/{addon}   nombre, descripción, precio, activo
 */
class PlanCatalogController extends Controller
{
    public function __construct(private readonly PlanCatalogService $service) {}

    public function updatePlan(Request $request, string $plan): Response
    {
        $limitRules = [];
        foreach (PlanCatalogService::LIMIT_FIELDS as $f) {
            $limitRules['limits.'.$f] = ['nullable', 'integer', 'min:0', 'max:10000000'];
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:60'],
            'description' => ['nullable', 'string', 'max:500'],
            'price_reference' => ['nullable', 'numeric', 'min:0', 'max:999999.99'],
            'billing_periods' => ['required', 'array', 'min:1'],
            'billing_periods.*' => ['in:monthly,annual', 'distinct'],
            // Otros periodos (trimestral, semestral, cada N meses) y el periodo con que nace la empresa nueva.
            'extra_periods' => ['nullable', 'array', 'max:10'],
            'extra_periods.*.months' => ['required', 'integer', 'min:'.BillingPeriods::MIN_MONTHS, 'max:'.BillingPeriods::MAX_MONTHS, 'not_in:12', 'distinct'],
            'extra_periods.*.price' => ['nullable', 'numeric', 'min:0', 'max:999999.99'],
            'default_period_months' => ['nullable', 'integer', 'min:1', 'max:'.BillingPeriods::MAX_MONTHS],
            'is_public' => ['required', 'boolean'],
            'is_active' => ['required', 'boolean'],
            'limits' => ['array'],
        ] + $limitRules, [
            'name.required' => 'Escribe el nombre del plan.',
            'name.max' => 'El nombre puede tener hasta 60 caracteres.',
            'description.max' => 'La descripción puede tener hasta 500 caracteres.',
            'price_reference.numeric' => 'El precio debe ser un número.',
            'price_reference.min' => 'El precio no puede ser negativo.',
            'billing_periods.required' => 'Elige al menos un periodo de cobro.',
            'billing_periods.min' => 'Elige al menos un periodo de cobro.',
            'extra_periods.max' => 'Puedes agregar hasta 10 periodos más.',
            'extra_periods.*.months.required' => 'Indica cada cuántos meses se paga.',
            'extra_periods.*.months.integer' => 'Los meses deben ser un número entero.',
            'extra_periods.*.months.min' => 'Un periodo dura al menos 2 meses (1 mes es el pago mensual).',
            'extra_periods.*.months.max' => 'Un periodo puede durar hasta 24 meses.',
            'extra_periods.*.months.not_in' => 'Cada 12 meses es el pago anual: márcalo en «Formas de pago».',
            'extra_periods.*.months.distinct' => 'Ese periodo ya está en la lista.',
            'extra_periods.*.price.numeric' => 'El precio debe ser un número.',
            'extra_periods.*.price.min' => 'El precio no puede ser negativo.',
            'limits.*.integer' => 'Los límites deben ser números enteros.',
            'limits.*.min' => 'Los límites no pueden ser negativos.',
        ]);

        $data['extra_periods'] = BillingPeriods::extras($data['extra_periods'] ?? []);
        $data['default_period_months'] = (int) ($data['default_period_months'] ?? 1);
        if (! in_array($data['default_period_months'], BillingPeriods::offered($data['billing_periods'], $data['extra_periods']), true)) {
            throw ValidationException::withMessages(['default_period_months' => 'El periodo predeterminado debe ser uno de los que ofrece el plan.']);
        }

        $this->service->updatePlan($plan, $data, $request->user()->id);

        return response()->noContent();
    }

    public function updateAddon(Request $request, string $addon): Response
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:60'],
            'description' => ['nullable', 'string', 'max:500'],
            'price_reference' => ['nullable', 'numeric', 'min:0', 'max:999999.99'],
            'is_active' => ['required', 'boolean'],
        ], [
            'name.required' => 'Escribe el nombre del complemento.',
            'price_reference.numeric' => 'El precio debe ser un número.',
            'price_reference.min' => 'El precio no puede ser negativo.',
        ]);

        $this->service->updateAddon($addon, $data, $request->user()->id);

        return response()->noContent();
    }
}
