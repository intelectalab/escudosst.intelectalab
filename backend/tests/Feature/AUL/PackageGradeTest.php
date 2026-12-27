<?php

// La nota del paquete cuenta para el curso (RN-AUL-67), el motivo de los guardados rechazados, su Excel y su aviso (SCR-AUL-33).
// Usa los ayudantes de ScormRunTest (runZip, runCourse, runLaunch, runCommit).

require_once __DIR__.'/ScormHelpers.php';

use App\Modules\AUL\AulAlerts;
use App\Modules\AUL\Scorm\RunToken;
use App\Modules\TRB\SheetReader;
use Illuminate\Support\Facades\DB;

beforeEach(fn () => runSetUp($this));
afterEach(fn () => runTearDown($this));

/** @return array<string, mixed> */
function pgCmi(string $raw, string $status = 'completed'): array
{
    return ['cmi.core.lesson_status' => $status, 'cmi.core.score.raw' => $raw, 'cmi.core.score.min' => '0', 'cmi.core.score.max' => '20'];
}

it('la nota del paquete entra como intento externo, en la escala del curso, y decide con la mínima del curso', function () {
    [$e, $l, $w] = runCourse($this, runZip());
    DB::update('update courses set passing_score = 70 where id = ?', [$this->course]);
    $a = runLaunch($this, $e, $l, $w)->json('data');
    // 10 de 20 es 50 %: el paquete dice «completado», pero el curso pide 70 %.
    $r = runCommit($this, $e, $l, $w, $a['run_token'], pgCmi('10'), true)->assertOk()->json('data');
    expect($r['lesson_done'])->toBeFalse()->and($r['missing'])->toContain('50 %')->toContain('70 %');
    $q = DB::selectOne('select * from quiz_attempts where enrollment_id = ?', [$e]);
    expect($q->source)->toBe('external')->and((float) $q->score)->toBe(50.0)->and($q->passed)->toBeFalse()->and($q->status)->toBe('graded');
    $this->postJson("/api/v1/aul/enrollments/{$e}/lessons/{$l}/done", [], $w)->assertStatus(409);
    expect($this->getJson("/api/v1/aul/enrollments/{$e}", $w)->json('data.lessons.0.scorm.can_restart'))->toBeTrue();

    $b = runLaunch($this, $e, $l, $w, ['restart' => true])->assertOk()->json('data');
    runCommit($this, $e, $l, $w, $b['run_token'], pgCmi('18'), true)->assertOk()->assertJsonPath('data.lesson_done', true);
    $en = DB::selectOne('select status, final_score, passed from course_enrollments where id = ?', [$e]);
    expect($en->status)->toBe('completed')->and((float) $en->final_score)->toBe(90.0)->and($en->passed)->toBeTrue();

    $g = $this->getJson("/api/v1/aul/admin/courses/{$this->course}/grades", $this->h)->assertOk()->json('data');
    expect($g['exams'])->toHaveCount(1)->and($g['rows'][0]['exams'][$l]['attempts'])->toBe(2)->and((float) $g['rows'][0]['exams'][$l]['best_pct'])->toBe(90.0);
    // La nota viene del paquete: no se modifica a mano.
    $this->postJson("/api/v1/aul/admin/attempts/{$q->id}/regrade", ['score_pct' => 100, 'reason' => 'Quiero subirla'], $this->h)->assertStatus(409);
    // Volver a abrirlo con peor nota no baja la del curso completado.
    $c = runLaunch($this, $e, $l, $w)->json('data');
    runCommit($this, $e, $l, $w, $c['run_token'], pgCmi('2'), true)->assertOk();
    expect((float) DB::selectOne('select final_score from course_enrollments where id = ?', [$e])->final_score)->toBe(90.0)
        ->and(DB::selectOne('select status from course_enrollments where id = ?', [$e])->status)->toBe('completed');
});

it('manda la mínima del curso sobre la del paquete; sin nota no estorba, y se puede apagar antes de matricular', function () {
    [$e, $l, $w] = runCourse($this, runZip('1.2', 1, '<adlcp:masteryscore>90</adlcp:masteryscore>'));
    DB::update('update courses set passing_score = 70 where id = ?', [$this->course]);
    $a = runLaunch($this, $e, $l, $w)->json('data');
    // El paquete pide 90 y lo da por desaprobado; el curso pide 70 y lo aprueba.
    runCommit($this, $e, $l, $w, $a['run_token'], ['cmi.core.lesson_status' => 'completed', 'cmi.core.score.raw' => '80'], true)->assertOk()
        ->assertJsonPath('data.status', 'failed')->assertJsonPath('data.lesson_done', true);
    $url = "/api/v1/aul/admin/courses/{$this->course}/lessons/{$l}/package-grade";
    $this->putJson($url, ['counts' => false, 'weight' => 1], $this->h)->assertStatus(409);   // ya hay matriculados
    $this->putJson($url, ['counts' => false, 'weight' => 1], $w)->assertForbidden();
    DB::update('update quiz_attempts set deleted_at = now() where enrollment_id = ?', [$e]);
    DB::update("update course_enrollments set status = 'cancelled' where id = ?", [$e]);
    $this->putJson($url, ['counts' => false, 'weight' => 0], $this->h)->assertStatus(422);
    $this->putJson($url, ['counts' => false, 'weight' => 2], $this->h)->assertOk();
    DB::update("update course_enrollments set status = 'enrolled', completed_at = null, passed = null, final_score = null, lesson_progress = '{}' where id = ?", [$e]);
    DB::update('update scorm_tracking set deleted_at = now() where enrollment_id = ?', [$e]);
    $b = runLaunch($this, $e, $l, $w)->json('data');
    // Apagada, vuelve a mandar el paquete y no se anota ninguna nota.
    runCommit($this, $e, $l, $w, $b['run_token'], ['cmi.core.lesson_status' => 'completed', 'cmi.core.score.raw' => '80'], true)->assertOk()->assertJsonPath('data.lesson_done', false);
    expect((int) DB::selectOne('select count(*) as n from quiz_attempts where enrollment_id = ? and deleted_at is null', [$e])->n)->toBe(0);
});

it('en un paquete con varias partes, la nota es el promedio y espera a que terminen todas', function () {
    [$e, $l, $w] = runCourse($this, runZip('1.2', 2));
    DB::update('update courses set passing_score = 70 where id = ?', [$this->course]);
    $a = runLaunch($this, $e, $l, $w)->json('data');
    runCommit($this, $e, $l, $w, $a['run_token'], pgCmi('12', 'failed'), true)->assertOk()->assertJsonPath('data.missing', fn ($m) => str_contains($m, 'falta 1'));
    expect((int) DB::selectOne('select count(*) as n from quiz_attempts where enrollment_id = ? and deleted_at is null', [$e])->n)->toBe(0);
    $b = runLaunch($this, $e, $l, $w)->json('data');
    expect($b['part'])->toBe('I2');
    runCommit($this, $e, $l, $w, $b['run_token'], pgCmi('20', 'passed'), true)->assertOk()->assertJsonPath('data.lesson_done', true);
    expect((float) DB::selectOne('select final_score from course_enrollments where id = ?', [$e])->final_score)->toBe(80.0);
});

it('dice por qué se rechazó cada guardado, lo exporta a Excel y avisa una vez por cada tanto', function () {
    [$e, $l, $w] = runCourse($this, runZip());
    $a = runLaunch($this, $e, $l, $w)->json('data');
    $id = DB::selectOne('select id from scorm_tracking where enrollment_id = ?', [$e])->id;
    $late = RunToken::make('run', ['e' => $e, 'l' => $l, 'r' => $id], -5);
    runCommit($this, $e, $l, $w, $late, [])->assertStatus(409);
    foreach (range(1, 3) as $i) {
        runCommit($this, $e, $l, $w, $a['run_token'], ['cmi.core.lesson_status' => 'inventado'])->assertStatus(409);
    }
    $t = $this->getJson("/api/v1/aul/admin/scorm/{$this->pkg}/tracking", $this->h)->assertOk()->json('data.0');
    expect(collect($t['rejected_reasons'])->pluck('count', 'text')->all())->toEqual(['Permiso vencido: pasó mucho tiempo sin guardar' => 1, 'Datos que no corresponden al estándar' => 3]);
    $alerts = fn () => (int) DB::selectOne("select count(*) as n from notifications where event_code = 'aul.scorm_rejected' and subject_id = ?", [$this->pkg])->n;
    $run = fn () => app(AulAlerts::class)->forCompany(DB::connection(), HUAYLAS_ID, false);
    $run();
    expect($alerts())->toBe(0);   // 4 de 5
    runCommit($this, $e, $l, $w, $a['run_token'], ['cmi.core.lesson_status' => 'inventado'])->assertStatus(409);
    $run();
    $first = $alerts();
    $run();
    expect($first)->toBeGreaterThan(0)->and($alerts())->toBe($first)
        ->and(DB::selectOne("select link from notifications where event_code = 'aul.scorm_rejected' and subject_id = ?", [$this->pkg])->link)->toBe('/m/aul/paquetes');

    $x = $this->get("/api/v1/aul/admin/scorm/{$this->pkg}/tracking.xlsx", $this->h)->assertOk();
    $tmp = tempnam(sys_get_temp_dir(), 'seg').'.xlsx';
    file_put_contents($tmp, $x->getContent());
    $all = json_encode(array_values(SheetReader::read($tmp, 'seguimiento.xlsx')), JSON_UNESCAPED_UNICODE);
    @unlink($tmp);
    expect($all)->toContain('Rosa')->toContain('Datos que no corresponden al estándar (4)')->toContain('Motivo de los rechazos');
    $this->get("/api/v1/aul/admin/scorm/{$this->pkg}/tracking.xlsx", $w)->assertStatus(403);
});
