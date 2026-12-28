<?php

namespace App\Modules\REC;

use App\Core\Contracts\PdfRenderer;
use App\Core\Http\ApiProblem;
use App\Http\Controllers\Controller;
use App\Modules\REC\Sat\SatFormEditor;
use App\Modules\REC\Sat\SatFormSet;
use App\Modules\SUS\Services\AccountsService;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Formularios del MTPE por versión (RN-ACC-16 y 17): los ve el equipo de la plataforma y los cambia solo el Dueño; todo queda en la bitácora.
 *  GET    /internal/catalogs/sat-forms                    versiones y última revisión de la norma
 *  GET    /internal/catalogs/sat-forms/{v}                contenido («base» es la del D.S. 006-2022-TR) y qué cambia frente a la anterior
 *  GET    /internal/catalogs/sat-forms/{v}/form.pdf?form= el formulario en blanco, para revisarlo
 *  POST   /internal/catalogs/sat-forms                    crea el borrador de la versión siguiente (uno a la vez)
 *  PUT    /internal/catalogs/sat-forms/{id}               guarda el borrador
 *  DELETE /internal/catalogs/sat-forms/{id}               descarta el borrador
 *  POST   /internal/catalogs/sat-forms/{id}/publish       lo publica desde su fecha de vigencia
 *  POST   /internal/catalogs/sat-forms/{id}/unpublish     lo devuelve a borrador si todavía no rige
 *  POST   /internal/catalogs/sat-forms/reviews            anota que se revisó si hay norma nueva y cuándo recordarlo
 */
class SatFormsController extends Controller
{
    public function __construct(private readonly AccountsService $accounts) {}

    private function db(): ConnectionInterface
    {
        return DB::connection('platform');
    }

    /** Última revisión de la norma y si ya toca otra. Sin ninguna revisión, toca desde el inicio. @return array<string, mixed> */
    public static function review(): array
    {
        $r = DB::connection('platform')->selectOne('select r.reviewed_at, r.outcome, r.note, r.next_review_on, u.full_name as reviewed_by from sat_form_reviews r left join users u on u.id = r.reviewed_by order by r.reviewed_at desc limit 1');

        return ['last' => $r, 'due' => ! $r || $r->next_review_on <= now('America/Lima')->toDateString()];
    }

    public function index(): JsonResponse
    {
        $rows = $this->db()->select(
            "select v.id, v.version_no, v.norm, v.norm_published_on, v.valid_from, v.effective_at, v.note, v.status, v.updated_at, v.published_at, u.full_name as published_by
               from sat_form_versions v left join users u on u.id = v.published_by order by v.version_no desc");
        $current = SatFormSet::at()->number;
        $list = array_map(fn ($r) => (array) $r + ['state' => $r->status === 'draft' ? 'draft' : ((int) $r->version_no === $current ? 'current' : (Carbon::parse($r->effective_at)->isFuture() ? 'scheduled' : 'replaced'))], $rows);
        $list[] = ['id' => 'base', 'version_no' => 1, 'norm' => SatFormSet::BASE_NORM, 'norm_published_on' => '2022-04-28', 'valid_from' => null, 'effective_at' => null, 'note' => null, 'status' => 'published',
            'published_by' => null, 'published_at' => null, 'state' => $current === 1 ? 'current' : 'replaced'];

        return response()->json(['data' => ['versions' => $list, 'review' => self::review()]]);
    }

    private function find(string $id, bool $draft = false): object
    {
        $r = $this->db()->selectOne('select * from sat_form_versions where id = ?', [$id]) ?? throw ApiProblem::notFound('Esa versión del formulario no existe.');
        if ($draft && $r->status !== 'draft') {
            throw ApiProblem::invalidTransition('Esta versión ya se publicó y no se cambia: crea una versión nueva.');
        }

        return $r;
    }

    /** Contenido de la versión publicada anterior a esta. @return array<string, mixed> */
    private function previous(int $number): array
    {
        $r = $this->db()->selectOne("select version_no, norm, content from sat_form_versions where status = 'published' and version_no < ? order by version_no desc limit 1", [$number]);

        return $r ? SatFormSet::fromRow($r)->content : SatFormSet::baseContent();
    }

    public function show(string $version): JsonResponse
    {
        if ($version === 'base') {
            $set = SatFormSet::base();
            $row = ['id' => 'base', 'version_no' => 1, 'norm' => $set->norm, 'norm_published_on' => '2022-04-28', 'valid_from' => null, 'note' => null, 'status' => 'published'];
            $changes = [];
            $prev = $set->content;
        } else {
            $r = $this->find($version);
            $set = SatFormSet::fromRow($r);
            $row = ['id' => $r->id, 'version_no' => (int) $r->version_no, 'norm' => $r->norm, 'norm_published_on' => $r->norm_published_on, 'valid_from' => $r->valid_from, 'note' => $r->note, 'status' => $r->status];
            $prev = $this->previous((int) $r->version_no);
            $changes = SatFormEditor::diff($prev, $set->content);
        }
        // Lo que ya estaba publicado: en el borrador se oculta, no se quita. Las opciones nuevas van siempre al final de su lista.
        $fixed = ['fields' => array_map(fn ($f) => array_column(array_merge([], ...array_column($f['sections'], 'fields')), 'key'), $prev['forms']),
            'options' => array_map(fn ($t) => count($t['rows']), $prev['tables'])];

        return response()->json(['data' => $row + ['content' => $set->content, 'changes' => $changes, 'fixed' => $fixed]]);
    }

    public function pdf(Request $request, string $version): Response
    {
        $form = (int) $request->validate(['form' => ['required', 'integer', 'between:1,4']])['form'];
        $set = $version === 'base' ? SatFormSet::base() : SatFormSet::fromRow($this->find($version));
        $html = view('reports.sat_sheet', ['s' => $set->blank($form), 'company' => ['legal_name' => ''], 'generatedAt' => now('America/Lima')->format('d/m/Y H:i')])->render();

        return response(app(PdfRenderer::class)->render($html, ['paper' => 'A4']), 200, ['Content-Type' => 'application/pdf', 'Cache-Control' => 'no-store, private',
            'Content-Disposition' => "inline; filename=\"formulario-mtpe-{$form}-v{$set->number}.pdf\""]);
    }

    public function store(Request $request): JsonResponse
    {
        $actor = $request->user()->id;
        $id = $this->db()->transaction(function () use ($actor) {
            $this->db()->statement('lock table sat_form_versions in share row exclusive mode');
            if ($this->db()->selectOne("select 1 as ok from sat_form_versions where status = 'draft'")) {
                throw ApiProblem::invalidTransition('Ya hay un borrador: termínalo o descártalo antes de crear otro.');
            }
            $last = $this->db()->selectOne("select version_no, norm, norm_published_on, content from sat_form_versions order by version_no desc limit 1");

            return $this->db()->selectOne("insert into sat_form_versions (version_no, norm, norm_published_on, content, status, created_by, updated_by) values (?, ?, ?, ?::jsonb, 'draft', ?, ?) returning id",
                [($last->version_no ?? 1) + 1, $last->norm ?? SatFormSet::BASE_NORM, $last ? $last->norm_published_on : '2022-04-28',
                    $last->content ?? json_encode(SatFormSet::baseContent(), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $actor, $actor])->id;
        });
        $this->accounts->audit($actor, 'sat_form_draft_created', 'sat_form_versions', $id, []);

        return $this->show($id)->setStatusCode(201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $r = $this->find($id, true);
        $d = $request->validate([
            'norm' => ['required', 'string', 'min:5', 'max:150'],
            'norm_published_on' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'valid_from' => ['nullable', 'date_format:Y-m-d'],
            'note' => ['nullable', 'string', 'max:500'],
            'content' => ['required', 'array'],
        ], ['norm.required' => 'Escribe la norma que aprueba el formulario.', 'norm.min' => 'Escribe la norma completa, por ejemplo «D.S. 006-2022-TR».', 'norm_published_on.before_or_equal' => 'La norma no puede publicarse en el futuro.']);
        $content = SatFormEditor::build($d['content'], $this->previous((int) $r->version_no));
        $n = $this->db()->update("update sat_form_versions set norm = ?, norm_published_on = ?, valid_from = ?, note = ?, content = ?::jsonb, updated_by = ? where id = ? and status = 'draft'",
            [trim($d['norm']), $d['norm_published_on'] ?? null, $d['valid_from'] ?? null, $d['note'] ?? null, json_encode($content, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $request->user()->id, $id]);
        if ($n === 0) {
            throw ApiProblem::invalidTransition('El borrador ya se publicó o se descartó: vuelve a cargar la pantalla.');
        }

        return $this->show($id);
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        $r = $this->find($id, true);
        $changes = SatFormEditor::diff($this->previous((int) $r->version_no), SatFormSet::fromRow($r)->content);
        $this->db()->delete("delete from sat_form_versions where id = ? and status = 'draft'", [$id]);
        $this->accounts->audit($request->user()->id, 'sat_form_draft_discarded', 'sat_form_versions', $id, ['norm' => $r->norm, 'changes' => $changes]);

        return response()->json(['data' => ['id' => $id]]);
    }

    public function publish(Request $request, string $id): JsonResponse
    {
        $r = $this->find($id, true);
        $today = now('America/Lima')->toDateString();
        $from = $r->valid_from ?: $today;
        if ($from < $today) {
            $this->fail('valid_from', 'La fecha desde la que rige no puede ser anterior a hoy: las fichas ya notificadas conservan su versión.');
        }
        $last = $this->db()->selectOne("select valid_from from sat_form_versions where status = 'published' order by version_no desc limit 1");
        if ($last && $from < $last->valid_from) {
            $this->fail('valid_from', 'Ya hay una versión que rige desde el '.Carbon::parse($last->valid_from)->format('d/m/Y').': usa esa fecha o una posterior.');
        }
        $prev = $this->db()->selectOne("select norm from sat_form_versions where status = 'published' and version_no < ? order by version_no desc limit 1", [$r->version_no]);
        $changes = SatFormEditor::diff($this->previous((int) $r->version_no), SatFormSet::fromRow($r)->content);
        if ($changes === [] && $r->norm === ($prev->norm ?? SatFormSet::BASE_NORM)) {
            $this->fail('content', 'El borrador es igual a la versión anterior: no hay nada que publicar.');
        }
        $actor = $request->user()->id;
        // Publicada hoy rige desde este momento, para que una ficha notificada en la mañana conserve la versión con la que se llenó.
        $effective = $from === $today ? now() : Carbon::parse($from, 'America/Lima');
        $n = $this->db()->update("update sat_form_versions set status = 'published', valid_from = ?, effective_at = ?::timestamptz, published_at = now(), published_by = ?, updated_by = ? where id = ? and status = 'draft'",
            [$from, $effective->toIso8601String(), $actor, $actor, $id]);
        if ($n === 0) {
            throw ApiProblem::invalidTransition('El borrador ya se publicó o se descartó: vuelve a cargar la pantalla.');
        }
        $this->accounts->audit($actor, 'sat_form_published', 'sat_form_versions', $id, ['version' => (int) $r->version_no, 'norm' => $r->norm, 'valid_from' => $from, 'changes' => $changes]);

        return $this->show($id);
    }

    public function unpublish(Request $request, string $id): JsonResponse
    {
        $r = $this->find($id);
        if ($r->status !== 'published' || ! Carbon::parse($r->effective_at)->isFuture()) {
            throw ApiProblem::invalidTransition('Esta versión ya rige: para corregirla crea una versión nueva.');
        }
        if ($this->db()->selectOne('select 1 as ok from sat_form_versions where version_no > ?', [$r->version_no])) {
            throw ApiProblem::invalidTransition('Hay una versión posterior: descártala primero.');
        }
        $this->db()->update("update sat_form_versions set status = 'draft', effective_at = null, published_at = null, published_by = null, updated_by = ? where id = ?", [$request->user()->id, $id]);
        $this->accounts->audit($request->user()->id, 'sat_form_unpublished', 'sat_form_versions', $id, ['version' => (int) $r->version_no, 'valid_from' => $r->valid_from]);

        return $this->show($id);
    }

    public function addReview(Request $request): JsonResponse
    {
        $d = $request->validate([
            'outcome' => ['required', 'in:no_change,new_norm'],
            'months' => ['required', 'integer', 'between:1,24'],
            'note' => ['nullable', 'string', 'max:500'],
        ], ['months.required' => 'Elige en cuántos meses recordarlo.', 'months.between' => 'Elige entre 1 y 24 meses.']);
        $next = now('America/Lima')->addMonthsNoOverflow((int) $d['months'])->toDateString();
        $actor = $request->user()->id;
        $id = $this->db()->selectOne('insert into sat_form_reviews (outcome, note, next_review_on, reviewed_by) values (?, ?, ?, ?) returning id', [$d['outcome'], $d['note'] ?? null, $next, $actor])->id;
        $this->accounts->audit($actor, 'sat_form_reviewed', 'sat_form_reviews', $id, ['outcome' => $d['outcome'], 'next_review_on' => $next, 'note' => $d['note'] ?? null]);

        return response()->json(['data' => self::review()], 201);
    }

    private function fail(string $field, string $message): never
    {
        throw new ApiProblem(422, 'validation_failed', 'Revisa los datos', $message, ['errors' => [$field => [$message]]]);
    }
}
