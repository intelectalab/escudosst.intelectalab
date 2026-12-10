<?php

namespace App\Core\Support;

/**
 * Correo saliente configurado en Panel › Proveedores y claves › Correo saliente (Elastic Email u otro SMTP).
 * Si está «Activo» y completo, reemplaza la configuración MAIL_* del servidor al crearse el gestor de correo; si no,
 * todo sigue como está en el servidor. La clave SMTP se guarda cifrada en platform_providers y nunca vuelve al navegador.
 */
final class PanelMail
{
    public static function apply(): void
    {
        try {
            $p = Providers::get('email');
        } catch (\Throwable) {
            return;   // sin base (instalación, pruebas sin tabla): se queda la del servidor
        }
        if (! $p['live']) {
            return;
        }
        $s = $p['settings'];
        $port = (int) ($s['port'] ?? 587);
        config([
            'mail.mailers.panel_smtp' => [
                'transport' => 'smtp',
                'scheme' => $port === 465 ? 'smtps' : null,
                'host' => $s['host'],
                'port' => $port,
                'username' => ($s['username'] ?? '') !== '' ? $s['username'] : null,
                'password' => $p['secrets']['password'] ?? null,
                'timeout' => 20,
            ],
            'mail.default' => 'panel_smtp',
            'mail.from.address' => $s['from_address'],
            'mail.from.name' => ($s['from_name'] ?? '') !== '' ? $s['from_name'] : config('mail.from.name'),
        ]);
    }
}
