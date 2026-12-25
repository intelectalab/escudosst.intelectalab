<?php

namespace App\Modules\WEB\Http\Controllers;

use App\Core\Contracts\FileStorage;
use App\Core\Http\ApiProblem;
use App\Core\Support\ImageClean;
use App\Core\Support\RichText;
use App\Core\Support\UploadGuard;
use App\Http\Controllers\Controller;
use App\Modules\SUS\Services\AccountsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Contenido de apoyo del sitio (SCR-WEB-11 y 23): preguntas frecuentes, testimonios y otros productos.
 *  Panel:   GET/POST /internal/site/{faqs|testimonials|products}, PATCH/DELETE .../{id}
 *  Público: GET /public/faqs, GET /public/testimonials (solo lo publicado/aprobado, vía funciones de la base)
 *
 * Testimonios (M-WEB §9): borrador → por aprobar → aprobado → publicado → retirado; por aprobar → rechazado. «Por aprobar»
 * exige el consentimiento adjunto (POST /internal/site/testimonials/{id}/consent) o el dado en la aplicación, salvo los de
 * ejemplo; si lleva el logo de la empresa, también el consentimiento de la empresa (RN-WEB-12). Aprobar, publicar y rechazar
 * es solo del dueño; en el sitio sale solo lo publicado. Quitar el consentimiento lo retira al momento. Los enlaces de otros productos deben ser https (RN-WEB-15). Borrar = baja lógica.
 */
class SiteContentController extends Controller
{
    private const TABLE = ['faqs' => 'site_faqs', 'testimonials' => 'site_testimonials', 'products' => 'site_products'];

    private const ORDER = [
        'faqs' => 'topic, sort_order, created_at',
        'testimonials' => "(status = 'pending_approval') desc, sort_order, created_at",
        'products' => 'sort_order, name',
    ];

    public const TESTIMONIAL_STATUS = ['draft' => 'Borrador', 'pending_approval' => 'Por aprobar', 'approved' => 'Aprobado', 'published' => 'Publicado', 'withdrawn' => 'Retirado', 'rejected' => 'Rechazado'];

    private const MESSAGES = [
        'required' => 'Completa este campo.',
        'max' => 'Es muy largo.',
        'in' => 'Elige una opción de la lista.',
        'url' => 'El enlace no es válido.',
        'starts_with' => 'El enlace debe empezar con https://.',
        'between' => 'Debe estar entre :min y :max.',
    ];

    // ---------------------------------------------------------------- Público

    public function publicFaqs(Request $request): JsonResponse
    {
        $topic = $request->query('tema');
        $r = json_decode(DB::connection('platform')->selectOne('select public_site_faqs(?) as r', [is_string($topic) ? $topic : null])->r, true);

        return response()->json(['data' => $r['faqs'] ?? []])->header('Cache-Control', 'public, max-age=60');
    }

    public function publicTestimonials(): JsonResponse
    {
        // Solo lo publicado, con consentimiento (o de ejemplo); el logo de la empresa solo con su consentimiento.
        $rows = DB::connection('platform')->select(
            "select author_name, author_role, company_name, quote, rating, photo_file_id, is_example,
                    case when company_consent_file_id is not null or is_example then company_logo_file_id end as company_logo_file_id
               from site_testimonials where status = 'published' and deleted_at is null and (publication_consent or is_example)
              order by sort_order, created_at");

        return response()->json(['data' => array_map(fn ($r) => ['quote' => RichText::forDisplay($r->quote)] + (array) $r, $rows)])->header('Cache-Control', 'public, max-age=60');
    }

    /** SCR-WEB-23: consentimiento del autor, logo de la empresa o consentimiento de la empresa (archivo). */
    public function testimonialUpload(Request $request, string $id, string $kind, AccountsService $accounts): JsonResponse
    {
        $t = $this->find('testimonials', $id);
        $isConsent = $kind !== 'logo';
        $request->validate(['file' => ['required', 'file', $isConsent ? 'max:5120' : 'max:1024']], [
            'file.required' => 'Elige un archivo.',
            'file.max' => $isConsent ? 'El consentimiento debe pesar menos de 5 MB.' : 'El logo debe pesar menos de 1 MB.',
        ]);
        $file = $request->file('file');
        $mime = UploadGuard::realMime($file);
        $allowed = $isConsent
            ? ['application/pdf' => 'pdf', 'image/png' => 'png', 'image/jpeg' => 'jpg']
            : ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp'];
        if (! isset($allowed[$mime])) {
            $msg = ($isConsent ? 'El consentimiento debe ser PDF, PNG o JPG.' : 'El logo debe ser PNG, JPG o WEBP.').' Este archivo es '.strtoupper(explode('/', $mime)[1] ?? 'desconocido').' por dentro.';
            throw new ApiProblem(422, 'validation_failed', 'Revisa el archivo', $msg, ['errors' => ['file' => [$msg]]]);
        }
        $ext = $allowed[$mime];
        ImageClean::uploaded($file, $mime);   // docs/10 §6: sin EXIF
        [$w, $h] = $ext === 'pdf' ? [null, null] : (@getimagesize($file->getRealPath()) ?: [null, null]);
        // Mismos tipos de archivo que los casos de éxito: el consentimiento es privado (no sale por la ruta pública de archivos).
        $assetKind = $isConsent ? 'story_consent' : 'story_logo';
        $disk = config('escudo.site_assets_disk', 'local');
        $assetId = (string) Str::uuid7();
        $path = ($isConsent ? 'private/' : 'site/')."testimonial-{$kind}-{$assetId}.{$ext}";
        app(FileStorage::class)->put($disk, $path, file_get_contents($file->getRealPath()));
        $column = ['consent' => 'consent_file_id', 'logo' => 'company_logo_file_id', 'company_consent' => 'company_consent_file_id'][$kind];
        $db = DB::connection('platform');
        $actor = $request->user()->id;
        $db->transaction(function () use ($db, $assetId, $assetKind, $disk, $path, $mime, $file, $w, $h, $actor, $column, $id, $kind) {
            $db->insert('insert into site_assets (id, kind, disk, path, mime_type, size_bytes, width, height, original_name, created_by) values (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$assetId, $assetKind, $disk, $path, $mime, $file->getSize(), $w, $h, mb_substr($file->getClientOriginalName(), 0, 200), $actor]);
            $db->update("update site_testimonials set {$column} = ?".($kind === 'consent' ? ', publication_consent = true, consent_given_at = coalesce(consent_given_at, now())' : '').', updated_by = ? where id = ?',
                [$assetId, $actor, $id]);
        });
        $accounts->audit($actor, "site_testimonial_{$kind}_attached", 'site_testimonials', $t->id, ['asset_id' => $assetId]);

        return response()->json(['data' => ['id' => $assetId]], 201);
    }

    public function testimonialConsent(Request $request, string $id, string $kind, AccountsService $accounts): StreamedResponse
    {
        $t = $this->find('testimonials', $id);
        $fid = $kind === 'company_consent' ? $t->company_consent_file_id : $t->consent_file_id;
        $a = $fid ? DB::connection('platform')->selectOne('select disk, path, mime_type, original_name from site_assets where id = ?', [$fid]) : null;
        if (! $a || ! app(FileStorage::class)->exists($a->disk, $a->path)) {
            throw ApiProblem::notFound('Este testimonio no tiene ese consentimiento adjunto.');
        }
        $accounts->audit($request->user()->id, 'site_testimonial_consent_downloaded', 'site_testimonials', $id, ['kind' => $kind]);

        return app(FileStorage::class)->download($a->disk, $a->path, $a->original_name ?: 'consentimiento', ['Content-Type' => $a->mime_type, 'Cache-Control' => 'no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function testimonialRemoveLogo(Request $request, string $id, AccountsService $accounts): Response
    {
        $this->find('testimonials', $id);
        DB::connection('platform')->update('update site_testimonials set company_logo_file_id = null, updated_by = ? where id = ?', [$request->user()->id, $id]);
        $accounts->audit($request->user()->id, 'site_testimonial_logo_removed', 'site_testimonials', $id, []);

        return response()->noContent();
    }

    // ---------------------------------------------------------------- Panel

    public function index(string $kind): JsonResponse
    {
        $rows = DB::connection('platform')->select('select * from '.self::TABLE[$kind].' where deleted_at is null order by '.self::ORDER[$kind]);

        return response()->json(['data' => $rows]);
    }

    public function store(Request $request, string $kind, AccountsService $accounts): JsonResponse
    {
        $data = $this->validated($request, $kind);
        $actor = $request->user()->id;
        $row = $this->prepare($kind, $data, null, $actor) + ['created_by' => $actor];
        $id = DB::connection('platform')->table(self::TABLE[$kind])->insertGetId($row);
        $accounts->audit($actor, "site_{$kind}_created", self::TABLE[$kind], $id, ['fields' => array_keys($row)]);

        return response()->json(['data' => ['id' => $id]], 201);
    }

    public function update(Request $request, string $kind, string $id, AccountsService $accounts): Response
    {
        $current = $this->find($kind, $id);
        $data = $this->validated($request, $kind);
        $actor = $request->user()->id;
        $row = $this->prepare($kind, $data, $current, $actor) + ['updated_by' => $actor];
        DB::connection('platform')->table(self::TABLE[$kind])->where('id', $id)->update($row);
        $accounts->audit($actor, "site_{$kind}_updated", self::TABLE[$kind], $id, ['status' => $row['status'] ?? null]);

        return response()->noContent();
    }

    public function destroy(Request $request, string $kind, string $id, AccountsService $accounts): Response
    {
        $this->find($kind, $id);
        DB::connection('platform')->table(self::TABLE[$kind])->where('id', $id)->update(['deleted_at' => now(), 'updated_by' => $request->user()->id]);
        $accounts->audit($request->user()->id, "site_{$kind}_deleted", self::TABLE[$kind], $id, []);

        return response()->noContent();
    }

    private function find(string $kind, string $id): object
    {
        return DB::connection('platform')->table(self::TABLE[$kind])->where('id', $id)->whereNull('deleted_at')->first()
            ?? throw ApiProblem::notFound('No existe.');
    }

    private function validated(Request $request, string $kind): array
    {
        return match ($kind) {
            'faqs' => $request->validate([
                'topic' => ['required', 'in:general,plans,security,data_protection,product,billing,support'],
                'question' => ['required', 'string', 'min:5', 'max:200'],
                'answer' => ['required', 'string', 'min:5', 'max:2000'],
                'status' => ['required', 'in:draft,published,archived'],
                'sort_order' => ['integer', 'between:0,999'],
            ], self::MESSAGES),
            'testimonials' => $request->validate([
                'author_name' => ['required', 'string', 'min:2', 'max:80'],
                'author_role' => ['nullable', 'string', 'max:80'],
                'company_name' => ['nullable', 'string', 'max:120'],
                'quote' => ['required', 'string', 'max:6000'],   // el largo se mide en texto visible (prepare)
                'rating' => ['nullable', 'integer', 'between:1,5'],
                'publication_consent' => ['boolean'],
                'consent_evidence' => ['nullable', 'string', 'max:300'],   // SCR-WEB-23: nota opcional; lo que se exige es el archivo del consentimiento
                'is_example' => ['boolean'],
                'status' => ['required', 'in:draft,pending_approval,approved,published,withdrawn,rejected'],
                'rejected_reason' => ['nullable', 'required_if:status,rejected', 'string', 'max:300'],
                'sort_order' => ['integer', 'between:0,999'],
            ], self::MESSAGES + ['consent_evidence.required_if' => 'Indica cómo se obtuvo el consentimiento (correo, formulario, contrato).',
                'rejected_reason.required_if' => 'Escribe por qué se rechaza.']),
            'products' => $request->validate([
                'name' => ['required', 'string', 'min:2', 'max:60'],
                'description' => ['nullable', 'string', 'max:200'],
                'url' => ['nullable', 'url', 'starts_with:https://', 'max:250'],
                'is_visible' => ['boolean'],
                'sort_order' => ['integer', 'between:0,999'],
            ], self::MESSAGES),
        };
    }

    /** Arma la fila a guardar con las reglas de cada tipo. */
    private function prepare(string $kind, array $d, ?object $current, string $actor): array
    {
        $clean = fn ($v) => is_string($v) ? (trim($v) === '' ? null : trim($v)) : $v;
        $row = array_map($clean, $d);

        if ($kind === 'testimonials') {
            $row['publication_consent'] = (bool) ($d['publication_consent'] ?? false);
            $row['is_example'] = (bool) ($d['is_example'] ?? false);
            $fail = function (string $msg) {
                throw new ApiProblem(422, 'validation_failed', 'Revisa los datos', $msg, ['errors' => ['status' => [$msg]]]);
            };
            $row['quote'] = RichText::forCard((string) $row['quote'], 10, 600, function (string $msg) {
                throw new ApiProblem(422, 'validation_failed', 'Revisa los datos', $msg, ['errors' => ['quote' => [$msg]]]);
            });
            $status = $row['status'];
            $was = $current->status ?? 'draft';
            // docs/05 §4.10: Soporte carga el testimonio y lo envía a aprobación; aprobar, publicar y rechazar es del Dueño.
            if (in_array($status, ['approved', 'published', 'rejected'], true) && request()->user()?->platform_role === 'support' && $was !== $status) {
                throw ApiProblem::forbidden('El testimonio lo aprueba el Dueño de la plataforma: envíalo «por aprobar».');
            }
            // M-WEB §9: transiciones permitidas.
            $next = ['draft' => ['draft', 'pending_approval'], 'pending_approval' => ['pending_approval', 'draft', 'approved', 'rejected'],
                'approved' => ['approved', 'published', 'withdrawn'], 'published' => ['published', 'withdrawn'], 'withdrawn' => ['withdrawn', 'draft'], 'rejected' => ['rejected', 'draft']];
            if ($current && ! in_array($status, $next[$was] ?? [$was], true)) {
                $fail('Ese cambio de estado no se puede hacer desde «'.self::TESTIMONIAL_STATUS[$was].'».');
            }
            if (! $current && ! in_array($status, ['draft', 'pending_approval'], true)) {
                $fail('Un testimonio nuevo se guarda como borrador o por aprobar.');
            }
            $hasConsent = ! empty($current?->consent_file_id) || ! empty($current?->consent_given_at);
            // Quitar el consentimiento a uno aprobado o publicado lo retira al momento (salvo los de ejemplo).
            if (in_array($was, ['approved', 'published'], true) && in_array($status, ['approved', 'published'], true) && ! $row['publication_consent'] && ! $row['is_example']) {
                $status = $row['status'] = 'withdrawn';
            }
            if ($status === 'pending_approval' && $was !== 'pending_approval' && ! $row['is_example'] && ! $hasConsent) {
                $fail('Adjunta el consentimiento del autor antes de enviarlo a aprobación (o márcalo como «ejemplo»).');
            }
            if (in_array($status, ['approved', 'published'], true)) {
                if (! $row['is_example'] && (! $row['publication_consent'] || ! $hasConsent)) {
                    $fail('Para aprobarlo necesitas el consentimiento del autor adjunto (o marcarlo como «ejemplo»).');
                }
                if (! $row['is_example'] && ! empty($current?->company_logo_file_id) && empty($current?->company_consent_file_id)) {
                    $fail('Lleva el logo de la empresa: adjunta también el consentimiento de la empresa (o quita el logo).');
                }
                $keep = in_array($was, ['approved', 'published'], true);
                $row['approved_at'] = $keep ? $current->approved_at : now();
                $row['approved_by'] = $keep ? $current->approved_by : $actor;
                $row['published_at'] = $status === 'published' ? ($was === 'published' ? $current->published_at : now()) : null;
            } else {
                $row['approved_at'] = null;
                $row['approved_by'] = null;
                $row['published_at'] = null;
            }
            $row['rejected_reason'] = $status === 'rejected' ? ($row['rejected_reason'] ?? null) : null;
        }
        if ($kind === 'products') {
            $row['is_visible'] = (bool) ($d['is_visible'] ?? true);
            $row['description_editable'] = false;   // ya lo revisó el dueño
        }

        return $row;
    }
}
