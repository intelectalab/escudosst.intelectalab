<?php

use App\Core\Auth\FeatureFlags;
use App\Core\Support\Antivirus;
use App\Core\Support\B2Cors;
use App\Core\Support\FieldCipher;
use App\Core\Support\FieldReencrypt;
use App\Core\Support\FileRetention;
use App\Core\Support\ReencryptColumnJob;
use App\Core\Support\RetentionPurge;
use App\Core\Support\SystemPulse;
use App\Core\Tenancy\DbContext;
use App\Models\User;
use App\Modules\API\Webhooks;
use App\Modules\AUD\AuditArchive;
use App\Modules\AUL\AulAlerts;
use App\Modules\AUL\Forum\ForumRetention;
use App\Modules\AUL\Invoicing\Invoicing;
use App\Modules\AUL\MoodleSync;
use App\Modules\AUL\Payments\Gateways;
use App\Modules\AUL\RecommendationDelivery;
use App\Modules\AUL\RecommendationEngine;
use App\Modules\AUL\Scorm\ContentController;
use App\Modules\AUL\Scorm\Lrs;
use App\Modules\AUL\Scorm\StatementRetention;
use App\Modules\AUL\VtaSales;
use App\Modules\CTR\ExpiryAlerts;
use App\Modules\DSH\Services\KpiSnapshots;
use App\Modules\NOT\AlertDelivery;
use App\Modules\NOT\SstAlerts;
use App\Modules\SUS\Services\AccountsService;
use App\Modules\SUS\Services\BackupAgent;
use App\Modules\SUS\Services\BackupRestoreTestService;
use App\Modules\SUS\Services\BackupService;
use App\Modules\SUS\Services\CompanyAnonymizer;
use App\Modules\SUS\Services\RenewalService;
use App\Modules\SUS\Services\SystemWatch;
use App\Modules\USR\Services\AccessExpiry;
use App\Modules\USR\Services\AccountSecurityService;
use App\Modules\USR\Services\InvitationService;
use App\Modules\USR\Services\MfaService;
use App\Modules\USR\Services\SupportAccessService;
use App\Modules\WEB\Http\Controllers\AnalyticsController;
use App\Modules\WEB\Http\Controllers\ReviewsController;
use App\Modules\WEB\Http\Controllers\SitePagesController;
use App\Modules\WEB\Services\ComplaintsService;
use App\Modules\WEB\Services\CrmService;
use App\Modules\WEB\Services\DemoService;
use App\Modules\WEB\Services\LeadRetention;
use App\Modules\WEB\Services\LegalDocumentsService;
use App\Modules\WEB\Services\NewsletterService;
use App\Modules\WEB\Services\ReferralLifecycle;
use App\Modules\WEB\Services\WebinarsService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Str;

/*
| Quita el segundo factor de un usuario (pérdida del celular, o en desarrollo para volver a probar el alta).
| En el siguiente ingreso, si su rol lo exige, se le pedirá configurarlo otra vez.
| Uso: php artisan escudo:mfa-reset correo@empresa.com
| Pendiente: en producción debe hacerlo soporte con autorización y quedar en la bitácora (AUD).
*/
/*
| Primer Dueño de la plataforma en producción (la carga inicial de producción no trae usuarios).
| Uso: php artisan escudo:create-owner tu.correo@empresa.com "Tu nombre"
| No pide contraseña: llega un correo con el enlace para crearla (y luego el código de verificación al ingresar).
*/
Artisan::command('escudo:create-owner {email} {name}', function (AccountSecurityService $accounts) {
    $owners = (int) DB::connection('platform')->selectOne("select count(*) as n from users where platform_role = 'owner' and deleted_at is null")->n;
    if ($owners > 0 && ! $this->confirm("Ya hay {$owners} Dueño(s) de la plataforma. ¿Crear otro?")) {
        return 1;
    }
    try {
        $accounts->invite(null, (string) $this->argument('name'), (string) $this->argument('email'), 'owner');
    } catch (Throwable $e) {
        $this->error('No se pudo: '.$e->getMessage());

        return 1;
    }
    $this->info('Listo. Revisa el correo '.$this->argument('email').': trae el enlace para crear la contraseña.');

    return 0;
})->purpose('Crea el primer Dueño de la plataforma y le envía el enlace para crear su contraseña');

/*
| Cuentas de prueba sin verificación en dos pasos (pedido de la dueña del producto, 16/12/2026; se aparta de RN-USR-05
| solo para estos usuarios). No envía correos (las direcciones pueden ser inventadas): muestra el enlace para crear la
| contraseña, que quien la use abre y completa. Cada cambio queda en la bitácora.
|   php artisan escudo:cuenta-prueba duenio prueba.duenio@example.com "Dueño de prueba"
|   php artisan escudo:cuenta-prueba empresa prueba.empresa@example.com "Administrador de prueba" --razon="Empresa Demo S.A.C." --ruc=20...
|   php artisan escudo:cuenta-prueba enlace prueba.duenio@example.com      (enlace nuevo si venció o se perdió)
|   php artisan escudo:cuenta-prueba quitar prueba.duenio@example.com      (vuelve a pedir la verificación en dos pasos)
|   php artisan escudo:cuenta-prueba borrar prueba.empresa@example.com      (da de baja la cuenta; si administra una empresa
|        en la que todos son @example.com, la empresa se anonimiza, se cancela su suscripción y queda archivada)
| «duenio» y «empresa» (crean la cuenta sin verificación en dos pasos) solo aceptan correos @example.com y, en producción,
| exigen --confirmar (decisión de la dueña, 23/12/2026).
*/
Artisan::command('escudo:cuenta-prueba {accion : duenio, empresa, enlace, quitar o borrar} {email} {nombre?} {--razon=} {--ruc=} {--plan=C} {--confirmar : en producción, confirma crear la cuenta sin verificación en dos pasos}',
    function (AccountSecurityService $security, AccountsService $accountsService, InvitationService $invitations) {
        $accion = (string) $this->argument('accion');
        $email = Str::lower(trim((string) $this->argument('email')));
        $nombre = trim((string) $this->argument('nombre'));
        $pdb = DB::connection('platform');
        Mail::fake();   // nada de correos a direcciones de prueba
        $mark = function (string $userId, bool $exempt) use ($pdb, $accountsService, $email): void {
            $pdb->update('update users set mfa_exempt = ?, updated_at = now() where id = ?', [$exempt, $userId]);
            $accountsService->audit(null, $exempt ? 'test_account_mfa_exempt' : 'test_account_mfa_required', 'users', $userId,
                ['email' => $email, 'mfa_exempt' => $exempt], 'Cuenta de prueba (consola del servidor)');
        };
        $user = fn () => $pdb->selectOne('select id, status, is_platform_staff from users where lower(email) = ? and deleted_at is null', [$email]);
        // Las membresías son datos de cada empresa: se leen con la conexión de la app y el contexto de la empresa.
        $companyLink = function (object $u) use ($pdb, $accountsService, $invitations, $email): ?string {
            foreach ($pdb->select('select id, coalesce(trade_name, legal_name) as name from companies where deleted_at is null') as $c) {
                $m = $accountsService->withCompany($c->id, fn ($db) => $db->selectOne(
                    'select id from memberships where user_id = ? and company_id = ? and deleted_at is null', [$u->id, $c->id]));
                if ($m) {
                    $name = $pdb->selectOne('select full_name from users where id = ?', [$u->id])->full_name;

                    return $invitations->send($u->id, $email, $name, $c->id, $c->name, $m->id, true);
                }
            }

            return null;
        };

        try {
            if ($accion === 'duenio' || $accion === 'empresa') {
                // Solo cuentas de prueba (@example.com); en producción, además, hace falta confirmarlo con --confirmar.
                if (! str_ends_with($email, '@example.com')) {
                    $this->error('Solo se crean cuentas de prueba sin verificación en dos pasos con correo @example.com.');

                    return 1;
                }
                if (app()->environment('production') && ! $this->option('confirmar')) {
                    $this->error('Estás en producción: para crear una cuenta sin verificación en dos pasos agrega --confirmar.');

                    return 1;
                }
                if ($user()) {
                    $this->error('Ese correo ya tiene una cuenta. Usa «enlace» para un enlace nuevo.');

                    return 1;
                }
                if ($nombre === '') {
                    $this->error('Falta el nombre de la persona.');

                    return 1;
                }
                if ($accion === 'duenio') {
                    $id = $security->invite(null, $nombre, $email, 'owner');
                    $mark($id, true);
                    $link = $security->teamInviteLink($id);
                } else {
                    $razon = trim((string) $this->option('razon'));
                    if ($razon === '' || ! $this->option('ruc')) {
                        $this->error('Para una empresa faltan --razon y --ruc.');

                        return 1;
                    }
                    $r = $accountsService->create([
                        'account_type' => 'direct', 'ruc' => (string) $this->option('ruc'), 'legal_name' => $razon, 'trade_name' => $razon,
                        'headcount' => 25, 'start' => 'active', 'plan' => (string) $this->option('plan'), 'billing_period' => 'annual',
                        'admin_email' => $email, 'admin_name' => $nombre, 'notes' => 'Cuenta de prueba con datos ficticios (consola del servidor, 16/12/2026).',
                    ], null);
                    $mark($r['admin_user_id'], true);
                    $link = $companyLink($user());
                    $this->line('Empresa: '.$razon.' (RUC '.$this->option('ruc').')');
                }
            } elseif ($accion === 'enlace' || $accion === 'quitar') {
                $u = $user() ?? throw new RuntimeException('No hay una cuenta con ese correo.');
                if ($accion === 'quitar') {
                    $mark($u->id, false);
                    $this->info('Listo: '.$email.' vuelve a pedir la verificación en dos pasos.');

                    return 0;
                }
                $link = $u->is_platform_staff ? $security->teamInviteLink($u->id) : ($companyLink($u) ?? throw new RuntimeException('La persona no tiene empresa.'));
            } elseif ($accion === 'borrar') {
                if (! str_ends_with($email, '@example.com')) {
                    $this->error('Solo se borran cuentas de prueba (correo @example.com).');

                    return 1;
                }
                $u = $user() ?? throw new RuntimeException('No hay una cuenta con ese correo.');
                foreach ($pdb->select('select id, legal_name from companies where deleted_at is null') as $c) {
                    $members = $accountsService->withCompany($c->id, fn ($db) => array_column($db->select(
                        'select distinct user_id from memberships where company_id = ?', [$c->id]), 'user_id'));
                    if (! in_array($u->id, $members, true)) {
                        continue;
                    }
                    $others = $pdb->select("select email from users where id = any(?::uuid[]) and lower(email) not like '%@example.com' and email not like 'anonimizado+%'",
                        ['{'.implode(',', $members).'}']);
                    if ($others) {
                        $this->warn('La empresa «'.$c->legal_name.'» tiene usuarios reales: no se toca (solo se quita a esta persona).');

                        continue;
                    }
                    app(CompanyAnonymizer::class)->run($c->id);
                    $pdb->update("update subscriptions set status = 'cancelled' where company_id = ? and status <> 'cancelled'", [$c->id]);
                    $pdb->update("update companies set status = 'archived', deleted_at = now() where id = ?", [$c->id]);
                    // La cuenta (cliente) sale del panel si ya no le queda ninguna empresa.
                    $pdb->update("update accounts set status = 'archived', deleted_at = now() where id = (select account_id from companies where id = ?)
                                    and not exists (select 1 from companies c2 where c2.account_id = accounts.id and c2.deleted_at is null)", [$c->id]);
                    $accountsService->audit(null, 'test_company_removed', 'companies', $c->id, ['legal_name' => $c->legal_name], 'Empresa de prueba borrada (consola del servidor)');
                    $this->line('Empresa de prueba anonimizada y archivada: '.$c->legal_name);
                }
                DB::delete('delete from personal_access_tokens where tokenable_id = ?', [$u->id]);   // sesiones abiertas
                $pdb->update("update users set email = 'borrado+' || id::text || '@escudosst.invalid', full_name = 'Cuenta de prueba borrada', phone_e164 = null,
                        password_hash = null, mfa_exempt = false, mfa_enabled = false, mfa_secret = null, mfa_recovery_codes = null,
                        status = 'disabled', deleted_at = now() where id = ?", [$u->id]);
                $accountsService->audit(null, 'test_account_removed', 'users', $u->id, ['email' => $email], 'Cuenta de prueba borrada (consola del servidor)');
                $this->info('Listo: '.$email.' quedó dada de baja (no puede entrar y sus sesiones se cerraron).');

                return 0;
            } else {
                $this->error('Acción desconocida: usa duenio, empresa, enlace, quitar o borrar.');

                return 1;
            }
        } catch (Throwable $e) {
            $this->error('No se pudo: '.$e->getMessage());

            return 1;
        }
        $this->info('Listo: '.$email.' es cuenta de prueba (sin verificación en dos pasos). No se envió ningún correo.');
        $this->line('Enlace para crear la contraseña (sirve una vez; mínimo 12 caracteres):');
        $this->line($link);

        return 0;
    })->purpose('Crea o ajusta una cuenta de prueba sin verificación en dos pasos y muestra el enlace para crear la contraseña');

/*
| Sesión para las pruebas de interfaz automáticas (frontend/e2e): crea un token de Sanctum «e2e-…» que vence en 2 horas
| sin pasar por la verificación en dos pasos. Solo en desarrollo o pruebas (APP_ENV local o testing); en cualquier otro
| entorno se niega. Imprime una línea JSON {token, company_id}. Las pruebas borran sus tokens al terminar.
| Uso: php artisan escudo:e2e-token corporativo@escudo.test --company=<uuid>
*/
Artisan::command('escudo:e2e-token {email} {--company=}', function () {
    if (! app()->environment(['local', 'testing'])) {
        $this->error('Solo se puede usar en desarrollo o pruebas (APP_ENV local o testing).');

        return 1;
    }
    $found = DB::selectOne('select id from app_auth_lookup_user(?)', [$this->argument('email')]);
    if ($found === null) {
        $this->error('No existe un usuario con ese correo.');

        return 1;
    }

    DbContext::setUser($found->id);
    try {
        $user = User::findOrFail($found->id);
        $companies = array_map(fn ($r) => $r->company_id, DB::select('select company_id from app_my_memberships() order by company_name'));
        $company = $this->option('company') ?: ($companies[0] ?? null);
        if ($company !== null && ! in_array($company, $companies, true)) {
            $this->error('El usuario no tiene acceso activo a esa empresa.');

            return 1;
        }
        $token = $user->createToken(name: 'e2e-'.now()->format('YmdHis'), expiresAt: now()->addHours(2));
        $token->accessToken->forceFill(['last_used_at' => now()])->save();
    } finally {
        DbContext::setUser(null);
    }

    $this->line(json_encode(['token' => $token->plainTextToken, 'company_id' => $company]));

    return 0;
})->purpose('Solo desarrollo: crea un token de 2 horas para las pruebas de interfaz automáticas');

Artisan::command('escudo:mfa-reset {email}', function (MfaService $mfa) {
    $found = DB::selectOne('select id from app_auth_lookup_user(?)', [$this->argument('email')]);

    if ($found === null) {
        $this->error('No existe un usuario con ese correo.');

        return 1;
    }

    DbContext::setUser($found->id);
    $mfa->disable(User::findOrFail($found->id));
    DB::update('update users set failed_login_count = 0, locked_until = null where id = ?', [$found->id]);
    DbContext::setUser(null);

    $this->info('Segundo factor quitado y cuenta desbloqueada para '.$this->argument('email').'.');

    return 0;
})->purpose('Quita la verificación en dos pasos de un usuario y lo desbloquea');

/*
| Cambia el correo de un usuario (en desarrollo: para que los códigos lleguen a tu Gmail real).
| Uso: php artisan escudo:user-email esencial@escudo.test tu.cuenta@gmail.com
| Pendiente: en producción el cambio de correo lo hace el propio usuario con verificación (USR).
*/
Artisan::command('escudo:user-email {actual} {nuevo}', function () {
    $nuevo = strtolower(trim($this->argument('nuevo')));

    if (! filter_var($nuevo, FILTER_VALIDATE_EMAIL)) {
        $this->error('El correo nuevo no es válido.');

        return 1;
    }

    $found = DB::selectOne('select id from app_auth_lookup_user(?)', [$this->argument('actual')]);

    if ($found === null) {
        $this->error('No existe un usuario con ese correo.');

        return 1;
    }

    if (DB::selectOne('select id from app_auth_lookup_user(?)', [$nuevo]) !== null) {
        $this->error('Ya existe otro usuario con '.$nuevo.'.');

        return 1;
    }

    DbContext::setUser($found->id);
    DB::update('update users set email = ? where id = ?', [$nuevo, $found->id]);
    DbContext::setUser(null);

    $this->info('Listo: ahora ingresa con '.$nuevo.' (misma contraseña).');

    return 0;
})->purpose('Cambia el correo de un usuario');

/*
| Vencimientos de suscripciones (SUS): avisos a 5, 3 y 0 días, pago pendiente con días de gracia y
| solo lectura al terminar la gracia. Corre solo todos los días; también se puede correr a mano.
| Uso: php artisan escudo:subscriptions-daily
*/
Artisan::command('escudo:subscriptions-daily', function (RenewalService $renewals) {
    $r = $renewals->run();
    SystemPulse::dailyRun($r);
    $this->info("Avisos: {$r['reminders']} · pago pendiente: {$r['past_due']} · pruebas vencidas: {$r['trial_expired']} · bloqueadas: {$r['blocked']}");
})->purpose('Avisos de vencimiento y bloqueo por falta de pago');

Schedule::command('escudo:subscriptions-daily')
    ->dailyAt(config('escudo.subscriptions.daily_at'))
    ->timezone('America/Lima')
    ->withoutOverlapping()
    ->runInBackground();

// Latido del programador de tareas: «Salud del sistema» avisa si deja de correr.
Schedule::call(fn () => SystemPulse::schedulerBeat())->everyMinute()->name('escudo:heartbeat');

// Latido del programador para el vigilante del servidor (deploy/escudo.sh watchdog) y el control de salud del contenedor:
// sale con 1 si el programador lleva más de N minutos sin latir (está detenido o trabado aunque el contenedor siga «Up»).
Artisan::command('escudo:scheduler:check {--minutes=5}', function () {
    $beat = SystemPulse::schedulerLastBeat();
    $age = $beat ? (int) floor((time() - strtotime($beat)) / 60) : null;
    if ($age === null || $age > (int) $this->option('minutes')) {
        $this->error('Programador sin latido'.($beat ? " desde hace {$age} min ({$beat})" : ''));

        return 1;
    }
    $this->info("Programador activo (último latido hace {$age} min)");

    return 0;
})->purpose('Revisa que el programador de tareas siga funcionando');

// Antivirus encendido o apagado desde Panel › Proveedores y claves: el vigilante del servidor (deploy/escudo.sh) lo
// pregunta cada 5 minutos y levanta o detiene el contenedor «clamav». Imprime «on» u «off».
Artisan::command('escudo:antivirus:wanted', function () {
    Cache::forget('antivirus:wanted');
    $this->line(Antivirus::wanted() ? 'on' : 'off');

    return 0;
})->purpose('Dice si el antivirus está encendido en el panel');

// Accesos de soporte vencidos: se cierran solos (docs/05 §4.6).
Schedule::call(fn () => app(SupportAccessService::class)->expire())->everyFifteenMinutes()->name('escudo:support-access-expire');

/*
| Copias de seguridad lógicas cifradas (docs/15 §9): base principal y médica, todos los días, y limpieza por retención.
| Uso: php artisan escudo:backup [--target=main|medical]
|      php artisan escudo:backup:decrypt archivo.dump.enc salida.dump --target=main   (para restaurar con pg_restore)
*/
Artisan::command('escudo:backup {--target=all : main, medical o all}', function (BackupService $backups) {
    $target = (string) $this->option('target');
    $targets = $target === 'all' ? array_keys(BackupService::TARGETS) : [$target];
    $failed = false;
    foreach ($targets as $t) {
        $id = $backups->run($t, 'schedule');
        $run = DB::connection('platform')->selectOne('select status, size_bytes, error, remote_status, remote_error from backup_runs where id = ?', [$id]);
        $run->status === 'ok' ? $this->info("{$t}: copia lista (".number_format($run->size_bytes / 1024, 1).' KB)') : $this->error("{$t}: falló — {$run->error}");
        $failed = $failed || $run->status !== 'ok';
        match ($run->remote_status) {
            'ok' => $this->info("{$t}: copia externa subida"),
            'failed' => $this->error("{$t}: copia externa falló — {$run->remote_error}"),
            'skipped' => $this->line("{$t}: copia externa sin configurar (BACKUP_S3_*)"),
            default => null,
        };
    }
    if ($target === 'all') {
        $this->info('Copias vencidas borradas: '.$backups->prune());
    }

    // Código de salida distinto de cero si alguna copia local falló: deploy/escudo.sh update no sigue sin copia previa.
    // (Si solo falla la copia externa, la local sirve y no se detiene.)
    return $failed ? 1 : 0;
})->purpose('Copia de seguridad cifrada de las bases de datos');

Artisan::command('escudo:backup:decrypt {input} {output} {--target=main}', function (BackupService $backups) {
    $backups->decrypt($this->argument('input'), $this->argument('output'), (string) $this->option('target'));
    $this->info('Descifrado en '.$this->argument('output').'. Para restaurar la base real usa ./deploy/escudo.sh restore (deploy/DESPLIEGUE.md «Restaurar de verdad»).');
})->purpose('Descifra un archivo de copia de seguridad para restaurarlo');

// Programa de copias (contenedor «copias»): atiende los botones del panel; lo corre docker/php/copias-loop.sh sin parar.
Artisan::command('escudo:copias:atender {--segundos=300}', fn (BackupAgent $agent) => $agent->serve(max(1, (int) $this->option('segundos'))))
    ->purpose('Atiende los pedidos de copia y de prueba de restauración del panel');

Artisan::command('escudo:copias:check {--minutes=5}', function () {
    $ok = BackupAgent::healthy((int) $this->option('minutes'));
    $ok ? $this->info('Programa de copias activo') : $this->error('Programa de copias sin latido');

    return $ok ? 0 : 1;
})->purpose('Revisa que el programa de copias siga funcionando');

Schedule::call(fn () => BackupAgent::beat())->everyMinute()->name('escudo:copias-latido');

/*
| Prueba de restauración (docs/15 §9 «Restauración probada»): restaura la última copia buena en una base temporal, revisa
| tablas, RLS, migraciones y filas de tablas clave, borra la base y deja el resultado en «Salud del sistema».
| Uso: php artisan escudo:backup:restore-test [--target=main|medical|all]   (sale con 1 si alguna prueba falla)
*/
Artisan::command('escudo:backup:restore-test {--target=all : main, medical o all}', function (BackupRestoreTestService $tests) {
    $target = (string) $this->option('target');
    $targets = $target === 'all' ? array_keys(BackupService::TARGETS) : [$target];
    $failed = false;
    foreach ($targets as $t) {
        $id = $tests->run($t, 'schedule');
        $r = DB::connection('platform')->selectOne('select status, duration_ms, tables_count, rls_tables_count, migrations_count, error from backup_restore_tests where id = ?', [$id]);
        if ($r->status === 'ok') {
            $this->info("{$t}: restauración probada en ".round($r->duration_ms / 1000, 1)." s — {$r->tables_count} tablas, {$r->rls_tables_count} con RLS".($r->migrations_count !== null ? ", {$r->migrations_count} migraciones" : ''));
        } else {
            $failed = true;
            $this->error("{$t}: la prueba de restauración falló — {$r->error}");
        }
    }

    return $failed ? 1 : 0;
})->purpose('Prueba de restauración de la última copia de seguridad en una base temporal');

Schedule::command('escudo:backup:restore-test')
    ->weeklyOn(config('escudo.backups.restore.weekly_day'), config('escudo.backups.restore.weekly_at'))
    ->timezone('America/Lima')
    ->withoutOverlapping(180)
    ->runInBackground()
    ->name('escudo:backup:restore-test');

Schedule::command('escudo:backup')
    ->dailyAt(config('escudo.backups.daily_at'))
    ->timezone('America/Lima')
    // El bloqueo «no correr dos a la vez» vence a las 3 horas: si un despliegue reinicia los contenedores en medio de una
    // copia, la del día siguiente no queda trabada (antes el bloqueo duraba 24 horas).
    ->withoutOverlapping(180)
    ->runInBackground()   // la copia puede tardar más de un minuto: no detiene al programador
    ->name('escudo:backup');

// Copia de recuperación: si a las 02:30 el servidor estaba apagado o reiniciándose (despliegue), esa noche no hubo copia.
// Cada hora se revisa: si la última copia buena tiene más de 24 horas y no hay otra corriendo, se saca en ese momento.
Schedule::command('escudo:backup')
    ->hourlyAt(40)
    ->timezone('America/Lima')
    ->when(function () {
        try {
            $db = DB::connection('platform');
            $running = $db->selectOne("select 1 as ok from backup_runs where status = 'running' and started_at > now() - interval '3 hours' limit 1");
            $last = $db->selectOne("select max(started_at) as at from backup_runs where status = 'ok' and target = 'main'")?->at;

            return ! $running && (! $last || strtotime((string) $last) < time() - 24 * 3600);
        } catch (Throwable) {
            return false;
        }
    })
    ->withoutOverlapping(180)
    ->runInBackground()
    ->name('escudo:backup-catchup');

Artisan::command('escudo:newsletter:send', function (NewsletterService $newsletter) {
    $this->info('Correos del boletín enviados: '.$newsletter->sendDue());
})->purpose('Envía las ediciones del boletín programadas cuya hora ya llegó');

Schedule::command('escudo:newsletter:send')->everyMinute()->withoutOverlapping()->runInBackground()->name('escudo:newsletter:send');

// docs/15 §11: métricas de Horizon (tiempos y volumen por cola) para ver colas atrasadas.
Schedule::command('horizon:snapshot')->everyFiveMinutes()->name('horizon:snapshot');

Artisan::command('escudo:analytics:daily', function () {
    $this->info(AnalyticsController::dailyMaintenance());
})->purpose('Resume las métricas del día anterior');

Schedule::command('escudo:analytics:daily')->dailyAt('00:15')->timezone('America/Lima')->withoutOverlapping()->runInBackground()->name('escudo:analytics:daily');

Artisan::command('escudo:demos:reminders', function (DemoService $demos) {
    $this->info('Recordatorios de demo enviados: '.$demos->sendReminders());
})->purpose('Envía los recordatorios del día anterior y de la hora previa de las demos confirmadas');

Schedule::command('escudo:demos:reminders')->everyFiveMinutes()->withoutOverlapping()->runInBackground()->name('escudo:demos:reminders');

Artisan::command('escudo:webinars:reminders', function (WebinarsService $webinars) {
    $this->info('Recordatorios de webinar enviados: '.$webinars->sendReminders());
})->purpose('Envía a los inscritos el recordatorio del día anterior y de la hora previa de cada webinar');

Schedule::command('escudo:webinars:reminders')->everyFiveMinutes()->withoutOverlapping()->runInBackground()->name('escudo:webinars:reminders');

Artisan::command('escudo:legal:reacceptance-notices', function (LegalDocumentsService $legal) {
    $this->info('Avisos de re-aceptación enviados: '.$legal->sendReacceptanceNotices());
})->purpose('Avisa por correo, web.legal_notice_days antes de su vigencia, la versión nueva de un documento que pide volver a aceptarlo');

Schedule::command('escudo:legal:reacceptance-notices')->dailyAt('08:00')->timezone('America/Lima')->withoutOverlapping()->runInBackground()->name('escudo:legal:reacceptance-notices');

Artisan::command('escudo:reviews:refresh', function () {
    $this->info('Reseñas actualizadas: '.ReviewsController::refreshDue());
})->purpose('Renueva la copia de las reseñas de Google cuando vence');

Schedule::command('escudo:reviews:refresh')->hourly()->withoutOverlapping()->runInBackground()->name('escudo:reviews:refresh');

Artisan::command('escudo:crm:sync', function (CrmService $crm) {
    $this->info('Envíos al CRM procesados: '.$crm->processDue());
})->purpose('Envía al CRM los registros pendientes y reintenta los fallidos');

Schedule::command('escudo:crm:sync')->everyMinute()->withoutOverlapping()->runInBackground()->name('escudo:crm:sync');

/*
| Alertas SST diarias (M-NOT): acciones vencidas o por vencer, notificaciones obligatorias, IPERC por revisar,
| inspecciones atrasadas, aptitudes, EPP y fotochecks por vencer, reportes sin revisar → campana de quien debe actuar.
| Uso: php artisan escudo:sst-alerts
*/
Artisan::command('escudo:sst-alerts', function (SstAlerts $alerts) {
    $this->info('Avisos creados: '.$alerts->run());
})->purpose('Genera las alertas SST del día en la campana de cada empresa');

Schedule::command('escudo:sst-alerts')->hourlyAt(5)->timezone('America/Lima')->withoutOverlapping()->runInBackground()->name('escudo:sst-alerts');

/*
| Avisos del aula virtual y de la venta de cursos (M-AUL §10, M-VTA §10): curso por vencer sin completar, participante
| rezagado, resumen diario de recomendaciones por aprobar, pedido por vencer sin pago y pago sin matrícula creada.
| Uso: php artisan escudo:aul-alerts
*/
Artisan::command('escudo:aul-alerts', function (AulAlerts $alerts) {
    $this->info('Avisos creados: '.$alerts->run());
})->purpose('Genera los avisos del aula virtual y de la venta de cursos');

Schedule::command('escudo:aul-alerts')->hourlyAt(15)->timezone('America/Lima')->withoutOverlapping()->runInBackground()->name('escudo:aul-alerts');

/*
| P-126: quita el texto de los foros archivados al vencer los meses que fijó la empresa o el Dueño; sin valor no quita nada.
| Uso: php artisan escudo:aul-forum-retention
*/
Artisan::command('escudo:aul-forum-retention', function (ForumRetention $retention) {
    $r = $retention->run();
    $this->info("Mensajes sin texto: {$r['posts']} en {$r['companies']} empresa(s).");
})->purpose('Quita el texto de los foros archivados al vencer su plazo de conservación');

Schedule::command('escudo:aul-forum-retention')->dailyAt('03:45')->timezone('America/Lima')->withoutOverlapping()->runInBackground()->name('escudo:aul-forum-retention');

/*
| Copias de trabajo de los paquetes SCORM en el disco del servidor: se quitan las que nadie abrió en una semana (el .zip original se queda).
| Uso: php artisan escudo:aul-scorm-cache
*/
Artisan::command('escudo:aul-scorm-cache', function () {
    $this->info('Copias quitadas: '.ContentController::prune());
})->purpose('Quita del disco las copias de paquetes SCORM sin uso');

Schedule::command('escudo:aul-scorm-cache')->dailyAt('04:10')->timezone('America/Lima')->withoutOverlapping()->runInBackground()->name('escudo:aul-scorm-cache');

/*
| RN-AUL-53: borra las declaraciones xAPI vencidas y las de quien pidió cancelar sus datos; sin plazo fijado no borra por fecha.
| Uso: php artisan escudo:xapi-retention
*/
Artisan::command('escudo:xapi-retention', function (StatementRetention $retention) {
    $r = $retention->run();
    $this->info("Declaraciones borradas: {$r['statements']} en {$r['companies']} empresa(s).");
})->purpose('Borra las declaraciones xAPI al vencer su plazo de conservación');

Schedule::command('escudo:xapi-retention')->dailyAt('03:55')->timezone('America/Lima')->withoutOverlapping()->runInBackground()->name('escudo:xapi-retention');

/*
| ESC-AUL-31: envía al LRS de cada empresa las declaraciones pendientes. Una falla no detiene los cursos.
| Uso: php artisan escudo:xapi-forward
*/
Artisan::command('escudo:xapi-forward', function (Lrs $lrs) {
    $r = $lrs->run();
    $this->info("LRS: {$r['sent']} declaración(es) de {$r['companies']} empresa(s); {$r['errors']} con error.");
})->purpose('Envía las declaraciones xAPI al LRS de cada empresa');

Schedule::command('escudo:xapi-forward')->everyTenMinutes()->withoutOverlapping()->runInBackground()->name('escudo:xapi-forward');

/*
| Sincronización automática con Moodle (historia AUL-15, M-AUL SCR-AUL-19): cada hora, en cada empresa con la conexión
| activa, envía las matrículas nuevas y trae notas y finalizaciones de los cursos enlazados, con las mismas reglas que
| los botones del curso (sin duplicar certificados ni asistencias). Queda en el historial de sincronización como «automática».
| Uso: php artisan escudo:moodle-sync
*/
Artisan::command('escudo:moodle-sync', function (MoodleSync $sync) {
    $r = $sync->run();
    $this->info("Moodle: {$r['courses']} curso(s) sincronizado(s) en {$r['companies']} empresa(s); {$r['errors']} error(es).");
})->purpose('Sincroniza solo las matrículas, notas y finalizaciones con el Moodle de cada empresa');

Schedule::command('escudo:moodle-sync')->hourlyAt(40)->timezone('America/Lima')->withoutOverlapping()->runInBackground()->name('escudo:moodle-sync');

/*
| Conciliación de la venta de cursos (M-VTA RN-VTA-09): consulta a la pasarela los pedidos pendientes sin webhook pasado
| vta_reconcile_after_minutes y aplica el resultado con las mismas reglas de idempotencia; además reintenta los
| comprobantes con error de envío al proveedor cuya espera ya pasó (RN-VTA-17).
| Uso: php artisan escudo:vta-reconcile
*/
Artisan::command('escudo:vta-reconcile', function (AccountsService $accounts) {
    $companies = DB::connection('platform')->select(
        "select c.id from companies c join feature_flags f on f.company_id = c.id and f.module_code = 'VTA' and f.mode = 'enabled' and f.deleted_at is null
          where c.deleted_at is null and c.status = 'active'");
    [$paid, $docs] = [0, 0];
    foreach ($companies as $c) {
        try {
            $accounts->withCompany($c->id, function () use ($c, &$paid, &$docs) {
                VtaSales::asCompany($c->id, function () use (&$paid, &$docs) {
                    $paid += Gateways::reconcile();
                    $docs += Invoicing::retryDue();
                });
            });
        } catch (Throwable $e) {
            report($e);
        }
    }
    $this->info("Pedidos conciliados: {$paid} · comprobantes reintentados: {$docs}");
})->purpose('Concilia los pagos pendientes con la pasarela y reintenta los comprobantes con error de envío');

Schedule::command('escudo:vta-reconcile')->everyFiveMinutes()->withoutOverlapping()->runInBackground()->name('escudo:vta-reconcile');

/*
| Entrega por correo y WhatsApp de los avisos de la campana (M-NOT): críticos al momento, enlaces de votación,
| respuesta a reportes y resumen diario por WhatsApp a quien lo aceptó. Cada intento queda en notification_deliveries.
| Uso: php artisan escudo:alerts-deliver
*/
Artisan::command('escudo:alerts-deliver', function (AlertDelivery $delivery) {
    $n = $delivery->run();
    $this->info("Correos: {$n['email']} · WhatsApp: {$n['whatsapp']}");
})->purpose('Envía por correo y WhatsApp los avisos que lo requieren');

Schedule::command('escudo:alerts-deliver')->everyMinute()->withoutOverlapping()->runInBackground()->name('escudo:alerts-deliver');

/*
| Vencimientos de contratistas (M-CTR RN-CTR-03, M-SCT): documentos y pólizas SCTR por vencer o vencidos → campana del
| Jefe SST de la empresa principal y del administrador del contratista.
| Uso: php artisan escudo:ctr-expiry
*/
Artisan::command('escudo:ctr-expiry', function (ExpiryAlerts $alerts) {
    $this->info('Avisos creados: '.$alerts->run());
})->purpose('Avisa los documentos y pólizas SCTR de contratistas por vencer o vencidos');

Schedule::command('escudo:ctr-expiry')->dailyAt('07:10')->timezone('America/Lima')->withoutOverlapping()->runInBackground()->name('escudo:ctr-expiry');

/*
| Webhooks del complemento API: envía los eventos pendientes firmados y reintenta los fallidos.
| Uso: php artisan escudo:webhooks
*/
Artisan::command('escudo:webhooks', function (AccountsService $accounts) {
    $this->info('Envíos: '.Webhooks::dispatch($accounts));
})->purpose('Envía los webhooks pendientes de las empresas con el complemento API');

Schedule::command('escudo:webhooks')->everyMinute()->withoutOverlapping()->runInBackground()->name('escudo:webhooks');

/*
| Reglas de recomendación del aula (M-AUL RN-AUL-24..30): certificados por vencer, brecha del puesto, ruta y
| complementarios → recomendaciones con motivo, sin repetir, respetando consentimiento y límite de envíos.
| Uso: php artisan escudo:aul-recommendations
*/
Artisan::command('escudo:aul-recommendations', function (RecommendationEngine $engine) {
    $this->info('Recomendaciones creadas: '.$engine->run());
})->purpose('Evalúa las reglas de recomendación de cursos del aula virtual');

/*
| Envío por correo y WhatsApp de las recomendaciones de cursos publicadas (M-AUL §10 «Curso recomendado», RN-AUL-29/30,
| M-VTA RN-VTA-22): con consentimiento, con enlace de baja y sin WhatsApp si no está configurado.
| Uso: php artisan escudo:aul-recommendations-deliver
*/
Artisan::command('escudo:aul-recommendations-deliver', function (RecommendationDelivery $delivery) {
    $n = $delivery->run();
    $this->info("Correos: {$n['email']} · WhatsApp: {$n['whatsapp']}");
})->purpose('Envía por correo y WhatsApp las recomendaciones de cursos');

Schedule::command('escudo:aul-recommendations-deliver')->everyFiveMinutes()->withoutOverlapping()->runInBackground()->name('escudo:aul-recommendations-deliver');

Schedule::command('escudo:aul-recommendations')->dailyAt('06:00')->timezone('America/Lima')->withoutOverlapping()->runInBackground()->name('escudo:aul-recommendations');

/*
| Historia de indicadores (M-DSH): guarda cada día el valor de los indicadores de cada empresa por mes y sede.
| Uso: php artisan escudo:kpi-snapshots
*/
Artisan::command('escudo:kpi-snapshots', function (KpiSnapshots $snapshots) {
    $this->info('Valores guardados: '.$snapshots->run());
})->purpose('Guarda el valor diario de los indicadores para su historia');

Schedule::command('escudo:kpi-snapshots')->dailyAt('01:30')->timezone('America/Lima')->withoutOverlapping()->runInBackground()->name('escudo:kpi-snapshots');

/*
| M-USR: accesos con fecha de vencimiento que ya vencieron: la membresía pasa a «vencida» (queda en la bitácora) y,
| si la persona no tiene otra empresa activa, se cierran sus sesiones abiertas.
| Uso: php artisan escudo:access-expiry
*/
Artisan::command('escudo:access-expiry', function (AccessExpiry $expiry) {
    $this->info('Accesos vencidos cerrados: '.$expiry->run());
})->purpose('Cierra los accesos vencidos y sus sesiones');

Schedule::command('escudo:access-expiry')->hourlyAt(5)->timezone('America/Lima')->withoutOverlapping()->runInBackground()->name('escudo:access-expiry');

/*
| M-WEB y docs/10 §9: los datos personales de los contactos de la web (leads) y de sus solicitudes de socio, cálculos y
| autodiagnósticos (con el PDF del informe) se borran al pasar su plazo de conservación (retain_until o, si no tiene,
| última actividad + web.lead_retention_months). Los convertidos en cliente y los socios aprobados se conservan.
| El registro queda anónimo (para las métricas) y eliminado lógicamente (App\Modules\WEB\Services\LeadRetention).
| Uso: php artisan escudo:web-retention
*/
Artisan::command('escudo:web-retention', function (LeadRetention $retention) {
    $this->line(json_encode($retention->run(), JSON_UNESCAPED_UNICODE));
})->purpose('Borra los datos personales de los contactos de la web al pasar el plazo');

/*
| M-WEB §9: publicaciones programadas. Páginas del sitio «programadas» (se publican solas a su hora) y versiones legales
| «programadas» (entran en vigencia al llegar su fecha; la anterior pasa a reemplazada).
| Uso: php artisan escudo:web-scheduled
*/
Artisan::command('escudo:web-scheduled', function (LegalDocumentsService $legal) {
    $this->line(json_encode(['pages' => SitePagesController::runScheduled(), 'legal' => $legal->activateScheduled()]));
})->purpose('Publica las páginas y versiones legales programadas cuando llega su hora');
Schedule::command('escudo:web-scheduled')->everyMinute()->withoutOverlapping()->runInBackground()->name('escudo:web-scheduled');

/*
| RN-WEB-48: los referidos siguen a la suscripción de su cuenta (cliente al pagar; cancelado si todas terminaron). Cada cambio
| de SUS ya lo sincroniza; esta revisión cada hora recoge lo que cambió por la renovación automática.
| Uso: php artisan escudo:web-referrals
*/
Artisan::command('escudo:web-referrals', function () {
    $this->line('Referidos actualizados: '.ReferralLifecycle::syncAll());
})->purpose('Pasa los referidos a cliente o cancelado según la suscripción de su cuenta');
Schedule::command('escudo:web-referrals')->hourly()->withoutOverlapping()->name('escudo:web-referrals');

/*
| M-WEB §10: correos «Reclamo por vencer» (responsable y dueños, `complaint_warning_days` hábiles antes) y «Reclamo vencido
| sin respuesta» (dueños). Cada aviso queda en el historial de la hoja y no se repite para el mismo plazo.
*/
Artisan::command('escudo:web-complaint-reminders', function (ComplaintsService $complaints) {
    $this->info('Avisos de plazo enviados: '.$complaints->sendDeadlineReminders());

    return 0;
})->purpose('Avisa por correo los reclamos por vencer y vencidos sin respuesta');

Schedule::command('escudo:web-complaint-reminders')->dailyAt('08:00')->timezone('America/Lima')->withoutOverlapping()->runInBackground()->name('escudo:web-complaint-reminders');

Schedule::command('escudo:web-retention')->dailyAt('03:10')->timezone('America/Lima')->withoutOverlapping()->runInBackground()->name('escudo:web-retention');

/*
| docs/10 §9: borrado al vencer la conservación de lo que no tiene obligación legal de conservarse: particiones mensuales de
| métricas del sitio y mensajes del chatbot (se crean por adelantado y se descartan completas), conversaciones del chatbot,
| Core Web Vitals, consentimientos de cookies (cuando web.cookie_consent_validity tenga un valor) y claves Idempotency-Key
| vencidas. Los registros SST, la historia clínica y la bitácora no se borran aquí (su purga necesita aprobación).
| Queda en la bitácora qué se borró. Uso: php artisan escudo:retention
*/
Artisan::command('escudo:retention', function (RetentionPurge $purge) {
    $this->line(json_encode($purge->run(), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
})->purpose('Borra los datos sin obligación de conservarse cuando vence su plazo');

Schedule::command('escudo:retention')->dailyAt('03:20')->timezone('America/Lima')->withoutOverlapping()->runInBackground()->name('escudo:retention');

/*
| docs/04 §6 y docs/10 §9: conservación de los archivos de los registros obligatorios. Calcula hasta cuándo se conserva
| cada archivo de un documento publicado (plazo de su categoría) y borra el que venció, solo si ese plazo está confirmado
| por el especialista; con un plazo «a confirmar» lo conserva. Deja una línea en la bitácora de cada empresa.
| Uso: php artisan escudo:files-retention [--dry-run]
*/
Artisan::command('escudo:files-retention {--dry-run : solo cuenta, no cambia nada} {--company= : solo esta empresa}', function (FileRetention $retention) {
    $this->line(json_encode($retention->run((bool) $this->option('dry-run'), $this->option('company') ?: null), JSON_UNESCAPED_UNICODE));
})->purpose('Calcula hasta cuándo se conservan los archivos de los registros obligatorios y borra los vencidos con plazo confirmado');

Schedule::command('escudo:files-retention')->dailyAt('03:30')->timezone('America/Lima')->withoutOverlapping()->runInBackground()->name('escudo:files-retention');

/*
| docs/10 §3: rotación de la llave de campos. Muestra qué columnas tienen datos cifrados y cuántos no están con la llave
| actual (FIELD_KEY), y los re-cifra por la cola (un trabajo por columna). Para rotar: la llave actual pasa a
| FIELD_PREVIOUS_KEYS, se pone una nueva en FIELD_KEY, se reinicia y se corre esto; cuando todo queda en 0 pendientes,
| la anterior se quita. Uso: php artisan escudo:fields-reencrypt [--dry-run] [--sync]
*/
Artisan::command('escudo:fields-reencrypt {--dry-run : solo muestra lo pendiente} {--sync : sin la cola, aquí mismo}', function (FieldReencrypt $reencrypt) {
    if (! FieldCipher::configured()) {
        $this->warn('Falta FIELD_KEY: los campos se siguen cifrando con APP_KEY. Ver deploy/DESPLIEGUE.md («Llave de los campos cifrados»).');
    }
    $cols = $reencrypt->scan();
    $this->table(['Tabla', 'Columna', 'Cifrados', 'Pendientes'], array_map(fn ($c) => [$c['table'], $c['column'], $c['encrypted'], $c['pending']], $cols));
    $todo = array_filter($cols, fn ($c) => $c['pending'] > 0);
    $this->line('PENDIENTES '.array_sum(array_column($cols, 'pending')));
    if ($this->option('dry-run') || ! FieldCipher::configured() || ! $todo) {
        return;
    }
    foreach ($todo as $c) {
        if ($this->option('sync')) {
            $r = $reencrypt->column($c['table'], $c['column'], $c['company']);
            $this->line("{$c['table']}.{$c['column']}: ".json_encode($r));
        } else {
            ReencryptColumnJob::dispatch($c['table'], $c['column'], $c['company']);
        }
    }
    if (! $this->option('sync')) {
        $this->info(count($todo).' columnas enviadas a la cola. Vuelve a correr con --dry-run para ver cuántas quedan.');
    }
})->purpose('Re-cifra los campos sensibles con la llave de campos actual (rotación)');

/*
| M-AUD RN-AUD-06: archiva cifrados los meses de la bitácora que pasaron audit_retention_years (por empresa) en el disco de
| copias y, si está configurado, en el almacenamiento externo. No borra registros: la purga necesita aprobación.
| Uso: php artisan escudo:audit-archive [--before=AAAA-MM-01]
*/
Artisan::command('escudo:audit-archive {--before=}', function (AuditArchive $archive) {
    $n = $archive->run($this->option('before') ?: null);
    $this->info("Meses de bitácora archivados: {$n}");
})->purpose('Archiva cifrada la bitácora que pasó su plazo de retención');

Schedule::command('escudo:audit-archive')->monthlyOn(2, '03:30')->timezone('America/Lima')->withoutOverlapping()->runInBackground()->name('escudo:audit-archive');

/*
| M-CON RN-CON-05: ¿el dominio propio está verificado? Lo usa ./deploy/escudo.sh domain <dominio> antes de publicarlo.
| Uso: php artisan escudo:con-domain sst.miconsultora.pe   (sale con error si no está verificado)
*/
Artisan::command('escudo:con-domain {domain}', function () {
    $d = strtolower(trim((string) $this->argument('domain')));
    $w = DB::connection('platform')->selectOne('select brand_name, domain_verified_at from white_label_settings where custom_domain = ? and deleted_at is null', [$d]);
    if (! $w) {
        $this->error("Ninguna consultora registró el dominio {$d}.");

        return 1;
    }
    if (! $w->domain_verified_at) {
        $this->error("El dominio {$d} ({$w->brand_name}) aún no está verificado por DNS.");

        return 1;
    }
    $this->info("Verificado: {$d} · {$w->brand_name}");

    return 0;
})->purpose('Comprueba que el dominio propio de una consultora esté verificado');

/*
| Vigilante del servidor (cada hora): si falta la copia de seguridad de alguna base (más de 26 h), la hace y avisa; si el
| disco pasa el 85 %, avisa. Uso: php artisan escudo:watch
*/
Artisan::command('escudo:watch', function (SystemWatch $watch) {
    $r = $watch->run();
    $this->info("Copia: {$r['backup']} · Disco usado: {$r['disk_used_pct']} %");
})->purpose('Vigila que la copia de seguridad se haga y que el disco no se llene');

Schedule::command('escudo:watch')->hourlyAt(17)->withoutOverlapping(120)->runInBackground()->name('escudo:watch');

/*
| M-CON: dominios propios verificados por DNS con marca activa, uno por línea (los usa ./deploy/escudo.sh domains-sync).
*/
Artisan::command('escudo:con-domains', function () {
    foreach (DB::connection('platform')->select("select custom_domain from white_label_settings where custom_domain is not null and domain_verified_at is not null
                                                  and status = 'active' and deleted_at is null order by custom_domain") as $r) {
        $this->line($r->custom_domain);
    }
})->purpose('Lista los dominios propios de consultoras listos para publicar');

/*
| docs/03 §7: borra el caché de módulos por plan de todas las empresas (lo corre «escudo.sh update» tras las migraciones,
| por si una migración cambió feature_flags directo en la base).
*/
Artisan::command('escudo:flags-forget', function () {
    FeatureFlags::forgetAll();
    $this->info('Caché de módulos por plan borrado.');
})->purpose('Borra el caché de módulos por plan (feature flags) de todas las empresas');

/*
| docs/09 §1: aplica la política CORS de subida directa (PUT con URL firmada) al bucket S3/Backblaze B2 configurado.
| Uso: php artisan escudo:b2-cors --dry-run    (muestra el JSON sin llamar a B2)
|      php artisan escudo:b2-cors              (aplica al disco s3; --disk=medical para el bucket médico)
*/
Artisan::command('escudo:b2-cors {--disk=s3} {--origin=*} {--dry-run}', function () {
    try {
        $res = B2Cors::apply((string) $this->option('disk'), (array) $this->option('origin'), (bool) $this->option('dry-run'));
    } catch (Throwable $e) {
        $this->error($e->getMessage());

        return 1;
    }
    $prefix = $this->option('dry-run') ? '[simulación] ' : '';
    $this->info("{$prefix}Reglas CORS para el bucket {$res['bucket']}:");
    $this->line(json_encode(['CORSRules' => $res['rules']], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

    return 0;
})->purpose('Aplica o muestra las reglas CORS del bucket S3/Backblaze B2 para subida directa desde el navegador');

/*
| En producción las tareas se reparten: las que leen las bases completas o escriben copias corren en el programa «copias», que tiene sus
| llaves; el resto, en el programador. En desarrollo (ESCUDO_PROGRAM vacío) las corre todas el mismo.
*/
if (config('escudo.program') !== '') {
    $copies = ['escudo:copias-latido', 'escudo:backup', 'escudo:backup-catchup', 'escudo:backup:restore-test', 'escudo:audit-archive', 'escudo:watch'];
    foreach (Schedule::events() as $event) {
        $event->when(in_array($event->description, $copies, true) === (config('escudo.program') === 'copias'));
    }
}
