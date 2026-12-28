<?php

// Parámetros propios de EscudoSST. Los valores marcados «a confirmar» deben
// pasar a la tabla de parámetros cuando seguridad los defina (RN-USR-06).

return [
    // docs/10: verificar la contraseña nueva contra listas de contraseñas filtradas (en pruebas se apaga para no salir a internet).
    'password_breach_check' => (bool) env('PASSWORD_BREACH_CHECK', true),

    'auth' => [
        // Intentos fallidos seguidos antes del bloqueo temporal (a confirmar).
        'max_failed_logins' => (int) env('AUTH_MAX_FAILED_LOGINS', 5),
        // Minutos de bloqueo (a confirmar).
        'lock_minutes' => (int) env('AUTH_LOCK_MINUTES', 15),
        // Vigencia del token de sesión en minutos (a confirmar).
        'token_ttl_minutes' => (int) env('AUTH_TOKEN_TTL_MINUTES', 720),
        // Minutos sin usar la sesión antes de cerrarla sola (inactividad). 0 = sin cierre por inactividad (a confirmar).
        'idle_minutes' => (int) env('AUTH_IDLE_MINUTES', 30),
        // docs/10 §5: inactividad más corta para el médico ocupacional y el personal de salud. 0 = igual que el resto (a confirmar).
        'idle_minutes_medical' => (int) env('AUTH_IDLE_MINUTES_MEDICAL', 15),
        // docs/10 §5: cada bloqueo nuevo sin un ingreso correcto entre medio dura el doble (tope en minutos).
        'lock_max_minutes' => (int) env('AUTH_LOCK_MAX_MINUTES', 60),
        // docs/10 §5: intentos de ingreso por minuto desde una misma IP, sea cual sea el correo (a confirmar).
        'login_per_ip_minute' => (int) env('AUTH_LOGIN_PER_IP_MINUTE', 30),
        // RN-USR-05 (docs/modulos/M-USR.md): roles con MFA obligatorio. Se suman a roles.requires_mfa
        // de la base, que hoy no incluye a sst_manager (docs/08-api.md lo omite). Decisión: más estricto.
        'mfa_required_roles' => [
            'platform_owner', 'platform_support', 'account_admin', 'consultant',
            'occupational_doctor', 'health_staff', 'sst_manager',
        ],
    ],

    // App del trabajador (docs/07 §5.2, docs/10 §5): DNI + código de activación de un solo uso, luego PIN en su equipo.
    'worker_app' => [
        // Horas de vigencia del código y del enlace de activación.
        'activation_hours' => (int) env('WORKER_APP_ACTIVATION_HOURS', 72),
        // PIN equivocados seguidos antes del bloqueo temporal, y minutos de bloqueo.
        'pin_max_attempts' => (int) env('WORKER_APP_PIN_MAX_ATTEMPTS', 5),
        'pin_lock_minutes' => (int) env('WORKER_APP_PIN_LOCK_MINUTES', 15),
    ],

    'subscriptions' => [
        // Duración de la prueba gratuita en días (docs/03 §9: «parámetro, por definir»).
        'trial_days' => (int) env('SUBSCRIPTION_TRIAL_DAYS', 14),
        // Vigencia del enlace de invitación del administrador de cuenta, en horas (a confirmar).
        'invitation_ttl_hours' => (int) env('INVITATION_TTL_HOURS', 72),
        // Días de gracia con «Pago pendiente» tras vencer el periodo; luego solo lectura (docs/03 §8: parámetro).
        'grace_days' => (int) env('SUBSCRIPTION_GRACE_DAYS', 3),
        // Días antes del vencimiento en que se avisa (0 = el mismo día). Pedido del equipo: 5, 3 y 0.
        'reminder_days' => [5, 3, 0],
        // Hora del proceso diario (America/Lima).
        'daily_at' => env('SUBSCRIPTION_DAILY_AT', '07:00'),
    ],

    // Dirección del frontend para armar enlaces en los correos.
    'frontend_url' => env('FRONTEND_URL', 'http://localhost:3000'),
    // RN-CAP-07: clave para calcular el código del QR de los certificados (si falta, se usa APP_KEY). No cambiarla: los QR impresos dejarían de servir.
    'certificate_verify_key' => env('CERTIFICATE_VERIFY_KEY'),

    // Datos clínicos (EMO) en la base médica (docs/10 §5): llave de aplicación propia, distinta de APP_KEY y de las de respaldo
    // («base64:...» de 32 bytes). Los archivos médicos van a su propio disco (bucket médico separado en producción).
    // M-NOT RN-NOT-07: secreto compartido con el proveedor de correo para informar rebotes (vacío = no se aceptan).
    'mail_webhook_secret' => env('MAIL_WEBHOOK_SECRET', ''),
    // Formularios públicos contra robots (WEB/Services/FormShield): tiempo mínimo de llenado, captcha opcional de
    // Cloudflare Turnstile (gratis; vacío = sin captcha) y tope de avisos al equipo por formulario y hora.
    'form_shield' => [
        'require_timing' => (bool) env('FORM_SHIELD_REQUIRE_TIMING', env('APP_ENV') !== 'testing'),
        'min_ms' => (int) env('FORM_SHIELD_MIN_MS', 2500),
        'turnstile_site_key' => env('TURNSTILE_SITE_KEY', ''),
        'turnstile_secret' => env('TURNSTILE_SECRET_KEY', ''),
        'team_alerts_per_hour' => (int) env('FORM_SHIELD_TEAM_ALERTS_PER_HOUR', 20),
    ],
    // M-API: vigencia del token OAuth2 «client credentials» (minutos).
    'api_token_minutes' => (int) env('API_TOKEN_MINUTES', 60),
    // M-FIR: minutos que vale el código de firma (OTP) enviado por correo.
    'fir_otp_minutes' => (int) env('FIR_OTP_MINUTES', 10),
    // Vigilante: avisa cuando el disco del servidor pasa este porcentaje.
    'disk_alert_pct' => (int) env('DISK_ALERT_PCT', 85),
    // M-IAA: proveedor de IA opcional. Vacío = solo la biblioteca y reglas de EscudoSST (sin costo). «anthropic» + llave = se usa
    // cuando la biblioteca no tiene el tema. La llave va solo en deploy/backend.env del servidor.
    'ai' => [
        'provider' => env('AI_PROVIDER', ''),
        'api_key' => env('AI_API_KEY', ''),
        'model' => env('AI_MODEL', 'claude-opus-5-5'),
    ],

    'medical' => [
        'field_key' => env('MEDICAL_FIELD_KEY'),
        'files_disk' => env('MEDICAL_FILES_DISK', 'local'),
        'reauth_minutes' => (int) env('MEDICAL_REAUTH_MINUTES', 15),
    ],

    // Antivirus de los archivos subidos (docs/10 §6, docs/15 §2.2 contenedor «clamav»). Sin CLAMAV_HOST no se revisa
    // (servidor sin el contenedor). Con él, todo archivo que llega a la API pasa por clamd antes de guardarse; si clamd no
    // responde, la subida se rechaza («no pudimos revisar el archivo») en vez de guardar algo sin revisar.
    'antivirus' => [
        'host' => env('CLAMAV_HOST', ''),
        'port' => (int) env('CLAMAV_PORT', 3310),
        'timeout' => (int) env('CLAMAV_TIMEOUT', 30),
    ],

    // Qué programa es este contenedor (compose.prod.yml): api, worker, programador, copias o mantenimiento. Cada uno recibe solo sus
    // claves (deploy/claves-por-programa.conf). Vacío = desarrollo: un solo programa hace todo.
    'program' => env('ESCUDO_PROGRAM', ''),

    // Copias de seguridad lógicas cifradas (docs/15 §9). Las llaves y la contraseña viven solo en backend/.env.
    // docs/10 §2 y §3: llave propia de los campos cifrados de la base principal (AES-256-GCM), distinta de APP_KEY.
    // Rotación: la anterior va a FIELD_PREVIOUS_KEYS (coma) y «php artisan escudo:fields-reencrypt» re-cifra por la cola.
    // docs/03 §7: modo de cada módulo por empresa en el caché compartido (Redis). Se borra al cambiar la suscripción;
    // además vence a los N segundos (red de seguridad). 0 = sin caché (pruebas automáticas).
    'flags' => [
        'cache_seconds' => (int) env('FLAGS_CACHE_SECONDS', 300),
    ],

    'fields' => [
        'key' => env('FIELD_KEY', ''),
        'previous_keys' => env('FIELD_PREVIOUS_KEYS', ''),
    ],

    'backups' => [
        'disk' => env('BACKUP_DISK', 'backups'),
        'retention_days' => (int) env('BACKUP_RETENTION_DAYS', 30),
        'daily_at' => env('BACKUP_DAILY_AT', '02:30'),
        // Si la última copia buena es más vieja que esto, se avisa en la campana (copia atrasada).
        'max_age_hours' => (int) env('BACKUP_MAX_AGE_HOURS', 26),
        'timeout_seconds' => (int) env('BACKUP_TIMEOUT_SECONDS', 1800),
        'db_username' => env('DB_BACKUP_USERNAME', 'escudo_backup'),
        'db_password' => env('DB_BACKUP_PASSWORD', ''),
        // La base médica tiene su propio usuario de copias. Sin él se usa el de la principal (desarrollo).
        'medical_db_username' => env('DB_MEDICAL_BACKUP_USERNAME') ?: env('DB_BACKUP_USERNAME', 'escudo_backup'),
        'medical_db_password' => env('DB_MEDICAL_BACKUP_PASSWORD') ?: env('DB_BACKUP_PASSWORD', ''),
        'key' => env('BACKUP_KEY'),
        'medical_key' => env('BACKUP_MEDICAL_KEY'),
        // Copia externa (fuera del servidor) en un almacenamiento compatible con S3 (Backblaze B2 u otro). Vacío = no se sube.
        'remote' => [
            'endpoint' => env('BACKUP_S3_ENDPOINT', ''),
            'bucket' => env('BACKUP_S3_BUCKET', ''),
            'key' => env('BACKUP_S3_KEY', ''),
            'secret' => env('BACKUP_S3_SECRET', ''),
            'region' => env('BACKUP_S3_REGION', ''),
            'retention_days' => (int) env('BACKUP_REMOTE_RETENTION_DAYS', 30),
        ],
        // Prueba de restauración (docs/15 §9): la última copia buena se restaura en una base temporal del mismo servidor
        // (o de BACKUP_RESTORE_DB_HOST si se indica un servidor aislado), se revisa y se borra. Necesita un usuario que
        // pueda crear bases (CREATEDB); no hace falta que sea superusuario. En producción: escudo_restore, uno en cada base.
        'restore' => [
            'host' => env('BACKUP_RESTORE_DB_HOST', ''),
            'port' => env('BACKUP_RESTORE_DB_PORT', ''),
            'username' => env('BACKUP_RESTORE_DB_USERNAME') ?: 'escudo_restore',
            'password' => (string) env('BACKUP_RESTORE_DB_PASSWORD', ''),
            'medical_username' => env('BACKUP_RESTORE_MEDICAL_DB_USERNAME') ?: (env('BACKUP_RESTORE_DB_USERNAME') ?: 'escudo_restore'),
            'medical_password' => env('BACKUP_RESTORE_MEDICAL_DB_PASSWORD') ?: (string) env('BACKUP_RESTORE_DB_PASSWORD', ''),
            // Semanal: día (0 = domingo … 6 = sábado) y hora de Lima. Ajustable.
            'weekly_day' => (int) env('BACKUP_RESTORE_TEST_DAY', 0),
            'weekly_at' => env('BACKUP_RESTORE_TEST_AT', '04:00'),
            // Si la última prueba buena es más vieja que esto, el panel la marca «vencida» (ciclo vigente).
            'max_age_days' => (int) env('BACKUP_RESTORE_MAX_AGE_DAYS', 8),
        ],
    ],

    // Disco donde se guardan los archivos subidos por las empresas (evidencias, fotos, planos, documentos).
    'files_disk' => env('FILES_DISK', env('FILESYSTEM_DISK', 'local')),

    // Disco donde se guardan el logo y el favicon del sitio (local en desarrollo; B2 en producción).
    'site_assets_disk' => env('SITE_ASSETS_DISK', 'local'),

    // Producción: las llamadas de la red interna de Docker (servidor de Next) no cuentan para el límite anti-abuso.
    'throttle_trust_internal' => (bool) env('THROTTLE_TRUST_INTERNAL', false),

    // Google Calendar para la agenda de demos (RN-WEB-74). Credenciales OAuth de Google Cloud (tipo «Aplicación web»).
    // La dirección de retorno debe estar autorizada en Google: <APP_URL>/api/v1/public/demo/google/callback
    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect_uri' => env('GOOGLE_REDIRECT_URI', rtrim((string) env('APP_URL', 'http://localhost:8000'), '/').'/api/v1/public/demo/google/callback'),
        // Reseñas de Google (SCR-WEB-81): llave de la API de Places, solo en el archivo de secretos del servidor.
        'places_api_key' => env('GOOGLE_PLACES_API_KEY'),
    ],
    // Aula virtual (docs/09 §10, AUL-T01): proveedor de video de las lecciones nuevas (hoy solo Vimeo).
    // docs/01 §1.4: motor de PDF (App\Core\Contracts\PdfRenderer). gotenberg = servicio «pdf» aislado y sin internet
    // (compose.prod.yml); dompdf = dentro de la API (desarrollo y pruebas). Si el servicio no responde, sale con dompdf.
    'pdf' => [
        'driver' => env('PDF_DRIVER', 'dompdf'),
        'url' => env('PDF_URL', 'http://pdf:3000'),
        'timeout' => (int) env('PDF_TIMEOUT', 60),
    ],

    'aul' => ['video_provider' => env('AUL_VIDEO_PROVIDER', 'vimeo')],

    // App\Core\Support\SafeHttp: en producción una dirección que no resuelve se rechaza. Solo las pruebas (dominios
    // .test sin DNS) lo permiten; las IP internas se rechazan siempre.
    'safe_http_allow_unresolved' => (bool) env('SAFE_HTTP_ALLOW_UNRESOLVED', false),
];
