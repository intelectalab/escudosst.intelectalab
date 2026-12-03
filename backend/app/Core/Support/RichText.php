<?php

namespace App\Core\Support;

use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;

/**
 * Texto con formato que se escribe con el editor tipo Word (frontend/components/ui/RichTextEditor.tsx).
 * Se limpia en el servidor antes de guardarlo y antes de mostrarlo: solo pasan etiquetas seguras (párrafos, títulos,
 * negrita, cursiva, subrayado, tachado, listas, citas, enlaces http/https/mailto/tel e imágenes https o del propio
 * sistema). Nada de <script>, <style>, <iframe>, atributos on*, style ni enlaces javascript:.
 * Del editor solo se conservan las clases de alineación y sangría (ql-align-*, ql-indent-*).
 *
 * Los textos que ya existen en texto simple (o con el formato ligero de antes: «## título», «- viñeta») se convierten
 * a HTML al mostrarlos, así siguen viéndose bien sin migrar datos.
 */
class RichText
{
    private const BLOCK_TAGS = ['p', 'h1', 'h2', 'h3', 'h4', 'blockquote', 'li', 'pre'];

    private const INLINE_TAGS = ['br', 'strong', 'b', 'em', 'i', 'u', 's', 'sub', 'sup', 'code', 'span'];

    private static ?HtmlSanitizer $sanitizer = null;

    private static function sanitizer(): HtmlSanitizer
    {
        if (self::$sanitizer) {
            return self::$sanitizer;
        }
        $c = (new HtmlSanitizerConfig)
            ->allowLinkSchemes(['http', 'https', 'mailto', 'tel'])
            ->allowRelativeLinks()
            ->allowMediaSchemes(['https'])
            ->allowRelativeMedias()
            ->forceAttribute('a', 'rel', 'noopener noreferrer nofollow')
            ->withMaxInputLength(500_000);
        foreach ([...self::BLOCK_TAGS, ...self::INLINE_TAGS, 'ul', 'ol'] as $tag) {
            $c = $c->allowElement($tag, in_array($tag, self::BLOCK_TAGS, true) || $tag === 'span' ? ['class'] : []);
        }
        // Tablas: las usan documentos y procedimientos que ya se guardaban en HTML (el editor no las crea).
        foreach (['table', 'thead', 'tbody', 'tfoot', 'tr', 'hr'] as $tag) {
            $c = $c->allowElement($tag);
        }
        $c = $c->allowElement('th', ['colspan', 'rowspan'])->allowElement('td', ['colspan', 'rowspan'])
            ->allowElement('a', ['href', 'target', 'class'])
            ->allowElement('img', ['src', 'alt', 'width', 'height'])
            // Lo peligroso se quita junto con su contenido (no queda el código suelto como texto).
            ->dropElement('script')->dropElement('style')->dropElement('iframe')->dropElement('object')
            ->dropElement('embed')->dropElement('template')->dropElement('noscript')->dropElement('svg')->dropElement('math');

        return self::$sanitizer = new HtmlSanitizer($c);
    }

    /** ¿Ya es HTML (del editor o de los módulos que guardaban HTML)? Si no, es texto simple de antes. */
    public static function isHtml(?string $value): bool
    {
        return $value !== null && preg_match('/<\s*\/?\s*(p|h[1-6]|ul|ol|li|br|strong|em|b|i|u|s|a|div|span|blockquote|img|pre|table)\b[^>]*>/i', $value) === 1;
    }

    /** HTML limpio listo para guardar o mostrar. Un texto simple se convierte primero (ver fromPlain). */
    public static function clean(?string $value): string
    {
        $value = (string) $value;
        if (trim($value) === '') {
            return '';
        }
        $html = self::isHtml($value) ? $value : self::fromPlain($value);
        $out = self::sanitizer()->sanitize($html);
        // Clases: solo alineación y sangría del editor (una clase del sitio podría tapar la página).
        $out = preg_replace_callback('/\sclass="([^"]*)"/', function ($m) {
            $keep = array_filter(preg_split('/\s+/', $m[1]) ?: [], fn ($c) => preg_match('/^ql-(align-(center|right|justify)|indent-[1-8])$/', $c));

            return $keep ? ' class="'.implode(' ', $keep).'"' : '';
        }, $out) ?? '';
        // target solo puede ser _blank (los enlaces ya llevan rel="noopener").
        $out = preg_replace('/\starget="(?!_blank")[^"]*"/', '', $out) ?? '';
        // Párrafos que quedaron vacíos al limpiar (p. ej. donde estaba un <script>).
        $out = preg_replace('#<p>\s*</p>#', '', $out) ?? '';

        return trim($out);
    }

    /** Si viene HTML se limpia; si viene vacío queda null (para columnas opcionales). */
    public static function cleanOrNull(?string $value): ?string
    {
        $c = self::clean($value);

        return $c === '' ? null : $c;
    }

    /**
     * Texto simple de antes → HTML: líneas en blanco separan párrafos; «#»/«##»/«###» son títulos; «- », «• » o «* »
     * viñetas; «> » nota. Todo escapado.
     */
    public static function fromPlain(string $text): string
    {
        $out = [];
        $text = str_replace(["\r\n", "\r"], "\n", trim($text));
        foreach (preg_split('/\n\s*\n/', $text) ?: [] as $block) {
            $lines = array_values(array_filter(array_map('rtrim', explode("\n", $block)), fn ($l) => trim($l) !== ''));
            if (! $lines) {
                continue;
            }
            $e = fn (string $s) => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            if (count($lines) === 1 && preg_match('/^(#{1,3})\s+(.+)$/', trim($lines[0]), $m)) {
                $out[] = self::heading($m[1], $e($m[2]));
            } elseif (count(array_filter($lines, fn ($l) => preg_match('/^\s*[-•*]\s+/', $l))) === count($lines)) {
                $out[] = '<ul>'.implode('', array_map(fn ($l) => '<li>'.$e(preg_replace('/^\s*[-•*]\s+/', '', $l)).'</li>', $lines)).'</ul>';
            } elseif (count(array_filter($lines, fn ($l) => str_starts_with(ltrim($l), '>'))) === count($lines)) {
                $out[] = '<blockquote>'.implode('<br>', array_map(fn ($l) => $e(ltrim(substr(ltrim($l), 1))), $lines)).'</blockquote>';
            } else {
                // Un título «## …» seguido de texto en el mismo bloque.
                $first = trim($lines[0]);
                if (count($lines) > 1 && preg_match('/^(#{1,3})\s+(.+)$/', $first, $m)) {
                    $out[] = self::heading($m[1], $e($m[2]));
                    array_shift($lines);
                }
                $out[] = '<p>'.implode('<br>', array_map($e, $lines)).'</p>';
            }
        }

        return implode('', $out);
    }

    /** «#» y «##» → h2, «###» → h3 (como el formato ligero de antes). */
    private static function heading(string $hashes, string $text): string
    {
        $h = max(2, strlen($hashes));

        return "<h{$h}>{$text}</h{$h}>";
    }

    /** Texto plano (para búsquedas, extractos, versión de texto del correo o lectura por la IA). */
    public static function toText(?string $value): string
    {
        $value = (string) $value;
        if (! self::isHtml($value)) {
            return trim($value);
        }
        $t = preg_replace(['#<br\s*/?>#i', '#</(p|h[1-6]|li|blockquote|pre)>#i'], ["\n", "\n"], $value) ?? '';
        $t = preg_replace('#<li[^>]*>#i', '- ', $t) ?? '';
        $t = html_entity_decode(strip_tags($t), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim(preg_replace("/\n{3,}/", "\n\n", $t) ?? '');
    }

    /**
     * Texto largo que llega de un formulario: si viene del editor (HTML) se limpia; si es texto simple se guarda como
     * siempre (sin etiquetas). El mínimo y el máximo se miden en texto visible. $fail recibe el mensaje de error.
     */
    public static function forSave(string $raw, int $min, int $max, callable $fail): string
    {
        if (self::isHtml($raw)) {
            $value = self::clean($raw);
            $len = self::textLength($value);
        } else {
            $value = str_replace("\r\n", "\n", trim(strip_tags($raw)));
            $len = mb_strlen($value);
        }
        if ($len < $min) {
            $fail("Escribe al menos {$min} caracteres.");
        }
        if ($len > $max) {
            $fail("Máximo {$max} caracteres (llevas {$len}).");
        }

        return $value;
    }

    /** Para mostrar: el HTML se limpia otra vez; el texto simple de antes se deja tal cual (la pantalla lo arma). */
    public static function forDisplay(?string $value): ?string
    {
        return $value !== null && self::isHtml($value) ? self::clean($value) : $value;
    }

    /** Resumen en texto plano, cortado en una palabra. */
    public static function excerpt(?string $value, int $max = 200): string
    {
        $plain = trim(preg_replace(['/^#+\s*/m', '/^-\s+/m', '/\s+/'], ['', '', ' '], self::toText($value)) ?? '');
        if (mb_strlen($plain) <= $max) {
            return $plain;
        }
        $cut = mb_substr($plain, 0, $max);

        return rtrim(mb_substr($cut, 0, mb_strrpos($cut, ' ') ?: $max), ' .,;').'…';
    }

    /** Largo del texto visible (los límites de los campos se miden en texto, no en etiquetas). */
    public static function textLength(?string $value): int
    {
        return mb_strlen(self::toText($value));
    }
}
