<?php

namespace App\Modules\IAA;

use App\Core\Contracts\FileStorage;
use App\Core\Http\ApiProblem;
use App\Core\Support\LegalParams;
use App\Http\Controllers\Controller;
use App\Modules\REC\RecordsService;
use App\Modules\REC\Registry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * M-IAA §12 «Produce: sugerencias aplicables en ATS y RIS». Como el resto del asistente, son propuestas pendientes
 * (RN-IAA-01) que una persona acepta (al borrador, a su nombre, RN-IAA-02) o descarta.
 *
 *  POST /iaa/ats/suggest    {ats_form_id, step_id?}  peligros, riesgos y controles por jerarquía para la tarea (o un paso)
 *                                                    del ATS, con la biblioteca de EscudoSST y el catálogo de peligros
 *  POST /iaa/risst/outline  {risst_version_id}       lee el texto (o el PDF) del borrador del RISST y propone qué secciones
 *                                                    mínimas del art. 74 (parámetro ris_risst_sections) ya incluye
 */
class IaaApplyController extends Controller
{
    private const HIERARCHY = ['elimination' => 'Eliminación', 'substitution' => 'Sustitución', 'engineering' => 'Control de ingeniería',
        'administrative' => 'Control administrativo', 'signage' => 'Señalización', 'ppe' => 'EPP'];

    public function __construct(private GuidedController $guided) {}

    // ── ATS ────────────────────────────────────────────────────────────────

    public function ats(Request $request): JsonResponse
    {
        Usage::guard();
        $d = $request->validate(['ats_form_id' => ['required', 'uuid'], 'step_id' => ['nullable', 'uuid']], ['ats_form_id.required' => 'Elige el ATS.']);
        $this->guided->needs('ATS', 'el ATS');
        $f = DB::selectOne('select id, code, task, tools_equipment, work_location, status from ats_forms where id = ? and deleted_at is null', [$d['ats_form_id']]);
        if (! $f) {
            throw ApiProblem::notFound('El ATS no existe.');
        }
        if ($f->status !== 'draft') {
            throw new ApiProblem(409, 'conflict', 'ATS cerrado', 'Solo se sugieren pasos mientras el ATS está en borrador.');
        }
        $step = ! empty($d['step_id']) ? DB::selectOne('select id, step_number, description from ats_steps where id = ? and ats_form_id = ? and deleted_at is null', [$d['step_id'], $f->id]) : null;
        if (! empty($d['step_id']) && ! $step) {
            throw ApiProblem::notFound('El paso no existe.');
        }
        $text = trim(implode(' ', array_filter([$f->task, $step?->description, $f->tools_equipment, $f->work_location])));
        if (Sensitive::has($text)) {
            Sensitive::reject('iperc_suggestion', 'ATS', 'ats_form_id', 'El ATS tiene datos de salud de personas: el asistente no los procesa.');
        }
        $started = microtime(true);
        $proposals = $this->guided->propose($text, null);
        $req = $this->guided->request('iperc_suggestion', 'ATS', 'ats_forms', $f->id, 'Peligros y controles para el ATS '.($f->code ?? '').($step ? " · paso {$step->step_number}" : ''), $started);
        $out = [];
        foreach ($proposals as $p) {
            $controls = array_map(fn ($c) => (self::HIERARCHY[$c['hierarchy'] ?? ''] ?? 'Control administrativo').': '.$c['description'], $p['controls'] ?? []);
            if ($controls === []) {
                continue;   // un paso de ATS sin controles no se puede guardar
            }
            // El campo del paso admite 500 caracteres: entran los controles completos que quepan, en el orden de la jerarquía.
            $fit = [];
            foreach ($controls as $c) {
                if (mb_strlen(implode("\n", [...$fit, $c])) <= 500) {
                    $fit[] = $c;
                }
            }
            $controls = $fit ?: [mb_substr($controls[0], 0, 500)];
            $out[] = $this->guided->suggestion($req, 'ats_step', 'ats_forms', $f->id, [
                'ats_form_id' => $f->id, 'step_id' => $step?->id, 'step_number' => $step?->step_number,
                'description' => mb_substr((string) ($step?->description ?? $f->task), 0, 1000),
                'hazards' => mb_substr((string) $p['hazard'], 0, 500), 'risks' => isset($p['risk']) ? mb_substr((string) $p['risk'], 0, 500) : null, 'controls' => implode("\n", $controls),
                'confidence' => $p['confidence'] ?? null,
            ], $p['rationale'] ?? null);
        }

        return response()->json(['data' => ['request_id' => $req, 'form' => ['id' => $f->id, 'code' => $f->code, 'task' => $f->task],
            'step' => $step ? ['id' => $step->id, 'step_number' => (int) $step->step_number] : null, 'suggestions' => $out]], 201);
    }

    /**
     * Al aceptar: con un paso elegido, sus peligros, riesgos y controles se suman a los que ya tiene; sin paso, se agrega uno
     * nuevo al final. Va por el motor de registros (mismas reglas que a mano: solo en borrador).
     */
    public static function applyAts(object $s, array $payload, array $edit): array
    {
        $v = array_merge($payload, array_intersect_key($edit, array_flip(['description', 'hazards', 'risks', 'controls'])));
        $records = app(RecordsService::class);
        $res = Registry::resource('ATS', 'ats_steps');
        $step = ! empty($payload['step_id']) ? DB::selectOne('select id, hazards, risks, controls from ats_steps where id = ? and deleted_at is null', [$payload['step_id']]) : null;
        $join = fn (?string $a, ?string $b) => trim(implode("\n", array_filter([trim((string) $a), trim((string) $b)], fn ($x) => $x !== '')));
        if ($step) {
            $records->authorize($res, 'update');
            $records->update($res, $step->id, array_filter(['hazards' => $join($step->hazards, $v['hazards'] ?? null), 'risks' => $join($step->risks, $v['risks'] ?? null) ?: null,
                'controls' => $join($step->controls, $v['controls'] ?? null)], fn ($x) => $x !== null));
            $id = $step->id;
        } else {
            $records->authorize($res, 'create');
            $n = (int) DB::selectOne('select coalesce(max(step_number), 0) as n from ats_steps where ats_form_id = ? and deleted_at is null', [$payload['ats_form_id']])->n;
            $id = $records->create($res, array_filter(['ats_form_id' => $payload['ats_form_id'], 'step_number' => $n + 1, 'description' => mb_substr(trim((string) $v['description']), 0, 1000),
                'hazards' => $v['hazards'] ?? null, 'risks' => $v['risks'] ?? null, 'controls' => $v['controls'] ?? null], fn ($x) => $x !== null && $x !== ''))['id'];
        }
        $edited = array_intersect_key($edit, array_flip(['description', 'hazards', 'risks', 'controls'])) !== [];

        return ['entity' => 'ats_steps', 'ids' => [$id], 'status' => $edited ? 'edited_accepted' : 'accepted', 'step_id' => $id, 'updated' => (bool) $step];
    }

    // ── RISST ──────────────────────────────────────────────────────────────

    public function risst(Request $request): JsonResponse
    {
        Usage::guard();
        $d = $request->validate(['risst_version_id' => ['required', 'uuid']], ['risst_version_id.required' => 'Elige la versión del reglamento.']);
        $this->guided->needs('RIS', 'el RISST');
        $v = DB::selectOne('select id, version_number, title, content_html, file_id, status, content_outline from risst_versions where id = ? and deleted_at is null', [$d['risst_version_id']]);
        if (! $v) {
            throw ApiProblem::notFound('La versión del reglamento no existe.');
        }
        if ($v->status !== 'draft') {
            throw new ApiProblem(409, 'conflict', 'Versión cerrada', 'Solo se revisa una versión en borrador.');
        }
        $started = microtime(true);
        $text = trim(html_entity_decode(strip_tags(str_replace(['</p>', '<br>', '<br/>', '<br />', '</h1>', '</h2>', '</h3>', '</li>'], "\n", (string) $v->content_html)), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $ocr = false;
        if (mb_strlen($text) < 20 && $v->file_id) {
            $f = DB::selectOne('select bucket, object_key, is_medical from files where id = ? and deleted_at is null', [$v->file_id]);
            $raw = $f && ! $f->is_medical && app(FileStorage::class)->exists($f->bucket, $f->object_key) ? (string) app(FileStorage::class)->get($f->bucket, $f->object_key) : '';
            if (str_starts_with($raw, '%PDF')) {
                [$text, $ocr] = PdfText::read($raw);
            }
        }
        if (mb_strlen(trim($text)) < 20) {
            throw new ApiProblem(422, 'validation_failed', 'No hay texto', 'El borrador no tiene texto ni un PDF legible: escribe o adjunta el reglamento y vuelve a intentarlo.',
                ['errors' => ['risst_version_id' => ['Sin texto para leer.']]]);
        }
        if (Sensitive::has($text)) {
            Sensitive::reject('document_reading', 'RIS', 'risst_version_id', 'El reglamento tiene datos de salud de personas: el asistente no lo procesa.');
        }
        $sections = LegalParams::list('ris_risst_sections');
        if ($sections === []) {
            throw new ApiProblem(409, 'conflict', 'Sin secciones', 'No están configuradas las secciones mínimas del RISST (parámetro ris_risst_sections).');
        }
        $norm = fn (string $s) => mb_strtolower(Str::ascii($s));
        $body = $norm($text);
        $found = [];
        $rows = [];
        foreach ($sections as $sec) {
            $words = array_values(array_filter(preg_split('/[^a-z]+/', $norm((string) $sec)) ?: [], fn ($w) => strlen($w) >= 5));
            $hits = array_filter($words, fn ($w) => str_contains($body, $w));
            $ok = str_contains($body, $norm((string) $sec)) || ($words && count($hits) / count($words) >= 0.6);
            if ($ok) {
                $found[] = $sec;
            }
            $rows[] = ['name' => $sec, 'found' => $ok];
        }
        $req = $this->guided->request('document_reading', 'RIS', 'risst_versions', $v->id, "Secciones del RISST versión {$v->version_number}", $started);
        $s = $this->guided->suggestion($req, 'risst_outline', 'risst_versions', $v->id, ['risst_version_id' => $v->id, 'sections' => $rows, 'content_outline' => $found,
            'confidence' => round(count($found) / max(1, count($sections)), 2)],
            ($ocr ? 'Leído de un PDF escaneado (OCR). ' : '').'Secciones del art. 74 que el texto del borrador parece incluir. Revísalas: marcar una sección dice que el reglamento la tiene.');

        return response()->json(['data' => ['suggestion' => $s, 'missing' => array_values(array_diff($sections, $found))]], 201);
    }

    /** Al aceptar: marca en el borrador las secciones confirmadas (la persona puede quitar o sumar antes de aceptar). */
    public static function applyRisst(object $s, array $payload, array $edit): array
    {
        $allowed = LegalParams::list('ris_risst_sections');
        $list = array_key_exists('content_outline', $edit) ? array_values(array_intersect($allowed, (array) $edit['content_outline'])) : $payload['content_outline'];
        $res = Registry::resource('RIS', 'risst_versions');
        $records = app(RecordsService::class);
        $records->authorize($res, 'update');
        $current = json_decode((string) DB::selectOne('select content_outline from risst_versions where id = ?', [$payload['risst_version_id']])?->content_outline, true) ?: [];
        $records->update($res, $payload['risst_version_id'], ['content_outline' => array_values(array_unique(array_merge($current, $list)))]);

        return ['entity' => 'risst_versions', 'ids' => [$payload['risst_version_id']], 'status' => array_key_exists('content_outline', $edit) ? 'edited_accepted' : 'accepted', 'sections' => count($list)];
    }
}
