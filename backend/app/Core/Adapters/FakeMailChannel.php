<?php

namespace App\Core\Adapters;

use App\Core\Contracts\MailChannel;
use Illuminate\Contracts\Mail\Mailable;

/** docs/09 §3: implementación de prueba de MailChannel que guarda los envíos en memoria en lugar de enviarlos. */
final class FakeMailChannel implements MailChannel
{
    /** @var list<array{to: mixed, mail: Mailable}> */
    public array $sent = [];

    public function send(mixed $to, Mailable $mail): void
    {
        $this->sent[] = ['to' => $to, 'mail' => $mail];
    }

    public function name(): string
    {
        return 'fake';
    }

    /** @return list<Mailable> */
    public function sentOf(string $class): array
    {
        return array_values(array_map(fn ($s) => $s['mail'], array_filter($this->sent, fn ($s) => $s['mail'] instanceof $class)));
    }
}
