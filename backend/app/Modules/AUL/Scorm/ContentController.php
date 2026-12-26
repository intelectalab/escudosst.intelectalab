<?php

namespace App\Modules\AUL\Scorm;

use App\Core\Contracts\FileStorage;
use App\Http\Controllers\Controller;
use App\Modules\SUS\Services\AccountsService;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use ZipArchive;

/**
 * Contenido de los paquetes SCORM, solo en el dominio aislado (middleware IsolateContentDomain):
 *  GET /public/scorm/ping                      el dominio llega a este servidor
 *  GET /public/scorm/{token}/_run.html         marco con la API de SCORM (resources/scorm/run.html)
 *  GET /public/scorm/{token}/{archivo}         un archivo del paquete, leído de su .zip
 * El permiso va en la dirección porque aquí no hay sesión ni cookies: dice qué paquete, hasta cuándo y qué página puede mostrarlo.
 */
class ContentController extends Controller
{
    private const TYPES = ['html' => 'text/html', 'htm' => 'text/html', 'xhtml' => 'application/xhtml+xml', 'js' => 'text/javascript', 'mjs' => 'text/javascript', 'css' => 'text/css', 'json' => 'application/json', 'xml' => 'text/xml', 'xsd' => 'text/xml',
        'txt' => 'text/plain', 'vtt' => 'text/vtt', 'svg' => 'image/svg+xml', 'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'gif' => 'image/gif', 'webp' => 'image/webp', 'ico' => 'image/x-icon', 'bmp' => 'image/bmp',
        'woff' => 'font/woff', 'woff2' => 'font/woff2', 'ttf' => 'font/ttf', 'otf' => 'font/otf', 'eot' => 'application/vnd.ms-fontobject', 'mp4' => 'video/mp4', 'm4v' => 'video/mp4', 'webm' => 'video/webm', 'ogv' => 'video/ogg',
        'mp3' => 'audio/mpeg', 'm4a' => 'audio/mp4', 'ogg' => 'audio/ogg', 'wav' => 'audio/wav', 'pdf' => 'application/pdf', 'wasm' => 'application/wasm'];

    public function __construct(private AccountsService $accounts, private FileStorage $storage) {}

    public static function cacheDir(): string
    {
        return storage_path('app/scorm-cache');
    }

    public function ping(): JsonResponse
    {
        return response()->json(['proof' => ContentDomain::proof((string) ContentDomain::host())]);
    }

    public function show(Request $request, string $token, string $path): Response
    {
        $t = RunToken::read('content', $token);
        if ($t === null) {
            return $this->guard(response('El permiso para ver este contenido venció. Vuelve a abrir la lección.', 403, ['Content-Type' => 'text/plain; charset=UTF-8']), 'none');
        }
        $app = (string) $t['o'];
        if ($path === '_run.html') {
            $html = str_replace('__APP_ORIGIN__', (string) json_encode($app, JSON_HEX_TAG | JSON_UNESCAPED_SLASHES), (string) file_get_contents(resource_path('scorm/run.html')));

            return $this->guard(response($html, 200, ['Content-Type' => 'text/html; charset=UTF-8', 'Cache-Control' => 'no-store']), $app);
        }
        $file = $this->extract((string) $t['c'], (string) $t['p'], $path);
        if ($file === null) {
            return $this->guard(response('', 404), $app);
        }
        $type = self::TYPES[strtolower(pathinfo($path, PATHINFO_EXTENSION))] ?? 'application/octet-stream';
        if (str_starts_with($type, 'text/')) {
            // Los paquetes viejos no siempre vienen en UTF-8.
            $sample = filesize($file) < 5 * 1048576 ? (string) file_get_contents($file) : '';
            $type .= '; charset='.($sample === '' || mb_check_encoding($sample, 'UTF-8') ? 'UTF-8' : 'windows-1252');
        }
        $r = new BinaryFileResponse($file, 200, ['Content-Type' => $type], false);
        $r->headers->set('Cache-Control', 'private, max-age=3600');

        return $this->guard($r, $app);
    }

    /** Política propia: el paquete corre su código, pero no sale de su dominio y solo la aplicación puede mostrarlo. */
    private function guard(Response $r, string $app): Response
    {
        $r->headers->set('Content-Security-Policy', "default-src 'self' 'unsafe-inline' 'unsafe-eval' data: blob:; connect-src 'self' data: blob:; frame-src 'self' data: blob:; object-src 'self'; base-uri 'self'; form-action 'self'; frame-ancestors 'self'"
            .($app === 'none' ? '' : ' '.$app));
        $r->headers->set('X-Content-Type-Options', 'nosniff');
        $r->headers->set('Referrer-Policy', 'no-referrer');
        $r->headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=(), payment=(), usb=()');
        $r->headers->remove('Set-Cookie');

        return $r;
    }

    /** Archivo del paquete en el disco de este servidor (copia temporal del .zip y de lo que se va pidiendo). */
    private function extract(string $company, string $package, string $path): ?string
    {
        if (str_contains($path, "\0") || str_contains($path, '\\') || preg_match('#(^|/)\.\.(/|$)#', $path)) {
            return null;
        }
        $p = Cache::remember("aul:scorm-pkg:{$package}", 600, fn () => (array) $this->accounts->withCompany($company, fn (ConnectionInterface $db) => $db->selectOne(
            "select f.bucket, f.object_key, p.package_hash from scorm_packages p join files f on f.id = p.package_file_id and f.deleted_at is null
              where p.id = ? and p.company_id = ? and p.deleted_at is null and p.status in ('ready', 'archived')", [$package, $company])));
        if (empty($p['object_key'])) {
            return null;
        }
        $dir = self::cacheDir().'/'.$package.'-'.substr((string) $p['package_hash'], 0, 12);
        $target = $dir.'/'.sha1($path);
        if (is_file($target)) {
            return $target;
        }
        File::ensureDirectoryExists($dir);
        @touch($dir);
        $zipPath = $dir.'/paquete.zip';
        if (! is_file($zipPath)) {
            $in = $this->storage->readStream((string) $p['bucket'], (string) $p['object_key']);
            if (! is_resource($in)) {
                return null;
            }
            $this->save($in, $zipPath);
        }
        $zip = new ZipArchive;
        if ($zip->open($zipPath, ZipArchive::RDONLY) !== true) {
            return null;
        }
        try {
            $i = $zip->locateName($path);
            $i = $i === false ? $zip->locateName($path, ZipArchive::FL_NOCASE) : $i;   // hechos en Windows: a veces no coinciden las mayúsculas
            $in = $i === false || str_ends_with($path, '/') ? false : $zip->getStreamIndex($i);
            if (! is_resource($in)) {
                return null;
            }
            $this->save($in, $target);
        } finally {
            $zip->close();
        }

        return $target;
    }

    /** Escribe aparte y cambia el nombre al final: dos personas a la vez nunca ven un archivo a medias. @param resource $in */
    private function save($in, string $to): void
    {
        $tmp = $to.'.'.bin2hex(random_bytes(6));
        $out = fopen($tmp, 'wb');
        stream_copy_to_stream($in, $out);
        fclose($out);
        fclose($in);
        rename($tmp, $to);
    }

    /** Borra las copias de paquetes que nadie abrió en una semana. */
    public static function prune(): int
    {
        $n = 0;
        foreach (is_dir(self::cacheDir()) ? File::directories(self::cacheDir()) : [] as $dir) {
            if (filemtime($dir) < time() - 7 * 86400) {
                File::deleteDirectory($dir);
                $n++;
            }
        }

        return $n;
    }
}
