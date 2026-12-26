<?php

namespace App\Modules\AUL\Scorm;

use App\Core\Http\ApiProblem;
use DOMDocument;
use DOMElement;
use DOMXPath;
use ZipArchive;

/**
 * Lee y revisa un paquete sin descomprimirlo en el disco (ESC-AUL-28, RN-AUL-45): su manifiesto, estándar y edición, partes y
 * recurso de lanzamiento. Aquí SCORM; cmi5, xAPI y AICC en OtherManifests. El contenido del paquete es de un tercero: nada se ejecuta ni se escribe fuera del .zip.
 */
final class PackageReader
{
    private const MAX_ENTRIES = 20000;

    private const MAX_UNPACKED = 1024 * 1024 * 1024;   // 1 GB: descarta los .zip «bomba»

    private const MAX_MANIFEST = 5 * 1024 * 1024;

    /** Dirección que sale del paquete. */
    public const OUTSIDE = '#^[a-z][a-z0-9+.\-]*:|^//|(^|/)\.\.(/|$)#i';

    /**
     * Lo que ni siquiera es un paquete reconocible se rechaza con su motivo; lo demás devuelve el informe (errors vacío = listo).
     *
     * @return array{standard: string, edition: ?string, identifier: ?string, title: ?string, entry_href: ?string, sco_count: int, mastery_score: ?float, max_seconds: ?int, errors: list<string>, warnings: list<string>, files: int, scos: list<array{id: string, title: string, href: string}>}
     */
    public static function read(string $path): array
    {
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw self::reject('El archivo no es un .zip válido o está dañado.');
        }
        try {
            $names = self::entries($zip);
            foreach (['imsmanifest.xml', 'cmi5.xml', 'tincan.xml'] as $file) {
                if (! isset($names[$file])) {
                    continue;
                }
                if ($names[$file] > self::MAX_MANIFEST) {
                    throw self::reject('El manifiesto del paquete es demasiado grande.');
                }
                $xml = (string) $zip->getFromName($file);

                return match ($file) {
                    'cmi5.xml' => OtherManifests::cmi5($xml, $names),
                    'tincan.xml' => OtherManifests::tincan($xml, $names),
                    default => self::manifest($xml, $names),
                };
            }
            if ($aicc = OtherManifests::aiccFiles($names)) {
                return OtherManifests::aicc($zip, $aicc, $names);
            }
            foreach (array_keys($names) as $n) {
                if (preg_match('#/(imsmanifest|cmi5|tincan)\.xml$#', $n, $m)) {
                    throw self::reject("El manifiesto {$m[1]}.xml está dentro de una carpeta: vuelve a comprimir el contenido, no la carpeta que lo contiene.");
                }
            }
            throw self::reject('Falta el manifiesto (imsmanifest.xml, cmi5.xml, tincan.xml o los archivos de AICC): el .zip no es un paquete que el aula pueda abrir.');
        } finally {
            $zip->close();
        }
    }

    /** Abre un manifiesto sin salir a internet ni aceptar definiciones externas. */
    public static function xml(string $xml, string $root, string $file): DOMXPath
    {
        $doc = new DOMDocument;
        $before = libxml_use_internal_errors(true);
        $ok = $xml !== '' && $doc->loadXML($xml, LIBXML_NONET | LIBXML_COMPACT);
        libxml_clear_errors();
        libxml_use_internal_errors($before);
        if (! $ok || $doc->doctype !== null || strcasecmp((string) $doc->documentElement?->localName, $root) !== 0) {
            throw self::reject("El manifiesto {$file} no se puede leer.");
        }

        return new DOMXPath($doc);
    }

    /** @return array<string, int> nombre => tamaño descomprimido */
    private static function entries(ZipArchive $zip): array
    {
        if ($zip->numFiles > self::MAX_ENTRIES) {
            throw self::reject('El paquete trae demasiados archivos.');
        }
        $out = [];
        $total = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $s = $zip->statIndex($i);
            $name = (string) ($s['name'] ?? '');
            if ($name === '' || str_contains($name, '\\') || str_contains($name, "\0") || str_starts_with($name, '/') || preg_match('#(^|/)\.\.(/|$)#', $name)) {
                throw self::reject('El paquete trae rutas de archivo no permitidas.');
            }
            if (($s['encryption_method'] ?? 0) !== 0) {
                throw self::reject('El paquete está protegido con contraseña: súbelo sin ella.');
            }
            if (($total += (int) $s['size']) > self::MAX_UNPACKED) {
                throw self::reject('El paquete descomprimido es demasiado grande.');
            }
            $out[$name] = (int) $s['size'];
        }

        return $out;
    }

    private static function manifest(string $xml, array $names): array
    {
        $x = self::xml($xml, 'manifest', 'imsmanifest.xml');
        $doc = $x->document;
        $text = fn (string $q, ?DOMElement $from = null) => ($n = $x->query($q, $from)?->item(0)) ? trim($n->textContent) : null;
        [$standard, $edition] = self::standard($x, (string) $text("/*/*[local-name()='metadata']/*[local-name()='schemaversion']"), $xml);

        $resources = [];
        foreach ($x->query("/*/*[local-name()='resources']/*[local-name()='resource']") ?: [] as $r) {
            /** @var DOMElement $r */
            $base = self::attr($r->parentNode instanceof DOMElement ? $r->parentNode : null, 'base').self::attr($r, 'base');
            $resources[$r->getAttribute('identifier')] = ['type' => strtolower(self::attr($r, 'scormtype')), 'href' => $r->getAttribute('href') === '' ? null : self::attr($doc->documentElement, 'base').$base.$r->getAttribute('href')];
        }
        $scos = array_filter($resources, fn ($r) => $r['type'] === 'sco');
        $errors = $warnings = [];
        if (! $scos) {
            $errors[] = 'El manifiesto no declara ningún contenido ejecutable (SCO).';
        }

        // Recurso de lanzamiento: el del primer ítem de la organización por defecto que apunta a un recurso.
        $default = $text("/*/*[local-name()='organizations']/@default");
        $org = null;
        foreach ($x->query("/*/*[local-name()='organizations']/*[local-name()='organization']") ?: [] as $o) {
            /** @var DOMElement $o */
            if ($org === null || ($default && $o->getAttribute('identifier') === $default)) {
                $org = $o;
            }
        }
        $item = $org ? $x->query(".//*[local-name()='item'][@identifierref]", $org)?->item(0) : null;
        $launch = $item instanceof DOMElement ? ($resources[$item->getAttribute('identifierref')]['href'] ?? null) : null;
        $launch ??= reset($scos)['href'] ?? null;
        if ($launch === null) {
            $errors[] = 'El manifiesto no indica el recurso de lanzamiento (el archivo con que se abre el curso).';
        } elseif (preg_match(self::OUTSIDE, $launch)) {
            $errors[] = 'El recurso de lanzamiento apunta fuera del paquete.';
            $launch = null;
        } elseif (! isset($names[rawurldecode((string) strtok($launch, '?#'))])) {
            $errors[] = 'El recurso de lanzamiento «'.mb_substr($launch, 0, 120).'» no está en el paquete.';
        }
        // Partes que se abren: los ítems de la organización que apuntan a un contenido del paquete, en su orden.
        $parts = [];
        foreach ($org ? ($x->query(".//*[local-name()='item'][@identifierref]", $org) ?: []) : [] as $n => $it) {
            /** @var DOMElement $it */
            $href = $resources[$it->getAttribute('identifierref')]['href'] ?? null;
            if ($href === null || preg_match(self::OUTSIDE, $href) || ! isset($names[rawurldecode((string) strtok($href, '?#'))])) {
                continue;
            }
            $params = trim($it->getAttribute('parameters'));
            if ($params !== '' && preg_match('/^[?&#]?[\w\-.~%=&+,;:@!$()*\/]{1,1000}$/', $params)) {
                $href .= $params[0] === '#' ? $params : (str_contains($href, '?') ? '&' : '?').ltrim($params, '?&');
            }
            $id = mb_substr($it->getAttribute('identifier') ?: 'parte-'.($n + 1), 0, 200);
            $parts[$id] ??= ['id' => $id, 'title' => mb_substr((string) $text("./*[local-name()='title']", $it), 0, 200) ?: 'Parte '.(count($parts) + 1), 'href' => $href];
        }
        if (! $parts && $launch !== null) {
            $parts['default'] = ['id' => 'default', 'title' => 'Contenido', 'href' => $launch];
        }
        if (count($scos) > 1) {
            $warnings[] = 'El paquete trae '.count($scos).' contenidos (SCO).';
        }

        $mastery = $item instanceof DOMElement ? ($text("./*[local-name()='masteryscore']", $item)
            ?? (is_numeric($m = $text(".//*[local-name()='minNormalizedMeasure']", $item)) ? (string) ((float) $m * 100) : null)) : null;

        return ['standard' => $standard, 'edition' => $edition, 'identifier' => mb_substr($doc->documentElement->getAttribute('identifier'), 0, 200) ?: null,
            'title' => $org ? (mb_substr((string) $text("./*[local-name()='title']", $org), 0, 200) ?: null) : null, 'entry_href' => $launch, 'sco_count' => max(1, count($scos)),
            'mastery_score' => is_numeric($mastery) && abs((float) $mastery) <= 9999 ? round((float) $mastery, 2) : null,
            'max_seconds' => $item instanceof DOMElement ? self::seconds((string) ($text("./*[local-name()='maxtimeallowed']", $item) ?? $text(".//*[local-name()='limitConditions']/@attemptAbsoluteDurationLimit", $item))) : null,
            'errors' => $errors, 'warnings' => $warnings, 'files' => count($names), 'scos' => array_values($parts)];
    }

    /** @return array{0: string, 1: ?string} */
    private static function standard(DOMXPath $x, string $version, string $xml): array
    {
        if ($version === '1.2') {
            return ['scorm_12', null];
        }
        if (preg_match('/2004\s*(2nd|3rd|4th)/i', $version, $m)) {
            return ['scorm_2004', strtolower($m[1])];
        }
        if (strcasecmp($version, 'CAM 1.3') === 0) {
            return ['scorm_2004', '2nd'];
        }
        // Algunos programas omiten la versión: el espacio de nombres de SCORM 1.2 no deja dudas; el de 2004 no dice la edición.
        if ($version === '' && str_contains($xml, 'adlcp_rootv1p2')) {
            return ['scorm_12', null];
        }
        throw self::reject($version === '' && str_contains($xml, 'adlcp_v1p3') ? 'El manifiesto es de SCORM 2004, pero no dice la edición (2.ª, 3.ª o 4.ª).'
            : 'El manifiesto no declara un estándar que el aula reciba: SCORM 1.2 o SCORM 2004.');
    }

    /** Atributo por su nombre sin prefijo ni mayúsculas (scormtype en 1.2, scormType en 2004, xml:base). */
    private static function attr(?DOMElement $e, string $name): string
    {
        foreach ($e->attributes ?? [] as $a) {
            if (strcasecmp($a->localName, $name) === 0) {
                return trim($a->value);
            }
        }

        return '';
    }

    /** «0000:30:00» (1.2) o «PT30M» (2004) en segundos. */
    private static function seconds(string $v): ?int
    {
        if (preg_match('/^(\d{2,4}):(\d{2}):(\d{2})(\.\d+)?$/', $v, $m)) {
            $s = (int) $m[1] * 3600 + (int) $m[2] * 60 + (int) $m[3];
        } elseif (preg_match('/^P(?:(\d+)D)?(?:T(?:(\d+)H)?(?:(\d+)M)?(?:(\d+)(?:\.\d+)?S)?)?$/', $v, $m)) {
            $s = (int) ($m[1] ?? 0) * 86400 + (int) ($m[2] ?? 0) * 3600 + (int) ($m[3] ?? 0) * 60 + (int) ($m[4] ?? 0);
        }

        return ! empty($s) ? $s : null;
    }

    private static function reject(string $msg): ApiProblem
    {
        return new ApiProblem(422, 'validation_failed', 'No es un paquete válido', $msg, ['errors' => ['file' => [$msg]]]);
    }
}
