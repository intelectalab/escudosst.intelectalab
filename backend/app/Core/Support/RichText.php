<?php

namespace App\Core\Support;

use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;

/**
 * Texto con formato que se escribe con el editor tipo Word (frontend/components/ui/RichTextEditor.tsx).
 * Se limpia en el servidor antes de guardarlo y antes de mostrarlo: solo pasan etiquetas seguras (párrafos, títulos,
 * negrita, cursiva, subrayado, tachado, listas, citas, enlaces http/https/mailto/tel e imágenes https o del propio
 * sistema). Nada de <script>, <style>, <iframe>, atributos on* ni enlaces javascript:.
 * Del editor solo se conservan las clases de alineación, sangría y tamaño (ql-align-*, ql-indent-*, ql-size-*) y, en
 * <span>, el color de letra y de fondo (style con color/background-color y un color #hex o rgb(); nada más).
 *
 * Los textos que ya existen en texto simple (o con el formato ligero de antes: «## título», «- viñeta») se convierten
 * a HTML al mostrarlos, así siguen viéndose bien sin migrar datos.
 */
class RichText
{
    private const BLOCK_TAGS = ['p', 'h1', 'h2', 'h3', 'h4', 'blockquote', 'li', 'pre'];

    private const INLINE_TAGS = ['br', 'strong', 'b', 'em', 'i', 'u', 's', 'sub', 'sup', 'code', 'span'];

    private const COLOR = '/^(#[0-9a-f]{3}|#[0-9a-f]{6}|rgba?\(\s*\d{1,3}\s*,\s*\d{1,3}\s*,\s*\d{1,3}\s*(,\s*(0|1|0?\.\d+)\s*)?\))$/i';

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
            $c = $c->allowElement($tag, match (true) {
                $tag === 'span' => ['class', 'style'],
                in_array($tag, self::BLOCK_TAGS, true) => ['class'],
                default => [],
            });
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

    /**
     * Columnas de texto largo que se escriben con el editor: las *_html, plantillas de certificados (body_template)
     * y textos de condiciones (política de reembolso de la venta de cursos).
     */
    public static function isRichField(string $name): bool
    {
        return str_ends_with($name, '_html') || in_array($name, ['refund_policy', 'body_template'], true);
    }

    /**
     * Texto legal por secciones (frontend/lib/legalText.ts): las líneas «## N. Título» y el texto simple de antes quedan
     * igual; cada línea con HTML (lo que escribe el editor en la nota inicial o en una sección) se limpia.
     */
    public static function cleanLegal(string $content): string
    {
        $lines = explode("\n", str_replace("\r\n", "\n", $content));

        // Ethical hacking (XSS): una línea con algo que parezca etiqueta y que no sea HTML del editor (p. ej. <svg onload>)
        // no pasa tal cual: se le quitan las etiquetas. «edad < 18» sigue igual.
        return implode("\n", array_map(fn ($l) => match (true) {
            self::isHtml($l) => self::clean($l),
            preg_match('~<\s*[a-z/!?]~i', $l) === 1 => strip_tags($l),
            default => $l,
        }, $lines));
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
        // Clases: solo alineación, sangría y tamaño del editor (una clase del sitio podría tapar la página).
        $out = preg_replace_callback('/\sclass="([^"]*)"/', function ($m) {
            $keep = array_filter(preg_split('/\s+/', $m[1]) ?: [], fn ($c) => preg_match('/^ql-(align-(center|right|justify)|indent-[1-8]|size-(small|large|huge))$/', $c));

            return $keep ? ' class="'.implode(' ', $keep).'"' : '';
        }, $out) ?? '';
        // Estilos: solo color de letra y de fondo con un color válido.
        $out = preg_replace_callback('/\sstyle="([^"]*)"/', function ($m) {
            $keep = self::safeStyle(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'));

            return $keep !== '' ? ' style="'.htmlspecialchars($keep, ENT_QUOTES, 'UTF-8').'"' : '';
        }, $out) ?? '';
        // target solo puede ser _blank (los enlaces ya llevan rel="noopener").
        $out = preg_replace('/\starget="(?!_blank")[^"]*"/', '', $out) ?? '';
        // Párrafos que quedaron vacíos al limpiar (p. ej. donde estaba un <script>).
        $out = preg_replace('#<p>\s*</p>#', '', $out) ?? '';

        return trim($out);
    }

    /** Del atributo style deja solo color y background-color con un color #hex o rgb()/rgba(). */
    public static function safeStyle(string $style): string
    {
        $keep = [];
        foreach (explode(';', $style) as $decl) {
            $p = explode(':', $decl);
            if (count($p) !== 2) {
                continue;
            }
            [$prop, $val] = [strtolower(trim($p[0])), trim($p[1])];
            if (in_array($prop, ['color', 'background-color'], true) && preg_match(self::COLOR, $val)) {
                $keep[] = "{$prop}: {$val}";
            }
        }

        return implode('; ', $keep);
    }

    /**
     * Para un correo: limpio y con los estilos escritos en cada etiqueta (los programas de correo no leen clases ni la
     * hoja de estilos del sitio). Un texto simple de antes se convierte primero a párrafos, así no pierde los saltos de línea.
     */
    public static function forEmail(?string $value): string
    {
        $styles = [
            'h1' => 'margin:22px 0 8px;font-size:19px;color:#0d3b6e;', 'h2' => 'margin:22px 0 8px;font-size:17px;color:#0d3b6e;',
            'h3' => 'margin:18px 0 6px;font-size:16px;color:#0d3b6e;', 'h4' => 'margin:16px 0 6px;font-size:15px;color:#0d3b6e;',
            'p' => 'margin:0 0 14px;', 'ul' => 'margin:0 0 14px;padding-left:20px;', 'ol' => 'margin:0 0 14px;padding-left:20px;',
            'li' => 'margin:4px 0;', 'blockquote' => 'margin:0 0 14px;padding:4px 0 4px 12px;border-left:4px solid #d7dee8;color:#4a5462;',
            'a' => 'color:#1f7fd1;', 'img' => 'max-width:100%;height:auto;', 'span' => '',
        ];
        $byClass = [
            'ql-align-center' => 'text-align:center;', 'ql-align-right' => 'text-align:right;', 'ql-align-justify' => 'text-align:justify;',
            'ql-size-small' => 'font-size:12px;', 'ql-size-large' => 'font-size:20px;', 'ql-size-huge' => 'font-size:28px;line-height:1.25;',
        ];
        for ($i = 1; $i <= 8; $i++) {
            $byClass["ql-indent-{$i}"] = 'padding-left:'.(2 * $i).'em;';
        }

        return preg_replace_callback('/<(h[1-4]|p|ul|ol|li|blockquote|a|img|span)\b([^>]*)>/', function ($m) use ($styles, $byClass) {
            $attrs = $m[2];
            $style = $styles[$m[1]];
            if (preg_match('/\sclass="([^"]*)"/', $attrs, $c)) {
                foreach (explode(' ', $c[1]) as $cls) {
                    $style .= $byClass[$cls] ?? '';
                }
            }
            if (preg_match('/\sstyle="([^"]*)"/', $attrs, $st)) {   // colores del editor (ya filtrados en clean)
                $style .= rtrim($st[1], '; ').';';
                $attrs = str_replace($st[0], '', $attrs);
            }

            return '<'.$m[1].$attrs.($style !== '' ? ' style="'.$style.'"' : '').'>';
        }, self::clean($value)) ?? '';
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

    /** Como forSave, sin imágenes: textos cortos que se publican dentro de una tarjeta (testimonios). */
    public static function forCard(string $raw, int $min, int $max, callable $fail): string
    {
        return self::forSave(preg_replace('#<img\b[^>]*>#i', '', $raw) ?? '', $min, $max, $fail);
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
