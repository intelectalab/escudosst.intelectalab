<?php

namespace App\Core\Http\Middleware;

use App\Core\Http\ApiProblem;
use App\Core\Support\Antivirus;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * docs/10 §6 «Subida de archivos: antivirus». Todo archivo que llega a la API se revisa con ClamAV antes de que el módulo
 * lo lea o lo guarde. Con virus se rechaza (422) y queda en el registro técnico (sin el archivo). Si el antivirus está
 * configurado pero no responde, la subida se rechaza (503): no se guarda nada sin revisar. Sin CLAMAV_HOST no hace nada.
 */
class ScanUploads
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! Antivirus::enabled() || ! $request->files->count()) {
            return $next($request);
        }
        foreach ($this->files($request->allFiles()) as $field => $file) {
            self::check($request, $field, $file);
        }

        return $next($request);
    }

    /**
     * Revisa un archivo que no llegó como subida de la petición (p. ej. el que se subió por URL firmada y se confirma
     * después): mismo resultado que el middleware (422 con virus, 503 si el antivirus no responde). Sin antivirus, nada.
     */
    public static function check(Request $request, string $field, UploadedFile $file): void
    {
        if (! Antivirus::enabled()) {
            return;
        }
        try {
            $virus = Antivirus::scan((string) $file->getRealPath());
        } catch (\RuntimeException $e) {
            Log::warning('antivirus_unavailable', ['path' => $request->path(), 'error' => $e->getMessage()]);
            throw new ApiProblem(503, 'antivirus_unavailable', 'No pudimos revisar el archivo',
                'El antivirus no respondió y por seguridad no guardamos archivos sin revisar. Inténtalo de nuevo en unos minutos.');
        }
        if ($virus !== null) {
            Log::warning('upload_virus_found', ['path' => $request->path(), 'field' => $field, 'virus' => $virus, 'user' => $request->user()?->id]);
            $msg = 'El archivo tiene un virus ('.$virus.') y no se guardó. Revisa tu equipo con un antivirus.';
            throw new ApiProblem(422, 'validation_failed', 'Archivo con virus', $msg, ['errors' => [$field => [$msg]]]);
        }
    }

    /**
     * Archivos de la petición, también los de listas (file[], fotos.0…), con el nombre de su campo.
     *
     * @param  array<mixed>  $files
     * @return iterable<string, UploadedFile>
     */
    private function files(array $files, string $prefix = ''): iterable
    {
        foreach ($files as $key => $f) {
            $name = $prefix === '' ? (string) $key : "{$prefix}.{$key}";
            if ($f instanceof UploadedFile) {
                if ($f->isValid()) {
                    yield $name => $f;
                }
            } elseif (is_array($f)) {
                yield from $this->files($f, $name);
            }
        }
    }
}
