<?php

namespace App\Modules\SUN;

use App\Core\Contracts\FileStorage;
use App\Core\Http\ApiProblem;
use App\Core\Tenancy\CompanyContext;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * GET /sun/dossiers/{id}/zip — descarga el expediente armado: un índice (indice.html, se abre en cualquier navegador)
 * con cada punto, su estado y su brecha, y una carpeta por punto con los documentos adjuntos que tenga en EscudoSST
 * (política, RISST, procedimientos, documentos, actas, certificados, constancias). Nunca incluye archivos médicos.
 */
class DossierZip extends Controller
{
    /** tabla de origen => columnas con archivos. */
    public const FILE_COLUMNS = [
        'sst_policies' => ['file_id'], 'risst_versions' => ['file_id'], 'procedure_versions' => ['file_id'], 'document_versions' => ['file_id'],
        'committee_meetings' => ['minutes_file_id'], 'training_certificates' => [], 'annual_plans' => [], 'event_notifications' => ['receipt_file_id'],
        'baseline_assessments' => [], 'iperc_matrices' => [], 'register_exports' => ['file_id'], 'sctr_coverages' => ['file_id'],
    ];

    public function __invoke(string $dossier): BinaryFileResponse
    {
        $d = Str::isUuid($dossier) ? DB::selectOne('select * from inspection_dossiers where id = ? and deleted_at is null', [$dossier]) : null;
        if (! $d) {
            throw ApiProblem::notFound('El expediente no existe o es de otra empresa.');
        }
        if (! $d->built_at) {
            throw new ApiProblem(409, 'conflict', 'Arma el expediente', 'Primero arma el expediente.');
        }

        $file = self::pack($d, app(CompanyContext::class)->companyId);
        DossierBuilder::markGenerated($d->id);

        return response()->download($file, 'expediente-'.Str::slug($d->title).'.zip', ['Content-Type' => 'application/zip'])->deleteFileAfterSend(true);
    }

    /** Arma el ZIP del expediente en un archivo temporal y devuelve su ruta (también lo usa la descarga del inspector). */
    public static function pack(object $d, string $companyId): string
    {
        $company = DB::selectOne('select legal_name, ruc from companies where id = ?', [$companyId]);
        $items = DB::select('select * from dossier_items where dossier_id = ? and deleted_at is null order by sort_order', [$d->id]);
        $tmp = tempnam(sys_get_temp_dir(), 'exp');
        $zip = new \ZipArchive;
        $zip->open($tmp, \ZipArchive::OVERWRITE);
        $st = ['included' => 'Incluido', 'missing' => 'Pendiente', 'expired' => 'Vencido', 'not_applicable' => 'No aplica', 'excluded' => 'Excluido', 'pending_approval' => 'Por aprobar (médico ocupacional)'];
        $rows = '';
        $files = 0;
        foreach ($items as $it) {
            $attached = [];
            // RN-SUN-05: los archivos salen de la copia congelada del ítem (como estaba al armar), no del registro actual.
            // Con varios trabajadores, cada uno tiene su carpeta (W1-xxxxxx) para que sus documentos no se mezclen.
            if ($it->status !== 'excluded') {
                foreach (DossierBuilder::frozenFiles($it) as $f) {
                    if (app(FileStorage::class)->exists($f->bucket, $f->object_key)) {
                        $name = sprintf('%s/%s', $it->section_code.($it->worker_id ? '-'.substr((string) $it->worker_id, -6) : ''), preg_replace('/[^\w.\- ]+/u', '_', (string) $f->original_name));
                        $zip->addFromString($name, app(FileStorage::class)->get($f->bucket, $f->object_key));
                        $attached[] = $name;
                        $files++;
                    }
                }
            }
            $rows .= '<tr><td>'.e($it->section_code).'</td><td>'.e($it->title).($it->gap_description ? '<br><small>'.e($it->gap_description).'</small>' : '').'</td><td>'.e($st[$it->status] ?? $it->status).'</td><td>'
                .($attached ? implode('<br>', array_map(fn ($a) => '<a href="'.e($a).'">'.e(basename($a)).'</a>', $attached)) : '—').'</td></tr>';
        }
        $html = '<!doctype html><html lang="es"><meta charset="utf-8"><title>'.e($d->title).'</title><style>body{font-family:Arial,sans-serif;margin:24px;color:#0b2440}table{border-collapse:collapse;width:100%}td,th{border:1px solid #cdd8e4;padding:6px;text-align:left;vertical-align:top}th{background:#eef4fb}small{color:#5b6b7c}</style>'
            .'<h1>'.e($d->title).'</h1><p>'.e($company->legal_name).' · RUC '.e(trim($company->ruc)).'<br>Periodo: '.e(date('d/m/Y', strtotime($d->period_from))).' al '.e(date('d/m/Y', strtotime($d->period_to)))
            .' · Revisado: '.e(date('d/m/Y H:i', strtotime($d->built_at))).'</p><table><tr><th>N.°</th><th>Punto</th><th>Estado</th><th>Documentos</th></tr>'.$rows.'</table><p><a href="certificado-de-integridad.html">Certificado de integridad de los registros</a></p>'
            .'<p><small>Generado con EscudoSST. Los registros sin archivo adjunto están en el sistema y se muestran en la diligencia.</small></p></html>';
        $zip->addFromString('indice.html', $html);
        $zip->addFromString('certificado-de-integridad.html', DossierIntegrity::html($d, $companyId));
        $zip->close();

        return $tmp;
    }
}
