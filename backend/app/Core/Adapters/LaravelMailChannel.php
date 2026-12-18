<?php

namespace App\Core\Adapters;

use App\Core\Contracts\MailChannel;
use Illuminate\Contracts\Mail\Mailable;
use Illuminate\Support\Facades\Mail;

/**
 * MailChannel con el correo de Laravel: el transporte es el de Panel › Proveedores y claves › Correo (Elastic Email por
 * SMTP en producción) o MAIL_* del servidor; en las pruebas, el «array» de phpunit.xml.
 */
final class LaravelMailChannel implements MailChannel
{
    public function send(mixed $to, Mailable $mail): void
    {
        Mail::to($to)->send($mail);
    }

    public function name(): string
    {
        return (string) config('mail.default');
    }
}
