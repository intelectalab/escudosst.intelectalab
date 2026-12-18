<?php

namespace App\Core\Contracts;

/**
 * Mensajería (WhatsApp) (docs/01 §2.1 y docs/09 §4). Hoy: API Cloud de Meta (App\Modules\NOT\WhatsAppCloud); otro BSP o
 * SMS se agrega como otra implementación (DA-02), sin tocar los módulos que avisan.
 */
interface MessagingChannel
{
    /** ¿Está en vivo y puede enviar? */
    public function ready(): bool;

    /** Nombre de la plantilla aprobada para un propósito (alert, digest, vote, report, otp, …) o null si no está configurada. */
    public function template(string $purpose): ?string;

    public function language(): string;

    /** @return array{ok: bool, id: ?string, error: ?string, code: ?string} */
    public function sendText(string $to, string $text): array;

    /** @return array{ok: bool, id: ?string, error: ?string, code: ?string} */
    public function sendTemplate(string $to, string $template, array $params = [], ?string $language = null): array;

    /** Prueba de conexión para el panel. @return array{0: bool, 1: string} */
    public function check(): array;
}
