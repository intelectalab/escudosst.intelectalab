<?php

namespace App\Modules\AUL\Video;

use App\Core\Http\ApiProblem;

/** Registro de proveedores de video del aula (config escudo.aul.video_providers; hoy solo Vimeo). */
final class Videos
{
    /** @var array<string, class-string<VideoProvider>> */
    private const DRIVERS = ['vimeo' => VimeoVideoProvider::class];

    /** Proveedor predeterminado para las lecciones nuevas. */
    public static function default(): VideoProvider
    {
        return self::for((string) config('escudo.aul.video_provider', 'vimeo'));
    }

    public static function for(string $code): VideoProvider
    {
        $class = self::DRIVERS[$code] ?? null;
        if (! $class) {
            throw new ApiProblem(422, 'validation_failed', 'Proveedor de video no disponible', "El proveedor de video «{$code}» no está disponible.");
        }

        return app($class);
    }
}
