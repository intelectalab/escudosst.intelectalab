<?php

namespace App\Modules\SUS\Http\Controllers;

use App\Core\Support\Sectors;
use App\Http\Controllers\Controller;
use App\Modules\SUS\Services\AccountsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Panel interno · Cuentas (SCR-SUS-02 y SCR-SUS-03; permisos sus.subscriptions.*).
 *
 *  GET  /internal/accounts                lista con empresas y suscripción vigente
 *  POST /internal/accounts                alta: cuenta + empresa + suscripción + administrador invitado
 *  GET  /internal/accounts/{id}           detalle con complementos, módulos, administradores y línea de tiempo
 *  PATCH /internal/accounts/{id}                                   corregir datos de la cuenta
 *  PATCH /internal/accounts/{id}/companies/{company}                 corregir datos de la empresa (RUC, razón social…)
 *  PATCH /internal/accounts/{id}/companies/{company}/admins/{user}   corregir nombre o correo del administrador invitado
 *  POST /internal/accounts/{id}/companies/{company}/admins/{user}/resend   reenviar invitación
 */
class AccountsController extends Controller
{
    public function __construct(private readonly AccountsService $service) {}

    public function index(): JsonResponse
    {
        return response()->json(['data' => $this->service->list()]);
    }

    public function show(string $account): JsonResponse
    {
        return response()->json(['data' => $this->service->show($account)]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'account_name' => ['nullable', 'string', 'max:120'],
            'account_type' => ['required', 'in:direct,group'],
            'ruc' => ['required', 'digits:11'],
            'legal_name' => ['required', 'string', 'min:3', 'max:160'],
            'trade_name' => ['nullable', 'string', 'max:120'],
            'economic_sector' => ['nullable', 'in:'.Sectors::csv()],
            'headcount' => ['required', 'integer', 'min:1', 'max:1000000'],
            'start' => ['required', 'in:trial,active'],
            'plan' => ['required_if:start,active', 'nullable', 'in:E,P,C'],
            // Periodo de cobro: meses de uno de los periodos del plan (1 mensual, 12 anual, otro N). Vacío = el predeterminado del plan.
            'period_months' => ['nullable', 'integer', 'min:1', 'max:24'],
            'billing_period' => ['nullable', 'in:monthly,annual'],
            'billing_email' => ['nullable', 'email:rfc', 'max:160'],
            'billing_phone' => ['nullable', 'string', 'max:30'],
            'notes' => ['nullable', 'string', 'max:500'],
            'admin_name' => ['required', 'string', 'min:3', 'max:120'],
            'admin_email' => ['required', 'email:rfc', 'max:160'],
        ], [
            'account_type.required' => 'Elige el tipo de cuenta.',
            'ruc.required' => 'Escribe el RUC.',
            'ruc.digits' => 'El RUC tiene 11 dígitos.',
            'legal_name.required' => 'Escribe la razón social.',
            'legal_name.min' => 'La razón social es muy corta.',
            'headcount.required' => 'Indica cuántos trabajadores tiene.',
            'headcount.integer' => 'El número de trabajadores debe ser un número entero.',
            'headcount.min' => 'Debe tener al menos 1 trabajador.',
            'plan.required_if' => 'Elige el plan contratado.',
            'billing_email.email' => 'El correo de facturación no es válido: sin tildes, ñ ni espacios y con su dominio completo (por ejemplo, pagos@empresa.com).',
            'admin_name.required' => 'Escribe el nombre del administrador.',
            'admin_name.min' => 'El nombre es muy corto.',
            'admin_email.required' => 'Escribe el correo del administrador.',
            'admin_email.email' => 'El correo del administrador no es válido: sin tildes, ñ ni espacios y con su dominio completo (por ejemplo, nombre@empresa.com).',
        ]);

        return response()->json(['data' => $this->service->create($data, $request->user()->id)], 201);
    }

    public function update(Request $request, string $account): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'min:3', 'max:120'],
            'billing_email' => ['sometimes', 'nullable', 'email:rfc', 'max:160'],
            'billing_phone' => ['sometimes', 'nullable', 'string', 'max:30', 'regex:/^[0-9+() -]{6,30}$/'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:500'],
        ], [
            'name.required' => 'Escribe el nombre de la cuenta.',
            'name.min' => 'El nombre es muy corto.',
            'billing_email.email' => 'El correo de facturación no es válido: sin tildes, ñ ni espacios y con su dominio completo (por ejemplo, pagos@empresa.com).',
            'billing_phone.regex' => 'El teléfono lleva solo números, espacios, +, guiones o paréntesis.',
        ]);
        $this->service->updateAccount($account, $data, $request->user()->id);

        return $this->show($account);
    }

    public function updateCompany(Request $request, string $account, string $company): JsonResponse
    {
        $data = $request->validate([
            'ruc' => ['sometimes', 'required', 'digits:11'],
            'legal_name' => ['sometimes', 'required', 'string', 'min:3', 'max:160'],
            'trade_name' => ['sometimes', 'nullable', 'string', 'max:120'],
            'economic_sector' => ['sometimes', 'nullable', 'in:'.Sectors::csv()],
            'headcount_declared' => ['sometimes', 'required', 'integer', 'min:1', 'max:1000000'],
        ], [
            'ruc.required' => 'Escribe el RUC.',
            'ruc.digits' => 'El RUC tiene 11 dígitos.',
            'legal_name.required' => 'Escribe la razón social.',
            'legal_name.min' => 'La razón social es muy corta.',
            'economic_sector.in' => 'Elige un sector de la lista.',
            'headcount_declared.required' => 'Indica cuántos trabajadores tiene.',
            'headcount_declared.integer' => 'El número de trabajadores debe ser un número entero.',
            'headcount_declared.min' => 'Debe tener al menos 1 trabajador.',
        ]);
        foreach (['legal_name', 'trade_name'] as $k) {
            if (array_key_exists($k, $data) && $data[$k] !== null) {
                $data[$k] = trim($data[$k]) === '' ? null : trim($data[$k]);
            }
        }
        $this->service->updateCompany($account, $company, $data, $request->user()->id);

        return $this->show($account);
    }

    public function correctAdmin(Request $request, string $account, string $company, string $user): JsonResponse
    {
        $data = $request->validate([
            'full_name' => ['sometimes', 'required', 'string', 'min:3', 'max:120'],
            'email' => ['sometimes', 'required', 'email:rfc', 'max:160'],
        ], [
            'full_name.required' => 'Escribe el nombre del administrador.',
            'full_name.min' => 'El nombre es muy corto.',
            'email.required' => 'Escribe el correo del administrador.',
            'email.email' => 'El correo no es válido: sin tildes, ñ ni espacios y con su dominio completo (por ejemplo, nombre@empresa.com).',
        ]);
        $this->service->correctAdmin($account, $company, $user, $data, $request->user()->id);

        return $this->show($account);
    }

    public function resendInvitation(Request $request, string $account, string $company, string $user): Response
    {
        $this->service->resendInvitation($account, $company, $user, $request->user()->id);

        return response()->noContent();
    }
}
