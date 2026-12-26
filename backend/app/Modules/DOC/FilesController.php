<?php

namespace App\Modules\DOC;

use App\Core\Auth\Permissions;
use App\Core\Contracts\FileStorage;
use App\Core\Http\ApiProblem;
use App\Core\Support\FileKey;
use App\Core\Support\ImageClean;
use App\Core\Support\LegalParams;
use App\Core\Support\UploadGuard;
use App\Core\Tenancy\CompanyContext;
use App\Core\Tenancy\DbContext;
use App\Http\Controllers\Controller;
use App\Modules\AUL\Forum\ForumAccess;
use App\Modules\CTR\ContractorStatus;
use App\Modules\REC\RecordsService;
use App\Modules\REC\Registry;
use App\Modules\SUS\Services\PlanLimits;
use App\Modules\TRB\WorkerSelf;
use App\Modules\VUL\MedicalAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Archivos de la empresa (evidencias, fotos, planos, documentos):
 *  POST /files        subir {file, module?} → {id, original_name, mime_type, size_bytes}
 *  GET  /files/{id}   ver o descargar (solo la empresa dueña, por RLS)
 *
 * - Tipos permitidos: PDF, imágenes (JPG, PNG, WEBP), Word, Excel; hasta file_max_size_mb (sin valor, 15 MB).
 * - Se guarda su huella SHA-256 (integridad) y quién lo subió. Las fotos se re-codifican sin EXIF (docs/10 §6).
 * - Los archivos de módulos médicos se marcan is_medical y solo los descargan roles con permiso sensible y la clave médica vigente.
 */
class FilesController extends Controller
{
    /** Tipos aceptados (por su contenido real) y su extensión. */
    public const TYPES = [
        'application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
    ];

    public function store(Request $request): JsonResponse
    {
        $file = $request->file('file');
        if (! $file || ! $file->isValid()) {
            throw new ApiProblem(422, 'validation_failed', 'Revisa el archivo', 'Elige un archivo.', ['errors' => ['file' => ['Elige un archivo.']]]);
        }
        $mime = UploadGuard::realMime($file);
        $ext = self::TYPES[$mime] ?? null;
        if (! $ext) {
            throw new ApiProblem(422, 'validation_failed', 'Revisa el archivo', 'Solo se aceptan PDF, imágenes (JPG, PNG, WEBP), Word o Excel.',
                ['errors' => ['file' => ['Tipo de archivo no permitido.']]]);
        }
        $maxMb = self::maxSizeMb();
        if ($file->getSize() > $maxMb * 1024 * 1024) {
            throw new ApiProblem(422, 'validation_failed', 'Revisa el archivo', "El archivo pesa más de {$maxMb} MB.", ['errors' => ['file' => ["Máximo {$maxMb} MB."]]]);
        }
        $module = strtoupper(substr((string) $request->input('module', ''), 0, 3)) ?: null;
        $entityType = preg_replace('/[^a-z0-9_]/', '', strtolower((string) $request->input('entity_type', ''))) ?: null;
        $entityId = Str::isUuid((string) $request->input('entity_id', '')) ? (string) $request->input('entity_id') : null;
        $id = self::put($file, $mime, $ext, $module, $entityType, $entityId);

        return response()->json(['data' => ['id' => $id, 'original_name' => $file->getClientOriginalName(), 'mime_type' => $mime, 'size_bytes' => (int) filesize((string) $file->getRealPath())]], 201);
    }

    /**
     * RN-DOC-07: tamaño máximo parametrizado (file_max_size_mb, parámetro de la plataforma por definir); mientras no tenga
     * valor rige el tope técnico de 15 MB.
     */
    public static function maxSizeMb(): int
    {
        $v = trim(LegalParams::text('file_max_size_mb', ''));

        return preg_match('/^\d{1,4}$/', $v) && (int) $v > 0 ? (int) $v : 15;
    }

    /**
     * Guarda un archivo subido en el almacenamiento de la empresa activa (con su huella SHA-256) y devuelve su id.
     * Lo usan otros módulos que conservan el archivo original (p. ej. la carga masiva de trabajadores).
     */
    public static function put(UploadedFile $file, string $mime, string $ext, ?string $module = null, ?string $entityType = null, ?string $entityId = null): string
    {
        // docs/03 §8: con el almacenamiento del plan lleno no se suben más archivos (los ya subidos siguen disponibles).
        PlanLimits::assertCanCreate('storage', (int) $file->getSize());
        // Ergonomía, teletrabajo e informes psicosociales agregados (PSI) no son datos clínicos. Un adjunto clínico no se guarda en
        // esta base (ck_files_1): va en la historia médica, con su propia clave.
        if ($module && $module !== 'PSI' && in_array($module, Permissions::MEDICAL_MODULES, true)) {
            throw new ApiProblem(422, 'validation_failed', 'No se adjunta aquí', 'Los archivos de salud se guardan en la historia médica del trabajador, no en esta ficha.');
        }
        $medical = false;
        // docs/10 §6: las fotos se guardan re-codificadas, sin EXIF (ubicación, equipo, fecha).
        $clean = ImageClean::uploaded($file, $mime);
        $size = (int) filesize((string) $file->getRealPath());   // ya re-codificada
        $ctx = app(CompanyContext::class);
        $disk = config('escudo.files_disk', 'local');
        $id = (string) Str::uuid7();
        $path = FileKey::forCompany($ctx->companyId, $module, $entityId ?: $entityType, $id, $ext);
        $stream = fopen($file->getRealPath(), 'rb');
        app(FileStorage::class)->writeStream($disk, $path, $stream);
        is_resource($stream) && fclose($stream);

        DB::insert(
            "insert into files (id, company_id, bucket, object_key, original_name, mime_type, size_bytes, sha256, module_code, entity_type, entity_id, status, exif_stripped,
                                uploaded_by, is_medical, created_by, updated_by)
             values (?, ?, ?, ?, ?, ?, ?, decode(?, 'hex'), ?, ?, ?, 'available', ?, ?, ?, ?, ?)",
            [$id, $ctx->companyId, $disk, $path, mb_substr($file->getClientOriginalName(), 0, 200), $mime, $size, hash_file('sha256', $file->getRealPath()),
                $module, $entityType, $entityId, $clean ? 'true' : 'false', (string) auth()->id(), $medical ? 'true' : 'false', (string) auth()->id(), (string) auth()->id()]
        );

        return $id;
    }

    public function show(Request $request, string $id): StreamedResponse
    {
        return self::stream($this->readable($id, $request));
    }

    /**
     * GET /files/{id}/preview?w=  imagen para mostrar en pantalla (plano del mapa de riesgos, M-MAP §7 paso 1: imagen o PDF).
     * Una imagen se entrega tal cual; de un PDF se dibuja la primera página en PNG (pdftoppm), de w píxeles de ancho
     * (miniaturas de SCR-MAP-01 con w pequeño; el plano del editor, del teléfono y del afiche con el ancho por defecto).
     */
    public function preview(Request $request, string $id): Response
    {
        $f = $this->readable($id, $request);
        if ($f->mime_type !== 'application/pdf') {
            return self::stream($f);
        }
        $w = max(120, min(3000, (int) $request->query('w', 2000)));
        $png = self::pdfFirstPage(app(FileStorage::class)->get($f->bucket, $f->object_key) ?? '', $w);
        if ($png === null) {
            throw new ApiProblem(422, 'validation_failed', 'No se pudo leer el PDF', 'No pudimos dibujar la primera página del PDF. Sube el plano como imagen (PNG o JPG) o como otro PDF.');
        }

        return response($png, 200, ['Content-Type' => 'image/png', 'Cache-Control' => 'private, max-age=3600', 'X-Content-Type-Options' => 'nosniff']);
    }

    /** Primera página de un PDF en PNG de $width píxeles de ancho, o null si no se puede dibujar. */
    public static function pdfFirstPage(string $pdf, int $width): ?string
    {
        if ($pdf === '' || ! is_executable('/usr/bin/pdftoppm')) {
            return null;
        }
        $dir = sys_get_temp_dir().'/plan-'.bin2hex(random_bytes(6));
        @mkdir($dir, 0700);
        file_put_contents("{$dir}/in.pdf", $pdf);
        try {
            $r = Process::timeout(60)->run(['/usr/bin/pdftoppm', '-png', '-f', '1', '-l', '1', '-singlefile', '-scale-to-x', (string) $width, '-scale-to-y', '-1', "{$dir}/in.pdf", "{$dir}/p"]);
            $out = "{$dir}/p.png";

            return $r->successful() && is_file($out) ? (string) file_get_contents($out) : null;
        } finally {
            array_map('unlink', glob("{$dir}/*") ?: []);
            @rmdir($dir);
        }
    }

    /**
     * El archivo, si existe en la empresa y el usuario lo puede ver (salud solo con permiso sensible; el trabajador solo lo suyo).
     * Decisión de seguridad (grupo B): un adjunto médico (is_medical) pide además la clave médica vigente, igual que los
     * datos clínicos de EMO, VMD y DES (cabecera X-Reauth-Token o X-Medical-Reauth; sin ella, 401 reauth_required), y su
     * apertura queda en sensitive_access_logs. Los archivos que no son médicos no cambian.
     */
    private function readable(string $id, Request $request): object
    {
        $f = Str::isUuid($id) ? DB::selectOne("select * from files where id = ? and deleted_at is null and status = 'available'", [$id]) : null;
        if (! $f) {
            throw ApiProblem::notFound('El archivo no existe o es de otra empresa.');
        }
        if ($f->is_medical && ! array_filter(Permissions::effective(), fn ($p) => str_ends_with($p, '.read_sensitive'))) {
            throw ApiProblem::forbidden('Es un archivo de salud: solo lo ve el personal autorizado.');
        }
        if (app(CompanyContext::class)->roleCode === 'worker' ? ! $this->workerMayRead($f) : ! $this->memberMayRead($f)) {
            throw ApiProblem::forbidden('Este archivo no es tuyo.');
        }
        if ($f->is_medical) {
            $reauth = MedicalAccess::reauthId($request);
            MedicalAccess::audit('medical_file', $f->id, null, 'download', $reauth, 'Adjunto médico');
        }

        return $f;
    }

    /**
     * RN-DOC-07: enlace de descarga firmado y de corta duración (signed_url_ttl minutos), para abrir o compartir el archivo
     * sin la sesión (p. ej. en otra pestaña o en el celular). Pasado el tiempo deja de funcionar. Los archivos médicos no
     * tienen enlace: se abren con la reautenticación médica.
     */
    public function link(string $id): JsonResponse
    {
        $f = Str::isUuid($id) ? DB::selectOne("select * from files where id = ? and deleted_at is null and status = 'available'", [$id]) : null;
        if (! $f) {
            throw ApiProblem::notFound('El archivo no existe o es de otra empresa.');
        }
        if ($f->is_medical) {
            throw ApiProblem::forbidden('Los archivos de salud no tienen enlace de descarga: se abren con la clave adicional.');
        }
        if (app(CompanyContext::class)->roleCode === 'worker' ? ! $this->workerMayRead($f) : ! $this->memberMayRead($f)) {
            throw ApiProblem::forbidden('Este archivo no es tuyo.');
        }
        $minutes = max(1, (int) LegalParams::number('signed_url_ttl', 10));
        $expires = now()->addMinutes($minutes);
        $url = URL::temporarySignedRoute('public.files.signed', $expires, ['company' => $f->company_id, 'id' => $f->id]);
        $ctx = app(CompanyContext::class);
        DB::insert("insert into audit_logs (company_id, actor_user_id, actor_role, actor_type, action, module_code, entity_type, entity_id, changes) values (?, ?, ?, 'user', 'export', 'DOC', 'files', ?, ?::jsonb)",
            [$ctx->companyId, (string) auth()->id(), $ctx->roleCode, $f->id, json_encode(['signed_link_minutes' => $minutes])]);

        return response()->json(['data' => ['url' => $url, 'expires_at' => $expires->toIso8601String(), 'minutes' => $minutes]]);
    }

    /** GET /public/files/{company}/{id}?expires=&signature= — descarga con el enlace firmado (sin sesión). */
    public function signed(string $company, string $id): StreamedResponse
    {
        if (! Str::isUuid($company) || ! Str::isUuid($id)) {
            throw ApiProblem::notFound('El archivo no existe.');
        }

        return DB::transaction(function () use ($company, $id) {
            DbContext::setCompany($company);
            $f = DB::selectOne("select * from files where id = ? and deleted_at is null and status = 'available' and not is_medical", [$id]);
            if (! $f) {
                throw ApiProblem::notFound('El archivo ya no está disponible.');
            }

            return self::stream($f);
        });
    }

    public static function stream(object $f): StreamedResponse
    {
        $name = str_replace('"', '', (string) ($f->original_name ?: 'archivo'));

        return app(FileStorage::class)->response($f->bucket, $f->object_key, $name, [
            'Content-Type' => $f->mime_type,
            'Content-Disposition' => ((str_starts_with($f->mime_type, 'image/') && $f->mime_type !== 'image/svg+xml') || $f->mime_type === 'application/pdf' ? 'inline' : 'attachment')."; filename=\"{$name}\"",
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** Un trabajador solo abre lo que subió, lo ligado a su ficha y los documentos que la empresa le da a leer y firmar. */
    /**
     * Ethical hacking (BOLA): conocer el id de un archivo no basta. Si el archivo cuelga de un registro, hay que poder leer
     * esa tabla (<módulo>.<tabla>.read) y, para el contratista y el participante externo, ver ese registro en concreto.
     */
    private function memberMayRead(object $f): bool
    {
        if ((string) $f->uploaded_by === (string) auth()->id()) {
            return true;
        }
        if ($f->entity_type === 'forum_posts') {
            return ForumAccess::mayReadFile((string) $f->id);   // RN-AUL-54: solo quien participa en el foro
        }
        $outsider = in_array(app(CompanyContext::class)->roleCode, ['contractor_admin', 'external_learner'], true);
        $res = $f->entity_type ? (Registry::data()['resources'][$f->entity_type] ?? null) : null;
        if ($res !== null && $f->entity_id) {
            if (! in_array(strtolower($res['module']).'.'.$f->entity_type.'.read', Permissions::effective(), true)) {
                return false;
            }
            if (! $outsider) {
                return true;
            }
            try {
                app(RecordsService::class)->find(Registry::resource($res['module'], $f->entity_type), (string) $f->entity_id);

                return true;
            } catch (ApiProblem) {
                return false;
            }
        }
        if (! $outsider) {
            return true;
        }
        $cid = ContractorStatus::scopedContractorId();

        // Documentos publicados de la empresa (SGSST, RISST, mapa de riesgos) y los documentos de su propio contratista.
        return (bool) DB::selectOne("select 1 as ok where exists (select 1 from document_versions where file_id = ?) or exists (select 1 from risst_versions where file_id = ?)
                                       or exists (select 1 from risk_maps where plan_file_id = ? and status in ('approved', 'effective') and deleted_at is null)
                                       or exists (select 1 from contractor_documents where file_id = ? and contractor_id = ?::uuid and deleted_at is null)",
            [$f->id, $f->id, $f->id, $f->id, $cid]);
    }

    private function workerMayRead(object $f): bool
    {
        if ((string) $f->uploaded_by === (string) auth()->id()) {
            return true;
        }
        if ($f->entity_type === 'forum_posts') {
            return ForumAccess::mayReadFile((string) $f->id);   // RN-AUL-54: solo quien participa en el foro
        }
        $workerId = WorkerSelf::id();
        if ($f->entity_type === 'workers' && (string) $f->entity_id === $workerId) {
            return true;
        }

        // El plano del mapa de riesgos vigente lo ve el trabajador (M-MAP: consulta el mapa de su sede).
        return (bool) DB::selectOne("select 1 as ok where exists (select 1 from document_versions where file_id = ?) or exists (select 1 from risst_versions where file_id = ?)
                                       or exists (select 1 from risk_maps where plan_file_id = ? and status in ('approved', 'effective') and deleted_at is null)", [$f->id, $f->id, $f->id]);
    }
}
