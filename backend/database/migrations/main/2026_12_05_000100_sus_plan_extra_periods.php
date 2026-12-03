<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * SCR-SUS-01 «Precio y suscripción»: además de mensual y anual, el plan puede cobrarse cada N meses
 * (trimestral, semestral u otro periodo de 2 a 24 meses), con un precio propio o, si se deja vacío,
 * el precio mensual × los meses. Y tiene un periodo predeterminado con el que nace la empresa nueva.
 *  - plans.extra_periods: [{"months": 3, "price": 330.00 | null}, ...]
 *  - plans.default_period_months: 1 = mensual, 12 = anual, N = uno de extra_periods.
 *  - subscriptions.period_months: meses que cubre cada periodo (mensual 1, anual 12, «months» N).
 * Se corre con el rol dueño: php artisan migrate --database=pgsql_owner
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        DB::statement("alter table plans add column if not exists extra_periods jsonb not null default '[]'::jsonb");
        DB::statement('alter table plans add column if not exists default_period_months integer not null default 1');
        DB::statement('alter table plans drop constraint if exists ck_plans_extra_periods');
        DB::statement("alter table plans add constraint ck_plans_extra_periods check (jsonb_typeof(extra_periods) = 'array' and jsonb_array_length(extra_periods) <= 10)");
        DB::statement('alter table plans drop constraint if exists ck_plans_default_period');
        DB::statement('alter table plans add constraint ck_plans_default_period check (default_period_months between 1 and 24)');
        DB::statement("comment on column plans.extra_periods is '[SUS] Otros periodos de pago además de mensual y anual: [{months 2-24, price nulo = mensual × meses}]'");
        DB::statement("comment on column plans.default_period_months is '[SUS] Periodo con el que nace la empresa nueva: 1 mensual, 12 anual, N otro periodo'");

        DB::statement('alter table subscriptions add column if not exists period_months integer not null default 1');
        DB::transaction(function () {
            DB::statement('alter table subscriptions no force row level security');
            DB::statement('alter table subscriptions drop constraint if exists subscriptions_billing_period_check');
            DB::statement('alter table subscriptions drop constraint if exists ck_subscriptions_period_months');
            DB::statement("update subscriptions set period_months = case when billing_period = 'annual' then 12 else 1 end");
            DB::statement("alter table subscriptions add constraint subscriptions_billing_period_check check (billing_period in ('monthly', 'annual', 'months'))");
            DB::statement("alter table subscriptions add constraint ck_subscriptions_period_months check (
                (billing_period = 'monthly' and period_months = 1) or (billing_period = 'annual' and period_months = 12)
                or (billing_period = 'months' and period_months between 2 and 24 and period_months <> 12))");
            DB::statement('alter table subscriptions force row level security');
        });
        DB::statement("comment on column subscriptions.period_months is '[SUS] Meses que cubre cada periodo de cobro (mensual 1, anual 12, otro periodo N)'");
    }

    public function down(): void
    {
        DB::transaction(function () {
            DB::statement('alter table subscriptions no force row level security');
            DB::statement('alter table subscriptions drop constraint if exists ck_subscriptions_period_months');
            DB::statement('alter table subscriptions drop constraint if exists subscriptions_billing_period_check');
            DB::statement("update subscriptions set billing_period = 'monthly' where billing_period = 'months'");
            DB::statement("alter table subscriptions add constraint subscriptions_billing_period_check check (billing_period in ('monthly', 'annual'))");
            DB::statement('alter table subscriptions force row level security');
        });
        DB::statement('alter table subscriptions drop column if exists period_months');
        DB::statement('alter table plans drop constraint if exists ck_plans_extra_periods');
        DB::statement('alter table plans drop constraint if exists ck_plans_default_period');
        DB::statement('alter table plans drop column if exists extra_periods');
        DB::statement('alter table plans drop column if exists default_period_months');
    }
};
