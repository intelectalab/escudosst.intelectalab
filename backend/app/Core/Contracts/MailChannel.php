<?php

namespace App\Core\Contracts;

use Illuminate\Contracts\Mail\Mailable;

/**
 * Correo saliente (docs/01 §2.1 y docs/09 §2). Producción: Elastic Email por SMTP (Panel › Proveedores y claves › Correo);
 * pruebas: FakeMailChannel, que guarda los envíos (docs/09 §3). Cambiar a SES o Postmark es cambiar esta implementación.
 */
interface MailChannel
{
    /** @param  string|array<int, string>|object  $to  correo, lista de correos o destinatario con «email» */
    public function send(mixed $to, Mailable $mail): void;

    /** Nombre del canal (para la salud del sistema). */
    public function name(): string;
}
