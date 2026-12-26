<?php

namespace App\Modules\SUN;

use App\Core\Http\ApiProblem;
use App\Core\Tenancy\CompanyContext;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Certificado de integridad del expediente (ESC-SUN-04): por cada registro incorporado, su identificador, su huella SHA-256,
 * la fecha de creación en el servidor y quién lo firmó. Va como anexo del PDF único y del ZIP.
 *
 *  GET /sun/dossiers/{id}/integrity
 *
 * Un registro cuya copia no coincide con su huella, o cuya fila de la bitácora no verifica, se informa como «no verificable»:
 * nunca se oculta. No afirma ninguna certificación: solo dice qué se comprobó y cómo.
 */
class DossierIntegrity extends Controller
{
    /** Tablas donde la base rechaza cambiar o borrar lo ya guardado (disparador trg_forbid_mutation), en palabras de la persona. */
    private const IMMUTABLE = [
        'audit_logs' => 'Bitácora de cambios', 'signatures' => 'Firmas', 'document_acknowledgements' => 'Cargos de lectura y entrega',
        'sensitive_access_logs' => 'Accesos a datos sensibles', 'access_events' => 'Ingresos en garita', 'election_ballots' => 'Votos de la elección del comité',
        'activity_reschedules' => 'Reprogramaciones del programa anual', 'dossier_share_accesses' => 'Accesos del inspector al expediente',
    ];

    public const STATES = ['ok' => 'Verificado', 'broken' => 'No verificable', 'none' => 'Resume varios registros o no tiene uno propio'];

    public function __invoke(string $dossier): JsonResponse
    {
        $d = Str::isUuid($dossier) ? DB::selectOne('select id, built_at from inspection_dossiers where id = ? and deleted_at is null', [$dossier]) : null;
        if (! $d) {
            throw ApiProblem::notFound('El expediente no existe o es de otra empresa.');
        }
        if (! $d->built_at) {
            throw new ApiProblem(409, 'conflict', 'Arma el expediente', 'Primero arma el expediente: el certificado se genera con lo ya revisado.');
        }

        return response()->json(['data' => self::certificate($d->id, app(CompanyContext::class)->companyId)]);
    }

    /** @return array{items: list<array<string, mixed>>, chain: array<string, mixed>, immutable: list<string>, checked_at: string} */
    public static function certificate(string $dossier, string $company): array
    {
        $rows = DB::select(
            "select row_number() over (order by i.sort_order, i.section_code) as number, i.section_code as code, i.title, i.status, i.source_id, i.snapshot_hash, i.snapshot->>'created_at' as created_at,
                    -- La huella solo se recalcula sobre la copia de un registro: la de un punto sin registro propio no guarda el texto exacto.
                    case when i.snapshot->>'id' = i.source_id::text then encode(sha256(convert_to(i.snapshot::text, 'UTF8')), 'hex') = i.snapshot_hash end as intact
               from dossier_items i where i.dossier_id = ? and i.deleted_at is null order by i.sort_order, i.section_code", [$dossier]);
        $problems = DB::select('select v.chain_seq, a.entity_id from audit_logs_verify_chain(?::uuid) v left join audit_logs a on a.company_id = ?::uuid and a.chain_seq = v.chain_seq', [$company, $company]);
        $broken = array_filter(array_column($problems, 'entity_id'));
        $signers = [];
        $ids = array_values(array_unique(array_filter(array_column($rows, 'source_id'))));
        if ($ids) {
            foreach (DB::select(
                'select s.subject_id, s.signer_name, s.signed_at from signatures s
                  where s.subject_id = any(?::uuid[]) and s.voids_signature_id is null and not exists (select 1 from signatures v where v.voids_signature_id = s.id) order by s.signed_at',
                ['{'.implode(',', $ids).'}']) as $s) {
                $signers[$s->subject_id][] = ['name' => $s->signer_name, 'at' => $s->signed_at];
            }
        }
        $items = array_map(function ($r) use ($broken, $signers) {
            $why = $r->intact === false ? 'La copia guardada no coincide con su huella.'
                : ($r->source_id && in_array($r->source_id, $broken, true) ? 'Su registro en la bitácora de cambios no verifica.' : null);

            return ['number' => (int) $r->number, 'code' => $r->code, 'title' => $r->title, 'status' => $r->status, 'record_id' => $r->source_id, 'hash' => $r->source_id ? $r->snapshot_hash : null,
                'created_at' => $r->created_at, 'signers' => $signers[$r->source_id] ?? [], 'state' => ! $r->source_id ? 'none' : ($why ? 'broken' : 'ok'), 'reason' => $why];
        }, $rows);

        return [
            'items' => $items,
            'chain' => ['ok' => $problems === [], 'problems' => count($problems), 'rows' => (int) DB::selectOne('select count(*) as n from audit_logs where company_id = ?', [$company])->n],
            'immutable' => array_values(self::IMMUTABLE),
            'checked_at' => now()->toIso8601String(),
        ];
    }

    /** ¿La huella corresponde a un registro de este expediente? Solo sí o no: no dice de qué registro ni de quién es. */
    public static function matches(string $dossier, string $hash): bool
    {
        return (bool) DB::selectOne("select 1 as ok from dossier_items where dossier_id = ? and deleted_at is null and source_id is not null and status <> 'excluded' and snapshot_hash = ? limit 1", [$dossier, strtolower($hash)]);
    }

    /** Anexo del ZIP: la misma información del certificado en una página que se abre sin conexión. */
    public static function html(object $d, string $company): string
    {
        $c = self::certificate($d->id, $company);
        $date = fn (?string $v) => $v ? \Carbon\CarbonImmutable::parse($v)->setTimezone('America/Lima')->format('d/m/Y H:i') : '—';
        $rows = implode('', array_map(fn ($i) => '<tr><td>'.$i['number'].'</td><td>'.e($i['code'].'. '.$i['title']).'</td><td><small>'.e($i['record_id'] ?? '—').'</small></td><td><small style="word-break:break-all">'.e($i['hash'] ?? '—').'</small></td><td>'
            .$date($i['created_at']).'</td><td>'.(implode('<br>', array_map(fn ($s) => e($s['name']).' ('.$date($s['at']).')', $i['signers'])) ?: '—').'</td><td>'.e(self::STATES[$i['state']]).($i['reason'] ? '<br><small>'.e($i['reason']).'</small>' : '').'</td></tr>', $c['items']));

        return '<!doctype html><html lang="es"><meta charset="utf-8"><title>Certificado de integridad</title><style>body{font-family:Arial,sans-serif;margin:24px;color:#0b2440}table{border-collapse:collapse;width:100%}td,th{border:1px solid #c9d6e4;padding:6px;text-align:left;vertical-align:top;font-size:13px}</style>'
            .'<h1>Certificado de integridad</h1><p>'.e($d->title).' · comprobado el '.$date($c['checked_at']).'</p>'
            .'<table><tr><th>N.°</th><th>Punto</th><th>Identificador</th><th>Huella SHA-256</th><th>Creado en el servidor</th><th>Firmado por</th><th>Comprobación</th></tr>'.$rows.'</table>'
            .implode('', array_map(fn ($p) => '<p>'.e($p).'</p>', self::statement($c))).'</html>';
    }

    /** @param array<string, mixed> $c  @return list<string> */
    public static function statement(array $c): array
    {
        return [
            'Estos registros no se pueden modificar ni borrar después de guardarse: '.mb_strtolower(implode(', ', $c['immutable'])).'. Los demás se pueden corregir, y cada cambio queda en la bitácora.',
            'Cada fila de la bitácora guarda la huella de la fila anterior: si alguien cambia o quita una, las siguientes dejan de coincidir.',
            $c['chain']['ok'] ? "Se comprobó la bitácora completa de la empresa ({$c['chain']['rows']} filas) y todas coinciden."
                : "Atención: al comprobar la bitácora de la empresa se encontraron {$c['chain']['problems']} filas que no coinciden.",
            'Este documento describe comprobaciones hechas por el sistema. No es una certificación de un tercero.',
        ];
    }
}
