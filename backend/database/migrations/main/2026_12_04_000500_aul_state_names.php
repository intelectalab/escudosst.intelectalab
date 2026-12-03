<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Nombres de estado como en la ficha M-AUL §9:
 *  - courses «draft → published → closed → archived»: se agrega closed. Al publicarse una versión nueva, la anterior queda
 *    cerrada (no recibe matrículas) y se archiva al terminar sus matrículas en curso. Las versiones que ya se archivaron con
 *    matrículas en curso pasan a closed.
 *  - quiz_attempts «started → submitted → graded»: in_progress pasa a started. expired se quita: el intento que vence se envía
 *    con lo guardado (queda submitted o graded), nunca se usó; si hubiera alguno, pasa a submitted.
 *  - course_recommendations: se agrega approved (aprobada, por enviar); el envío la publica en el portal (sent).
 *  - lms_connections «draft → active → error → disabled»: pending pasa a draft.
 * learning_activity_sessions y recommendation_rules no tienen columna de estado (la sesión se abre/cierra con ended_at y
 * end_reason; la regla usa is_active): no llevan CHECK de estado.
 * Las tablas tienen FORCE RLS: el dueño solo puede migrar los datos quitándolo un momento dentro de la transacción.
 * Se corre con el rol dueño: php artisan migrate --database=pgsql_owner
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private function swap(string $table, array $values, array $renames, ?string $default = null, ?string $extra = null): void
    {
        DB::transaction(function () use ($table, $values, $renames, $default, $extra) {
            DB::statement("alter table {$table} drop constraint if exists {$table}_status_check");
            DB::statement("alter table {$table} no force row level security");
            foreach ($renames as $from => $to) {
                DB::statement("update {$table} set status = ? where status = ?", [$to, $from]);
            }
            if ($extra) {
                DB::statement($extra);
            }
            DB::statement("alter table {$table} force row level security");
            if ($default) {
                DB::statement("alter table {$table} alter column status set default '{$default}'");
            }
            DB::statement("alter table {$table} add constraint {$table}_status_check check (status in ('".implode("', '", $values)."'))");
        });
    }

    public function up(): void
    {
        $this->swap('courses', ['draft', 'published', 'closed', 'archived'], [], null,
            "update courses c set status = 'closed' where c.status = 'archived' and c.deleted_at is null
                and exists (select 1 from courses n where n.previous_course_id = c.id and n.deleted_at is null)
                and exists (select 1 from course_enrollments e where e.course_id = c.id and e.deleted_at is null and e.status in ('enrolled', 'in_progress'))");
        $this->swap('quiz_attempts', ['started', 'submitted', 'graded'], ['in_progress' => 'started'], 'started',
            "update quiz_attempts set status = 'submitted', submitted_at = coalesce(submitted_at, expires_at, updated_at) where status = 'expired'");
        $this->swap('course_recommendations', ['suggested', 'approved', 'sent', 'viewed', 'clicked', 'converted', 'dismissed', 'expired'], []);
        $this->swap('lms_connections', ['draft', 'active', 'error', 'disabled'], ['pending' => 'draft'], 'draft');
    }

    public function down(): void
    {
        $this->swap('courses', ['draft', 'published', 'archived'], ['closed' => 'archived']);
        $this->swap('quiz_attempts', ['in_progress', 'submitted', 'graded', 'expired'], ['started' => 'in_progress'], 'in_progress');
        $this->swap('course_recommendations', ['suggested', 'sent', 'viewed', 'clicked', 'converted', 'dismissed', 'expired'], ['approved' => 'suggested']);
        $this->swap('lms_connections', ['pending', 'active', 'error', 'disabled'], ['draft' => 'pending'], 'pending');
    }
};
