<?php

namespace App\Modules\DOC;

use App\Core\Http\ApiProblem;
use App\Core\Tenancy\CompanyContext;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;

/**
 * RN-OFF-06: subida reanudable de las fotos guardadas sin conexión. La app manda el archivo por partes; si se corta la señal,
 * pregunta cuánto llegó y sigue desde ahí en vez de volver a empezar. Al terminar, el archivo pasa por las mismas reglas que
 * POST /files (tipo, tamaño, almacenamiento del plan, sin EXIF).
 *  POST /files/uploads                 {name, type, size, module?} → {id, received: 0}
 *  GET  /files/uploads/{id}            → {id, received}
 *  PUT  /files/uploads/{id}?offset=N   cuerpo: los bytes desde N → {id, received}
 *  POST /files/uploads/{id}/complete   → igual que POST /files
 * Las partes quedan en el disco del servidor, separadas por empresa y usuario; las de más de 2 días se borran solas.
 */
class ResumableUploads extends Controller
{
    private const MAX_CHUNK = 2 * 1024 * 1024;

    public function start(Request $request): JsonResponse
    {
        $d = $request->validate(['name' => ['required', 'string', 'max:200'], 'type' => ['required', 'string', 'max:120'], 'size' => ['required', 'integer', 'min:1'], 'module' => ['nullable', 'string', 'max:10'],
            'entity_type' => ['nullable', 'string', 'max:64'], 'entity_id' => ['nullable', 'uuid']],
            ['size.min' => 'El archivo está vacío.']);
        $maxMb = FilesController::maxSizeMb();
        if ($d['size'] > $maxMb * 1024 * 1024) {
            throw new ApiProblem(422, 'validation_failed', 'Revisa el archivo', "El archivo pesa más de {$maxMb} MB.", ['errors' => ['size' => ["Máximo {$maxMb} MB."]]]);
        }
        $this->sweep();
        $id = (string) Str::uuid7();
        @mkdir($this->dir(), 0770, true);
        file_put_contents($this->path($id).'.json', json_encode(['name' => $d['name'], 'type' => $d['type'], 'size' => (int) $d['size'], 'module' => $d['module'] ?? null,
            'entity_type' => $d['entity_type'] ?? null, 'entity_id' => $d['entity_id'] ?? null]));
        touch($this->path($id));

        return response()->json(['data' => ['id' => $id, 'received' => 0]], 201);
    }

    public function status(string $id): JsonResponse
    {
        $this->meta($id);

        return response()->json(['data' => ['id' => $id, 'received' => $this->received($id)]]);
    }

    public function chunk(Request $request, string $id): JsonResponse
    {
        $meta = $this->meta($id);
        $received = $this->received($id);
        $offset = (int) $request->query('offset', '-1');
        if ($offset !== $received) {
            // La parte no sigue a lo que ya llegó (p. ej. se reenvió): la app retoma desde lo recibido.
            throw new ApiProblem(409, 'conflict', 'La subida va en otro punto', 'Retoma la subida desde lo recibido.', ['received' => $received]);
        }
        $body = $request->getContent();
        if ($body === '' || strlen($body) > self::MAX_CHUNK || $received + strlen($body) > $meta['size']) {
            throw new ApiProblem(422, 'validation_failed', 'Revisa la parte', 'La parte del archivo no es válida.');
        }
        file_put_contents($this->path($id), $body, FILE_APPEND | LOCK_EX);

        return response()->json(['data' => ['id' => $id, 'received' => $this->received($id)]]);
    }

    public function complete(Request $request, string $id, FilesController $files): JsonResponse
    {
        $meta = $this->meta($id);
        if ($this->received($id) !== $meta['size']) {
            throw new ApiProblem(409, 'conflict', 'Falta parte del archivo', 'Aún no llega todo el archivo: sigue la subida.', ['received' => $this->received($id)]);
        }
        $request->files->set('file', new UploadedFile($this->path($id), $meta['name'], $meta['type'], null, true));
        $request->merge(['module' => $meta['module'], 'entity_type' => $meta['entity_type'] ?? null, 'entity_id' => $meta['entity_id'] ?? null]);
        try {
            return $files->store($request);
        } finally {
            @unlink($this->path($id));
            @unlink($this->path($id).'.json');
        }
    }

    private function meta(string $id): array
    {
        $f = $this->path($id).'.json';
        if (! is_file($f)) {
            throw ApiProblem::notFound('Esa subida ya no existe: vuelve a subir el archivo.');
        }

        return json_decode((string) file_get_contents($f), true);
    }

    private function received(string $id): int
    {
        clearstatcache(true, $this->path($id));

        return (int) @filesize($this->path($id));
    }

    private function dir(): string
    {
        return storage_path('app/uploads/'.app(CompanyContext::class)->companyId.'/'.auth()->id());
    }

    private function path(string $id): string
    {
        return $this->dir().'/'.$id;
    }

    /** Borra las subidas abandonadas (más de 2 días) del usuario. */
    private function sweep(): void
    {
        foreach (glob($this->dir().'/*') ?: [] as $f) {
            if (filemtime($f) < time() - 2 * 86400) {
                @unlink($f);
            }
        }
    }
}
