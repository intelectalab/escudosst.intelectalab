<?php

namespace App\Modules\WEB\Services;

use App\Core\Support\Providers;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Defensa de los formularios públicos contra robots (consulta, demo, cotización, registro de prueba, libro de
 * reclamaciones, agenda, aliados, boletín, webinars y recursos). Se suma al campo trampa de cada formulario y al
 * límite por IP («web-forms»):
 *  - Tiempo mínimo: el sitio envía `_elapsed_ms` (milisegundos desde que se abrió la página). Una persona tarda más
 *    de unos segundos; un robot envía al instante o sin abrir la página.
 *  - Spam: nombres con enlaces o mensajes con muchos enlaces.
 *  - Captcha de Cloudflare Turnstile, solo si se configuran sus claves (TURNSTILE_SITE_KEY / TURNSTILE_SECRET_KEY).
 *  - Tope de avisos al equipo: el mismo correo no vuelve a avisar en 12 horas y cada formulario avisa como máximo
 *    `team_alerts_per_hour` veces por hora. Las solicitudes igual quedan guardadas en el panel.
 */
final class FormShield
{
    /** Motivo por el que se toma como robot, o null si pasa. */
    public static function botReason(Request $request): ?string
    {
        $cfg = config('escudo.form_shield');
        $elapsed = $request->input('_elapsed_ms');
        if ($elapsed === null || $elapsed === '') {
            if ($cfg['require_timing']) {
                return 'sin tiempo de llenado';
            }
        } elseif (! is_numeric($elapsed) || (int) $elapsed < (int) $cfg['min_ms']) {
            return 'enviado demasiado rápido';
        }
        foreach (['full_name', 'name', 'company_name', 'legal_name', 'consumer_name'] as $f) {
            if (preg_match('~https?://|www\.~i', (string) $request->input($f))) {
                return 'enlace en el nombre';
            }
        }
        foreach (['message', 'detail', 'description', 'question'] as $f) {
            if (preg_match_all('~https?://|www\.~i', (string) $request->input($f)) > 2) {
                return 'mensaje con muchos enlaces';
            }
        }

        return null;
    }

    /** Captcha de Cloudflare: true si no está configurado o si el token es válido. */
    /** Claves de Turnstile: las del panel (Proveedores y claves › Captcha, encendido) mandan; si no, las del servidor. */
    public static function turnstileSecret(): string
    {
        return (string) Providers::value('captcha', 'secret_key', config('escudo.form_shield.turnstile_secret'));
    }

    public static function turnstileSiteKey(): string
    {
        return (string) Providers::value('captcha', 'site_key', config('escudo.form_shield.turnstile_site_key'));
    }

    public static function captchaOk(Request $request): bool
    {
        $secret = self::turnstileSecret();
        if ($secret === '') {
            return true;
        }
        $token = (string) $request->input('cf_token');
        if ($token === '') {
            return false;
        }
        try {
            $r = Http::asForm()->timeout(8)->post('https://challenges.cloudflare.com/turnstile/v0/siteverify', [
                'secret' => $secret, 'response' => $token, 'remoteip' => $request->ip(),
            ]);

            return (bool) $r->json('success');
        } catch (\Throwable $e) {
            // Si Cloudflare no responde no se bloquea a las personas: quedan el tiempo mínimo y los límites.
            Log::warning('No se pudo validar el captcha', ['error' => $e->getMessage()]);

            return true;
        }
    }

    /** Correos automáticos del sitio a una misma dirección por día (todos los formularios juntos). */
    private const VISITOR_MAILS_PER_DAY = 5;

    /**
     * ¿Se envía la respuesta automática a la dirección que escribió el visitante? El sitio no verifica esa dirección:
     * sin este tope, alguien podría usar los formularios para llenar de correos el buzón de otra persona desde nuestro
     * dominio. La solicitud igual queda guardada; solo se deja de enviar el correo.
     */
    public static function visitorMail(?string $email): bool
    {
        $email = mb_strtolower(trim((string) $email));
        if ($email === '') {
            return false;
        }
        $key = 'shield:visitor:'.sha1($email).':'.now()->format('Ymd');
        Cache::add($key, 0, now()->addDays(2));
        $n = (int) Cache::increment($key);
        if ($n === self::VISITOR_MAILS_PER_DAY + 1) {
            Log::warning('Tope diario de correos automáticos a una misma dirección', ['email_hash' => substr(sha1($email), 0, 12)]);
        }

        return $n <= self::VISITOR_MAILS_PER_DAY;
    }

    /** ¿Se avisa al equipo de esta solicitud? Evita que un robot o un envío repetido llene el correo. */
    public static function teamAlert(string $form, ?string $email): bool
    {
        if ($email) {
            $dup = 'shield:dup:'.$form.':'.sha1(mb_strtolower(trim($email)));
            if (! Cache::add($dup, 1, now()->addHours(12))) {
                return false;
            }
        }
        $key = 'shield:hour:'.$form.':'.now()->format('YmdH');
        Cache::add($key, 0, now()->addHours(2));
        $n = (int) Cache::increment($key);
        $max = max(1, (int) config('escudo.form_shield.team_alerts_per_hour'));
        if ($n === $max + 1) {
            Log::warning('Tope de avisos al equipo alcanzado en un formulario público', ['form' => $form, 'max' => $max]);
        }

        return $n <= $max;
    }
}
