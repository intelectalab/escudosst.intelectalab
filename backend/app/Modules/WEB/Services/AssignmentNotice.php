<?php

namespace App\Modules\WEB\Services;

use App\Core\Contracts\MailChannel;
use App\Modules\WEB\Mail\SiteRequestMail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * M-WEB §10 «Lead asignado» y «Nueva solicitud de demo, contacto o cotización» (responsable asignado): correo al asignar.
 * La campana del panel cuenta lo que tiene asignado cada persona (PlatformNotificationsController). No se avisa a quien se
 * asigna a sí mismo.
 */
class AssignmentNotice
{
    /** @param list<array{0: string, 1: string}> $rows */
    public static function send(?string $userId, string $actorId, string $title, string $intro, array $rows, string $path): void
    {
        if (! $userId || $userId === $actorId) {
            return;
        }
        $u = DB::connection('platform')->selectOne("select email, full_name from users where id = ? and status = 'active' and deleted_at is null", [$userId]);
        if (! $u) {
            return;
        }
        try {
            app(MailChannel::class)->send($u->email, new SiteRequestMail(explode(' ', trim((string) $u->full_name))[0] ?: 'equipo', $title, $intro, $rows, null,
                'Ver en el panel', rtrim((string) config('escudo.frontend_url'), '/').$path));
        } catch (\Throwable $e) {
            Log::warning('No se pudo avisar la asignación', ['error' => $e->getMessage()]);
        }
    }
}
