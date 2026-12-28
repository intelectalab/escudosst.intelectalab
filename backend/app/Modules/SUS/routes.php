<?php

use App\Modules\SUS\Http\Controllers\AccountsController;
use App\Modules\SUS\Http\Controllers\BackupsController;
use App\Modules\SUS\Http\Controllers\BillingController;
use App\Modules\SUS\Http\Controllers\CatalogsController;
use App\Modules\SUS\Http\Controllers\CompanyRetentionController;
use App\Modules\SUS\Http\Controllers\EmailWebhookController;
use App\Modules\SUS\Http\Controllers\GlobalCatalogsController;
use App\Modules\SUS\Http\Controllers\HealthController;
use App\Modules\SUS\Http\Controllers\MetricsController;
use App\Modules\SUS\Http\Controllers\ModuleOverridesController;
use App\Modules\SUS\Http\Controllers\MySubscriptionController;
use App\Modules\SUS\Http\Controllers\PlanCatalogController;
use App\Modules\SUS\Http\Controllers\PlanModulesController;
use App\Modules\SUS\Http\Controllers\PlatformHomeController;
use App\Modules\SUS\Http\Controllers\PlatformNotificationsController;
use App\Modules\SUS\Http\Controllers\PlatformReportsController;
use App\Modules\SUS\Http\Controllers\PlatformSearchController;
use App\Modules\SUS\Http\Controllers\AulaSettingsController;
use App\Modules\SUS\Http\Controllers\ProvidersController;
use App\Modules\SUS\Http\Controllers\RoleTemplatesController;
use App\Modules\SUS\Http\Controllers\SetupStepsController;
use App\Modules\SUS\Http\Controllers\SpecialistCatalogsController;
use App\Modules\SUS\Http\Controllers\SubscriptionsController;
use App\Modules\SUS\Http\Controllers\SupportTicketsController;
use Illuminate\Support\Facades\Route;

// Panel interno del dueño de la plataforma (docs/08-api.md §16). Sin X-Company-Id.
Route::middleware(['auth:sanctum', 'platform'])->prefix('internal')->group(function () {
    // Avisos de la campana del panel
    Route::get('notifications', [PlatformNotificationsController::class, 'index']);
    Route::get('home', PlatformHomeController::class);
    // Primeros pasos de la plataforma: solo el Dueño.
    Route::middleware('platform.owner')->controller(SetupStepsController::class)->group(function () {
        Route::get('setup', 'index');
        Route::put('setup/{step}', 'mark')->where('step', '[a-z_]{2,40}');
        Route::delete('setup/{step}', 'unmark')->where('step', '[a-z_]{2,40}');
    });
    // Buscador de la cabecera del panel (empresas, consultas e interesados)
    Route::get('search', PlatformSearchController::class)->middleware('throttle:60,1');
    // Consultas de las empresas al equipo
    Route::get('support-tickets', [SupportTicketsController::class, 'index']);
    Route::post('support-tickets/{id}/reply', [SupportTicketsController::class, 'reply'])->whereUuid('id');
    Route::post('support-tickets/{id}/close', [SupportTicketsController::class, 'close'])->whereUuid('id');
    // Proveedores y claves (IA, pagos, facturación electrónica, WhatsApp, firma digital): solo el dueño cambia claves.
    Route::get('providers', [ProvidersController::class, 'index']);
    // Correos con rebote, queja o baja avisados por el proveedor de correo (Proveedores y claves › Correo saliente).
    Route::get('providers/email/suppressions', [EmailWebhookController::class, 'index']);
    Route::post('providers/email/suppressions/{id}/clear', [EmailWebhookController::class, 'clear'])->whereUuid('id')->middleware('platform.owner');
    Route::put('providers/{code}', [ProvidersController::class, 'update'])->whereIn('code', ['ai', 'payments', 'einvoice', 'whatsapp', 'esign', 'backups', 'google', 'microsoft', 'email', 'captcha', 'antivirus'])->middleware('platform.owner');
    Route::post('providers/{code}/test', [ProvidersController::class, 'test'])->whereIn('code', ['ai', 'payments', 'einvoice', 'whatsapp', 'esign', 'backups', 'google', 'microsoft', 'email', 'captcha', 'antivirus'])->middleware(['platform.owner', 'throttle:10,1']);
    // Aula virtual: dominio de los paquetes SCORM, proveedor de video y meses de los foros.
    Route::get('aula', [AulaSettingsController::class, 'show']);
    Route::put('aula', [AulaSettingsController::class, 'update'])->middleware('platform.owner');
    Route::post('aula/check', [AulaSettingsController::class, 'check'])->middleware(['platform.owner', 'throttle:10,1']);
    // M-USR · Roles de las empresas: el Dueño define los permisos predeterminados de cada rol base (Soporte solo ve).
    Route::get('catalogs/company-roles', [RoleTemplatesController::class, 'index']);
    Route::put('catalogs/company-roles/{code}', [RoleTemplatesController::class, 'update'])->where('code', '[a-z_]{2,40}')->middleware('platform.owner');
    // SCR-SUS-01 · Planes y módulos
    Route::get('plans', [PlanModulesController::class, 'index']);
    // docs/05 §1: planes, cuentas, cobros y catálogos globales los cambia el Dueño; Soporte solo consulta (sus.subscriptions.view).
    Route::middleware('platform.owner')->group(function () {
        Route::patch('plans/{plan}', [PlanCatalogController::class, 'updatePlan'])->where('plan', '[A-Za-z]');
        Route::put('plans/{plan}/modules/{module}', [PlanModulesController::class, 'update'])
            ->where(['plan' => '[A-Za-z]', 'module' => '[A-Za-z]{3}']);
        Route::patch('addons/{addon}', [PlanCatalogController::class, 'updateAddon'])->where('addon', '[A-Za-z]{3}');
        // RN-SUS-02: excepción de un módulo para una empresa (sus.feature_flags.update).
        Route::put('companies/{company}/modules/{module}/override', [ModuleOverridesController::class, 'update'])
            ->whereUuid('company')->where('module', '[A-Za-z]{3}');
        Route::delete('companies/{company}/modules/{module}/override', [ModuleOverridesController::class, 'destroy'])
            ->whereUuid('company')->where('module', '[A-Za-z]{3}');
    });

    // SCR-SUS-02 / SCR-SUS-03 · Cuentas y suscripciones
    Route::get('accounts', [AccountsController::class, 'index']);
    Route::post('accounts', [AccountsController::class, 'store'])->middleware('platform.owner');
    Route::get('accounts/{account}', [AccountsController::class, 'show']);
    // ten.accounts.update (M-TEN §3): el Dueño corrige los datos de la cuenta, de sus empresas y del administrador aún invitado.
    Route::middleware('platform.owner')->group(function () {
        Route::patch('accounts/{account}', [AccountsController::class, 'update'])->whereUuid('account');
        Route::patch('accounts/{account}/companies/{company}', [AccountsController::class, 'updateCompany'])->whereUuid(['account', 'company']);
        Route::patch('accounts/{account}/companies/{company}/admins/{user}', [AccountsController::class, 'correctAdmin'])->whereUuid(['account', 'company', 'user']);
    });
    // Conservación de una empresa cancelada: fecha, aviso, vista previa de lo que se borraría y postergar (solo el Dueño).
    Route::get('companies/{company}/retention', [CompanyRetentionController::class, 'show'])->whereUuid('company');
    Route::post('companies/{company}/retention/postpone', [CompanyRetentionController::class, 'postpone'])->whereUuid('company')->middleware('platform.owner');
    Route::post('accounts/{account}/companies/{company}/admins/{user}/resend', [AccountsController::class, 'resendInvitation'])->middleware('platform.owner');
    Route::get('billing', [BillingController::class, 'index']);
    Route::middleware('platform.owner')->group(function () {
        Route::post('billing/invoices/{invoice}/emit', [BillingController::class, 'emit'])->whereUuid('invoice');
        Route::post('billing/invoices/{invoice}/sync', [BillingController::class, 'sync'])->whereUuid('invoice');
        Route::post('billing/invoices/{invoice}/void', [BillingController::class, 'void'])->whereUuid('invoice');
    });
    Route::get('metrics', [MetricsController::class, 'index']);
    // M-SUS §11: cuentas por plan; altas y bajas · comprobantes por periodo (Excel).
    Route::get('reports/accounts.xlsx', [PlatformReportsController::class, 'accounts'])->middleware(['platform.owner', 'throttle:20,1']);
    Route::get('reports/invoices.xlsx', [PlatformReportsController::class, 'invoices'])->middleware(['platform.owner', 'throttle:20,1']);

    // SCR-SUS-08 · Catálogos globales
    Route::prefix('catalogs')->group(function () {
        Route::get('/', [CatalogsController::class, 'summary']);
        Route::get('legal-parameters', [CatalogsController::class, 'legalParameters']);
        Route::get('legal-norms', [CatalogsController::class, 'legalNorms']);
        // Contenido que valida un especialista SST/legal: lo lee el equipo, lo cambia solo el Dueño.
        Route::get('legal-parameters/{id}/companies', [SpecialistCatalogsController::class, 'overrides'])->whereUuid('id');
        Route::get('legal-norms/{id}/requirements', [SpecialistCatalogsController::class, 'requirements'])->whereUuid('id');
        Route::get('scat', [SpecialistCatalogsController::class, 'scat']);
        Route::middleware('platform.owner')->group(function () {
            Route::post('legal-parameters/{id}/versions', [CatalogsController::class, 'newVersion'])->whereUuid('id');
            Route::post('legal-parameters/{id}/confirm', [CatalogsController::class, 'confirm'])->whereUuid('id');
            Route::put('legal-parameters/{id}/companies/{company}', [SpecialistCatalogsController::class, 'setOverride'])->whereUuid(['id', 'company']);
            Route::delete('legal-parameters/{id}/companies/{company}', [SpecialistCatalogsController::class, 'removeOverride'])->whereUuid(['id', 'company']);
            Route::post('legal-norms', [CatalogsController::class, 'saveNorm']);
            Route::patch('legal-norms/{id}', [CatalogsController::class, 'saveNorm'])->whereUuid('id');
            Route::post('legal-norms/{id}/requirements', [SpecialistCatalogsController::class, 'createRequirement'])->whereUuid('id');
            Route::patch('norm-requirements/{id}', [SpecialistCatalogsController::class, 'updateRequirement'])->whereUuid('id');
            Route::post('norm-requirements/{id}/confirm', [SpecialistCatalogsController::class, 'confirmRequirement'])->whereUuid('id');
            Route::post('norm-requirements/{id}/archive', [SpecialistCatalogsController::class, 'archiveRequirement'])->whereUuid('id');
            Route::post('norm-requirements/{id}/restore', [SpecialistCatalogsController::class, 'restoreRequirement'])->whereUuid('id');
            Route::post('scat', [SpecialistCatalogsController::class, 'createScat']);
            Route::post('scat/reorder', [SpecialistCatalogsController::class, 'reorderScat']);
            Route::patch('scat/{id}', [SpecialistCatalogsController::class, 'updateScat'])->whereUuid('id');
            Route::post('scat/{id}/confirm', [SpecialistCatalogsController::class, 'confirmScat'])->whereUuid('id');
        });
        // M-ISO y M-DSH (platform_owner): normas ISO con sus cláusulas y KPI globales.
        Route::get('iso', [GlobalCatalogsController::class, 'iso']);
        Route::get('kpis', [GlobalCatalogsController::class, 'kpis']);
        Route::middleware('platform.owner')->controller(GlobalCatalogsController::class)->group(function () {
            Route::post('iso-standards', 'saveStandard');
            Route::patch('iso-standards/{id}', 'saveStandard')->whereUuid('id');
            Route::post('iso-clauses', 'saveClause');
            Route::patch('iso-clauses/{id}', 'saveClause')->whereUuid('id');
            Route::post('kpis', 'saveKpi');
            Route::patch('kpis/{id}', 'saveKpi')->whereUuid('id');
        });
        Route::get('hazards', [CatalogsController::class, 'hazards']);
        Route::get('sector-packs', [CatalogsController::class, 'sectorPacks']);
        Route::get('holidays', [CatalogsController::class, 'holidays']);
        Route::middleware('platform.owner')->group(function () {
            Route::post('hazards', [CatalogsController::class, 'saveHazard']);
            Route::patch('hazards/{id}', [CatalogsController::class, 'saveHazard'])->whereUuid('id');
            Route::patch('sector-packs/{id}', [CatalogsController::class, 'packStatus'])->whereUuid('id');
            Route::post('sector-packs/{id}/publish-version', [CatalogsController::class, 'publishPackVersion'])->whereUuid('id');
            Route::post('sector-packs/{id}/items', [CatalogsController::class, 'savePackItem'])->whereUuid('id');
            Route::patch('sector-pack-items/{item}', [CatalogsController::class, 'updatePackItem'])->whereUuid('item');
            Route::delete('sector-pack-items/{item}', [CatalogsController::class, 'deletePackItem'])->whereUuid('item');
            Route::post('holidays', [CatalogsController::class, 'createHoliday']);
            Route::patch('holidays/{id}', [CatalogsController::class, 'updateHoliday'])->whereUuid('id');
            Route::delete('holidays/{id}', [CatalogsController::class, 'deleteHoliday'])->whereUuid('id');
        });
    });
    Route::get('health', [HealthController::class, 'index']);
    Route::post('health/run-daily', [HealthController::class, 'runDaily']);
    Route::get('backups', [BackupsController::class, 'index']);
    Route::post('backups', [BackupsController::class, 'store'])->middleware(['platform.owner', 'throttle:sus-backups']);
    Route::post('backups/restore-test', [BackupsController::class, 'restoreTest'])->middleware(['platform.owner', 'throttle:sus-backups']);
    Route::middleware('platform.owner')->group(function () {
        Route::post('subscriptions/{subscription}/change-plan', [SubscriptionsController::class, 'changePlan']);
        Route::post('subscriptions/{subscription}/suspend', [SubscriptionsController::class, 'suspend']);
        Route::post('subscriptions/{subscription}/reactivate', [SubscriptionsController::class, 'reactivate']);
        Route::post('subscriptions/{subscription}/addons', [SubscriptionsController::class, 'addAddon']);
        Route::post('subscriptions/{subscription}/payments', [SubscriptionsController::class, 'registerPayment']);
        Route::delete('subscriptions/{subscription}/addons/{addon}', [SubscriptionsController::class, 'removeAddon'])
            ->where('addon', '[A-Za-z]{3}');
    });
});

// Lado del cliente (con empresa activa): estado de su suscripción y avisos en el sistema.
Route::middleware(['auth:sanctum', 'company'])->group(function () {
    Route::get('me/subscription', [MySubscriptionController::class, 'show']);
    Route::get('me/subscription/detail', [MySubscriptionController::class, 'detail']);
    Route::post('me/subscription/upgrade', [MySubscriptionController::class, 'upgrade'])->middleware('throttle:10,1');
    Route::post('me/subscription/cancel', [MySubscriptionController::class, 'cancel'])->middleware('throttle:10,1');
    Route::post('me/subscription/cancel/revert', [MySubscriptionController::class, 'revertCancel'])->middleware('throttle:10,1');
    Route::get('me/notifications', [MySubscriptionController::class, 'notifications']);
    Route::post('me/notifications/read-all', [MySubscriptionController::class, 'readAll']);
    Route::post('me/notifications/{notification}/read', [MySubscriptionController::class, 'read'])->whereUuid('notification');
});

// Estado de los proveedores para la app de la empresa (avisos de «modo de prueba»).
Route::middleware(['auth:sanctum'])->get('providers/status', [ProvidersController::class, 'status']);

// Webhook del proveedor de correo (rebote, queja, baja): sin sesión, con clave en la dirección.
Route::middleware('throttle:600,1')->match(['get', 'post'], 'webhooks/email/{token}', [EmailWebhookController::class, 'receive'])->where('token', '[a-f0-9]{40}');

// Consultas al equipo de EscudoSST desde la aplicación de empresa (Ayuda › Escribir al equipo).
Route::middleware(['auth:sanctum', 'company'])->prefix('me')->group(function () {
    Route::get('support-tickets', [SupportTicketsController::class, 'mine']);
    Route::post('support-tickets', [SupportTicketsController::class, 'store'])->middleware('throttle:10,1');
});
