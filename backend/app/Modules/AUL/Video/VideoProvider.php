<?php

namespace App\Modules\AUL\Video;

/**
 * Proveedor de video de los cursos del aula (docs/09 §10, AUL-T01). EscudoSST solo guarda el identificador del video
 * (course_lessons.video_provider + video_external_id); nunca el archivo. Implementación de la v1: Vimeo.
 */
interface VideoProvider
{
    /** Código guardado en course_lessons.video_provider. */
    public function code(): string;

    /** Nombre para mostrar. */
    public function name(): string;

    /** Identificador del video a partir de lo que pega la persona (enlace o número); null si no se reconoce. */
    public function parse(string $input): ?string;

    /** Página del video en el proveedor (para «Ver»). */
    public function watchUrl(string $id): string;

    /** Reproductor embebido, sin datos personales del participante (docs/09 §10). */
    public function embedUrl(string $id): string;

    /** Mensaje cuando no se reconoce el enlace. */
    public function invalidMessage(): string;
}
