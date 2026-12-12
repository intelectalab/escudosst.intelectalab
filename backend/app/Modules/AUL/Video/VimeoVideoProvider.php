<?php

namespace App\Modules\AUL\Video;

/** Vimeo (docs/09 §10): enlace https://vimeo.com/123456789, https://player.vimeo.com/video/123456789 o solo el número. */
final class VimeoVideoProvider implements VideoProvider
{
    public function code(): string
    {
        return 'vimeo';
    }

    public function name(): string
    {
        return 'Vimeo';
    }

    public function parse(string $input): ?string
    {
        return preg_match('~^(?:https://(?:www\.|player\.)?vimeo\.com/(?:video/)?)?(\d{5,12})(?:[/?#].*)?$~', trim($input), $m) ? $m[1] : null;
    }

    public function watchUrl(string $id): string
    {
        return "https://vimeo.com/{$id}";
    }

    public function embedUrl(string $id): string
    {
        // dnt=1: sin rastreo del reproductor; api=1: eventos para medir lo realmente visto.
        return "https://player.vimeo.com/video/{$id}?dnt=1&api=1";
    }

    public function invalidMessage(): string
    {
        return 'No reconocemos ese video de Vimeo: pega el enlace (https://vimeo.com/123456789) o su número.';
    }
}
