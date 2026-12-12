<?php

namespace App\Modules\MAP;

use App\Core\Http\ApiProblem;
use App\Core\Support\ImageClean;
use App\Core\Support\UploadGuard;
use App\Http\Controllers\Controller;
use App\Modules\SUS\Services\AccountsService;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * M-MAP RN-MAP-07: biblioteca controlada de pictogramas (NTP 399.010-1). Global; la mantiene el administrador de la plataforma
 * y se carga vacía (no se precargan códigos ni imágenes).
 * Plataforma (ve el equipo; cambia solo el Dueño; cada cambio queda en la bitácora):
 *  GET  /internal/catalogs/map-pictograms               lista (sin la imagen)
 *  POST /internal/catalogs/map-pictograms               {ntp_code, name, marker_type, image?, is_active?}
 *  POST /internal/catalogs/map-pictograms/{id}          mismo cuerpo (multipart), para cambiarlo
 *  GET  /internal/catalogs/map-pictograms/{id}/image
 * Empresa:
 *  GET  /map/pictograms                                 activos con imagen (los que puede elegir el editor)
 *  GET  /map/pictograms/{id}/image
 */
class PictogramsController extends Controller
{
    public const TYPES = ['hazard', 'mandatory', 'prohibition', 'warning', 'evacuation', 'emergency_equipment', 'first_aid', 'assembly_point', 'fire'];

    public function __construct(private readonly AccountsService $accounts) {}

    public function index(): JsonResponse
    {
        return response()->json(['data' => DB::connection('platform')->select(
            'select id, ntp_code, name, marker_type, is_active, image_data is not null as has_image, updated_at from map_pictograms where deleted_at is null order by marker_type, ntp_code')]);
    }

    public function save(Request $request, ?string $id = null): JsonResponse
    {
        $db = DB::connection('platform');
        $before = $id ? ($this->find($db, $id)) : null;
        $d = $request->validate([
            'ntp_code' => [$before ? 'sometimes' : 'required', 'string', 'max:40'],
            'name' => [$before ? 'sometimes' : 'required', 'string', 'max:160'],
            'marker_type' => [$before ? 'sometimes' : 'required', 'in:'.implode(',', self::TYPES)],
            'is_active' => ['sometimes', 'boolean'],
            'image' => ['nullable', 'file', 'max:512'],
        ], ['ntp_code.required' => 'Pon el código NTP del pictograma.', 'name.required' => 'Pon el nombre del pictograma.', 'image.max' => 'La imagen pesa más de 512 KB.']);
        $fields = [];
        foreach (['ntp_code', 'name', 'marker_type'] as $k) {
            if (array_key_exists($k, $d)) {
                $fields[$k] = trim((string) $d[$k]);
            }
        }
        if (array_key_exists('is_active', $d)) {
            $fields['is_active'] = $request->boolean('is_active');
        }
        if (isset($fields['ntp_code']) && $db->selectOne('select 1 as ok from map_pictograms where upper(ntp_code) = upper(?) and deleted_at is null and id <> coalesce(?::uuid, uuidv7())', [$fields['ntp_code'], $id])) {
            throw new ApiProblem(422, 'validation_failed', 'Revisa los datos', 'Ya existe un pictograma con ese código NTP.', ['errors' => ['ntp_code' => ['Ya existe un pictograma con ese código NTP.']]]);
        }
        if ($file = $request->file('image')) {
            $mime = UploadGuard::realMime($file);
            if (! in_array($mime, ['image/png', 'image/jpeg', 'image/webp'], true)) {
                throw new ApiProblem(422, 'validation_failed', 'Revisa la imagen', 'La imagen debe ser PNG, JPG o WEBP.', ['errors' => ['image' => ['La imagen debe ser PNG, JPG o WEBP.']]]);
            }
            ImageClean::uploaded($file, $mime, 'image');   // docs/10 §6: sin EXIF
            $fields['image_mime'] = $mime;
        }
        $actor = (string) auth()->id();
        $sets = [];
        $binds = [];
        foreach ($fields as $k => $v) {
            $sets[] = $k;
            $binds[] = is_bool($v) ? ($v ? 'true' : 'false') : $v;
        }
        if ($before) {
            $id = $before->id;
            if ($sets) {
                $db->update('update map_pictograms set '.implode(', ', array_map(fn ($k) => "{$k} = ?", $sets)).', updated_by = ? where id = ?', [...$binds, $actor, $id]);
            }
        } else {
            $id = (string) Str::uuid7();
            $db->insert('insert into map_pictograms (id, '.implode(', ', $sets).', created_by, updated_by) values (?, '.implode(', ', array_fill(0, count($sets), '?')).', ?, ?)', [$id, ...$binds, $actor, $actor]);
        }
        if ($file ?? null) {
            $pdo = $db->getPdo();
            $st = $pdo->prepare('update map_pictograms set image_data = :img where id = :id');
            $st->bindValue(':img', file_get_contents($file->getRealPath()), \PDO::PARAM_LOB);
            $st->bindValue(':id', $id);
            $st->execute();
        }
        $this->accounts->audit($actor, $before ? 'map_pictogram_updated' : 'map_pictogram_created', 'map_pictograms', $id,
            array_diff_key($fields, ['image_mime' => true]) + ['image' => isset($fields['image_mime'])]);

        return response()->json(['data' => ['id' => $id]], $before ? 200 : 201);
    }

    public function platformImage(string $id): Response
    {
        return $this->image(DB::connection('platform'), $id, false);
    }

    /** Para la empresa: pictogramas activos con imagen (el editor elige de ellos). */
    public function active(): JsonResponse
    {
        return response()->json(['data' => DB::select(
            'select id, ntp_code, name, marker_type from map_pictograms where deleted_at is null and is_active and image_data is not null order by marker_type, ntp_code')]);
    }

    public function companyImage(string $id): Response
    {
        return $this->image(DB::connection(), $id, true);
    }

    /** ¿La biblioteca tiene pictogramas activos con imagen para ese tipo de marcador? */
    public static function libraryHas(string $type): bool
    {
        return (bool) DB::selectOne('select 1 as ok from map_pictograms where marker_type = ? and is_active and image_data is not null and deleted_at is null limit 1', [$type]);
    }

    public static function validCode(string $type, string $code): bool
    {
        return $code !== '' && (bool) DB::selectOne('select 1 as ok from map_pictograms where marker_type = ? and upper(ntp_code) = upper(?) and is_active and image_data is not null and deleted_at is null', [$type, $code]);
    }

    private function image(ConnectionInterface $db, string $id, bool $activeOnly): Response
    {
        $p = Str::isUuid($id) ? $db->selectOne('select image_data, image_mime from map_pictograms where id = ? and deleted_at is null'.($activeOnly ? ' and is_active' : ''), [$id]) : null;
        if (! $p || $p->image_data === null) {
            throw ApiProblem::notFound('El pictograma no existe o no tiene imagen.');
        }
        $bytes = is_resource($p->image_data) ? stream_get_contents($p->image_data) : (string) $p->image_data;

        return response($bytes, 200, ['Content-Type' => $p->image_mime ?: 'image/png', 'Cache-Control' => 'private, max-age=3600', 'X-Content-Type-Options' => 'nosniff']);
    }

    private function find(ConnectionInterface $db, string $id): object
    {
        return (Str::isUuid($id) ? $db->selectOne('select * from map_pictograms where id = ? and deleted_at is null', [$id]) : null) ?? throw ApiProblem::notFound('El pictograma no existe.');
    }
}
