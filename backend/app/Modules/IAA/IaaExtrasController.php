<?php

namespace App\Modules\IAA;

use App\Core\Contracts\FileStorage;
use App\Core\Http\ApiProblem;
use App\Core\Tenancy\CompanyContext;
use App\Http\Controllers\Controller;
use App\Modules\REC\RecordsService;
use App\Modules\REC\Registry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Asistente (M-IAA), con la biblioteca y reglas de EscudoSST:
 *  POST /iaa/document/read {file_id}       SCR-IAA-03: lee un PDF (p. ej. requerimiento SUNAFIL) y propone los datos del expediente
 *  POST /iaa/courses/suggest {position_id?} SCR-IAA-04: propone cursos del aula por cargo según los peligros de su IPERC y las
 *                                           capacitaciones exigidas; al aceptarlas van a la bandeja de recomendaciones por aprobar
 * Todo pasa antes por el redactor (RN-IAA-03) y queda como sugerencia pendiente (RN-IAA-01).
 */
class IaaExtrasController extends Controller
{
    /** Qué documento se lee: requerimiento SUNAFIL, informe de monitoreo (MAG) o documento de una contratista (CTR). */
    private const KINDS = ['sunafil' => 'SUN', 'monitoring' => 'MAG', 'contractor' => 'CTR'];

    public function readDocument(Request $request): JsonResponse
    {
        Usage::guard();
        $d = $request->validate([
            'file_id' => ['required', 'uuid'],
            'kind' => ['nullable', 'in:sunafil,monitoring,contractor'],
            'campaign_id' => ['nullable', 'uuid'],
            'contractor_id' => ['nullable', 'uuid'],
        ], ['file_id.required' => 'Sube el documento PDF.']);
        $kind = $d['kind'] ?? 'sunafil';
        $module = self::KINDS[$kind];
        // Revisión de seguridad: el asistente solo lee el PDF que la misma persona acaba de subir para esta lectura (así lo
        // hace la pantalla). Conocer el id de otro archivo de la empresa (de SUN, CTR, contratos…) no basta para leerlo aquí.
        $f = DB::selectOne('select id, bucket, object_key, original_name, mime_type, is_medical from files where id = ? and uploaded_by = ? and deleted_at is null',
            [$d['file_id'], (string) auth()->id()]);
        if (! $f) {
            throw ApiProblem::notFound('El archivo no existe.');
        }
        if ($f->is_medical) {
            Sensitive::reject('document_reading', $module, 'file_id', 'El asistente no lee documentos médicos.', 'Revisa el archivo', 'Documento médico.');
        }
        $raw = app(FileStorage::class)->exists($f->bucket, $f->object_key) ? app(FileStorage::class)->get($f->bucket, $f->object_key) : '';
        if (! str_starts_with((string) $raw, '%PDF')) {
            throw new ApiProblem(422, 'validation_failed', 'Revisa el archivo', 'El archivo no es un PDF.', ['errors' => ['file_id' => ['No es un PDF.']]]);
        }
        $started = microtime(true);
        // Texto del PDF; si es escaneado (foto) se lee con OCR gratuito en el servidor.
        [$text, $ocr] = PdfText::read($raw);
        if (mb_strlen(trim($text)) < 20) {
            throw new ApiProblem(422, 'validation_failed', 'No se pudo leer', 'No se pudo leer el documento (la imagen está borrosa o no tiene texto): escribe los datos a mano.', ['errors' => ['file_id' => ['PDF sin texto.']]]);
        }
        if (Sensitive::has($text)) {
            Sensitive::reject('document_reading', $module, 'file_id', 'El documento tiene datos de salud: el asistente no lo procesa.', 'Revisa el archivo', 'Datos de salud.');
        }
        [$clean, $found] = Redactor::redact($text);
        if ($kind !== 'sunafil') {
            return $this->readOther($kind, $module, $f, $clean, $found, $ocr, $started, $d);
        }
        $fields = self::sunafilFields($clean);
        $req = $this->request('document_reading', 'SUN', 'files', $f->id, 'Lectura de '.$f->original_name, $started, $found);
        $s = $this->suggestion($req, 'dossier_fields', 'inspection_dossiers', null, $fields + ['file_id' => $f->id],
            $ocr ? 'Datos leídos de un documento escaneado (OCR). Revísalos con cuidado antes de crear el expediente: la lectura de imágenes puede confundir letras.'
                : 'Datos leídos del documento. Revísalos antes de crear el expediente: el asistente puede equivocarse.');

        return response()->json(['data' => ['suggestion' => $s, 'redacted' => $found, 'ocr' => $ocr, 'preview' => mb_substr($clean, 0, 1200)]], 201);
    }

    /** Campos de un requerimiento de SUNAFIL (orden, inspector, comparecencia, periodo y documentos pedidos). */
    public static function sunafilFields(string $t): array
    {
        $one = fn (string $re) => preg_match($re, $t, $m) ? trim($m[1]) : null;
        $order = $one('/orden\s+de\s+inspecci[oó]n\s*(?:n[°ºo.]*\s*)?[:\-]?\s*([0-9][\w\-\/]*)/iu');
        $inspector = $one('/inspector(?:a)?(?:\s+(?:auxiliar|del\s+trabajo|comisionad[oa]))?\s*[:\-]\s*([^\n\[]{4,80})/iu');
        $date = $one('/comparecencia[^\n]{0,80}?(\d{1,2}[\/\-]\d{1,2}[\/\-]\d{4})/iu') ?? $one('/(\d{1,2}[\/\-]\d{1,2}[\/\-]\d{4})/u');
        $time = $one('/comparecencia[^\n]{0,120}?(\d{1,2}:\d{2})/iu') ?? $one('/\b(\d{1,2}:\d{2})\s*(?:horas|hrs|h\b|a\.?\s?m|p\.?\s?m)/iu');
        $appearance = null;
        if ($date) {
            [$dd, $mm, $yy] = preg_split('/[\/\-]/', $date);
            $appearance = sprintf('%04d-%02d-%02d', $yy, $mm, $dd).($time ? 'T'.str_pad($time, 5, '0', STR_PAD_LEFT).':00' : 'T09:00:00');
        }
        $period = preg_match('/periodo[^\n]{0,40}?(\d{1,2}[\/\-]\d{1,2}[\/\-]\d{4})[^\n]{0,20}?(\d{1,2}[\/\-]\d{1,2}[\/\-]\d{4})/iu', $t, $pm)
            ? array_map(function ($x) {
                [$d, $m, $y] = preg_split('/[\/\-]/', $x);

                return sprintf('%04d-%02d-%02d', $y, $m, $d);
            }, [$pm[1], $pm[2]]) : null;
        // Documentos pedidos: líneas numeradas o con viñeta.
        $docs = [];
        foreach (preg_split('/\n/', $t) as $line) {
            if (preg_match('/^\s*(?:\d{1,2}[\.\)\-]|[a-z]\)|[•\-–])\s*(.{6,200})$/u', $line, $lm)) {
                $docs[] = trim($lm[1]);
            }
        }

        return ['inspection_order_number' => $order, 'inspector_name' => $inspector, 'appearance_at' => $appearance,
            'period_from' => $period[0] ?? null, 'period_to' => $period[1] ?? null, 'requested_documents' => array_slice($docs, 0, 40),
            'confidence' => round((($order ? 1 : 0) + ($appearance ? 1 : 0) + ($inspector ? 1 : 0) + ($docs ? 1 : 0)) / 4, 2)];
    }

    /** Aplica la lectura: crea el expediente en cola con los datos (editables por la persona antes de aceptar). */
    public static function applyDossier(object $s, array $payload, array $edit): array
    {
        // Revisión de seguridad: igual que applyMonitoring y applyContractorDocument, aceptar exige poder crear el expediente.
        app(RecordsService::class)->authorize(Registry::resource('SUN', 'inspection_dossiers'), 'create');
        $v = array_merge($payload, array_intersect_key($edit, array_flip(['inspection_order_number', 'inspector_name', 'appearance_at', 'period_from', 'period_to', 'title'])));
        $year = (int) date('Y');
        $row = app(RecordsService::class)->create(Registry::resource('SUN', 'inspection_dossiers'), array_filter([
            'title' => $v['title'] ?? ('Requerimiento SUNAFIL'.(! empty($v['inspection_order_number']) ? ' · Orden '.$v['inspection_order_number'] : '')),
            'request_type' => 'sunafil_inspection',
            'inspection_order_number' => $v['inspection_order_number'] ?? null,
            'inspector_name' => $v['inspector_name'] ?? null,
            'appearance_at' => $v['appearance_at'] ?? null,
            'requirement_file_id' => $payload['file_id'] ?? null,
            'period_from' => $v['period_from'] ?? "{$year}-01-01",
            'period_to' => $v['period_to'] ?? date('Y-m-d'),
        ], fn ($x) => $x !== null && $x !== ''));
        // Documentos que pide el inspector (los leídos, corregidos por la persona): quedan en el expediente para armarlo.
        $docs = array_values(array_filter(array_map(fn ($d) => mb_substr(trim((string) $d), 0, 300),
            (array) (array_key_exists('requested_documents', $edit) ? $edit['requested_documents'] : ($payload['requested_documents'] ?? []))), fn ($d) => $d !== ''));
        if ($docs) {
            DB::update("update inspection_dossiers set scope = coalesce(scope, '{}'::jsonb) || jsonb_build_object('requested_documents', ?::jsonb) where id = ?",
                [json_encode(array_slice($docs, 0, 60), JSON_UNESCAPED_UNICODE), $row['id']]);
        }

        return ['entity' => 'inspection_dossiers', 'ids' => [$row['id']]];
    }

    // ── SCR-IAA-03: informes de monitoreo (MAG) y documentos de contratistas (CTR) ─────────────

    private function readOther(string $kind, string $module, object $f, string $clean, array $found, bool $ocr, float $started, array $d): JsonResponse
    {
        $warn = $ocr ? 'Datos leídos de un documento escaneado (OCR): la lectura de imágenes puede confundir letras y números. ' : 'Datos leídos del documento. ';
        if ($kind === 'monitoring') {
            $campaign = ! empty($d['campaign_id']) ? DB::selectOne('select id, title from monitoring_campaigns where id = ? and deleted_at is null', [$d['campaign_id']]) : null;
            if (! empty($d['campaign_id']) && ! $campaign) {
                throw ApiProblem::notFound('La campaña no existe.');
            }
            $fields = self::monitoringFields($clean);
            $req = $this->request('document_reading', 'MAG', 'files', $f->id, 'Lectura del informe de monitoreo '.$f->original_name, $started, $found);
            $s = $this->suggestion($req, 'monitoring_report', 'monitoring_campaigns', $campaign?->id, $fields + ['file_id' => $f->id],
                $warn.'Revísalos con el informe antes de cargarlos a la campaña: las mediciones quedan en borrador hasta que se aprueben.');
        } else {
            $contractor = ! empty($d['contractor_id']) ? DB::selectOne('select id from contractors where id = ? and deleted_at is null', [$d['contractor_id']]) : null;
            if (! empty($d['contractor_id']) && ! $contractor) {
                throw ApiProblem::notFound('La contratista no existe.');
            }
            $fields = self::contractorFields($clean, $contractor?->id);
            $req = $this->request('document_reading', 'CTR', 'files', $f->id, 'Lectura del documento de contratista '.$f->original_name, $started, $found);
            $s = $this->suggestion($req, 'contractor_document', 'contractors', $fields['contractor_id'], $fields + ['file_id' => $f->id],
                $warn.'Revísalos antes de registrar el documento: queda «presentado» y lo revisa el responsable de contratistas.');
        }

        return response()->json(['data' => ['suggestion' => $s, 'redacted' => $found, 'ocr' => $ocr, 'preview' => mb_substr($clean, 0, 1200)]], 201);
    }

    private static function ymd(?string $dmy): ?string
    {
        if (! $dmy || ! preg_match('/^(\d{1,2})[\/\-](\d{1,2})[\/\-](\d{4})$/', trim($dmy), $m) || ! checkdate((int) $m[2], (int) $m[1], (int) $m[3])) {
            return null;
        }

        return sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]);
    }

    /** Todas las fechas dd/mm/aaaa del texto, en orden. @return list<string> */
    private static function dates(string $t): array
    {
        preg_match_all('/\b(\d{1,2}[\/\-]\d{1,2}[\/\-]\d{4})\b/u', $t, $m);

        return array_values(array_filter(array_map([self::class, 'ymd'], $m[1])));
    }

    /**
     * Informe de monitoreo: laboratorio, RUC, acreditación, periodo y las mediciones de los puntos de monitoreo de la empresa
     * que aparecen por su código en el informe (valor y unidad en la misma línea).
     */
    public static function monitoringFields(string $t): array
    {
        $one = fn (string $re) => preg_match($re, $t, $m) ? trim($m[1]) : null;
        $provider = $one('/(?:laboratorio|empresa\s+(?:consultora|proveedora|de\s+monitoreo)|proveedor|raz[oó]n\s+social)\s*[:\-]\s*([^\n\[]{3,120})/iu');
        $ruc = $one('/\bR\.?U\.?C\.?\s*(?:N[°º.o]*\s*)?[:\-]?\s*((?:20|10|15|17)\d{9})\b/u');
        $accreditation = $one('/acreditaci[oó]n[^\n:]{0,40}[:\-]\s*([^\n]{3,80})/iu') ?? $one('/\b(INACAL[^\n]{0,60})/u');
        $period = preg_match('/del\s+(\d{1,2}[\/\-]\d{1,2}[\/\-]\d{4})\s+al\s+(\d{1,2}[\/\-]\d{1,2}[\/\-]\d{4})/iu', $t, $pm) ? [self::ymd($pm[1]), self::ymd($pm[2])] : null;
        $all = self::dates($t);
        if (! $period && $all) {
            $sorted = $all;
            sort($sorted);
            $period = [$sorted[0], end($sorted)];
        }

        $points = DB::select('select p.id, p.code, p.name, p.agent_type_id, a.name as agent, a.default_unit from monitoring_points p left join agent_types a on a.id = p.agent_type_id
                               where p.deleted_at is null and p.status = \'active\' order by length(p.code) desc');
        $readings = [];
        foreach (preg_split('/\n/', $t) as $line) {
            foreach ($points as $p) {
                if (! preg_match('/(?<![\w-])'.preg_quote((string) $p->code, '/').'(?![\w-])/iu', $line)) {
                    continue;
                }
                $rest = preg_replace('/(?<![\w-])'.preg_quote((string) $p->code, '/').'(?![\w-])/iu', ' ', $line);
                $rest = preg_replace('/\b\d{1,2}[\/\-]\d{1,2}[\/\-]\d{4}\b|\b\d{1,2}:\d{2}\b/u', ' ', (string) $rest);
                // El valor va junto a la unidad del agente (la del catálogo); si el agente no la tiene, el primer número de la línea.
                $unit = trim((string) $p->default_unit);
                $re = $unit !== '' ? '/(\d+(?:[.,]\d+)?)\s*'.preg_quote($unit, '/').'/iu' : '/(?<![\w.])(\d+(?:[.,]\d+)?)(?![\w.])(?:\s*([^\s\d][^\s]{0,9}))?/u';
                if (! preg_match($re, (string) $rest, $vm)) {
                    continue;
                }
                $on = self::dates($line)[0] ?? null;
                $readings[] = ['monitoring_point_id' => $p->id, 'point' => $p->code.' · '.$p->name, 'agent_type_id' => $p->agent_type_id, 'agent' => $p->agent,
                    'value' => (float) str_replace(',', '.', $vm[1]), 'unit' => $unit !== '' ? $unit : (($vm[2] ?? '') !== '' ? $vm[2] : null), 'measured_on' => $on, 'line' => mb_substr(trim($line), 0, 200)];
                break;
            }
        }

        return ['provider_name' => $provider ? mb_substr($provider, 0, 200) : null, 'provider_ruc' => $ruc, 'laboratory_accreditation' => $accreditation,
            'starts_on' => $period[0] ?? null, 'ends_on' => $period[1] ?? null, 'readings' => array_slice($readings, 0, 100),
            'confidence' => round((($provider ? 1 : 0) + ($period ? 1 : 0) + ($readings ? 2 : 0)) / 4, 2)];
    }

    /** Al aceptar: completa la campaña con los datos del informe (y lo adjunta) y registra las mediciones leídas en borrador. */
    public static function applyMonitoring(object $s, array $payload, array $edit): array
    {
        $records = app(RecordsService::class);
        $campaign = (string) ($edit['campaign_id'] ?? $s->target_id ?? '');
        if ($campaign === '' || ! DB::selectOne("select 1 as ok from monitoring_campaigns where id = ? and deleted_at is null and status <> 'closed'", [$campaign])) {
            throw new ApiProblem(422, 'validation_failed', 'Revisa los datos', 'Elige la campaña de monitoreo (abierta) a la que corresponde el informe.', ['errors' => ['campaign_id' => ['Elige la campaña.']]]);
        }
        $v = array_merge($payload, array_intersect_key($edit, array_flip(['provider_name', 'provider_ruc', 'laboratory_accreditation', 'starts_on', 'ends_on'])));
        $resCampaign = Registry::resource('MAG', 'monitoring_campaigns');
        $records->authorize($resCampaign, 'update');
        $records->update($resCampaign, $campaign, array_filter([
            'provider_name' => $v['provider_name'] ?? null, 'provider_ruc' => $v['provider_ruc'] ?? null, 'laboratory_accreditation' => $v['laboratory_accreditation'] ?? null,
            'starts_on' => $v['starts_on'] ?? null, 'ends_on' => $v['ends_on'] ?? null, 'report_file_id' => $payload['file_id'] ?? null,
        ], fn ($x) => $x !== null && $x !== ''));

        $readings = array_key_exists('readings', $edit) ? (array) $edit['readings'] : ($payload['readings'] ?? []);
        $ids = [];
        $errors = [];
        if ($readings) {
            $res = Registry::resource('MAG', 'measurements');
            $records->authorize($res, 'create');
            $fallback = $v['ends_on'] ?? $v['starts_on'] ?? DB::selectOne('select coalesce(ends_on, starts_on) as d from monitoring_campaigns where id = ?', [$campaign])->d ?? date('Y-m-d');
            foreach (array_slice($readings, 0, 100) as $r) {
                if (! is_array($r) || empty($r['monitoring_point_id']) || ! is_numeric($r['value'] ?? null)) {
                    continue;
                }
                try {
                    $ids[] = $records->create($res, array_filter([
                        'campaign_id' => $campaign, 'monitoring_point_id' => $r['monitoring_point_id'], 'agent_type_id' => $r['agent_type_id'] ?? null,
                        'measured_at' => date(DATE_ATOM, strtotime(($r['measured_on'] ?? null ?: $fallback).' 09:00')), 'value' => (float) $r['value'], 'unit' => $r['unit'] ?? null,
                        'notes' => 'Leída del informe del laboratorio con el Asistente IA.',
                    ], fn ($x) => $x !== null && $x !== ''))['id'];
                } catch (ApiProblem $e) {
                    $errors[] = ($r['point'] ?? 'Punto').': '.(! empty($e->extra['errors']) ? implode(' ', array_merge(...array_values($e->extra['errors']))) : ($e->detail ?? $e->title));
                } catch (ValidationException $e) {
                    $errors[] = ($r['point'] ?? 'Punto').': '.implode(' ', array_merge(...array_values($e->errors())));
                }
            }
        }

        return ['entity' => 'measurements', 'ids' => $ids ?: [$campaign], 'campaign_id' => $campaign, 'measurements' => count($ids), 'errors' => $errors];
    }

    /** Documento de una contratista: contratista (por su RUC), requisito que cumple (por su nombre), emisión y vencimiento. */
    public static function contractorFields(string $t, ?string $contractorId): array
    {
        $one = fn (string $re) => preg_match($re, $t, $m) ? trim($m[1]) : null;
        if (! $contractorId) {
            preg_match_all('/\b((?:20|10|15|17)\d{9})\b/u', $t, $rm);
            $contractorId = $rm[1] ? DB::selectOne('select id from contractors where ruc = any(?::text[]) and deleted_at is null limit 1', ['{'.implode(',', array_unique($rm[1])).'}'])?->id : null;
        }
        $issued = self::ymd($one('/(?:fecha\s+de\s+emisi[oó]n|emitid[oa]\s+el|expedid[oa]\s+el|fecha\s+de\s+expedici[oó]n)\D{0,20}(\d{1,2}[\/\-]\d{1,2}[\/\-]\d{4})/iu'));
        $expires = self::ymd($one('/(?:fecha\s+de\s+vencimiento|vencimiento|vence|vigencia\s+hasta|v[aá]lid[oa]\s+hasta|vigente\s+hasta|fin\s+de\s+(?:la\s+)?vigencia)\D{0,20}(\d{1,2}[\/\-]\d{1,2}[\/\-]\d{4})/iu'));
        if (preg_match('/vigencia[^\n]{0,30}?del\s+(\d{1,2}[\/\-]\d{1,2}[\/\-]\d{4})\s+al\s+(\d{1,2}[\/\-]\d{1,2}[\/\-]\d{4})/iu', $t, $vm)) {
            $issued ??= self::ymd($vm[1]);
            $expires ??= self::ymd($vm[2]);
        }
        // Requisito que el documento cumple: el de nombre (o tipo de documento) que más palabras comparte con el texto.
        $low = mb_strtolower($t);
        $best = null;
        $bestScore = 0;
        foreach (DB::select('select id, name, document_kind, applies_to from contractor_requirements where deleted_at is null and is_active') as $r) {
            $score = str_contains($low, mb_strtolower($r->name)) ? 10 : count(array_filter(self::words($r->name.' '.$r->document_kind), fn ($w) => str_contains($low, $w)));
            if ($score > $bestScore) {
                [$best, $bestScore] = [$r, $score];
            }
        }
        $best = $bestScore >= 2 ? $best : null;

        return ['contractor_id' => $contractorId, 'requirement_id' => $best?->id, 'requirement' => $best?->name, 'document_kind' => $best?->document_kind,
            'issued_on' => $issued, 'expires_on' => $expires,
            'confidence' => round((($contractorId ? 1 : 0) + ($best ? 1 : 0) + ($issued ? 1 : 0) + ($expires ? 1 : 0)) / 4, 2)];
    }

    /** Al aceptar: registra el documento de la contratista con el PDF leído (queda «presentado» para su revisión). */
    public static function applyContractorDocument(object $s, array $payload, array $edit): array
    {
        $v = array_merge($payload, array_intersect_key($edit, array_flip(['contractor_id', 'contractor_worker_id', 'requirement_id', 'document_kind', 'issued_on', 'expires_on'])));
        if (empty($v['contractor_id'])) {
            throw new ApiProblem(422, 'validation_failed', 'Revisa los datos', 'Elige la contratista dueña del documento.', ['errors' => ['contractor_id' => ['Elige la contratista.']]]);
        }
        $records = app(RecordsService::class);
        $res = Registry::resource('CTR', 'contractor_documents');
        $records->authorize($res, 'create');
        $row = $records->create($res, array_filter([
            'contractor_id' => $v['contractor_id'], 'contractor_worker_id' => $v['contractor_worker_id'] ?? null, 'requirement_id' => $v['requirement_id'] ?? null,
            'document_kind' => $v['document_kind'] ?? null, 'file_id' => $payload['file_id'] ?? null, 'issued_on' => $v['issued_on'] ?? null, 'expires_on' => $v['expires_on'] ?? null,
        ], fn ($x) => $x !== null && $x !== ''));

        return ['entity' => 'contractor_documents', 'ids' => [$row['id']]];
    }

    public function courses(Request $request): JsonResponse
    {
        Usage::guard();
        $d = $request->validate([
            'scope' => ['nullable', 'in:position,person,buyer_company'],
            'position_id' => ['nullable', 'uuid'],
            'worker_id' => ['required_if:scope,person', 'nullable', 'uuid'],
            'buyer_company_ruc' => ['required_if:scope,buyer_company', 'nullable', 'regex:/^(10|15|17|20)[0-9]{9}$/'],
        ], ['worker_id.required_if' => 'Elige a la persona.', 'buyer_company_ruc.required_if' => 'Elige la empresa compradora.', 'buyer_company_ruc.regex' => 'El RUC no es válido.']);
        $started = microtime(true);
        $courses = DB::select("select id, title, coalesce(target_audience, '') || ' ' || coalesce(category, '') || ' ' || coalesce(summary, '') as extra from courses
                                where deleted_at is null and status = 'published'");
        $scope = $d['scope'] ?? 'position';
        if ($scope === 'person') {
            return $this->coursesForPerson((string) $d['worker_id'], $courses, $started);
        }
        if ($scope === 'buyer_company') {
            return $this->coursesForBuyer((string) $d['buyer_company_ruc'], $courses, $started);
        }
        $positions = DB::select('select p.id, p.name from positions p where p.deleted_at is null'.(! empty($d['position_id']) ? ' and p.id = ?' : '').' order by p.name limit 200',
            ! empty($d['position_id']) ? [$d['position_id']] : []);
        $req = $this->request('other', 'AUL', 'positions', $d['position_id'] ?? null, 'Cursos sugeridos por cargo', $started, []);
        $out = [];
        foreach ($positions as $p) {
            // Datos seudonimizados (RN-IAA-09): solo el cargo, sus peligros y capacitaciones exigidas; nunca nombres ni salud.
            $ctx = mb_strtolower($p->name.' '.implode(' ', array_column(DB::select(
                "select r.hazard || ' ' || coalesce(r.risk, '') as t from iperc_rows r join iperc_matrices m on m.current_version_id = r.iperc_version_id
                  where m.deleted_at is null and r.deleted_at is null and (m.position_id = ? or r.position_id = ?) limit 80", [$p->id, $p->id]), 't'))
                .' '.implode(' ', array_column(DB::select('select t.title from position_training_requirements q join trainings t on t.id = q.training_id
                                                           where q.position_id = ? and q.deleted_at is null', [$p->id]), 'title')));
            $workers = array_column(DB::select("select id from workers where current_position_id = ? and status = 'active' and deleted_at is null", [$p->id]), 'id');
            if (! $workers) {
                continue;
            }
            foreach ($courses as $c) {
                $hits = array_values(array_filter(self::words($c->title.' '.$c->extra), fn ($w) => str_contains($ctx, $w)));
                if (count($hits) < 1) {
                    continue;
                }
                $pending = array_column(DB::select("select w.id from workers w where w.id = any(?::uuid[])
                    and not exists (select 1 from course_enrollments e where e.worker_id = w.id and e.course_id = ? and e.deleted_at is null and e.status <> 'cancelled')
                    and not exists (select 1 from course_recommendations r where r.worker_id = w.id and r.course_id = ? and r.deleted_at is null and r.status not in ('dismissed', 'expired'))",
                    ['{'.implode(',', $workers).'}', $c->id, $c->id]), 'id');
                if (! $pending) {
                    continue;
                }
                // Si ya hay una sugerencia pendiente igual, se muestra esa (no se duplica).
                $same = DB::selectOne("select * from ai_suggestions where suggestion_type = 'course_recommendation' and status = 'pending' and deleted_at is null
                                        and target_id = ? and payload->>'course_id' = ? limit 1", [$p->id, $c->id]);
                if ($same) {
                    $out[] = ['id' => $same->id, 'type' => $same->suggestion_type, 'target_id' => $same->target_id, 'status' => $same->status, 'rationale' => $same->rationale,
                        'confidence' => $same->confidence === null ? null : (float) $same->confidence, 'payload' => json_decode($same->payload, true)];

                    continue;
                }
                $out[] = $this->suggestion($req, 'course_recommendation', 'positions', $p->id, [
                    'course_id' => $c->id, 'course' => $c->title, 'position_id' => $p->id, 'position' => $p->name, 'workers' => count($pending),
                    'confidence' => min(1, round(count($hits) / 3, 2)),
                ], "El cargo «{$p->name}» tiene peligros o capacitaciones relacionados con: ".implode(', ', array_slice($hits, 0, 4)).'. '.count($pending).' trabajador(es) aún no lo llevan.');
            }
        }

        return response()->json(['data' => ['suggestions' => $out]], 201);
    }

    /** Peligros del IPERC vigente y capacitaciones exigidas del cargo (datos seudonimizados, RN-IAA-09). */
    private static function positionContext(?string $positionId): string
    {
        if (! $positionId) {
            return '';
        }

        return implode(' ', array_column(DB::select(
            "select r.hazard || ' ' || coalesce(r.risk, '') as t from iperc_rows r join iperc_matrices m on m.current_version_id = r.iperc_version_id
              where m.deleted_at is null and r.deleted_at is null and (m.position_id = ? or r.position_id = ?) limit 80", [$positionId, $positionId]), 't'))
            .' '.implode(' ', array_column(DB::select('select t.title from position_training_requirements q join trainings t on t.id = q.training_id
                                                       where q.position_id = ? and q.deleted_at is null', [$positionId]), 'title'));
    }

    /**
     * SCR-IAA-04 por persona: con su cargo (peligros y capacitaciones exigidas) y los cursos que ya llevó; sin nombre ni datos
     * médicos ni de aptitud (RN-IAA-09). Solo cursos que aún no lleva ni tiene recomendados.
     */
    private function coursesForPerson(string $workerId, array $courses, float $started): JsonResponse
    {
        $w = DB::selectOne("select w.id, w.current_position_id, p.name as position from workers w left join positions p on p.id = w.current_position_id
                             where w.id = ? and w.deleted_at is null and w.status = 'active'", [$workerId]);
        if (! $w) {
            throw ApiProblem::notFound('La persona no existe o no está activa.');
        }
        $taken = DB::select("select c.id, c.title from course_enrollments e join courses c on c.id = e.course_id where e.worker_id = ? and e.deleted_at is null and e.status <> 'cancelled'", [$w->id]);
        $ctx = mb_strtolower(($w->position ?? '').' '.self::positionContext($w->current_position_id).' '.implode(' ', array_column($taken, 'title')));
        $takenIds = array_column($taken, 'id');
        $req = $this->request('other', 'AUL', 'workers', $w->id, 'Cursos sugeridos para una persona'.($w->position ? " (cargo {$w->position})" : ''), $started, []);
        $out = [];
        foreach ($courses as $c) {
            if (in_array($c->id, $takenIds, true) || DB::selectOne("select 1 as ok from course_recommendations where worker_id = ? and course_id = ? and deleted_at is null and status not in ('dismissed', 'expired')", [$w->id, $c->id])) {
                continue;
            }
            $hits = array_values(array_filter(self::words($c->title.' '.$c->extra), fn ($x) => str_contains($ctx, $x)));
            if (! $hits) {
                continue;
            }
            $same = DB::selectOne("select * from ai_suggestions where suggestion_type = 'course_recommendation' and status = 'pending' and deleted_at is null
                                    and target_id = ? and payload->>'course_id' = ? limit 1", [$w->id, $c->id]);
            $out[] = $same ? $this->presentRow($same) : $this->suggestion($req, 'course_recommendation', 'workers', $w->id, [
                'scope' => 'person', 'course_id' => $c->id, 'course' => $c->title, 'worker_id' => $w->id, 'position_id' => $w->current_position_id, 'position' => $w->position, 'workers' => 1,
                'confidence' => min(1, round(count($hits) / 3, 2)),
            ], 'Su cargo'.($w->position ? " «{$w->position}»" : '').' o los cursos que ya llevó se relacionan con: '.implode(', ', array_slice($hits, 0, 4)).'. Aún no lleva este curso.');
        }

        return response()->json(['data' => ['suggestions' => $out]], 201);
    }

    /**
     * SCR-IAA-04 por empresa compradora: con los cursos que ya compró (pedidos pagados) o que llevaron sus participantes;
     * solo cursos publicados que aún no compró. La recomendación queda a nombre de la empresa (RUC), no de personas.
     */
    private function coursesForBuyer(string $ruc, array $courses, float $started): JsonResponse
    {
        $bought = DB::select("select distinct c.id, c.title, o.buyer_legal_name as name from orders o join order_items i on i.order_id = o.id and i.deleted_at is null join courses c on c.id = i.course_id
                               where o.buyer_ruc = ? and o.status in ('paid', 'fulfilled', 'partially_refunded') and o.deleted_at is null", [$ruc]);
        $learned = DB::select('select distinct c.id, c.title, l.buyer_company_name as name from external_learners l join course_enrollments e on e.external_learner_id = l.id and e.deleted_at is null
                                 join courses c on c.id = e.course_id where l.buyer_company_ruc = ? and l.deleted_at is null', [$ruc]);
        $known = array_merge($bought, $learned);
        if (! $known) {
            throw ApiProblem::notFound('Esa empresa compradora aún no tiene compras ni participantes en el aula.');
        }
        $name = collect($known)->pluck('name')->filter()->first();
        $ctx = mb_strtolower(implode(' ', array_column($known, 'title')));
        $have = array_unique(array_column($known, 'id'));
        $req = $this->request('other', 'AUL', 'buyer_company', null, 'Cursos sugeridos para una empresa compradora', $started, []);
        $out = [];
        foreach ($courses as $c) {
            if (in_array($c->id, $have, true) || DB::selectOne("select 1 as ok from course_recommendations where buyer_company_ruc = ? and course_id = ? and deleted_at is null and status not in ('dismissed', 'expired')", [$ruc, $c->id])) {
                continue;
            }
            $hits = array_values(array_filter(self::words($c->title.' '.$c->extra), fn ($x) => str_contains($ctx, $x)));
            if (! $hits) {
                continue;
            }
            $same = DB::selectOne("select * from ai_suggestions where suggestion_type = 'course_recommendation' and status = 'pending' and deleted_at is null
                                    and payload->>'buyer_company_ruc' = ? and payload->>'course_id' = ? limit 1", [$ruc, $c->id]);
            $out[] = $same ? $this->presentRow($same) : $this->suggestion($req, 'course_recommendation', 'buyer_company', null, [
                'scope' => 'buyer_company', 'course_id' => $c->id, 'course' => $c->title, 'buyer_company_ruc' => $ruc, 'buyer_company_name' => $name, 'workers' => 0,
                'confidence' => min(1, round(count($hits) / 3, 2)),
            ], 'La empresa ya compró o llevó cursos relacionados con: '.implode(', ', array_slice($hits, 0, 4)).'. Aún no compró este curso.');
        }

        return response()->json(['data' => ['suggestions' => $out]], 201);
    }

    private function presentRow(object $s): array
    {
        return ['id' => $s->id, 'type' => $s->suggestion_type, 'target_id' => $s->target_id, 'status' => $s->status, 'rationale' => $s->rationale,
            'confidence' => $s->confidence === null ? null : (float) $s->confidence, 'payload' => json_decode($s->payload, true)];
    }

    /** Al aceptar: una recomendación «sugerida» por trabajador en la bandeja del aula; solo se envía cuando alguien la aprueba allí. */
    public static function applyCourse(object $s, array $payload): array
    {
        // Revisión de seguridad: aceptar deja recomendaciones en la bandeja del aula; exige poder crearlas.
        app(RecordsService::class)->authorize(Registry::resource('AUL', 'course_recommendations'), 'create');
        $ctx = app(CompanyContext::class);
        $uid = (string) auth()->id();
        $ids = [];
        if (($payload['scope'] ?? 'position') === 'person') {
            $id = DB::selectOne("insert into course_recommendations (company_id, course_id, worker_id, source, recommended_by, target_scope, target_position_id, reason_code, message,
                                     ai_suggestion_id, channel, status, dedupe_key, created_by, updated_by)
                                 values (?, ?, ?, 'ai', ?, 'person', ?, 'ai_person_match', ?, ?, 'in_app', 'suggested', ?, ?, ?) on conflict do nothing returning id",
                [$ctx->companyId, $payload['course_id'], $payload['worker_id'], $uid, $payload['position_id'] ?? null, mb_substr((string) $s->rationale, 0, 500), $s->id,
                    'ai:'.$payload['course_id'].':'.$payload['worker_id'], $uid, $uid])?->id;

            return ['entity' => 'course_recommendations', 'ids' => array_filter([$id])];
        }
        if (($payload['scope'] ?? 'position') === 'buyer_company') {
            $id = DB::selectOne("insert into course_recommendations (company_id, course_id, buyer_company_ruc, buyer_company_name, source, recommended_by, target_scope, reason_code, message,
                                     ai_suggestion_id, status, dedupe_key, created_by, updated_by)
                                 values (?, ?, ?, ?, 'ai', ?, 'buyer_company', 'ai_buyer_company_match', ?, ?, 'suggested', ?, ?, ?) on conflict do nothing returning id",
                [$ctx->companyId, $payload['course_id'], $payload['buyer_company_ruc'], $payload['buyer_company_name'] ?? null, $uid, mb_substr((string) $s->rationale, 0, 500), $s->id,
                    'ai:'.$payload['course_id'].':ruc:'.$payload['buyer_company_ruc'], $uid, $uid])?->id;

            return ['entity' => 'course_recommendations', 'ids' => array_filter([$id])];
        }
        foreach (DB::select("select w.id from workers w where w.current_position_id = ? and w.status = 'active' and w.deleted_at is null
                              and not exists (select 1 from course_recommendations r where r.worker_id = w.id and r.course_id = ? and r.deleted_at is null and r.status not in ('dismissed', 'expired'))",
            [$payload['position_id'], $payload['course_id']]) as $w) {
            $ids[] = DB::selectOne("insert into course_recommendations (company_id, course_id, worker_id, source, recommended_by, target_scope, target_position_id, reason_code, message,
                                        ai_suggestion_id, channel, status, dedupe_key, created_by, updated_by)
                                    values (?, ?, ?, 'ai', ?, 'position', ?, 'ai_position_match', ?, ?, 'in_app', 'suggested', ?, ?, ?) returning id",
                [$ctx->companyId, $payload['course_id'], $w->id, $uid, $payload['position_id'], mb_substr((string) $s->rationale, 0, 500), $s->id,
                    'ai:'.$payload['course_id'].':'.$w->id, $uid, $uid])->id;
        }

        return ['entity' => 'course_recommendations', 'ids' => $ids];
    }

    /** Palabras significativas (5+ letras, sin las comunes). */
    private static function words(string $s): array
    {
        $stop = ['curso', 'cursos', 'básico', 'básicos', 'basico', 'conceptos', 'personal', 'trabajo', 'trabajos', 'virtual', 'general', 'seguridad', 'salud', 'correcto', 'sobre', 'para'];
        $w = preg_split('/[^\p{L}]+/u', mb_strtolower($s)) ?: [];

        return array_values(array_unique(array_filter($w, fn ($x) => mb_strlen($x) >= 5 && ! in_array($x, $stop, true))));
    }

    private function request(string $feature, string $module, string $subjectType, ?string $subjectId, string $summary, float $started, array $found): string
    {
        $ctx = app(CompanyContext::class);
        $user = (string) auth()->id();

        return DB::selectOne(
            "insert into ai_requests (company_id, user_id, feature, module_code, subject_type, subject_id, provider, model, prompt_template_code, prompt_version,
                input_redacted, contains_medical_data, input_summary, latency_ms, status, completed_at, created_by, updated_by)
             values (?, ?, ?, ?, ?, ?, 'escudosst_library', 'reglas', ?, '1', true, false, ?, ?, 'completed', now(), ?, ?) returning id",
            [$ctx->companyId, $user, $feature, $module, $subjectType, $subjectId, $feature, mb_substr($summary.($found ? ' (datos ocultos: '.implode(', ', $found).')' : ''), 0, 200),
                (int) ((microtime(true) - $started) * 1000), $user, $user]
        )->id;
    }

    private function suggestion(string $reqId, string $type, string $targetType, ?string $targetId, array $payload, ?string $rationale): array
    {
        $ctx = app(CompanyContext::class);
        $confidence = $payload['confidence'] ?? null;
        unset($payload['confidence']);
        $s = DB::selectOne(
            "insert into ai_suggestions (company_id, ai_request_id, suggestion_type, target_type, target_id, payload, rationale, confidence, status, expires_at, created_by, updated_by)
             values (?, ?, ?, ?, ?, ?::jsonb, ?, ?, 'pending', now() + interval '30 days', ?, ?) returning *",
            [$ctx->companyId, $reqId, $type, $targetType, $targetId, json_encode($payload, JSON_UNESCAPED_UNICODE), $rationale, $confidence, (string) auth()->id(), (string) auth()->id()]);

        return ['id' => $s->id, 'type' => $s->suggestion_type, 'target_id' => $s->target_id, 'status' => $s->status, 'rationale' => $s->rationale,
            'confidence' => $s->confidence === null ? null : (float) $s->confidence, 'payload' => json_decode($s->payload, true)];
    }
}
