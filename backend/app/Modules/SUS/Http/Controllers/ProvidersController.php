<?php

namespace App\Modules\SUS\Http\Controllers;

use Anthropic\Client;
use Anthropic\Core\Exceptions\APIStatusException;
use Anthropic\Core\Exceptions\AuthenticationException;
use Anthropic\Core\Exceptions\NotFoundException;
use App\Core\Contracts\MessagingChannel;
use App\Core\Http\ApiProblem;
use App\Core\Support\Antivirus;
use App\Core\Support\EmailSuppressions;
use App\Core\Support\FieldCipher;
use App\Core\Support\Providers;
use App\Core\Support\Ruc;
use App\Core\Support\SafeHttp;
use App\Http\Controllers\Controller;
use App\Modules\NOT\WhatsAppCloud;
use App\Modules\SUS\Services\AccountsService;
use App\Modules\SUS\Services\RemoteBackupStore;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

/**
 * Panel › Proveedores y claves: pagos, facturación electrónica, WhatsApp, firma digital y copias de seguridad externas.
 *  GET  /internal/providers               lo configurado (las claves nunca se devuelven: solo «configurada · termina en …»),
 *                                         con ayudas, webhook para copiar y preguntas pendientes para el equipo
 *  PUT  /internal/providers/{code}        {provider, mode, settings{}, secrets{}} (un secreto vacío conserva el anterior)
 *  POST /internal/providers/{code}/test   prueba la conexión: copias externas (sube y borra un archivo) y WhatsApp
 *                                         (verifica el número; con {to} envía la plantilla de prueba)
 *  GET  /providers/status                 para la app de la empresa: qué servicios están en modo de prueba
 */
class ProvidersController extends Controller
{
    public function index(): JsonResponse
    {
        $out = [];
        foreach (Providers::CATALOG as $code => [$name, $options, $fields, $secretFields, $what, $test]) {
            $r = DB::connection('platform')->selectOne('select * from platform_providers where code = ?', [$code]);
            $p = Providers::get($code);
            $m = Providers::META[$code] ?? [];
            $out[] = [
                'code' => $code, 'name' => $name, 'what' => $what, 'test_note' => $test, 'options' => $options, 'fields' => $fields, 'secret_fields' => $secretFields,
                'provider' => $p['provider'], 'mode' => $p['mode'], 'settings' => $p['settings'], 'live' => $p['live'],
                // Los 4 últimos caracteres solo ayudan a reconocer una llave larga; en una clave corta (p. ej. la del correo) serían
                // una parte importante del secreto, así que se muestra solo que está guardada.
                'secrets_set' => array_map(fn ($v) => $v ? '••••'.(mb_strlen((string) $v) >= 12 ? mb_substr((string) $v, -4) : '') : null, array_intersect_key($p['secrets'], $secretFields)),
                'required' => $m['required'] ?? [], 'optional_secrets' => $m['optional_secrets'] ?? [], 'hints' => (object) ($m['hints'] ?? []), 'modes' => $m['modes'] ?? null,
                'pending' => (bool) ($m['pending'] ?? false), 'questions' => $m['questions'] ?? [], 'setup_steps' => $m['setup_steps'] ?? [], 'notice' => $m['notice'] ?? null,
                'webhook_url' => $code === 'email' ? EmailSuppressions::url() : (isset($m['webhook']) ? rtrim((string) config('app.url'), '/').$m['webhook'] : null), 'webhook_note' => $m['webhook_note'] ?? null,
                'testable' => in_array($code, ['ai', 'backups', 'whatsapp', 'email', 'einvoice', 'microsoft', 'captcha', 'antivirus'], true), 'test_input' => $m['test_input'] ?? null, 'test_label' => $m['test_label'] ?? null,
                'last_test' => $r?->last_tested_at ? ['at' => $r->last_tested_at, 'ok' => (bool) $r->last_test_ok, 'message' => $r->last_test_message] : null,
                'updated_at' => $r?->updated_at,
            ];
        }

        return response()->json(['data' => $out]);
    }

    public function update(Request $request, string $code, AccountsService $accounts): JsonResponse
    {
        $c = Providers::CATALOG[$code] ?? throw ApiProblem::notFound('Proveedor desconocido.');
        $d = $request->validate([
            'provider' => ['nullable', 'in:'.implode(',', array_keys($c[1]))],
            'mode' => ['required', 'in:test,live'],
            'settings' => ['array'],
            'settings.*' => ['nullable', 'string', 'max:200'],
            'secrets' => ['array'],
            'secrets.*' => ['nullable', 'string', 'max:500'],
        ], ['provider.in' => 'Elige un proveedor de la lista.']);
        $current = Providers::get($code);
        $secrets = $current['secrets'];
        foreach (array_keys($c[3]) as $k) {
            $v = trim((string) ($d['secrets'][$k] ?? ''));
            if ($v !== '') {
                $secrets[$k] = $v;   // vacío = se conserva la anterior
            }
        }
        $settings = array_intersect_key(array_map(fn ($v) => trim((string) $v), $d['settings'] ?? []), $c[2]);
        $this->checkSettings($code, $settings);
        $meta = Providers::META[$code] ?? [];
        if ($d['mode'] === 'live' && ($meta['pending'] ?? false)) {
            $this->fail('mode', 'Este servicio aún no está integrado: guarda los datos en modo de prueba. Se activará cuando el equipo defina el proveedor.');
        }
        if ($d['mode'] === 'live' && ! Providers::complete($code, $d['provider'] ?? null, $settings, $secrets)) {
            $missing = array_map(fn ($k) => $c[2][$k], array_filter($meta['required'] ?? [], fn ($k) => ($settings[$k] ?? '') === ''));
            $this->fail('mode', 'Para pasar a «en vivo» elige el proveedor y completa sus claves'.($missing ? ' y estos datos: '.implode(', ', $missing) : '').'.');
        }
        DB::connection('platform')->update(
            'update platform_providers set provider = ?, mode = ?, settings = ?::jsonb, secret_enc = ?, secret_hint = ?, updated_at = now(), updated_by = ? where code = ?',
            [$d['provider'] ?? null, $d['mode'], json_encode((object) $settings), $secrets ? FieldCipher::encrypt(json_encode($secrets)) : null,
                $secrets ? implode(',', array_keys($secrets)) : null, $request->user()->id, $code]
        );
        if ($code === 'antivirus') {
            Cache::forget('antivirus:wanted');
            Cache::forget('antivirus:ping');
        }
        if ($code === 'email') {
            // Los procesos de la cola leen el correo al arrancar: se reinician para que tomen el cambio.
            Artisan::call('queue:restart');
        }
        // En la bitácora: qué cambió, nunca las claves.
        $accounts->audit($request->user()->id, 'platform_provider_updated', 'platform_providers', null, ['code' => $code, 'provider' => $d['provider'] ?? null, 'mode' => $d['mode'],
            'secrets_changed' => array_keys(array_filter($d['secrets'] ?? []))]);

        return response()->json(['data' => ['live' => Providers::live($code)]]);
    }

    public function test(Request $request, string $code): JsonResponse
    {
        Providers::CATALOG[$code] ?? throw ApiProblem::notFound('Proveedor desconocido.');
        $d = $request->validate(['to' => ['nullable', 'string', 'max:120']]);
        $p = Providers::get($code);
        [$ok, $msg] = match (true) {
            ! $p['provider'] => [false, 'Elige el proveedor primero.'],
            $code === 'ai' && $p['provider'] === 'anthropic' => $this->testAnthropic($p),
            $code === 'email' => $this->testEmail($p, $d['to'] ?? null),
            $code === 'backups' => app(RemoteBackupStore::class)->using(RemoteBackupStore::fromPanel())->testConnection(),
            $code === 'whatsapp' && $p['provider'] === 'meta' => $this->testWhatsApp($p, $d['to'] ?? null),
            $code === 'whatsapp' => [null, 'El envío automático está integrado con la API Cloud de Meta. Con este proveedor falta integrarlo.'],
            $code === 'einvoice' => $this->testEinvoice($p),
            $code === 'microsoft' => $this->testMicrosoft($p),
            $code === 'captcha' => $this->testCaptcha($p),
            $code === 'antivirus' => $this->testAntivirus($p),
            default => [null, 'Este servicio aún no está integrado: la prueba estará disponible cuando el equipo defina el proveedor.'],
        };
        if ($ok !== null) {
            DB::connection('platform')->update('update platform_providers set last_tested_at = now(), last_test_ok = ?, last_test_message = ? where code = ?', [$ok ? 'true' : 'false', $msg, $code]);
        }

        return response()->json(['data' => ['ok' => $ok, 'message' => $msg]]);
    }

    public function status(): JsonResponse
    {
        return response()->json(['data' => Providers::status()]);
    }

    /**
     * Cloudflare responde «invalid-input-secret» si la clave secreta no existe; con una clave buena y una respuesta
     * inventada responde «invalid-input-response». Así se comprueba la clave sin resolver un captcha.
     *
     * @return array{0: bool, 1: string}
     */
    private function testCaptcha(array $p): array
    {
        $secret = (string) ($p['secrets']['secret_key'] ?? '');
        if ($secret === '') {
            return [false, 'Falta la clave secreta.'];
        }
        try {
            $r = Http::asForm()->timeout(8)
                ->post('https://challenges.cloudflare.com/turnstile/v0/siteverify', ['secret' => $secret, 'response' => 'prueba-escudosst']);
        } catch (\Throwable) {
            return [false, 'No se pudo hablar con Cloudflare. Inténtalo de nuevo en unos minutos.'];
        }
        $codes = (array) ($r->json('error-codes') ?? []);
        if (in_array('invalid-input-secret', $codes, true)) {
            return [false, 'Cloudflare no reconoce la clave secreta: cópiala de nuevo desde Turnstile.'];
        }

        return [true, 'La clave secreta es válida. Cambia el modo a «Encendido» y guarda para usar el captcha.'];
    }

    /** @return array{0: ?bool, 1: string} */
    private function testAntivirus(array $p): array
    {
        $version = Antivirus::version();
        if ($version !== null && Antivirus::ping()) {
            return [true, 'Encendido y revisando los archivos. Firmas: '.$version.'.'];
        }
        if ($p['mode'] !== 'live') {
            return [null, 'Está apagado: los archivos no se revisan con antivirus. Cambia el modo a «Encendido» y guarda.'];
        }

        return [null, 'Encendiéndose: el servidor lo levanta en los próximos 5 minutos y luego carga las firmas de virus (unos minutos más). Mientras tanto los archivos se guardan como antes. Vuelve a «Ver estado» en 10 minutos.'];
    }

    /** @return array{0: bool, 1: string} */
    private function testWhatsApp(array $p, ?string $to): array
    {
        $wa = app(MessagingChannel::class, ['provider' => $p]);
        if (trim((string) $to) === '') {
            return $wa->check();
        }
        if (! WhatsAppCloud::normalize($to)) {
            $this->fail('to', 'Escribe el número con código de país, por ejemplo +51 987 654 321.');
        }
        $tpl = $wa->template('test') ?? 'hello_world';
        $r = $wa->sendTemplate((string) $to, $tpl, [], $tpl === 'hello_world' ? 'en_US' : null);

        return $r['ok'] ? [true, "Mensaje de prueba enviado con la plantilla «{$tpl}». Revisa el WhatsApp de ese número."] : [false, (string) $r['error']];
    }

    /** Validaciones propias de algunos datos (dirección https, números). */
    private function checkSettings(string $code, array $settings): void
    {
        if ($code === 'backups') {
            if (($settings['endpoint'] ?? '') !== '' && ! preg_match('#^https?://[^\s/]+#i', $settings['endpoint'])) {
                $this->fail('settings.endpoint', 'La dirección debe empezar con https://');
            }
            $days = $settings['retention_days'] ?? '';
            if ($days !== '' && (! ctype_digit($days) || (int) $days < 1 || (int) $days > 3650)) {
                $this->fail('settings.retention_days', 'Escribe un número de días entre 1 y 3650.');
            }
        }
        if ($code === 'email') {
            if (($settings['port'] ?? '') !== '' && (! ctype_digit($settings['port']) || (int) $settings['port'] < 1 || (int) $settings['port'] > 65535)) {
                $this->fail('settings.port', 'El puerto es un número, por ejemplo 2525 o 587.');
            }
            if (($settings['from_address'] ?? '') !== '' && ! filter_var($settings['from_address'], FILTER_VALIDATE_EMAIL)) {
                $this->fail('settings.from_address', 'Escribe un correo válido, por ejemplo avisos@tudominio.com.');
            }
            if (($settings['host'] ?? '') !== '' && ! preg_match('/^[a-z0-9.-]+$/i', $settings['host'])) {
                $this->fail('settings.host', 'Escribe solo el nombre del servidor, por ejemplo smtp.elasticemail.com (sin https://).');
            }
        }
        if ($code === 'google' && ($settings['client_id'] ?? '') !== '' && ! str_ends_with($settings['client_id'], '.apps.googleusercontent.com')) {
            $this->fail('settings.client_id', 'El ID de cliente de Google termina en .apps.googleusercontent.com.');
        }
        if ($code === 'microsoft') {
            if (($settings['client_id'] ?? '') !== '' && ! preg_match('/^[0-9a-f-]{36}$/i', $settings['client_id'])) {
                $this->fail('settings.client_id', 'El ID de aplicación de Microsoft es un UUID (ej. 11111111-2222-3333-4444-555555555555).');
            }
            if (($settings['tenant_id'] ?? '') !== '' && ! preg_match('/^(common|organizations|consumers|[0-9a-f-]{36}|[a-z0-9.-]+\.[a-z]{2,})$/i', $settings['tenant_id'])) {
                $this->fail('settings.tenant_id', 'Usa «common», un dominio verificado o el UUID de tu inquilino (Tenant ID).');
            }
        }
        if ($code === 'einvoice') {
            if (($settings['ruc'] ?? '') !== '' && ! Ruc::isValid($settings['ruc'])) {
                $this->fail('settings.ruc', 'El RUC emisor debe tener 11 dígitos válidos.');
            }
            if (($settings['api_url'] ?? '') !== '' && ! str_starts_with($settings['api_url'], 'https://')) {
                $this->fail('settings.api_url', 'La dirección de la API del OSE debe empezar con https://');
            }
            if (($settings['series_invoice'] ?? '') !== '' && ! preg_match('/^F[A-Z0-9]{3}$/i', $settings['series_invoice'])) {
                $this->fail('settings.series_invoice', 'La serie de factura tiene 4 caracteres y empieza con F (ej. F001).');
            }
            if (($settings['series_receipt'] ?? '') !== '' && ! preg_match('/^B[A-Z0-9]{3}$/i', $settings['series_receipt'])) {
                $this->fail('settings.series_receipt', 'La serie de boleta tiene 4 caracteres y empieza con B (ej. B001).');
            }
        }
        if ($code === 'whatsapp' && ($settings['phone_id'] ?? '') !== '' && ! ctype_digit($settings['phone_id'])) {
            $this->fail('settings.phone_id', 'El ID del número son solo dígitos (no es el número de teléfono).');
        }
    }

    /**
     * Correo saliente: sin destinatario, comprueba que el servidor SMTP responde; con destinatario, envía un mensaje de
     * prueba con los datos guardados (aunque aún esté desactivado, para probar antes de activarlo).
     *
     * @return array{0: bool, 1: string}
     */
    private function testEmail(array $p, ?string $to): array
    {
        $s = $p['settings'];
        if (($s['host'] ?? '') === '' || ($s['port'] ?? '') === '') {
            return [false, 'Completa el servidor y el puerto.'];
        }
        $port = (int) $s['port'];
        $to = trim((string) $to);
        if ($to === '') {
            $sock = @fsockopen(($port === 465 ? 'ssl://' : '').$s['host'], $port, $errno, $err, 8);
            if (! $sock) {
                return [false, "No se pudo conectar con {$s['host']}:{$port} ({$err})."];
            }
            stream_set_timeout($sock, 8);
            $banner = (string) fgets($sock, 512);
            fclose($sock);

            return str_starts_with($banner, '220') ? [true, "El servidor {$s['host']}:{$port} responde. Para probar el envío, escribe un correo."]
                : [false, 'El servidor respondió algo inesperado: '.mb_substr(trim($banner), 0, 120)];
        }
        if (! filter_var($to, FILTER_VALIDATE_EMAIL)) {
            $this->fail('to', 'Escribe un correo válido.');
        }
        if (($s['from_address'] ?? '') === '') {
            return [false, 'Completa el correo remitente.'];
        }
        config(['mail.mailers.panel_test' => ['transport' => 'smtp', 'scheme' => $port === 465 ? 'smtps' : null, 'host' => $s['host'], 'port' => $port,
            'username' => ($s['username'] ?? '') !== '' ? $s['username'] : null, 'password' => $p['secrets']['password'] ?? null, 'timeout' => 20]]);
        try {
            Mail::mailer('panel_test')->raw('Correo de prueba de EscudoSST: el correo saliente está bien configurado.',
                fn ($m) => $m->to($to)->from($s['from_address'], ($s['from_name'] ?? '') !== '' ? $s['from_name'] : 'EscudoSST')->subject('Prueba de correo saliente'));
        } catch (\Throwable $e) {
            $msg = $e->getMessage();
            // Los dos errores más comunes con Elastic Email y sus marcas, explicados en simple.
            $why = match (true) {
                (bool) preg_match('/authenticat|535/i', $msg) => ' El usuario o la contraseña SMTP no sirven: usa los de una credencial SMTP creada en el panel del proveedor (la API key no sirve como contraseña).',
                (bool) preg_match('/553|not allowed|sender/i', $msg) => " El proveedor no permite enviar como {$s['from_address']}: usa un correo del dominio verificado y permitido para esa credencial.",
                (bool) preg_match('/connection|timed out|refused|resolve/i', $msg) => " No se pudo conectar con {$s['host']}:{$port}: revisa el servidor y el puerto.",
                default => '',
            };

            return [false, 'No se pudo enviar.'.$why.' Detalle: '.mb_substr($msg, 0, 200)];
        }

        return [true, "Correo de prueba enviado a {$to}. Revisa la bandeja (y la carpeta de spam)."];
    }

    private function fail(string $field, string $msg): never
    {
        throw new ApiProblem(422, 'validation_failed', 'Revisa los datos', $msg, ['errors' => [$field => [$msg]]]);
    }

    /** @return array{0: bool, 1: string} */
    private function testEinvoice(array $p): array
    {
        if ($p['provider'] !== 'nubefact') {
            return [false, 'La conexión automática hoy está integrada para Nubefact. Selecciona «Nubefact» para probar.'];
        }
        $s = $p['settings'];
        $token = $p['secrets']['token'] ?? '';
        if (empty($s['ruc']) || empty($s['series_invoice']) || empty($s['api_url']) || $token === '') {
            return [false, 'Completa primero RUC, serie de factura, dirección de la API y Token de Nubefact, y guarda.'];
        }
        try {
            $res = SafeHttp::for((string) $s['api_url'], 10)->acceptJson()
                ->withHeaders(['Authorization' => 'Token token="'.$token.'"'])
                ->post((string) $s['api_url'], [
                    'operacion' => 'consultar_comprobante',
                    'tipo_de_comprobante' => 1,
                    'serie' => strtoupper((string) $s['series_invoice']),
                    'numero' => 0,
                ]);
            if ($res->status() === 401 || $res->status() === 403) {
                return [false, 'Nubefact rechazó el token o la ruta (HTTP '.$res->status().'). Revisa los datos en API (Integración).'];
            }

            return [true, 'Conexión verificada con Nubefact (HTTP '.$res->status().'). Listo para pasar a «Activo» cuando quieras emitir.'];
        } catch (\Throwable $e) {
            return [false, 'No se pudo contactar la ruta de Nubefact: '.mb_substr($e->getMessage(), 0, 180)];
        }
    }

    /** @return array{0: bool, 1: string} */
    private function testMicrosoft(array $p): array
    {
        $clientId = trim((string) ($p['settings']['client_id'] ?? ''));
        $tenant = trim((string) ($p['settings']['tenant_id'] ?? '')) ?: 'common';
        $secret = trim((string) ($p['secrets']['client_secret'] ?? ''));
        if ($clientId === '' || $secret === '') {
            return [false, 'Completa el ID de aplicación (Client ID) y el Secreto de cliente (Client Secret) y guarda primero.'];
        }
        try {
            $res = Http::timeout(10)->get("https://login.microsoftonline.com/{$tenant}/v2.0/.well-known/openid-configuration");
            if (! $res->successful()) {
                return [false, "Microsoft Entra no reconoció el Tenant ID «{$tenant}» (HTTP {$res->status()})."];
            }

            return [true, "Configuración válida para el inquilino «{$tenant}». Cuando lo actives, los anfitriones podrán conectar su Microsoft 365 / Teams en Sitio web › Agenda de demos."];
        } catch (\Throwable $e) {
            return [false, 'No se pudo consultar Microsoft Entra: '.mb_substr($e->getMessage(), 0, 180)];
        }
    }

    /** @return array{0: bool, 1: string} */
    private function testAnthropic(array $p): array
    {
        $key = $p['secrets']['api_key'] ?? null;
        if (! $key) {
            return [false, 'Falta la clave de la API.'];
        }
        // Consulta gratuita (no usa tokens): que la clave sirva y que el modelo elegido exista.
        $model = trim((string) ($p['settings']['model'] ?? '')) ?: 'claude-opus-5-5';
        try {
            (new Client(apiKey: (string) $key))->models->retrieve($model);

            return [true, "Conexión correcta (modelo {$model})."];
        } catch (AuthenticationException) {
            return [false, 'La clave no es válida.'];
        } catch (NotFoundException) {
            return [false, "El modelo {$model} no existe o la clave no tiene acceso."];
        } catch (APIStatusException $e) {
            return [false, 'El proveedor respondió con un error: '.mb_substr($e->getMessage(), 0, 200)];
        } catch (\Throwable $e) {
            return [false, 'No se pudo conectar: '.mb_substr($e->getMessage(), 0, 200)];
        }
    }
}
