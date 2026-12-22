<?php

namespace App\Core\Support;

use Illuminate\Support\Facades\DB;

/**
 * Proveedores externos (tabla platform_providers). Un proveedor está «en vivo» cuando tiene proveedor elegido, claves,
 * los datos obligatorios y modo «live»; si no, el módulo que lo usa trabaja en modo de prueba (simula y lo dice en pantalla).
 * Todo se configura desde Panel › Proveedores y claves: nadie tiene que tocar el código ni el servidor para conectarlos.
 */
final class Providers
{
    /** Qué se configura de cada uno: [nombre, proveedores posibles, campos visibles, campos secretos, para qué sirve, qué pasa en modo de prueba]. */
    public const CATALOG = [
        'ai' => ['Asistente IA (opcional)', ['anthropic' => 'Anthropic (Claude)'], ['model' => 'Modelo'], ['api_key' => 'Clave de la API'],
            'Cuando la biblioteca del asistente no tiene el tema, pide sugerencias a la IA. Antes oculta nombres, DNI, teléfonos y correos; nunca envía datos de salud. El uso lo paga Intelectalab (límite mensual por empresa).',
            'El asistente responde solo con la biblioteca y las reglas de EscudoSST, sin costo.'],
        'payments' => ['Pagos en línea', ['culqi' => 'Culqi', 'niubiz' => 'Niubiz', 'izipay' => 'Izipay', 'mercadopago' => 'Mercado Pago', 'other' => 'Otro'],
            ['public_key' => 'Clave pública', 'merchant_id' => 'Código de comercio'], ['secret_key' => 'Clave secreta', 'webhook_secret' => 'Secreto del webhook'],
            'Venta de cursos (VTA) y, más adelante, pago de la suscripción con tarjeta.',
            'Los pedidos se pagan con «Simular pago aprobado» o con pago manual (número de operación): no se cobra nada en línea.'],
        'einvoice' => ['Facturación electrónica (OSE)', ['nubefact' => 'Nubefact', 'efact' => 'Efact', 'other' => 'Otro'], ['ruc' => 'RUC emisor', 'series_invoice' => 'Serie de factura', 'series_receipt' => 'Serie de boleta', 'api_url' => 'Dirección de la API (la da el OSE)'],
            ['token' => 'Token o clave del OSE'],
            'Emitir facturas y boletas válidas ante SUNAT por suscripciones y cursos.',
            'Los comprobantes quedan «de prueba» (no válidos ante SUNAT) para revisar montos y datos.'],
        'whatsapp' => ['WhatsApp', ['meta' => 'API Cloud de Meta', 'twilio' => 'Twilio', 'bsp_peru' => 'Proveedor (BSP) en Perú', 'other' => 'Otro'],
            ['phone' => 'Número que envía', 'phone_id' => 'ID del número de teléfono', 'waba_id' => 'ID de la cuenta de WhatsApp Business', 'template_lang' => 'Idioma de las plantillas',
                'template_alert' => 'Plantilla: alerta', 'template_digest' => 'Plantilla: resumen diario', 'template_vote' => 'Plantilla: enlace de votación', 'template_report' => 'Plantilla: respuesta a un reporte',
                'template_otp' => 'Plantilla: código de firma', 'template_recommendation' => 'Plantilla: recomendación de curso', 'template_invitation' => 'Plantilla: invitación a la empresa', 'template_test' => 'Plantilla: prueba', 'verify_token' => 'Token de verificación del webhook'],
            ['token' => 'Token de acceso', 'app_secret' => 'Clave secreta de la app (firma del webhook)'],
            'Avisos por WhatsApp (alertas críticas, resumen diario, enlaces de votación y respuesta a reportes) a quienes lo aceptaron, y reportes de actos y condiciones por chat desde el QR.',
            'No se envía nada por WhatsApp: los avisos llegan a la campana de la app y por correo.'],
        'esign' => ['Firma digital certificada', ['llama_pe' => 'Llama.pe', 'reniec' => 'RENIEC (DNIe)', 'other' => 'Otro'], ['account' => 'Cuenta', 'api_url' => 'Dirección de la API'], ['api_key' => 'Clave de la API'],
            'Firma con certificado digital (además de la firma electrónica simple que ya trae EscudoSST).',
            'Se usa la firma electrónica simple con evidencia (contraseña o firma asistida).'],
        'google' => ['Google (agenda de demos y reseñas)', ['google' => 'Google Cloud'], ['client_id' => 'ID de cliente OAuth'],
            ['client_secret' => 'Secreto del cliente OAuth', 'places_api_key' => 'Llave de la API de Places (reseñas)'],
            'Conecta Google Calendar para la agenda de demos (con enlace de Meet) y trae las reseñas de Google del negocio al sitio.',
            'Se usan las variables GOOGLE_* del servidor si existen; si no, la agenda funciona sin calendario externo y no se traen reseñas.'],
        'microsoft' => ['Microsoft 365 / Teams (agenda de demos)', ['microsoft' => 'Microsoft Entra ID (Azure)'],
            ['tenant_id' => 'ID de inquilino (Tenant ID)', 'client_id' => 'ID de aplicación (Client ID)'],
            ['client_secret' => 'Secreto de cliente (Client Secret)'],
            'Permite a cada asesor conectar su calendario de Microsoft 365 / Outlook y generar automáticamente el enlace de Microsoft Teams al confirmar una demo.',
            'Apagado por defecto: las demos por Teams siguen funcionando pegando el enlace manualmente al confirmar la reunión.'],
        'email' => ['Correo saliente (SMTP)', ['elastic_email' => 'Elastic Email', 'smtp' => 'Otro servidor SMTP'],
            ['host' => 'Servidor SMTP', 'port' => 'Puerto', 'username' => 'Usuario', 'from_address' => 'Correo remitente', 'from_name' => 'Nombre del remitente'],
            ['password' => 'Contraseña SMTP (de la credencial SMTP, no la API key)'],
            'Envía los correos del sistema (avisos, recuperación de clave, boletín y respuestas del sitio) por este servidor.',
            'Se usa la configuración de correo del servidor (MAIL_*).'],
        'backups' => ['Copias de seguridad externas', ['b2' => 'Backblaze B2', 's3' => 'Amazon S3', 'other' => 'Otro compatible con S3 (MinIO, Wasabi, DigitalOcean Spaces…)'],
            ['endpoint' => 'Dirección (endpoint)', 'bucket' => 'Bucket', 'region' => 'Región', 'retention_days' => 'Días que se guardan'],
            ['key_id' => 'ID de la clave (Key ID)', 'secret' => 'Clave secreta (Application key)'],
            'Sube cada copia de seguridad (ya cifrada) a un almacenamiento fuera del servidor y borra las que pasan los días indicados.',
            'Se usan las variables BACKUP_S3_* del servidor si existen; si no, las copias solo quedan en el servidor.'],
        'captcha' => ['Captcha (Cloudflare Turnstile)', ['turnstile' => 'Cloudflare Turnstile (gratuito)'], ['site_key' => 'Clave del sitio (Site Key)'],
            ['secret_key' => 'Clave secreta (Secret Key)'],
            'Comprueba que quien envía un formulario sin sesión es una persona: activación de la app del trabajador, carrito y pago de cursos, y formularios del sitio (demo, contacto, reclamos). Casi siempre es invisible.',
            'Sin captcha: siguen los demás controles (límite de intentos, campo trampa y tiempo mínimo de llenado).'],
        'antivirus' => ['Antivirus de archivos (ClamAV)', ['clamav' => 'ClamAV (gratuito, en el mismo servidor)'], [], [],
            'Revisa cada archivo que se sube (fotos, PDF, Excel, evidencias) antes de guardarlo; si tiene virus, lo rechaza y avisa.',
            'Apagado: los archivos se revisan por tipo real, tamaño y re-codificación de imágenes, pero no con antivirus.'],
    ];

    /**
     * Detalles de cada uno para el panel: datos obligatorios para «en vivo», claves opcionales, nombre de los modos, ayudas por
     * campo, dirección de webhook para copiar, dato que pide la prueba y las preguntas para el equipo. «pending» = el proveedor
     * aún no está decidido ni integrado: se guardan los datos, pero sigue en modo de prueba hasta integrarlo.
     */
    public const META = [
        'ai' => [
            'required' => [],
            'modes' => ['test' => 'Apagada (solo biblioteca)', 'live' => 'Encendida'],
            'hints' => ['model' => 'Vacío = claude-opus-5-5. La clave se crea en platform.claude.com › API keys.'],
            'test_label' => 'Probar conexión (hace una consulta muy corta)',
            'setup_steps' => [
                'Ingresa a console.anthropic.com y crea una clave en «API keys».',
                'Pega la clave aquí y elige el modelo (puedes dejarlo vacío para usar el predeterminado).',
                'Haz clic en «Probar conexión», luego cambia el modo a «Encendida» y guarda.',
            ],
        ],
        'payments' => [
            'required' => [],
            'optional_secrets' => ['webhook_secret'],
            'webhook' => '/api/v1/webhooks/payments/platform',
            'webhook_note' => 'Dirección que pedirá la pasarela para avisar los pagos. La recepción se activa cuando se integre la pasarela elegida.',
            'pending' => true,
            'questions' => [
                '¿Qué pasarela usarán: Culqi, Niubiz, Izipay o Mercado Pago?',
                '¿Una sola cuenta de EscudoSST (suscripciones y cursos) o cada empresa que vende cursos conecta la suya (docs/09 §12 dice que el dinero va a la empresa)?',
                '¿Se cobrará Yape a través de esa pasarela?',
                'Datos que hacen falta: clave pública, clave secreta, código de comercio, secreto del webhook y claves del entorno de pruebas (sandbox).',
            ],
        ],
        'einvoice' => [
            'required' => ['ruc', 'series_invoice', 'api_url'],
            'modes' => ['test' => 'Apagado (modo manual, no envía a SUNAT)', 'live' => 'Activo (envía comprobantes a SUNAT)'],
            'hints' => [
                'ruc' => 'Tu RUC emisor de 11 dígitos (ej. 20XXXXXXXXX).',
                'series_invoice' => 'Serie electrónica de facturas configurada en tu OSE, por ejemplo F001.',
                'series_receipt' => 'Serie electrónica de boletas configurada en tu OSE, por ejemplo B001 (opcional).',
                'api_url' => 'En Nubefact › API (Integración): copia la «Ruta» que empieza con https://api.nubefact.com/api/v1/…',
                'token' => 'En Nubefact › API (Integración): copia tu «Token» secreto.',
            ],
            'test_label' => 'Verificar configuración',
            'notice' => 'La integración automática ya está programada para Nubefact y permanece apagada por defecto (modo manual). Las facturas de suscripción no se enviarán a SUNAT hasta que pegues tus credenciales y cambies el modo a «Activo».',
            'setup_steps' => [
                'Crea tu cuenta de empresa en Nubefact (puedes empezar en su entorno demo/pruebas antes de pasar a producción) y habilita tu RUC y series (ej. F001 y B001).',
                'En el panel de Nubefact, abre el menú «API (Integración)» y copia dos datos: la «Ruta» (URL) y el «Token».',
                'Selecciona «Nubefact» como proveedor, pega tu RUC, serie de factura (F001), serie de boleta (B001), la Ruta y el Token.',
                'Guarda en modo «Apagado» primero y haz clic en «Verificar configuración» para comprobar formato y conexión.',
                'Cuando estés lista para emitir a SUNAT, cambia el modo a «Activo» y guarda. Desde ese momento podrás emitir y anular facturas desde Facturación.',
            ],
        ],
        'whatsapp' => [
            'required' => ['phone_id', 'template_alert'],
            // La clave de la app solo hace falta para recibir reportes por chat; los avisos salen sin ella.
            'optional_secrets' => ['app_secret'],
            'hints' => [
                'phone' => 'Formato internacional, por ejemplo +51 987 654 321.',
                'phone_id' => 'Meta › WhatsApp › Configuración de la API: «Identificador del número de teléfono».',
                'waba_id' => 'Meta › WhatsApp › Configuración de la API: «Identificador de la cuenta de WhatsApp Business».',
                'template_lang' => 'Código del idioma con que se aprobaron las plantillas, por ejemplo es, es_PE o es_MX.',
                'template_alert' => 'Obligatoria. Variables: {{1}} título, {{2}} detalle, {{3}} enlace.',
                'template_digest' => 'Opcional. Variables: {{1}} nombre, {{2}} cantidad de alertas, {{3}} enlace. Sin ella se usa la de alerta.',
                'template_vote' => 'Opcional. Variables: {{1}} elección, {{2}} enlace para votar. Sin ella se usa la de alerta.',
                'template_report' => 'Opcional. Variables: {{1}} código del reporte, {{2}} enlace. Sin ella se usa la de alerta.',
                'template_otp' => 'Opcional. Variable: {{1}} código de un solo uso para firmar. Sin ella el código va solo por correo.',
                'template_recommendation' => 'Opcional, de categoría marketing en Meta. Variables: {{1}} curso, {{2}} motivo, {{3}} enlace del curso, {{4}} enlace para darse de baja. Sin ella las recomendaciones de cursos no salen por WhatsApp (quedan en el portal y el correo).',
                'template_invitation' => 'Opcional. Variables: {{1}} empresa, {{2}} enlace para aceptar. Sin ella se usa la de alerta.',
                'template_test' => 'Para «Probar». Vacío = hello_world (la plantilla de ejemplo de Meta, en inglés).',
                'verify_token' => 'Una palabra que inventas y pegas también en Meta › Webhooks › Token de verificación.',
                'app_secret' => 'Meta › Configuración de la app › Básica › Clave secreta de la app. Sin ella no se aceptan mensajes entrantes.',
            ],
            'webhook' => '/api/v1/webhooks/whatsapp',
            'webhook_note' => 'Pégala en Meta › WhatsApp › Configuración › Webhook y suscríbete al campo «messages»: así llegan los reportes por chat desde el QR.',
            'test_input' => ['key' => 'to', 'label' => 'Número para la prueba', 'placeholder' => '+51 987 654 321',
                'hint' => 'Vacío: solo se verifica el número y el token. Con un número: se envía la plantilla de prueba.'],
            'notice' => 'Solo se usa la API oficial de WhatsApp Business (plantillas aprobadas por Meta y aceptación de cada persona). No se conectan apps que vinculan un teléfono con código QR: no son oficiales y Meta puede bloquear el número. El envío automático funciona hoy con la API Cloud de Meta; con Twilio u otro BSP falta integrarlo.',
            'questions' => [
                '¿Usarán la API Cloud de Meta directa o un BSP (docs/13 DA-02 recomienda un BSP con soporte local)? Con Meta ya funciona; con otro BSP hay que integrarlo.',
                '¿Qué número enviará los mensajes (uno solo para la plataforma, DA-14)?',
                'Nombres exactos de las plantillas aprobadas por Meta y su idioma.',
            ],
        ],
        'esign' => [
            'required' => [],
            'pending' => true,
            'questions' => [
                '¿Qué proveedor de firma digital acreditado por INDECOPI (IOFE) usarán?',
                '¿Firmará la empresa con un certificado propio o cada persona con su certificado (DNIe u otro)?',
                '¿Qué documentos deben llevar firma digital certificada (el resto sigue con firma electrónica simple)?',
                'Datos que hacen falta: cuenta, clave de la API, dirección de la API de pruebas y de producción y cómo se verifica una firma.',
            ],
        ],
        'google' => [
            'required' => ['client_id'],
            'optional_secrets' => ['places_api_key'],
            'modes' => ['test' => 'Desactivado (usa la configuración del servidor, si hay)', 'live' => 'Activo'],
            'hints' => [
                'client_id' => 'Google Cloud › APIs y servicios › Credenciales › ID de cliente OAuth (tipo «Aplicación web»). Termina en .apps.googleusercontent.com.',
                'client_secret' => 'En la misma credencial. La dirección de retorno autorizada se muestra abajo.',
                'places_api_key' => 'Opcional: Google Cloud › Credenciales › Clave de API con la API de Places habilitada. El ID del lugar se pone en Sitio web › Reseñas.',
            ],
            'webhook' => '/api/v1/public/demo/google/callback',
            'webhook_note' => 'Dirección de retorno: pégala en la credencial OAuth de Google, en «URI de redireccionamiento autorizados».',
            'setup_steps' => [
                'Entra a console.cloud.google.com, crea un proyecto y habilita «Google Calendar API» (y «Places API» si deseas traer reseñas).',
                'En «Pantalla de consentimiento OAuth», configura el nombre de tu app y agrega tu dominio.',
                'En «Credenciales › Crear credenciales › ID de cliente de OAuth», elige «Aplicación web» y pega la dirección de retorno mostrada abajo en «URI de redireccionamiento autorizados».',
                'Copia el «ID de cliente» y el «Secreto del cliente» aquí, cambia el modo a «Activo» y guarda.',
                'Por último, cada asesor de demos entra a «Sitio web › Agenda de demos › Anfitriones» y hace clic en «Conectar Google Calendar» con su propia cuenta.',
            ],
        ],
        'microsoft' => [
            'required' => ['client_id'],
            'modes' => ['test' => 'Apagado (enlace de Teams manual)', 'live' => 'Activo (calendario y Teams automáticos)'],
            'hints' => [
                'tenant_id' => 'Opcional: escribe «common» (por defecto, admite cuentas corporativas y personales) o el ID de directorio (Tenant ID) de tu organización en Microsoft Entra ID.',
                'client_id' => 'Microsoft Entra (portal.azure.com) › Registros de aplicaciones › Tu app › «ID de aplicación (cliente)».',
                'client_secret' => 'En tu app de Entra › Certificados y secretos › Nuevo secreto de cliente › copia el campo «Valor» (no el ID).',
            ],
            'webhook' => '/api/v1/public/demo/microsoft/callback',
            'webhook_note' => 'Dirección de retorno (Redirect URI): pégala en Microsoft Entra › Registros de aplicaciones › Autenticación › Web.',
            'test_label' => 'Verificar configuración',
            'notice' => 'Registrar la aplicación en Microsoft Entra (Azure) es gratuito. Para generar enlaces automáticos de Microsoft Teams se requiere que el anfitrión use una cuenta Microsoft 365 Empresa/Educación; con cuentas Outlook personales solo se sincroniza el calendario.',
            'setup_steps' => [
                'Ingresa gratis a portal.azure.com (o entra.microsoft.com) › «Registros de aplicaciones» › «Nuevo registro».',
                'Ponle un nombre (ej. «EscudoSST Agenda Demos»), elige «Cuentas en cualquier directorio organizativo y cuentas personales de Microsoft» y en «URI de redirección (Web)» pega la dirección de retorno de abajo.',
                'En «Permisos de API › Agregar un permiso › Microsoft Graph › Permisos delegados», agrega: Calendars.ReadWrite, OnlineMeetings.ReadWrite, offline_access, openid y email.',
                'En «Certificados y secretos › Nuevo secreto de cliente», crea un secreto y copia inmediatamente su «Valor».',
                'Copia aquí el «ID de aplicación (Client ID)», el «Valor» del secreto (y opcionalmente tu Tenant ID o deja «common»), cambia el modo a «Activo» y guarda.',
                'Finalmente, cada asesor va a «Sitio web › Agenda de demos › Anfitriones» y hace clic en «Conectar Microsoft 365 / Teams» para autorizar su propia cuenta.',
            ],
        ],
        'email' => [
            'required' => ['host', 'port', 'from_address'],
            'modes' => ['test' => 'Desactivado (usa la configuración del servidor)', 'live' => 'Activo'],
            'hints' => [
                'host' => 'El que muestra el panel del proveedor junto a la credencial SMTP. Elastic Email: smtp.elasticemail.com; si es una marca de Elastic Email con otro nombre, su propio servidor (por ejemplo smtp.srv-routing.com).',
                'port' => '2525 (o 587). Si el servidor lo ofrece, la conexión se cifra con TLS sola; con 465 se usa TLS directo.',
                'username' => 'El usuario de la credencial SMTP creada en el panel del proveedor (Settings › Manage SMTP, o Definições › Administrar SMTP).',
                'from_address' => 'Debe ser de un dominio verificado en el proveedor y permitido para la credencial, por ejemplo soporte@tudominio.com. Si no, el envío falla con «553 Envelope FROM … not allowed».',
                'password' => 'La contraseña de esa misma credencial SMTP. La API key no sirve aquí (da «Failed to authenticate»).',
            ],
            'webhook_note' => 'Para los avisos de rebote, queja y baja: en el panel del proveedor, Definições › Administrar webhooks › Crear webhook, método GET, pega esta dirección y marca solo Rebote/Error, Quejas y Subscripción cancelada. La lista de correos con aviso sale abajo.',
            'test_input' => ['key' => 'to', 'label' => 'Correo para la prueba', 'placeholder' => 'tu@correo.com',
                'hint' => 'Vacío: solo se comprueba que el servidor responde. Con un correo: se envía un mensaje de prueba.'],
        ],
        'backups' => [
            'required' => ['endpoint', 'bucket'],
            'modes' => ['test' => 'Desactivada (usa la configuración del servidor, si hay)', 'live' => 'Activa'],
            'hints' => [
                'endpoint' => 'Por ejemplo https://s3.us-west-004.backblazeb2.com (B2) o https://s3.amazonaws.com.',
                'bucket' => 'Privado y solo para copias.',
                'region' => 'Por ejemplo us-west-004. Vacío = us-east-1.',
                'retention_days' => 'Vacío = 30.',
            ],
            'test_label' => 'Probar conexión (sube y borra un archivo pequeño)',
        ],
        'captcha' => [
            'required' => ['site_key'],
            'modes' => ['test' => 'Apagado (sin captcha)', 'live' => 'Encendido'],
            'hints' => [
                'site_key' => 'Cloudflare › Turnstile › tu widget › «Site Key». Es pública: se muestra en las páginas.',
                'secret_key' => 'En el mismo widget, «Secret Key». Se guarda cifrada.',
            ],
            'test_label' => 'Verificar la clave secreta',
            'setup_steps' => [
                'Crea una cuenta gratuita en dash.cloudflare.com (no hace falta tener el dominio en Cloudflare).',
                'Entra a «Turnstile» › «Add widget». Nombre: EscudoSST. En «Hostnames» agrega escudosst.com. Modo: «Managed».',
                'Copia la «Site Key» y la «Secret Key» aquí.',
                'Haz clic en «Verificar la clave secreta», cambia el modo a «Encendido» y guarda.',
            ],
        ],
        'antivirus' => [
            'required' => [],
            'no_secrets' => true,
            'modes' => ['test' => 'Apagado', 'live' => 'Encendido'],
            'test_label' => 'Ver estado',
            'notice' => 'Usa entre 1,5 y 2 GB de memoria del servidor. Al encenderlo, el servidor lo levanta solo en los próximos 5 minutos y luego carga las firmas de virus (unos minutos más); mientras tanto los archivos se siguen guardando como hoy. Ya encendido, si el antivirus deja de responder, las subidas se detienen en vez de guardar algo sin revisar. Al apagarlo, el servidor lo detiene y libera la memoria.',
        ],
    ];

    /** @return array{code: string, provider: ?string, mode: string, settings: array, secrets: array, live: bool} */
    public static function get(string $code): array
    {
        $r = DB::connection('platform')->selectOne('select * from platform_providers where code = ?', [$code]);
        $secrets = [];
        if ($r?->secret_enc) {
            try {
                $secrets = json_decode(FieldCipher::decrypt($r->secret_enc), true) ?: [];
            } catch (\Throwable) {
                $secrets = [];
            }
        }
        $settings = json_decode($r?->settings ?? '{}', true) ?: [];

        return ['code' => $code, 'provider' => $r?->provider, 'mode' => $r?->mode ?? 'test', 'settings' => $settings,
            'secrets' => $secrets, 'live' => (bool) (self::complete($code, $r?->provider, $settings, $secrets) && ($r?->mode === 'live'))];
    }

    /** ¿Tiene proveedor, todas las claves y los datos obligatorios? */
    public static function complete(string $code, ?string $provider, array $settings, array $secrets): bool
    {
        $needed = array_diff(array_keys(self::CATALOG[$code][3] ?? []), self::META[$code]['optional_secrets'] ?? []);
        $required = self::META[$code]['required'] ?? [];

        return $provider && ($needed || (self::META[$code]['no_secrets'] ?? false)) && ! array_diff($needed, array_keys(array_filter($secrets)))
            && ! array_filter($required, fn ($k) => trim((string) ($settings[$k] ?? '')) === '');
    }

    /**
     * Dato o clave de un proveedor activo («en vivo»); si no está activo o el dato está vacío, el valor de respaldo
     * (normalmente la variable del servidor). Así lo cargado en el panel manda y el servidor sigue funcionando sin él.
     */
    public static function value(string $code, string $key, mixed $fallback = null): mixed
    {
        try {
            $p = self::get($code);
        } catch (\Throwable) {
            return $fallback;
        }
        if ($p['mode'] !== 'live' || ! $p['provider']) {
            return $fallback;
        }
        $v = $p['secrets'][$key] ?? $p['settings'][$key] ?? null;

        return filled($v) ? $v : $fallback;
    }

    public static function live(string $code): bool
    {
        return self::get($code)['live'];
    }

    /** Estado de los que usan las empresas, sin claves (para mostrar avisos de «modo de prueba»). */
    public static function status(): array
    {
        $out = [];
        foreach (self::CATALOG as $code => $c) {
            if (in_array($code, ['backups', 'google', 'microsoft', 'email', 'captcha', 'antivirus'], true)) {
                continue;   // internos de la plataforma
            }
            $p = self::get($code);
            $out[$code] = ['name' => $c[0], 'live' => $p['live'], 'provider' => $p['provider'], 'test_note' => $c[5]];
        }

        return $out;
    }
}
