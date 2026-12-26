<?php

namespace App\Modules\AUL\Scorm;

use App\Core\Http\ApiProblem;
use App\Core\Support\LegalParams;
use App\Core\Tenancy\CompanyContext;
use App\Http\Controllers\Controller;
use App\Modules\AUL\Forum\ForumAccess;
use App\Modules\AUL\Forum\Forums;
use App\Modules\DOC\FilesController;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Biblioteca de paquetes SCORM (SCR-AUL-23, ESC-AUL-28):
 *  GET    /aul/admin/scorm            paquetes con su validación y los cursos que los usan
 *  POST   /aul/admin/scorm            subir {file, title?, replaces_package_id?}
 *  PUT    /aul/admin/scorm/{id}       cambiar el nombre
 *  POST   /aul/admin/scorm/{id}/archive
 *  DELETE /aul/admin/scorm/{id}       solo si ningún curso lo usa
 * RN-AUL-46: la biblioteca funciona sin el dominio aislado; abrir el paquete dentro del curso no. Mientras el Dueño no escriba ese dominio
 * en Panel › Proveedores y claves (DA-71), un curso con una lección SCORM no se publica.
 */
class PackageLibrary extends Controller
{
    /** Tope del servidor (nginx y PHP aceptan 64 MB por envío); el Dueño puede fijar uno menor (P-113). */
    public const SERVER_MAX_MB = 60;

    public const SOURCES = ['package', 'activity_time', 'both'];

    public const NOT_RUNNABLE = 'los paquetes SCORM todavía no se pueden abrir dentro del curso, porque EscudoSST aún no tiene configurado el dominio donde se abren. Quita la lección o deja el curso en borrador.';

    public static function maxMb(): int
    {
        return max(1, min(self::SERVER_MAX_MB, (int) LegalParams::number('aul.scorm_package_max_mb', self::SERVER_MAX_MB)));
    }

    public static function sourceDefault(): string
    {
        $v = LegalParams::text('aul.scorm_completion_source_default', 'both');

        return in_array($v, self::SOURCES, true) ? $v : 'both';
    }

    public function index(): JsonResponse
    {
        $this->staff();
        $rows = DB::select(
            "select p.id, p.title, p.standard, p.scorm_edition, p.entry_href, p.sco_count, p.mastery_score, p.max_time_allowed_seconds, p.size_mb, p.package_version, p.replaces_package_id, p.validated_at,
                    p.validation_report, p.status, p.created_at, u.full_name as uploaded_by, fl.original_name as file_name
               from scorm_packages p left join users u on u.id = p.uploaded_by left join files fl on fl.id = p.package_file_id
              where p.deleted_at is null order by p.status = 'archived', p.title, p.package_version desc");
        $uses = [];
        foreach (DB::select("select l.scorm_package_id as pid, c.id, c.title, c.status from course_lessons l join courses c on c.id = l.course_id and c.deleted_at is null where l.deleted_at is null and l.scorm_package_id is not null order by c.title") as $r) {
            $uses[$r->pid][$r->id] = ['id' => $r->id, 'title' => $r->title, 'status' => $r->status];
        }
        foreach ($rows as $p) {
            $p->validation_report = json_decode($p->validation_report ?? '{}', true);
            $p->courses = array_values($uses[$p->id] ?? []);
        }

        return response()->json(['data' => $rows, 'meta' => ['max_mb' => self::maxMb(), 'completion_source_default' => self::sourceDefault(), 'can_open' => ContentDomain::configured(),
            'can' => ['create' => ForumAccess::has('scorm_packages.create'), 'update' => ForumAccess::has('scorm_packages.update'), 'delete' => ForumAccess::has('scorm_packages.delete')]]]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->staff();
        $d = $request->validate(['title' => ['nullable', 'string', 'max:200'], 'replaces_package_id' => ['nullable', 'uuid']]);
        $file = $request->file('file');
        if (! $file || ! $file->isValid()) {
            throw Forums::invalid('file', 'Elige el paquete en .zip.');
        }
        if ($file->getSize() > ($max = self::maxMb()) * 1024 * 1024) {
            throw Forums::invalid('file', "El paquete pesa más de {$max} MB.");
        }
        $old = null;
        if (! empty($d['replaces_package_id'])) {
            $old = $this->find($d['replaces_package_id']);
            if (DB::selectOne('select 1 as ok from scorm_packages where replaces_package_id = ? and deleted_at is null', [$old->id])) {
                throw new ApiProblem(409, 'conflict', 'Ya tiene una versión nueva', 'Ese paquete ya fue reemplazado: sube la versión nueva sobre el más reciente.');
            }
        }
        $path = (string) $file->getRealPath();
        $hash = hash_file('sha256', $path);
        $same = DB::selectOne('select id, title, package_version, status from scorm_packages where package_hash = ? and deleted_at is null order by package_version desc limit 1', [$hash]);
        if ($same && (! $old || $same->id !== $old->id)) {
            throw new ApiProblem(409, 'duplicate_package', 'Ya está en tu biblioteca', "Es el mismo contenido de «{$same->title}» (versión {$same->package_version}). Úsalo o súbelo como su versión nueva.",
                ['existing' => ['id' => $same->id, 'title' => $same->title]]);
        }
        $r = PackageReader::read($path);
        $title = trim((string) ($d['title'] ?? '')) ?: ($old->title ?? $r['title'] ?? pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME));
        $ok = $r['errors'] === [];
        $id = DB::transaction(function () use ($file, $r, $title, $hash, $old, $ok) {
            $fid = FilesController::put($file, 'application/zip', 'zip', 'AUL', 'scorm_packages');
            $me = ForumAccess::me();
            $pid = DB::selectOne(
                "insert into scorm_packages (company_id, title, standard, scorm_edition, package_file_id, package_hash, manifest_identifier, entry_href, sco_count, mastery_score, max_time_allowed_seconds, size_mb,
                        package_version, replaces_package_id, uploaded_by, validated_at, validation_report, status, created_by, updated_by)
                 values (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, now(), ?::jsonb, ?, ?, ?) returning id",
                [app(CompanyContext::class)->companyId, mb_substr($title, 0, 200), $r['standard'], $r['edition'], $fid, $hash, $r['identifier'], $r['entry_href'], $r['sco_count'], $r['mastery_score'], $r['max_seconds'],
                    max(0.01, round($file->getSize() / 1048576, 2)), $old ? (int) $old->package_version + 1 : 1, $old?->id, $me,
                    json_encode(['errors' => $r['errors'], 'warnings' => $r['warnings'], 'files' => $r['files'], 'scos' => $r['scos']], JSON_UNESCAPED_UNICODE), $ok ? 'ready' : 'error', $me, $me])->id;
            DB::update('update files set entity_id = ? where id = ?', [$pid, $fid]);
            Forums::audit('aul.scorm_uploaded', 'scorm_packages', $pid, ['title' => $title, 'status' => $ok ? 'ready' : 'error', 'version' => $old ? (int) $old->package_version + 1 : 1]);

            return $pid;
        });
        self::archiveReplaced(DB::connection());

        return response()->json(['data' => ['id' => $id, 'title' => $title, 'status' => $ok ? 'ready' : 'error', 'errors' => $r['errors'], 'warnings' => $r['warnings']]], 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $p = $this->find($id);
        $d = $request->validate(['title' => ['required', 'string', 'min:3', 'max:200']], ['title.required' => 'Escribe el nombre.', 'title.min' => 'El nombre es muy corto.']);
        DB::update('update scorm_packages set title = ?, updated_by = ? where id = ?', [trim($d['title']), ForumAccess::me(), $p->id]);

        return response()->json(['data' => ['id' => $p->id]]);
    }

    public function archive(string $id): JsonResponse
    {
        $p = $this->find($id);
        $this->assertUnused($p);
        DB::update("update scorm_packages set status = 'archived', updated_by = ? where id = ?", [ForumAccess::me(), $p->id]);
        Forums::audit('aul.scorm_archived', 'scorm_packages', $p->id, ['title' => $p->title]);

        return response()->json(['data' => ['id' => $p->id, 'status' => 'archived']]);
    }

    public function destroy(string $id): JsonResponse
    {
        $p = $this->find($id);
        $this->assertUnused($p);
        DB::transaction(function () use ($p) {
            DB::update('update scorm_packages set deleted_at = now(), updated_by = ? where id = ?', [ForumAccess::me(), $p->id]);
            DB::update("update files set status = 'deleted', deleted_at = now(), updated_by = ? where id = ?", [ForumAccess::me(), $p->package_file_id]);
            Forums::audit('aul.scorm_deleted', 'scorm_packages', $p->id, ['title' => $p->title]);
        });

        return response()->json(['data' => ['deleted' => true]]);
    }

    /** Paquete listo para usarse en una lección. */
    public static function ready(string $id): object
    {
        $p = Str::isUuid($id) ? DB::selectOne('select * from scorm_packages where id = ? and deleted_at is null', [$id]) : null;
        if (! $p || $p->status !== 'ready') {
            throw Forums::invalid('scorm_package_id', $p && $p->status === 'error' ? 'Ese paquete tiene errores y no se puede usar en una lección.' : 'Elige un paquete listo de la biblioteca.');
        }

        return $p;
    }

    /** RN-AUL-45 y §9: la versión reemplazada por una lista se archiva cuando ningún curso vigente la usa. */
    public static function archiveReplaced(ConnectionInterface $db): int
    {
        return $db->update(
            "update scorm_packages p set status = 'archived' where p.deleted_at is null and p.status in ('ready', 'error')
                and exists (select 1 from scorm_packages n where n.replaces_package_id = p.id and n.status = 'ready' and n.deleted_at is null)
                and not exists (select 1 from course_lessons l join courses c on c.id = l.course_id and c.deleted_at is null and c.status <> 'archived' where l.scorm_package_id = p.id and l.deleted_at is null)");
    }

    private function assertUnused(object $p): void
    {
        $c = DB::selectOne("select c.title from course_lessons l join courses c on c.id = l.course_id and c.deleted_at is null and c.status <> 'archived' where l.scorm_package_id = ? and l.deleted_at is null limit 1", [$p->id]);
        if ($c) {
            throw new ApiProblem(409, 'conflict', 'Paquete en uso', "Lo usa el curso «{$c->title}»: quita primero esa lección.");
        }
    }

    private function staff(): void
    {
        ForumAccess::staffCourses('x');   // personal del aula; el participante no ve la biblioteca
    }

    private function find(string $id): object
    {
        $this->staff();

        return DB::selectOne('select * from scorm_packages where id = ? and deleted_at is null', [$id]) ?? throw ApiProblem::notFound('El paquete no existe o es de otra empresa.');
    }
}
