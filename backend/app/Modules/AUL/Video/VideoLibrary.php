<?php

namespace App\Modules\AUL\Video;

use App\Core\Http\ApiProblem;
use App\Core\Support\FieldCipher;
use App\Core\Support\LegalParams;
use App\Core\Support\SafeHttp;
use App\Core\Tenancy\CompanyContext;
use App\Modules\AUL\AulAlerts;
use App\Http\Controllers\Controller;
use App\Modules\AUL\AulaParams;
use App\Modules\AUL\AulaPlatform;
use App\Modules\AUL\Forum\ForumAccess;
use App\Modules\AUL\Forum\Forums;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use RuntimeException;

/**
 * Videos propios de la empresa y su cuenta de video (SCR-AUL-20 a 22, DA-69):
 *  GET    /aul/admin/video                          conexiones (sin claves), videos, minutos del mes y formulario de cada proveedor
 *  POST   /aul/admin/video/connections              conectar {provider, name, signed_playback_enabled, token_ttl_seconds?, upload_max_mb?, fields{}, secrets{}}
 *  PUT    /aul/admin/video/connections/{id}         (una clave vacía conserva la anterior)
 *  POST   /aul/admin/video/connections/{id}/test    prueba las claves; bien probada queda activa
 *  POST   /aul/admin/video/connections/{id}/default la que se usa para los videos nuevos
 *  POST   /aul/admin/video/connections/{id}/toggle  apagar o volver a encender
 *  DELETE /aul/admin/video/connections/{id}         solo si no guarda videos
 *  POST   /aul/admin/video/assets                   preparar una subida {title, bytes, mime, connection_id?, course_id?, duration?, thumbnail?}
 *  POST   /aul/admin/video/assets/{id}/uploaded     el navegador terminó de subir
 *  POST   /aul/admin/video/assets/{id}/refresh      preguntar al proveedor cómo va
 *  POST   /aul/admin/video/assets/{id}/retry        volver a procesar uno que falló, sin subirlo otra vez (si el proveedor aún lo tiene)
 *  POST   /aul/admin/video/assets/{id}/archive      {archive} guardarlo aparte: no se ofrece para lecciones nuevas y las que ya lo usan siguen
 *  PUT    /aul/admin/video/assets/{id}              cambiar el nombre
 *  GET    /aul/admin/video/assets/{id}/playback     verlo (personal del aula)
 *  DELETE /aul/admin/video/assets/{id}              borrarlo también del proveedor; solo si ninguna lección lo usa
 * El video conserva su proveedor aunque la empresa cambie el suyo por defecto.
 */
class VideoLibrary extends Controller
{
    private const MIMES = ['video/mp4', 'video/webm', 'video/quicktime', 'video/x-matroska', 'video/x-msvideo', 'video/mpeg'];

    public function index(): JsonResponse
    {
        $this->staff();
        $conns = array_map(fn ($c) => $this->view($c), DB::select('select * from media_connections where deleted_at is null order by is_default desc, name'));
        $assets = DB::select(
            "select a.id, a.title, a.provider, a.media_connection_id, a.processing_status, a.processing_error, a.duration_seconds, a.size_mb, a.plays_count, a.last_played_at, a.created_at, a.status, a.thumbnail_url, u.full_name as uploaded_by,
                    (select coalesce(sum(s.video_seconds), 0) / 60 from learning_activity_sessions s join course_lessons l on l.id = s.lesson_id where l.media_asset_id = a.id and s.deleted_at is null)::int as minutes
               from media_assets a left join users u on u.id = a.uploaded_by where a.deleted_at is null order by a.created_at desc");
        $uses = [];
        foreach (DB::select('select l.media_asset_id as aid, c.id, c.title from course_lessons l join courses c on c.id = l.course_id and c.deleted_at is null where l.deleted_at is null and l.media_asset_id is not null order by c.title') as $r) {
            $uses[$r->aid][$r->id] = ['id' => $r->id, 'title' => $r->title];
        }
        foreach ($assets as $a) {
            $a->courses = array_values($uses[$a->id] ?? []);
        }
        $form = [];
        foreach (VideoProviders::FORM as $code => $f) {
            $one = fn (array $g) => array_map(fn ($k, $x) => ['key' => $k, 'label' => $x[0], 'hint' => $x[1], 'required' => $x[2]], array_keys($g), array_values($g));
            $form[] = ['code' => $code, 'name' => VideoProviders::NAMES[$code], 'signed' => $f['signed'], 'note' => $f['note'], 'fields' => $one($f['fields']), 'secrets' => $one($f['secrets'])];
        }

        return response()->json(['data' => ['connections' => $conns, 'assets' => $assets, 'usage' => VideoUsage::month(DB::connection(), $this->company()), 'providers' => $form,
            'courses' => DB::select("select id, title, media_connection_id from courses where company_id is not null and deleted_at is null and status in ('draft', 'published') order by title"),
            'provider_default' => AulaPlatform::get('aul.video_provider_default'), 'ttl_default' => self::ttlDefault(), 'max_mb' => self::platformMaxMb(),
            'can' => ['connect' => ForumAccess::has('media_connections.create'), 'edit' => ForumAccess::has('media_connections.update'), 'disconnect' => ForumAccess::has('media_connections.delete'), 'test' => ForumAccess::has('media_connections.verify'),
                'upload' => ForumAccess::has('media_assets.create'), 'rename' => ForumAccess::has('media_assets.update'), 'delete' => ForumAccess::has('media_assets.delete')]]]);
    }

    /** GET /aul/video/usage?month=AAAA-MM: minutos vistos y espacio por mes, curso y video (ESC-AUL-27). */
    public function usage(Request $request): JsonResponse
    {
        $this->staff();
        $d = $request->validate(['month' => ['nullable', 'date_format:Y-m']]);

        return response()->json(['data' => VideoUsage::report(DB::connection(), $this->company(), $d['month'] ?? now('America/Lima')->format('Y-m'))]);
    }

    // ------------------------------------------------------------------ Conexiones

    public function connect(Request $request): JsonResponse
    {
        return $this->saveConnection($request, null);
    }

    public function updateConnection(Request $request, string $id): JsonResponse
    {
        return $this->saveConnection($request, $this->conn($id));
    }

    private function saveConnection(Request $request, ?object $c): JsonResponse
    {
        $this->staff();
        $d = $request->validate([
            'provider' => [$c ? 'nullable' : 'required', Rule::in(array_keys(VideoProviders::NAMES))], 'name' => ['required', 'string', 'min:2', 'max:80'],
            'signed_playback_enabled' => ['boolean'], 'token_ttl_seconds' => ['nullable', 'integer', 'between:60,86400'], 'upload_max_mb' => ['nullable', 'integer', 'between:1,20480'],
            'fields' => ['array'], 'fields.*' => ['nullable', 'string', 'max:300'], 'secrets' => ['array'], 'secrets.*' => ['nullable', 'string', 'max:6000'],
        ], ['provider.required' => 'Elige el proveedor.', 'provider.in' => 'Elige un proveedor de la lista.', 'name.required' => 'Ponle un nombre a la conexión.', 'name.min' => 'El nombre es muy corto.',
            'token_ttl_seconds.between' => 'Escribe entre 60 y 86400 segundos.', 'upload_max_mb.between' => 'Escribe entre 1 y 20480 MB.']);
        $provider = $c->provider ?? $d['provider'];
        $form = VideoProviders::FORM[$provider];
        $signed = $form['signed'] && ($d['signed_playback_enabled'] ?? true);
        $fields = [];
        foreach (array_keys($form['fields']) as $k) {
            $fields[$k] = trim((string) ($d['fields'][$k] ?? '')) ?: null;
        }
        $fields = $this->checkFields($fields);
        $given = array_filter(array_map(fn ($v) => trim((string) $v), array_intersect_key($d['secrets'] ?? [], $form['secrets'])), fn ($v) => $v !== '');
        // Las claves guardadas no viajan a otra dirección ni a otra cuenta: si cambian, hay que pegarlas de nuevo.
        $moved = $c ? array_filter(['api_base_url', 'library_id', 'playback_hostname', 'storage_bucket'], fn ($k) => array_key_exists($k, $fields) && $fields[$k] !== $c->{$k}) : [];
        if ($moved && array_intersect($moved, ['api_base_url', 'library_id', 'storage_bucket']) && DB::selectOne('select 1 as ok from media_assets where media_connection_id = ? and deleted_at is null', [$c->id])) {
            throw new ApiProblem(409, 'conflict', 'Conexión con videos', 'Esta cuenta ya guarda videos de tus cursos. Para usar otra cuenta, crea una conexión nueva: los videos actuales siguen en la suya.');
        }
        $secrets = $moved ? $given : $given + ($c ? VideoProviders::secrets($c) : []);
        foreach (VideoProviders::missing($provider, $fields, $secrets, $signed) as $k) {
            $isSecret = isset($form['secrets'][$k]);
            throw Forums::invalid(($isSecret ? 'secrets.' : 'fields.').$k, $isSecret && $moved ? 'Cambiaste los datos de la cuenta: pega de nuevo sus claves.' : 'Falta: '.($form[$isSecret ? 'secrets' : 'fields'][$k][0]).'.');
        }
        if (DB::selectOne('select 1 as ok from media_connections where lower(name) = lower(?) and deleted_at is null and id is distinct from ?::uuid', [trim($d['name']), $c?->id])) {
            throw Forums::invalid('name', 'Ya tienes una conexión con ese nombre.');
        }
        // Cambiar datos o claves pide volver a probar; cambiar solo el nombre o los límites, no.
        $same = $c && ! $given && ! $moved && (bool) $c->signed_playback_enabled === $signed;
        $row = $fields + ['name' => trim($d['name']), 'signed_playback_enabled' => $signed ? 'true' : 'false', 'token_ttl_seconds' => $d['token_ttl_seconds'] ?? $c->token_ttl_seconds ?? self::ttlDefault(),
            'upload_max_mb' => $d['upload_max_mb'] ?? null, 'credentials_enc' => FieldCipher::encrypt((string) json_encode($secrets)), 'status' => $same ? $c->status : 'pending', 'updated_by' => ForumAccess::me()];
        $id = DB::transaction(function () use ($c, $row, $provider, $given) {
            if ($c) {
                DB::table('media_connections')->where('id', $c->id)->update($row);
                $id = $c->id;
            } else {
                $first = ! DB::selectOne('select 1 as ok from media_connections where is_default and deleted_at is null');
                $row += ['company_id' => $this->company(), 'provider' => $provider, 'credentials_secret_ref' => 'app-encrypted://media_connections/credentials_enc', 'is_default' => $first ? 'true' : 'false', 'created_by' => ForumAccess::me()];
                $id = DB::selectOne('insert into media_connections ('.implode(', ', array_keys($row)).') values ('.implode(', ', array_fill(0, count($row), '?')).') returning id', array_values($row))->id;
            }
            // En la bitácora: qué cambió, nunca las claves.
            Forums::audit('aul.video_connection_saved', 'media_connections', $id, ['provider' => $provider, 'name' => $row['name'], 'secrets_changed' => array_keys($given)]);

            return $id;
        });

        return response()->json(['data' => $this->view($this->conn($id))], $c ? 200 : 201);
    }

    /** @param array<string, ?string> $f @return array<string, ?string> */
    private function checkFields(array $f): array
    {
        if (! empty($f['api_base_url'])) {
            $f['api_base_url'] = rtrim($f['api_base_url'], '/');
            try {
                SafeHttp::check($f['api_base_url']);
            } catch (RuntimeException $e) {
                throw Forums::invalid('fields.api_base_url', $e->getMessage());
            }
        }
        if (! empty($f['playback_hostname'])) {
            $f['playback_hostname'] = strtolower(rtrim((string) preg_replace('#^https?://#i', '', $f['playback_hostname']), '/'));
            if (! preg_match('/^(?=.{4,200}$)([a-z0-9]([a-z0-9\-]{0,61}[a-z0-9])?\.)+[a-z]{2,}$/', $f['playback_hostname'])) {
                throw Forums::invalid('fields.playback_hostname', 'Escribe solo el dominio, sin https:// ni carpetas.');
            }
            if (array_key_exists('library_id', $f) && ! str_ends_with($f['playback_hostname'], '.cloudflarestream.com')) {
                throw Forums::invalid('fields.playback_hostname', 'El dominio de Cloudflare Stream termina en .cloudflarestream.com');
            }
        }
        if (! empty($f['library_id']) && ! preg_match('/^[A-Za-z0-9]{1,64}$/', $f['library_id'])) {
            throw Forums::invalid('fields.library_id', 'El id lleva solo letras y números.');
        }
        if (! empty($f['storage_bucket']) && ! preg_match('/^[A-Za-z0-9][A-Za-z0-9.\-_]{1,62}$/', $f['storage_bucket'])) {
            throw Forums::invalid('fields.storage_bucket', 'Escribe solo el nombre del bucket.');
        }
        if (! empty($f['storage_region']) && ! preg_match('/^[a-z0-9\-]{2,40}$/', $f['storage_region'])) {
            throw Forums::invalid('fields.storage_region', 'La región lleva minúsculas, números y guiones. Por ejemplo: us-east-1.');
        }
        foreach (array_filter(array_map('trim', explode(',', (string) ($f['allowed_domains'] ?? '')))) as $h) {
            if (! preg_match('/^([a-z0-9]([a-z0-9\-]{0,61}[a-z0-9])?\.)+[a-z]{2,}$/i', $h)) {
                throw Forums::invalid('fields.allowed_domains', "«{$h}» no es un dominio. Escribe, por ejemplo: aula.miempresa.pe");
            }
        }

        return $f;
    }

    public function test(string $id): JsonResponse
    {
        $this->staff();
        $c = $this->conn($id);
        try {
            $msg = VideoProviders::host($c)->test();
            DB::update("update media_connections set status = case when status = 'disabled' then status else 'active' end, last_tested_at = now(), last_error = null, updated_by = ? where id = ?", [ForumAccess::me(), $c->id]);

            return response()->json(['data' => ['ok' => true, 'message' => $msg]]);
        } catch (RuntimeException $e) {
            $msg = mb_substr($e->getMessage(), 0, 300);
            DB::update("update media_connections set status = case when status = 'disabled' then status else 'error' end, last_tested_at = now(), last_error = ?, updated_by = ? where id = ?", [$msg, ForumAccess::me(), $c->id]);

            return response()->json(['data' => ['ok' => false, 'message' => $msg]]);
        }
    }

    public function makeDefault(string $id): JsonResponse
    {
        $this->staff();
        $c = $this->conn($id);
        DB::transaction(function () use ($c) {
            DB::update('update media_connections set is_default = false, updated_by = ? where is_default and deleted_at is null and id <> ?', [ForumAccess::me(), $c->id]);
            DB::update('update media_connections set is_default = true, updated_by = ? where id = ?', [ForumAccess::me(), $c->id]);
            Forums::audit('aul.video_connection_default', 'media_connections', $c->id, ['name' => $c->name]);
        });

        return response()->json(['data' => ['id' => $c->id]]);
    }

    public function toggle(string $id): JsonResponse
    {
        $this->staff();
        $c = $this->conn($id);
        $to = $c->status === 'disabled' ? 'pending' : 'disabled';
        DB::update('update media_connections set status = ?, updated_by = ? where id = ?', [$to, ForumAccess::me(), $c->id]);
        Forums::audit('aul.video_connection_status', 'media_connections', $c->id, ['name' => $c->name, 'to' => $to]);

        return response()->json(['data' => ['id' => $c->id, 'status' => $to]]);
    }

    public function disconnect(string $id): JsonResponse
    {
        $this->staff();
        $c = $this->conn($id);
        if ((int) DB::selectOne('select count(*) as n from media_assets where media_connection_id = ? and deleted_at is null', [$c->id])->n > 0) {
            throw new ApiProblem(409, 'conflict', 'Conexión con videos', 'Hay videos guardados en esa cuenta: bórralos primero o apaga la conexión para que no reciba más.');
        }
        DB::transaction(function () use ($c) {
            DB::update('update media_connections set deleted_at = now(), is_default = false, credentials_enc = null, updated_by = ? where id = ?', [ForumAccess::me(), $c->id]);
            Forums::audit('aul.video_connection_deleted', 'media_connections', $c->id, ['name' => $c->name]);
        });

        return response()->json(['data' => ['deleted' => true]]);
    }

    // ------------------------------------------------------------------ Videos

    public function createAsset(Request $request): JsonResponse
    {
        $this->staff();
        $d = $request->validate(['title' => ['required', 'string', 'min:2', 'max:150'], 'bytes' => ['required', 'integer', 'min:1'], 'mime' => ['required', Rule::in(self::MIMES)],
            'connection_id' => ['nullable', 'uuid'], 'course_id' => ['nullable', 'uuid'], 'duration' => ['nullable', 'integer', 'between:1,86400'],
            'thumbnail' => ['nullable', 'string', 'max:40000', 'regex:#^data:image/jpeg;base64,[A-Za-z0-9+/]+=*$#']],
            ['title.required' => 'Escribe el nombre del video.', 'mime.in' => 'Elige un archivo de video (MP4, MOV, WebM, MKV, AVI o MPEG).', 'bytes.min' => 'El archivo está vacío.']);
        // La cuenta: la elegida; si no, la del curso; si no, la de la empresa para los videos nuevos.
        $own = $d['connection_id'] ?? (empty($d['course_id']) ? null : DB::selectOne('select media_connection_id as id from courses where id = ? and deleted_at is null', [$d['course_id']])?->id);
        $c = $own ? $this->conn($own) : DB::selectOne('select * from media_connections where is_default and deleted_at is null');
        if (! $c || $c->status !== 'active') {
            throw new ApiProblem(409, 'no_video_provider', 'Falta la cuenta de video', $c ? "La conexión «{$c->name}» no está activa: pruébala primero." : 'Conecta primero la cuenta de video de tu empresa.');
        }
        if ($c->provider === 's3_compatible' && ! in_array($d['mime'], ['video/mp4', 'video/webm', 'video/quicktime'], true)) {
            throw Forums::invalid('mime', 'En almacenamiento propio el video se ve tal como se sube: usa MP4.');
        }
        $max = array_filter([$c->upload_max_mb, self::platformMaxMb()]);
        if ($max && $d['bytes'] > min($max) * 1048576) {
            throw Forums::invalid('bytes', 'El video pesa más de '.min($max).' MB.');
        }
        try {
            $up = VideoProviders::host($c)->createUpload(trim($d['title']), (int) $d['bytes'], $d['mime']);
        } catch (RuntimeException $e) {
            throw new ApiProblem(502, 'video_provider_error', 'No se pudo empezar la subida', $e->getMessage());
        }
        $id = DB::selectOne("insert into media_assets (company_id, media_connection_id, provider, title, external_id, size_mb, duration_seconds, thumbnail_url, uploaded_by, processing_status, created_by, updated_by)
                             values (?, ?, ?, ?, ?, ?, ?, ?, ?, 'uploading', ?, ?) returning id",
            [$this->company(), $c->id, $c->provider, trim($d['title']), $up['external_id'], max(0.01, round($d['bytes'] / 1048576, 2)), $d['duration'] ?? null, $d['thumbnail'] ?? null, ForumAccess::me(), ForumAccess::me(), ForumAccess::me()])->id;
        Forums::audit('aul.video_upload_started', 'media_assets', $id, ['title' => trim($d['title']), 'provider' => $c->provider]);

        return response()->json(['data' => ['id' => $id, 'upload' => $up['upload']]], 201);
    }

    public function uploaded(string $id): JsonResponse
    {
        $this->staff();
        $a = $this->asset($id);
        if (in_array($a->processing_status, ['pending', 'uploading'], true)) {
            DB::update("update media_assets set processing_status = 'processing', updated_by = ? where id = ?", [ForumAccess::me(), $a->id]);
        }

        return $this->refresh($id);
    }

    public function refresh(string $id): JsonResponse
    {
        $this->staff();
        $a = $this->asset($id);
        try {
            self::sync(DB::connection(), $a, $this->conn($a->media_connection_id));
        } catch (RuntimeException $e) {
            throw new ApiProblem(502, 'video_provider_error', 'El proveedor no respondió', $e->getMessage());
        }
        $a = $this->asset($id);

        return response()->json(['data' => ['id' => $a->id, 'processing_status' => $a->processing_status, 'processing_error' => $a->processing_error, 'duration_seconds' => $a->duration_seconds]]);
    }

    public function retry(string $id): JsonResponse
    {
        $this->staff();
        $a = $this->asset($id);
        if ($a->processing_status !== 'error') {
            throw new ApiProblem(409, 'conflict', 'No hace falta', 'Este video no tiene un error.');
        }
        $c = $this->conn($a->media_connection_id);
        try {
            $again = VideoProviders::host($c)->retry($a);
            DB::update("update media_assets set processing_status = 'processing', processing_error = null, updated_by = ? where id = ?", [ForumAccess::me(), $a->id]);
            if (! $again) {
                self::sync(DB::connection(), $this->asset($id), $c, notify: false);
            }
        } catch (RuntimeException $e) {
            throw new ApiProblem(409, 'video_retry_failed', 'No se pudo volver a procesar', $e->getMessage().' Bórralo y súbelo de nuevo.');
        }
        $a = $this->asset($id);
        if ($a->processing_status === 'error') {
            throw new ApiProblem(409, 'video_retry_failed', 'No se pudo volver a procesar', 'El proveedor sigue diciendo que el video falló. Bórralo y súbelo de nuevo.');
        }
        Forums::audit('aul.video_retry', 'media_assets', $a->id, ['title' => $a->title, 'provider' => $a->provider]);

        return response()->json(['data' => ['id' => $a->id, 'processing_status' => $a->processing_status]]);
    }

    public function archive(Request $request, string $id): JsonResponse
    {
        $this->staff();
        $a = $this->asset($id);
        $to = $request->validate(['archive' => ['required', 'boolean']])['archive'] ? 'archived' : 'active';
        DB::update('update media_assets set status = ?, updated_by = ? where id = ?', [$to, ForumAccess::me(), $a->id]);
        Forums::audit('aul.video_status', 'media_assets', $a->id, ['title' => $a->title, 'to' => $to]);

        return response()->json(['data' => ['id' => $a->id, 'status' => $to]]);
    }

    public function rename(Request $request, string $id): JsonResponse
    {
        $this->staff();
        $a = $this->asset($id);
        $d = $request->validate(['title' => ['required', 'string', 'min:2', 'max:150']], ['title.required' => 'Escribe el nombre del video.', 'title.min' => 'El nombre es muy corto.']);
        DB::update('update media_assets set title = ?, updated_by = ? where id = ?', [trim($d['title']), ForumAccess::me(), $a->id]);

        return response()->json(['data' => ['id' => $a->id]]);
    }

    public function watch(string $id): JsonResponse
    {
        $this->staff();

        return response()->json(['data' => self::play($this->asset($id))]);
    }

    public function destroy(string $id): JsonResponse
    {
        $this->staff();
        $a = $this->asset($id);
        if ($c = DB::selectOne('select c.title from course_lessons l join courses c on c.id = l.course_id and c.deleted_at is null where l.media_asset_id = ? and l.deleted_at is null limit 1', [$a->id])) {
            throw new ApiProblem(409, 'conflict', 'Video en uso', "Lo usa el curso «{$c->title}»: quita primero esa lección.");
        }
        try {
            VideoProviders::host($this->conn($a->media_connection_id))->delete($a);
        } catch (RuntimeException $e) {
            // Si el proveedor ya no lo tiene (o la subida nunca terminó), se quita igual de la lista.
            if (! str_contains($e->getMessage(), 'no encuentra') && $a->processing_status !== 'error') {
                throw new ApiProblem(502, 'video_provider_error', 'No se pudo borrar', $e->getMessage());
            }
        }
        DB::update('update media_assets set deleted_at = now(), updated_by = ? where id = ?', [ForumAccess::me(), $a->id]);
        Forums::audit('aul.video_deleted', 'media_assets', $a->id, ['title' => $a->title, 'provider' => $a->provider]);

        return response()->json(['data' => ['deleted' => true]]);
    }

    // ------------------------------------------------------------------ Uso desde el aula

    /** Video listo para ponerlo en una lección. */
    public static function ready(string $id): object
    {
        $a = Str::isUuid($id) ? DB::selectOne("select * from media_assets where id = ? and deleted_at is null and status = 'active'", [$id]) : null;
        if (! $a || $a->processing_status !== 'ready') {
            throw Forums::invalid('media_asset_id', $a ? 'Ese video todavía no está listo.' : 'Elige un video de tu biblioteca.');
        }

        return $a;
    }

    /**
     * Permiso para ver el video: vale lo que dura más el margen de la conexión; después el enlace deja de servir.
     *
     * @return array{kind: string, url: string, expires_at: string}
     */
    public static function play(object $a): array
    {
        if ($a->processing_status !== 'ready') {
            throw new ApiProblem(409, 'video_not_ready', 'Video en proceso', 'El video todavía se está procesando. Vuelve en unos minutos.');
        }
        $c = DB::selectOne('select * from media_connections where id = ?', [$a->media_connection_id]);
        $expires = time() + (int) $c->token_ttl_seconds + (int) $a->duration_seconds;
        try {
            return VideoProviders::host($c)->playback($a, $expires) + ['expires_at' => gmdate('c', $expires)];
        } catch (RuntimeException $e) {
            report($e);
            throw new ApiProblem(502, 'video_provider_error', 'El video no está disponible', 'No se pudo abrir el video en este momento. Avisa a quien administra el curso.');
        }
    }

    /** ¿Puede el participante bajar los videos de este curso? Manda el curso; si no dice nada, la empresa (P-112). */
    public static function downloadable(?bool $course): bool
    {
        return $course ?? AulaParams::flag('aul.video_download_allowed');
    }

    /** Enlace temporal para bajar el video. */
    public static function download(object $a): string
    {
        if ($a->processing_status !== 'ready' || ! in_array($a->provider, VideoProviders::DOWNLOADS, true)) {
            throw new ApiProblem(409, 'video_not_downloadable', 'Sin descarga', 'Este video no se puede descargar.');
        }
        $c = DB::selectOne('select * from media_connections where id = ?', [$a->media_connection_id]);
        try {
            $url = VideoProviders::host($c)->download($a, time() + 3600);
        } catch (RuntimeException $e) {
            report($e);
            throw new ApiProblem(502, 'video_provider_error', 'No se pudo descargar', 'El proveedor de video no entregó el archivo. Avisa a quien administra el curso.');
        }

        return $url ?? throw new ApiProblem(409, 'video_download_preparing', 'Preparando la descarga', 'El archivo se está preparando. Inténtalo en unos minutos.');
    }

    /** Trae del proveedor cómo va un video. */
    public static function sync(ConnectionInterface $db, object $a, object $c, bool $notify = true): void
    {
        if (in_array($a->processing_status, ['ready', 'error'], true)) {
            return;
        }
        $s = VideoProviders::host($c)->status($a);
        // «Subiendo» según el proveedor no hace retroceder un video cuya subida ya terminó en el navegador; a los dos días sin llegar, es una subida abandonada.
        $status = $s['status'] === 'uploading' ? (strtotime($a->created_at) < time() - 172800 ? 'error' : $a->processing_status) : $s['status'];
        $error = $status !== 'error' ? null : ($s['status'] === 'uploading' ? 'La subida no terminó. Bórralo y súbelo de nuevo.' : mb_substr((string) $s['error'], 0, 300));
        $db->update("update media_assets set processing_status = ?, processing_error = ?, ready_at = case when ? = 'ready' then now() end, external_id = coalesce(?, external_id), playback_id = coalesce(?, playback_id),
                duration_seconds = coalesce(?::int, duration_seconds), width = coalesce(?::int, width), height = coalesce(?::int, height), size_mb = coalesce(?::numeric, size_mb) where id = ?",
            [$status, $error, $status, $s['external_id'] ?? null, $s['playback_id'] ?? null, $s['duration'] ?? null, $s['width'] ?? null, $s['height'] ?? null, ! empty($s['size']) ? max(0.01, round($s['size'] / 1048576, 2)) : null, $a->id]);
        if ($status === 'error' && $notify) {
            AulAlerts::note($db, $a->company_id, 'aul.video_failed', $a->id, $a->uploaded_by, null, 'Un video no se pudo preparar', "«{$a->title}»: {$error}", '/m/aul/videos', 'normal', 'aul.video_failed:'.$a->id.':'.now()->format('YmdH'));
        }
    }

    /** Revisión de cada hora: los videos que nadie está mirando en pantalla también terminan de procesarse. */
    public static function syncPending(ConnectionInterface $db, string $company): void
    {
        $rows = $db->select("select * from media_assets where company_id = ? and deleted_at is null and processing_status in ('pending', 'uploading', 'processing') order by updated_at limit 5", [$company]);
        foreach ($rows as $a) {
            $c = $db->selectOne("select * from media_connections where id = ? and deleted_at is null and status <> 'disabled'", [$a->media_connection_id]);
            try {
                if ($c) {
                    self::sync($db, $a, $c);
                }
            } catch (RuntimeException) {
                // el proveedor no respondió: se vuelve a intentar en la próxima hora
            }
        }
    }

    public static function ttlDefault(): int
    {
        return max(60, min(86400, (int) LegalParams::number('aul.video_signed_token_ttl_seconds', 600)));
    }

    private static function platformMaxMb(): ?int
    {
        $v = AulaPlatform::get('aul.video_upload_max_mb');

        return is_numeric($v) && (int) $v > 0 ? (int) $v : null;
    }

    // ------------------------------------------------------------------ Apoyo

    private function view(object $c): array
    {
        $secrets = VideoProviders::secrets($c);
        $form = VideoProviders::FORM[$c->provider];
        if (! ForumAccess::has('media_connections.read')) {
            // Quien sube videos necesita saber a qué cuenta van, no sus datos.
            return ['id' => $c->id, 'provider' => $c->provider, 'provider_name' => VideoProviders::NAMES[$c->provider], 'name' => $c->name, 'status' => $c->status, 'is_default' => (bool) $c->is_default, 'upload_max_mb' => $c->upload_max_mb];
        }

        return ['id' => $c->id, 'provider' => $c->provider, 'provider_name' => VideoProviders::NAMES[$c->provider], 'name' => $c->name, 'status' => $c->status, 'is_default' => (bool) $c->is_default,
            'signed_playback_enabled' => $form['signed'] && $c->signed_playback_enabled, 'token_ttl_seconds' => (int) $c->token_ttl_seconds, 'upload_max_mb' => $c->upload_max_mb, 'last_tested_at' => $c->last_tested_at, 'last_error' => $c->last_error,
            'fields' => array_intersect_key((array) $c, $form['fields']),
            // De las claves solo se dice si están y, en las largas, cómo terminan.
            'secrets_set' => array_map(fn ($k) => empty($secrets[$k]) ? null : (strlen($secrets[$k]) >= 16 && $k !== 'signing_private_key' ? '•••'.substr($secrets[$k], -4) : '•••'), array_combine($ks = array_keys($form['secrets']), $ks))];
    }

    private function conn(string $id): object
    {
        return DB::selectOne('select * from media_connections where id = ? and deleted_at is null', [$id]) ?? throw ApiProblem::notFound('Esa conexión no existe.');
    }

    private function asset(string $id): object
    {
        return DB::selectOne('select * from media_assets where id = ? and deleted_at is null', [$id]) ?? throw ApiProblem::notFound('Ese video no existe.');
    }

    private function staff(): void
    {
        ForumAccess::staffCourses('x');   // personal del aula: el participante no ve la biblioteca
    }

    private function company(): string
    {
        return (string) app(CompanyContext::class)->companyId;
    }
}
