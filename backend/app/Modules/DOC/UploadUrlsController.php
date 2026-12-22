<?php

namespace App\Modules\DOC;

use App\Core\Contracts\FileStorage;
use App\Core\Http\ApiProblem;
use App\Core\Http\Middleware\ScanUploads;
use App\Core\Support\LegalParams;
use App\Core\Tenancy\CompanyContext;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

/**
 * Subida directa con URL firmada (docs/08 §12): el archivo no pasa por la API al subirse.
 *  POST /files/upload-urls          {name, mime_type, size_bytes, sha256?, module?} → {id, method: PUT, upload_url, headers, expires_at}
 *  PUT  <upload_url>                el cliente sube los bytes (con B2: directo al bucket; en el servidor propio: ruta firmada)
 *  POST /files/{id}/confirm         {sha256?} → comprueba tamaño, huella y tipo real, y lo deja como POST /files → {id del archivo…}
 *  GET  /files/{id}/download-url    URL firmada de corta duración (signed_url_ttl), igual que POST /files/{id}/link
 * Al confirmar, el archivo pasa por las mismas reglas que POST /files (tipo real, tamaño, almacenamiento del plan, fotos sin
 * EXIF) y se borra la copia de paso. Las subidas sin confirmar vencen con la URL (signed_url_ttl) y se limpian a los 2 días.
 */
class UploadUrlsController extends Controller
{
    public function create(Request $request): JsonResponse
    {
        $d = $request->validate([
            'name' => ['required', 'string', 'max:200'],
            'mime_type' => ['required', 'string', 'in:'.implode(',', array_keys(FilesController::TYPES))],
            'size_bytes' => ['required', 'integer', 'min:1'],
            'sha256' => ['nullable', 'string', 'regex:/^[0-9a-fA-F]{64}$/'],
            'module' => ['nullable', 'string', 'max:10'],
            'entity_type' => ['nullable', 'string', 'max:64'],
            'entity_id' => ['nullable', 'uuid'],
        ], ['mime_type.in' => 'Solo se aceptan PDF, imágenes (JPG, PNG, WEBP), Word o Excel.', 'size_bytes.min' => 'El archivo está vacío.'],
            ['name' => 'nombre', 'mime_type' => 'tipo', 'size_bytes' => 'tamaño']);
        $maxMb = FilesController::maxSizeMb();
        if ($d['size_bytes'] > $maxMb * 1024 * 1024) {
            throw new ApiProblem(422, 'validation_failed', 'Revisa el archivo', "El archivo pesa más de {$maxMb} MB.", ['errors' => ['size_bytes' => ["Máximo {$maxMb} MB."]]]);
        }
        $ctx = app(CompanyContext::class);
        $user = (string) auth()->id();
        $id = (string) Str::uuid7();
        $expires = now()->addMinutes(max(1, (int) LegalParams::number('signed_url_ttl', 10)));
        $disk = (string) config('escudo.files_disk', 'local');
        $files = app(FileStorage::class);
        $direct = $files->supportsSignedUrls($disk);
        $meta = ['name' => $d['name'], 'type' => $d['mime_type'], 'size' => (int) $d['size_bytes'], 'module' => $d['module'] ?? null,
            'entity_type' => $d['entity_type'] ?? null, 'entity_id' => $d['entity_id'] ?? null,
            'sha256' => isset($d['sha256']) ? strtolower($d['sha256']) : null, 'disk' => $direct ? $disk : null, 'key' => $direct ? self::stagingKey($ctx->companyId, $id) : null,
            'expires_at' => $expires->getTimestamp()];
        @mkdir(self::dir($ctx->companyId, $user), 0770, true);
        file_put_contents(self::path($ctx->companyId, $user, $id).'.json', json_encode($meta));

        if ($direct) {
            $signed = $files->temporaryUploadUrl($disk, (string) $meta['key'], $expires, $d['mime_type']);
            $url = (string) $signed['url'];
            $headers = $signed['headers'] + ['Content-Type' => $d['mime_type']];
        } else {
            $url = URL::temporarySignedRoute('files.upload.put', $expires, ['company' => $ctx->companyId, 'user' => $user, 'id' => $id]);
            $headers = ['Content-Type' => $d['mime_type']];
        }

        return response()->json(['data' => ['id' => $id, 'method' => 'PUT', 'upload_url' => $url, 'headers' => $headers, 'expires_at' => $expires->toIso8601String()]], 201);
    }

    /** PUT /public/uploads/{company}/{user}/{id}?expires=&signature= — recibe los bytes en el servidor propio (sin B2). */
    public function put(Request $request, string $company, string $user, string $id): JsonResponse
    {
        $meta = self::meta($company, $user, $id);
        if ($meta['disk'] !== null) {
            throw ApiProblem::notFound('Esta subida va directo al almacenamiento.');
        }
        $body = $request->getContent();
        if ($body === '' || strlen($body) !== $meta['size']) {
            throw new ApiProblem(422, 'validation_failed', 'Revisa el archivo', 'El archivo no tiene el tamaño declarado ('.$meta['size'].' bytes).');
        }
        file_put_contents(self::path($company, $user, $id), $body, LOCK_EX);

        return response()->json(['data' => ['id' => $id, 'received' => strlen($body)]]);
    }

    public function confirm(Request $request, string $id, FilesController $files): JsonResponse
    {
        $ctx = app(CompanyContext::class);
        $user = (string) auth()->id();
        $meta = self::meta($ctx->companyId, $user, $id);
        $local = self::path($ctx->companyId, $user, $id);
        $storage = app(FileStorage::class);
        if ($meta['disk'] !== null) {
            $bytes = $storage->exists($meta['disk'], $meta['key']) ? (string) $storage->get($meta['disk'], $meta['key']) : '';
            file_put_contents($local, $bytes, LOCK_EX);
        }
        clearstatcache(true, $local);
        $size = (int) @filesize($local);
        if ($size !== $meta['size']) {
            throw new ApiProblem(409, 'conflict', 'El archivo no llegó completo', $size === 0 ? 'Aún no se subió el archivo a la URL firmada.'
                : "Llegaron {$size} de {$meta['size']} bytes: vuelve a subirlo.", ['received' => $size]);
        }
        $sha = strtolower(trim((string) ($request->input('sha256') ?? $meta['sha256'] ?? '')));
        if ($sha !== '' && ! hash_equals($sha, hash_file('sha256', $local))) {
            throw new ApiProblem(422, 'validation_failed', 'El archivo cambió', 'La huella SHA-256 no coincide con la declarada: vuelve a subirlo.', ['errors' => ['sha256' => ['No coincide.']]]);
        }
        $upload = new UploadedFile($local, $meta['name'], $meta['type'], null, true);
        $request->files->set('file', $upload);
        $request->merge(['module' => $meta['module'], 'entity_type' => $meta['entity_type'] ?? null, 'entity_id' => $meta['entity_id'] ?? null]);
        try {
            ScanUploads::check($request, 'file', $upload);   // la subida por URL firmada no pasa por el middleware: se revisa aquí

            return $files->store($request);
        } finally {
            @unlink($local);
            @unlink($local.'.json');
            if ($meta['disk'] !== null) {
                $storage->delete($meta['disk'], $meta['key']);
            }
        }
    }

    public function downloadUrl(string $id, FilesController $files): JsonResponse
    {
        return $files->link($id);
    }

    private static function meta(string $company, string $user, string $id): array
    {
        $f = Str::isUuid($id) ? self::path($company, $user, $id).'.json' : '';
        $m = $f !== '' && is_file($f) ? json_decode((string) file_get_contents($f), true) : null;
        if (! $m || ($m['expires_at'] ?? 0) < now()->subDays(2)->getTimestamp()) {
            throw ApiProblem::notFound('Esa subida no existe o venció: pide una URL nueva.');
        }

        return $m;
    }

    private static function stagingKey(string $company, string $id): string
    {
        return "staging/{$company}/{$id}";
    }

    private static function dir(string $company, string $user): string
    {
        return storage_path("app/uploads/{$company}/{$user}");
    }

    private static function path(string $company, string $user, string $id): string
    {
        return self::dir($company, $user).'/'.$id;
    }
}
