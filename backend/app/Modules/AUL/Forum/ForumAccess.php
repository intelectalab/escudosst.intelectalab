<?php

namespace App\Modules\AUL\Forum;

use App\Core\Auth\Permissions;
use App\Core\Http\ApiProblem;
use App\Core\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Quién entra a un foro (M-AUL RN-AUL-54): los matriculados del curso, su capacitador asignado y la administración del aula.
 * El personal (capacitador y administración) ve todos los mensajes; el participante, los publicados y los suyos.
 */
final class ForumAccess
{
    private const OUTSIDERS = ['worker', 'external_learner', 'contractor_admin'];

    /** Matrículas de una cuenta: por su ficha de trabajador, su cuenta de participante externo o la cuenta matriculada. */
    public const MINE = "(e.user_id = ? or e.worker_id in (select w.id from workers w where w.user_id = ?)
        or e.worker_id in (select m.worker_id from memberships m where m.user_id = ? and m.worker_id is not null and m.deleted_at is null)
        or e.external_learner_id in (select x.id from external_learners x where x.user_id = ? and x.deleted_at is null))";

    private const OPEN = "e.deleted_at is null and e.status <> 'cancelled' and (e.access_until is null or e.access_until > now())";

    public static function me(): string
    {
        return (string) auth()->id();
    }

    /** @return list<string> */
    public static function mine(?string $user = null): array
    {
        return array_fill(0, 4, $user ?? self::me());
    }

    public static function has(string $permission): bool
    {
        return in_array("aul.{$permission}", Permissions::effective(), true);
    }

    /** Capacitador asignado al curso o quien administra el aula. */
    public static function isStaff(string $courseId): bool
    {
        $role = app(CompanyContext::class)->roleCode;
        if (in_array($role, self::OUTSIDERS, true) || ! self::has('course_forums.update')) {
            return false;
        }

        return $role !== 'trainer' || (bool) DB::selectOne(
            'select 1 as ok from trainer_permissions where course_id = ? and trainer_user_id = ? and deleted_at is null
                and (valid_from is null or valid_from <= current_date) and (valid_until is null or valid_until >= current_date)', [$courseId, self::me()]);
    }

    /** Filtro SQL de los cursos que administra quien consulta. @return array{0: string, 1: list<string>} */
    public static function staffCourses(string $col): array
    {
        if (in_array(app(CompanyContext::class)->roleCode, self::OUTSIDERS, true) || ! self::has('course_forums.update')) {
            throw ApiProblem::forbidden('Los foros los administra el personal del aula. Los tuyos están en «Mis foros».');
        }
        if (app(CompanyContext::class)->roleCode !== 'trainer') {
            return ['', []];
        }

        return [" and exists (select 1 from trainer_permissions tp where tp.course_id = {$col} and tp.trainer_user_id = ? and tp.deleted_at is null
            and (tp.valid_from is null or tp.valid_from <= current_date) and (tp.valid_until is null or tp.valid_until >= current_date))", [self::me()]];
    }

    /** Matrícula con acceso vigente en el curso (la más reciente). */
    public static function enrollment(string $courseId, ?string $user = null): ?object
    {
        return DB::selectOne('select e.* from course_enrollments e where e.course_id = ? and '.self::OPEN.' and '.self::MINE.' order by e.enrolled_at desc nulls last limit 1',
            [$courseId, ...self::mine($user)]);
    }

    /** El foro con su curso, si quien lo pide puede entrar. Agrega staff (bool) y enrollment (?object). */
    public static function forum(string $id, bool $staffOnly = false): object
    {
        $f = Str::isUuid($id) ? DB::selectOne(
            'select f.*, c.title as course_title, c.code as course_code, c.status as course_status, c.completion_commitment
               from course_forums f join courses c on c.id = f.course_id and c.deleted_at is null where f.id = ? and f.deleted_at is null', [$id]) : null;
        if ($f) {
            $f->staff = self::isStaff($f->course_id);
            $f->enrollment = $f->staff ? null : self::enrollment($f->course_id);
        }
        // Mismo mensaje exista o no: quien no participa no se entera de que el foro existe.
        if (! $f || (! $f->staff && ($staffOnly || ! $f->enrollment || $f->status === 'draft'))) {
            throw ApiProblem::notFound('El foro no existe o no participas en su curso.');
        }
        if (! $f->staff && $f->completion_commitment === 'mandatory' && ! $f->enrollment->commitment_accepted_at) {
            throw new ApiProblem(409, 'commitment_required', 'Acepta el compromiso', 'Antes de entrar al foro acepta el compromiso de culminación en el curso.');
        }

        return $f;
    }

    /** @return array{0: object, 1: object} tema y foro */
    public static function thread(string $id, bool $staffOnly = false): array
    {
        $t = Str::isUuid($id) ? DB::selectOne('select * from forum_threads where id = ? and deleted_at is null', [$id]) : null;
        $f = $t ? self::forum($t->forum_id, $staffOnly) : null;
        if (! $f || (! $f->staff && $t->moderation_status !== 'published' && $t->author_user_id !== self::me())) {
            throw ApiProblem::notFound('El tema no existe o ya no está publicado.');
        }

        return [$t, $f];
    }

    /** @return array{0: object, 1: object, 2: object} mensaje, tema y foro */
    public static function post(string $id, bool $staffOnly = false): array
    {
        $p = Str::isUuid($id) ? DB::selectOne('select * from forum_posts where id = ? and deleted_at is null', [$id]) : null;
        [$t, $f] = $p ? self::thread($p->thread_id, $staffOnly) : [null, null];
        if (! $p || (! $f->staff && $p->moderation_status !== 'published' && $p->author_user_id !== self::me())) {
            throw ApiProblem::notFound('El mensaje no existe o ya no está publicado.');
        }

        return [$p, $t, $f];
    }

    /** El adjunto de un mensaje lo abre quien puede leer ese mensaje. */
    public static function mayReadFile(string $fileId): bool
    {
        $p = DB::selectOne('select id from forum_posts where attachment_file_id = ? and deleted_at is null', [$fileId]);
        try {
            return $p && self::post($p->id);
        } catch (ApiProblem) {
            return false;
        }
    }
}
