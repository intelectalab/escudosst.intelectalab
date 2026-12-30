<?php

namespace App\Modules\SUS\Services;

use App\Core\Http\ApiProblem;
use App\Core\Support\CompanySettings;
use App\Core\Support\RichText;
use App\Modules\AUL\AulaPlatform;
use App\Modules\MRL\NormChanges;
use App\Modules\PSE\PackPublished;
use App\Modules\VUL\VulController;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Catálogos globales del panel del dueño (SCR-SUS-08, docs/03 §11): parámetros legales con vigencia, normas,
 * peligros base, paquetes sectoriales y feriados. Son datos de la plataforma (company_id NULL) que usan todas las empresas.
 *
 * Reglas:
 *  - Un parámetro legal nunca se sobrescribe: cambiar su valor crea una VERSIÓN nueva con fecha de inicio y cierra la
 *    anterior el día previo (las empresas usan el valor vigente a cada fecha). Toda versión nueva queda «a confirmar».
 *  - «Confirmar» lo hace un especialista SST/legal (docs/03 §3: todo valor legal queda a confirmar hasta revisión).
 *  - Nada se borra: normas derogadas, peligros y paquetes se desactivan o retiran. Los feriados sí se pueden quitar.
 *  - Todo cambio queda en la bitácora de la plataforma.
 */
class CatalogsService
{
    public function __construct(private readonly AccountsService $accounts) {}

    private function db(): ConnectionInterface
    {
        return DB::connection('platform');
    }

    public function summary(): array
    {
        $db = $this->db();

        return [
            'legal_parameters' => [
                'total' => (int) $db->selectOne('select count(distinct key) as n from legal_parameters where company_id is null and deleted_at is null')->n,
                'to_confirm' => (int) $db->selectOne(
                    'select count(*) as n from legal_parameters where company_id is null and deleted_at is null and to_confirm
                        and valid_from <= current_date and (valid_to is null or valid_to >= current_date)'
                )->n,
            ],
            'legal_norms' => ['total' => (int) $db->selectOne('select count(*) as n from legal_norms where deleted_at is null')->n],
            'hazards' => ['total' => (int) $db->selectOne('select count(*) as n from hazard_catalog where company_id is null and deleted_at is null and is_active')->n],
            'sector_packs' => ['total' => (int) $db->selectOne("select count(*) as n from sector_packs where deleted_at is null and status = 'published'")->n],
            'holidays' => [
                'total' => (int) $db->selectOne("select count(*) as n from holidays where deleted_at is null and holiday_on >= date_trunc('year', current_date)")->n,
                'to_confirm' => (int) $db->selectOne('select count(*) as n from holidays where deleted_at is null and to_confirm and holiday_on >= current_date')->n,
            ],
        ];
    }

    // ---------------------------------------------------------------- Parámetros legales

    /**
     * Dónde usa el sistema cada parámetro (para que el dueño y el especialista sepan qué cambia al editarlo).
     * Clave → lista de usos en lenguaje simple.
     */
    public const USAGE = [
        'minor_age_years' => [
            'Grupos vulnerables: decide quién es menor de edad para las alertas y la compatibilidad del puesto.',
            'Trabajadores: al registrar o cambiar el puesto de un menor se revisan los peligros prohibidos.',
        ],
        'minor_forbidden_hazard_families' => [
            'Trabajadores: no deja asignar a un menor a un puesto cuyo IPERC tenga estas familias de peligro.',
            'Grupos vulnerables: bloquea la reubicación de un menor a esos puestos y lo muestra en la compatibilidad.',
        ],
        'idle_minutes' => ['Cierre de sesión por inactividad de todos, también del panel. Cada empresa puede poner su propio valor en Usuarios, roles y permisos › Ajustes. Si una persona está en varias empresas, rige el más corto.'],
        'idle_minutes_medical' => ['Cierre de sesión por inactividad del médico ocupacional y el personal de salud. Cada empresa puede poner su propio valor en Usuarios, roles y permisos › Ajustes.'],
        'aul_idle_minutes' => ['Aula virtual: deja de contar el tiempo de una lección abierta sin usar. Cada empresa puede poner su propio valor en Aula virtual › Ajustes.'],
        'aul.passing_score_default' => ['Aula virtual: nota mínima de los cursos que no tienen la suya. Sin valor, un curso con evaluación no se publica hasta ponerle una. Cada empresa puede poner su propio valor en Aula virtual › Ajustes.'],
        'aul.quiz_max_attempts' => ['Aula virtual: intentos de las evaluaciones que no tienen los suyos. Cada empresa puede poner su propio valor en Aula virtual › Ajustes.'],
        'aul.quiz_attempt_cooldown_hours' => ['Aula virtual: espera para volver a rendir una evaluación desaprobada. Cada empresa puede poner su propio valor en Aula virtual › Ajustes.'],
        'aul.quiz_time_limit_minutes' => ['Aula virtual: tiempo de las evaluaciones que no tienen el suyo. Sin valor, no hay límite. Cada empresa puede poner su propio valor en Aula virtual › Ajustes.'],
        'aul.quiz_random_questions_default' => ['Aula virtual: preguntas con las que nace una evaluación nueva. Cada empresa puede poner su propio valor en Aula virtual › Ajustes.'],
        'aul.quiz_answers_disclosure' => ['Aula virtual: cuándo ve el participante qué respuestas estuvieron bien. Cada empresa puede poner su propio valor en Aula virtual › Ajustes.'],
        'aul.sequential_progress_default' => ['Aula virtual: al crear un curso. Cada empresa puede poner su propio valor en Aula virtual › Ajustes.'],
        'aul.completion_commitment_default' => ['Aula virtual: al crear un curso. Cada empresa puede poner su propio valor en Aula virtual › Ajustes.'],
        'aul.enrollment_start_deadline_days' => ['Aula virtual: aviso de participantes que no empezaron. Cada empresa puede poner su propio valor en Aula virtual › Ajustes.'],
        'aul.certificate_min_hours' => ['Aula virtual: horas reales que se piden antes de emitir el certificado. Cada empresa puede poner su propio valor en Aula virtual › Ajustes.'],
        'aul.certificate_validity_months_default' => ['Aula virtual: vencimiento del certificado de los cursos que no tienen el suyo. Cada empresa puede poner su propio valor en Aula virtual › Ajustes.'],
        'aul.trainer_can_enroll_default' => ['Aula virtual: capacitadores sin un permiso propio en el curso. Cada empresa puede poner su propio valor en Aula virtual › Ajustes.'],
        'aul.forum_default_on_new_course' => ['Aula virtual: al crear un curso. Cada empresa puede poner su propio valor en Aula virtual › Ajustes.'],
        'aul.forum_moderation_default' => ['Aula virtual: al crear un foro. Cada empresa puede poner su propio valor en Aula virtual › Ajustes.'],
        'aul.forum_answer_sla_hours' => ['Aula virtual: aviso y porcentaje de consultas respondidas en plazo. Cada empresa puede poner su propio valor en Aula virtual › Ajustes.'],
        'aul.forum_edit_window_minutes' => ['Aula virtual: tiempo para corregir un mensaje propio del foro. Cada empresa puede poner su propio valor en Aula virtual › Ajustes.'],
        'aul.forum_reports_to_hide' => ['Aula virtual: oculta un mensaje reportado hasta moderarlo. Cada empresa puede poner su propio valor en Aula virtual › Ajustes.'],
        'aul.forum_daily_digest_hour' => ['Aula virtual: hora del resumen diario de los foros. Cada empresa puede poner su propio valor en Aula virtual › Ajustes.'],
        'aul.scorm_completion_source_default' => ['Aula virtual: al agregar una lección de paquete SCORM. Cada empresa puede poner su propio valor en Aula virtual › Ajustes.'],
        'aul.forum_attachment_max_mb' => ['Aula virtual: tamaño máximo del adjunto de un mensaje del foro. Sin valor rige el máximo general de archivos.'],
        'aul.scorm_package_max_mb' => ['Aula virtual: tamaño máximo al subir un paquete SCORM. Sin valor rige el tope del servidor (60 MB).'],
        'aul.forum_retention_months' => ['Aula virtual: quita el texto y los adjuntos de los foros archivados al pasar estos meses. Cada empresa puede poner su propio valor en Aula virtual › Ajustes.'],
        'aul.xapi_statement_retention_months' => ['Aula virtual: borra las declaraciones de los paquetes cmi5 y xAPI al pasar estos meses desde que se cierra la matrícula. Cada empresa puede poner su propio valor en Aula virtual › Ajustes.'],
        'aul.xapi_forward_to_lrs' => ['Aula virtual: si una conexión nueva con un LRS nace enviando. Cada empresa puede poner su propio valor en Aula virtual › Ajustes.'],
        'aul.scorm_rejected_alert_count' => ['Aula virtual: aviso de que un paquete no guarda el avance. Cada empresa puede poner su propio valor en Aula virtual › Ajustes.'],
        'aul.video_download_allowed' => ['Aula virtual: si el participante puede bajar los videos propios. Cada empresa puede poner su propio valor en Aula virtual › Ajustes.'],
        'recommendation_attribution_days' => ['Aula virtual y venta de cursos: cuenta una matrícula o compra como resultado de la recomendación. Cada empresa puede poner su propio valor en Aula virtual › Ajustes.'],
        'aul.scorm_content_domain' => ['Aula virtual: dirección donde se abren los paquetes SCORM. También se cambia en Proveedores y claves › Aula virtual.'],
        'aul.video_provider_default' => ['Aula virtual: proveedor que se propone a la empresa que aún no conectó su cuenta de video. También se cambia en Proveedores y claves › Aula virtual.'],
        'aul.video_upload_max_mb' => ['Aula virtual: tamaño máximo de un video subido desde el aula. También se cambia en Proveedores y claves › Aula virtual.'],
        'aul.video_signed_token_ttl_seconds' => ['Aula virtual: duración del permiso para ver un video, si la conexión de la empresa no indica otra.'],
        'aul.scorm_commit_token_ttl_minutes' => ['Aula virtual: duración del permiso con que un paquete SCORM guarda su avance; se renueva mientras se usa.'],
        'training_expiry_notice_days' => ['Capacitaciones: avisa y marca «por vencer». Cada empresa puede poner su propio valor en Capacitaciones › Ajustes.'],
        'sus.idle_company_days' => ['Inicio del panel: aviso de empresas que no entran al sistema.'],
        'adjustment_notice_days' => ['Grupos vulnerables: aviso de adecuación de puesto por vencer.'],
    ];

    /** Parámetros que solo usa el panel: no llevan valor por empresa. */
    public const PLATFORM_ONLY = ['sus.idle_company_days', 'aul.forum_attachment_max_mb', 'aul.scorm_package_max_mb',
        'aul.scorm_content_domain', 'aul.video_provider_default', 'aul.video_upload_max_mb', 'aul.video_signed_token_ttl_seconds', 'aul.scorm_commit_token_ttl_minutes'];

    /** Mínimo y máximo de los parámetros del panel; los de empresa usan los de su ajuste (CompanySettings). */
    private const RANGES = ['sus.idle_company_days' => [1, 365], 'aul.forum_attachment_max_mb' => [1, 60], 'aul.scorm_package_max_mb' => [1, 60],
        'aul.video_upload_max_mb' => [1, 20480], 'aul.video_signed_token_ttl_seconds' => [60, 86400], 'aul.scorm_commit_token_ttl_minutes' => [10, 1440]];

    /** Valores JSON con forma conocida: lista de familias de peligro del catálogo base. */
    private const FAMILY_LIST_KEYS = ['minor_forbidden_hazard_families'];

    public function legalParameters(): array
    {
        return array_map(fn ($r) => (array) $r + ['is_current' => (bool) $r->is_current, 'used_in' => self::USAGE[$r->key] ?? [], 'platform_only' => in_array($r->key, self::PLATFORM_ONLY, true),
            'server_value' => self::serverValue((string) $r->key), 'min' => CompanySettings::DEFS[$r->key]['min'] ?? null, 'max' => CompanySettings::DEFS[$r->key]['max'] ?? null] + self::classify($r), $this->db()->select(
                'select p.id, p.key, p.value, p.value_type, p.unit, p.description, p.legal_reference, p.source, p.sector,
                    p.valid_from, p.valid_to, p.to_confirm, p.confirmed_by, p.confirmed_at,
                    n.id as norm_id, n.number as norm_number, n.title as norm_title,
                    (p.valid_from <= current_date and (p.valid_to is null or p.valid_to >= current_date)) as is_current
               from legal_parameters p left join legal_norms n on n.id = p.legal_norm_id
              where p.company_id is null and p.deleted_at is null
              order by p.key, p.valid_from desc'
            ));
    }

    /** Valor del servidor que rige mientras el parámetro está «por definir»; null si no tiene respaldo. */
    private static function serverValue(string $key): ?int
    {
        $path = CompanySettings::DEFS[$key]['server'] ?? null;

        return $path ? (int) config($path) : null;
    }

    /**
     * Clasifica un parámetro para mostrarlo y tratarlo bien:
     *  - area: sst | privacy (datos personales) | sales (venta de cursos) | web (sitio web) | billing (cobro de suscripciones) | platform (panel)
     *  - kind: legal (lo valida un especialista SST/legal) | internal (valor de la plataforma, no legal)
     *          | pending (aún sin valor: «por definir» o tabla vacía) | reference (apunta a otro catálogo)
     *
     * @return array{area: string, kind: string}
     */
    public static function classify(object $p): array
    {
        $key = (string) $p->key;
        $area = match (true) {
            in_array($key, self::PLATFORM_ONLY, true), self::serverValue($key) !== null => 'platform',
            str_starts_with($key, 'web.') => 'web',
            str_starts_with($key, 'sus.') => 'billing',
            str_starts_with($key, 'arco_') || str_starts_with($key, 'data_breach') => 'privacy',
            $key === 'igv_rate' => 'sales',
            default => 'sst',
        };
        $value = trim((string) $p->value);
        $desc = mb_strtolower((string) $p->description);
        $kind = match (true) {
            $key === 'web.business_holidays' => 'reference',
            self::serverValue($key) !== null => 'internal',   // «por definir» no es un pendiente: rige el del servidor
            $value === 'por_definir' || str_contains($value, '"rows": []') || str_contains($value, '"rows":[]') => 'pending',
            str_contains($desc, 'no legal') || str_contains($desc, 'parámetro de plataforma') || str_contains($desc, 'valor interno')
                || str_contains($desc, 'términos vigentes del proveedor') => 'internal',
            default => 'legal',
        };

        return ['area' => $area, 'kind' => $kind];
    }

    public function newParameterVersion(string $id, array $data, string $actor): array
    {
        $p = $this->find('legal_parameters', $id, 'El parámetro no existe.');
        $data['value'] = $this->assertParameterValue($p, $data['value']);
        // Un valor interno con respaldo del servidor se puede corregir el mismo día; los legales, nunca: cada cambio es una versión.
        if (self::serverValue((string) $p->key) !== null && $data['valid_from'] === $p->valid_from) {
            $this->db()->update('update legal_parameters set value = ?, updated_by = ? where id = ?', [$data['value'], $actor, $p->id]);
            $this->accounts->audit($actor, 'legal_parameter_versioned', 'legal_parameters', $p->id, ['key' => $p->key,
                'before' => ['value' => $p->value, 'valid_from' => $p->valid_from], 'after' => ['value' => $data['value'], 'valid_from' => $data['valid_from']]], $data['reason']);

            return ['id' => $p->id];
        }
        if ($data['valid_from'] <= $p->valid_from) {
            throw $this->validation('valid_from', 'La nueva vigencia debe empezar después del '.date('d/m/Y', strtotime($p->valid_from)).'.');
        }

        return $this->db()->transaction(function () use ($p, $data, $actor) {
            // Cierra la versión anterior el día previo al inicio de la nueva.
            $this->db()->update(
                'update legal_parameters set valid_to = (?::date - 1), updated_by = ? where id = ? and (valid_to is null or valid_to >= ?::date)',
                [$data['valid_from'], $actor, $p->id, $data['valid_from']]
            );
            $newId = $this->db()->selectOne(
                "insert into legal_parameters (company_id, key, value, value_type, unit, description, legal_norm_id, legal_reference, source, sector,
                                               valid_from, to_confirm, created_by)
                 values (null, ?, ?, ?, ?, ?, ?, ?, 'panel', ?, ?, true, ?) returning id",
                [$p->key, trim($data['value']), $p->value_type, $p->unit, $p->description, $p->legal_norm_id,
                    $data['legal_reference'] ?? $p->legal_reference, $p->sector, $data['valid_from'], $actor]
            )->id;
            $this->accounts->audit($actor, 'legal_parameter_versioned', 'legal_parameters', $newId, [
                'key' => $p->key,
                'before' => ['value' => $p->value, 'valid_from' => $p->valid_from],
                'after' => ['value' => trim($data['value']), 'valid_from' => $data['valid_from']],
            ], $data['reason']);

            return ['id' => $newId];
        });
    }

    public function confirmParameter(string $id, string $confirmedBy, string $actor): void
    {
        $p = $this->find('legal_parameters', $id, 'El parámetro no existe.');
        if (! $p->to_confirm) {
            throw $this->conflict('Este valor ya fue confirmado.');
        }
        $kind = self::classify($p)['kind'];
        if ($kind === 'pending') {
            throw $this->conflict('Este parámetro aún no tiene valor: primero registra el valor con «Nueva versión».');
        }
        if ($kind === 'reference') {
            throw $this->conflict('Este parámetro solo apunta a otro catálogo; no tiene un valor que confirmar.');
        }
        $this->db()->update(
            'update legal_parameters set to_confirm = false, confirmed_by = ?, confirmed_at = now(), updated_by = ? where id = ?',
            [$confirmedBy, $actor, $p->id]
        );
        $this->accounts->audit($actor, 'legal_parameter_confirmed', 'legal_parameters', $p->id, [
            'key' => $p->key, 'value' => $p->value, 'confirmed_by' => $confirmedBy,
        ]);
    }

    // ---------------------------------------------------------------- Normas legales

    public function legalNorms(): array
    {
        return $this->db()->select(
            "select n.*, (select count(*) from legal_parameters p where p.legal_norm_id = n.id and p.deleted_at is null and p.company_id is null) as parameters_count,
                    (select count(*) from legal_norm_requirements t where t.legal_norm_id = n.id and t.deleted_at is null) as requirements_count,
                    (select count(*) from legal_norm_requirements t where t.legal_norm_id = n.id and t.deleted_at is null and t.to_confirm) as requirements_to_confirm
               from legal_norms n where n.deleted_at is null
              order by case n.norm_type when 'law' then 0 when 'supreme_decree' then 1 when 'ministerial_resolution' then 2 else 3 end, n.published_on desc nulls last, n.number"
        );
    }

    public function saveNorm(?string $id, array $data, string $actor): array
    {
        $fields = array_intersect_key($data, array_flip(['norm_type', 'number', 'title', 'issuing_entity', 'published_on', 'effective_on', 'repealed_on', 'scope', 'sector', 'summary', 'official_url', 'status']));
        $dup = $this->db()->selectOne('select id from legal_norms where norm_type = ? and number = ? and deleted_at is null and id is distinct from ?::uuid',
            [$fields['norm_type'], $fields['number'], $id]);
        if ($dup) {
            throw $this->validation('number', 'Ya existe una norma de ese tipo con ese número.');
        }

        if ($id === null) {
            $id = $this->db()->table('legal_norms')->insertGetId($fields + ['created_by' => $actor]);
            $this->accounts->audit($actor, 'legal_norm_created', 'legal_norms', $id, ['number' => $fields['number'], 'title' => $fields['title']]);
        } else {
            $before = $this->find('legal_norms', $id, 'La norma no existe.');
            $this->db()->table('legal_norms')->where('id', $id)->update($fields + ['updated_by' => $actor]);
            $this->accounts->audit($actor, 'legal_norm_updated', 'legal_norms', $id, [
                'number' => $fields['number'],
                'before' => array_intersect_key((array) $before, $fields),
                'after' => $fields,
            ]);
            // Novedades normativas (M-MRL RN-MRL-05): los requisitos vinculados de cada empresa quedan «requiere revisión».
            if ($reason = NormChanges::reason($before, $fields)) {
                $flagged = app(NormChanges::class)->flag($id, $reason);

                return ['id' => $id, 'flagged' => $flagged];
            }
        }

        return ['id' => $id];
    }

    // ---------------------------------------------------------------- Peligros base

    public function hazards(): array
    {
        return array_map(fn ($r) => array_merge((array) $r, ['typical_controls' => json_decode($r->typical_controls ?? '[]', true) ?: []]), $this->db()->select(
            'select id, code, hazard_family, hazard, risk, possible_consequence, typical_controls, sector, source, is_active
               from hazard_catalog where company_id is null and deleted_at is null order by hazard_family, code'
        ));
    }

    public function saveHazard(?string $id, array $data, string $actor): array
    {
        $fields = [
            'hazard_family' => $data['hazard_family'],
            'hazard' => trim($data['hazard']),
            'risk' => trim($data['risk']),
            'possible_consequence' => $data['possible_consequence'] ?? null,
            'typical_controls' => json_encode(array_values(array_filter(array_map(fn ($c) => trim((string) $c), $data['typical_controls'] ?? []))), JSON_UNESCAPED_UNICODE),
            'sector' => $data['sector'] ?? null,
            'is_active' => $data['is_active'] ?? true,
        ];

        if ($id === null) {
            $code = Str::upper(trim($data['code']));
            if ($this->db()->selectOne('select 1 from hazard_catalog where company_id is null and code = ? and deleted_at is null', [$code])) {
                throw $this->validation('code', 'Ya existe un peligro con ese código.');
            }
            $id = $this->db()->table('hazard_catalog')->insertGetId($fields + ['code' => $code, 'source' => 'panel', 'created_by' => $actor]);
            $this->accounts->audit($actor, 'hazard_created', 'hazard_catalog', $id, ['code' => $code, 'hazard' => $fields['hazard']]);
        } else {
            $before = $this->find('hazard_catalog', $id, 'El peligro no existe.');
            $this->db()->table('hazard_catalog')->where('id', $id)->update($fields + ['updated_by' => $actor]);
            $this->accounts->audit($actor, 'hazard_updated', 'hazard_catalog', $id, [
                'code' => $before->code,
                'before' => ['hazard' => $before->hazard, 'risk' => $before->risk, 'is_active' => $before->is_active],
                'after' => ['hazard' => $fields['hazard'], 'risk' => $fields['risk'], 'is_active' => $fields['is_active']],
            ]);
        }

        return ['id' => $id];
    }

    // ---------------------------------------------------------------- Paquetes sectoriales

    public function sectorPacks(): array
    {
        $items = collect($this->db()->select(
            "select id, sector_pack_id, item_type, code, name, version, case when item_type in ('pets_model', 'record_format', 'document_template', 'sunafil_obligation') then payload end as payload
               from sector_pack_items where deleted_at is null order by sort_order, name"
        ))->map(function ($i) {
            $i->payload = $i->payload ? json_decode($i->payload, true) : null;

            return $i;
        })->groupBy('sector_pack_id');

        return array_map(fn ($p) => (array) $p + ['items' => $items->get($p->id, collect())->values()->all()], $this->db()->select(
            'select p.id, p.code, p.name, p.sector, p.description, p.legal_references, p.version_number, p.status
               from sector_packs p where p.deleted_at is null order by p.name'
        ));
    }

    public function setPackStatus(string $id, string $status, string $actor): void
    {
        $p = $this->find('sector_packs', $id, 'El paquete no existe.');
        $this->db()->update('update sector_packs set status = ?, updated_by = ? where id = ?', [$status, $actor, $id]);
        $this->accounts->audit($actor, 'sector_pack_status', 'sector_packs', $id, ['name' => $p->name, 'before' => ['status' => $p->status], 'after' => ['status' => $status]]);
        if ($status === 'published') {
            PackPublished::announce($id);
        }
    }

    /**
     * M-PSE §7.3: publica una versión nueva del paquete (sube su número). Las empresas que lo tienen instalado quedan con
     * «actualización disponible» y su Jefe SST recibe el aviso en ese momento (app y correo, §10).
     *
     * @return array{version: int, companies: int}
     */
    public function publishPackVersion(string $id, string $actor): array
    {
        $p = $this->find('sector_packs', $id, 'El paquete no existe.');
        $version = (int) $this->db()->selectOne("update sector_packs set version_number = version_number + 1, status = 'published', updated_by = ?, updated_at = now() where id = ? returning version_number",
            [$actor, $id])->version_number;
        $this->accounts->audit($actor, 'sector_pack_version', 'sector_packs', $id, ['name' => $p->name, 'before' => ['version' => (int) $p->version_number, 'status' => $p->status],
            'after' => ['version' => $version, 'status' => 'published']]);

        return ['version' => $version, 'companies' => PackPublished::announce($id)];
    }

    /**
     * M-PSE: el dueño de la plataforma carga en un paquete sus «PETS modelo», «formatos de registro», «formatos de documento» y
     * «obligaciones SUNAFIL» con su contenido
     * (pse.sector_pack_items.create). Editar un ítem sube su versión: las empresas que lo instalaron lo ven en «Actualizaciones».
     */
    public function savePackItem(string $packId, ?string $itemId, array $d, string $actor): array
    {
        $this->find('sector_packs', $packId, 'El paquete no existe.');
        $payload = match ($d['item_type']) {
            'pets_model' => ['code' => $d['code'], 'title' => $d['name'], 'procedure_type' => $d['procedure_type'] ?? 'pets', 'is_critical_task' => (bool) ($d['is_critical_task'] ?? false),
                'content_html' => RichText::cleanOrNull($d['content_html'] ?? null), 'steps' => array_values(array_filter($d['steps'] ?? [], fn ($s) => trim((string) ($s['step'] ?? '')) !== '')),
                'required_ppe' => array_values(array_filter(array_map('trim', $d['required_ppe'] ?? [])))],
            'sunafil_obligation' => ['code' => $d['code'], 'name' => $d['name'], 'legal_basis' => $d['legal_basis'] ?? null, 'severity' => $d['severity'] ?? 'serious',
                'evidence_hint' => $d['evidence_hint'] ?? null],
            default => ['code' => $d['code'], 'title' => $d['name'], 'description' => $d['description'] ?? null, 'content_html' => RichText::cleanOrNull($d['content_html'] ?? null),
                'category_code' => $d['category_code'] ?? ($d['item_type'] === 'record_format' ? 'REGISTER' : 'OTHER')],
        };
        if ($d['item_type'] === 'pets_model' && empty($payload['content_html']) && $payload['steps'] === []) {
            throw new ApiProblem(422, 'validation_failed', 'Revisa los datos', 'El PETS modelo necesita su texto o al menos un paso.', ['errors' => ['steps' => ['El PETS modelo necesita su texto o al menos un paso.']]]);
        }
        if (in_array($d['item_type'], ['record_format', 'document_template'], true) && empty($payload['content_html'])) {
            throw new ApiProblem(422, 'validation_failed', 'Revisa los datos', 'Escribe el contenido del formato.', ['errors' => ['content_html' => ['Escribe el contenido del formato.']]]);
        }
        $key = $d['item_type'].':'.$d['code'];
        $dup = $this->db()->selectOne('select id from sector_pack_items where sector_pack_id = ? and item_key = ? and deleted_at is null and id is distinct from ?::uuid', [$packId, $key, $itemId]);
        if ($dup) {
            throw new ApiProblem(409, 'conflict', 'Código repetido', 'El paquete ya tiene un ítem de ese tipo con ese código.');
        }
        if ($itemId) {
            $old = $this->find('sector_pack_items', $itemId, 'El ítem no existe.');
            $this->db()->update('update sector_pack_items set code = ?, name = ?, payload = ?::jsonb, item_key = ?, version = version + 1, updated_by = ?, updated_at = now() where id = ?',
                [$d['code'], $d['name'], json_encode($payload, JSON_UNESCAPED_UNICODE), $key, $actor, $itemId]);
            $this->accounts->audit($actor, 'sector_pack_item_update', 'sector_pack_items', $itemId, ['name' => $d['name'], 'before_version' => (int) $old->version]);
            $id = $itemId;
        } else {
            $order = (int) $this->db()->selectOne('select coalesce(max(sort_order), 0) + 1 as n from sector_pack_items where sector_pack_id = ?', [$packId])->n;
            $id = $this->db()->selectOne('insert into sector_pack_items (sector_pack_id, item_type, code, name, payload, sort_order, item_key, version, created_by, updated_by)
                                          values (?, ?, ?, ?, ?::jsonb, ?, ?, 1, ?, ?) returning id',
                [$packId, $d['item_type'], $d['code'], $d['name'], json_encode($payload, JSON_UNESCAPED_UNICODE), $order, $key, $actor, $actor])->id;
            $this->accounts->audit($actor, 'sector_pack_item_create', 'sector_pack_items', $id, ['type' => $d['item_type'], 'name' => $d['name']]);
        }

        return ['id' => $id];
    }

    public function deletePackItem(string $itemId, string $actor): void
    {
        $it = $this->find('sector_pack_items', $itemId, 'El ítem no existe.');
        if (! in_array($it->item_type, ['pets_model', 'record_format', 'document_template', 'sunafil_obligation'], true)) {
            throw new ApiProblem(409, 'conflict', 'No se quita aquí', 'Desde aquí solo se quitan los PETS modelo, los formatos y las obligaciones SUNAFIL.');
        }
        // RN-PSE-06: lo ya instalado en las empresas no se borra; solo deja de ofrecerse.
        $this->db()->update('update sector_pack_items set deleted_at = now(), updated_by = ? where id = ?', [$actor, $itemId]);
        $this->accounts->audit($actor, 'sector_pack_item_delete', 'sector_pack_items', $itemId, ['name' => $it->name]);
    }

    // ---------------------------------------------------------------- Feriados

    public function holidays(): array
    {
        return $this->db()->select(
            "select id, holiday_on, name, scope, region_ubigeo, is_non_working, to_confirm
               from holidays where deleted_at is null and holiday_on >= date_trunc('year', current_date) - interval '1 year'
              order by holiday_on"
        );
    }

    public function createHoliday(array $data, string $actor): array
    {
        if ($this->db()->selectOne("select 1 from holidays where holiday_on = ? and scope = 'national' and deleted_at is null", [$data['holiday_on']])) {
            throw $this->validation('holiday_on', 'Ya hay un feriado nacional en esa fecha.');
        }
        $id = $this->db()->table('holidays')->insertGetId([
            'holiday_on' => $data['holiday_on'], 'name' => trim($data['name']), 'scope' => 'national',
            'is_non_working' => $data['is_non_working'] ?? true, 'to_confirm' => false, 'created_by' => $actor,
        ]);
        $this->accounts->audit($actor, 'holiday_created', 'holidays', $id, ['date' => $data['holiday_on'], 'name' => trim($data['name'])]);

        return ['id' => $id];
    }

    public function updateHoliday(string $id, array $data, string $actor): void
    {
        $h = $this->find('holidays', $id, 'El feriado no existe.');
        $this->db()->update('update holidays set to_confirm = ?, is_non_working = ?, updated_by = ? where id = ?',
            [$data['to_confirm'] ?? $h->to_confirm, $data['is_non_working'] ?? $h->is_non_working, $actor, $id]);
        $this->accounts->audit($actor, 'holiday_updated', 'holidays', $id, ['date' => $h->holiday_on, 'name' => $h->name]);
    }

    public function deleteHoliday(string $id, string $actor): void
    {
        $h = $this->find('holidays', $id, 'El feriado no existe.');
        $this->db()->update('update holidays set deleted_at = now(), updated_by = ? where id = ?', [$actor, $id]);
        $this->accounts->audit($actor, 'holiday_deleted', 'holidays', $id, ['date' => $h->holiday_on, 'name' => $h->name]);
    }

    // ---------------------------------------------------------------- Ayudantes

    private function find(string $table, string $id, string $notFound): object
    {
        $row = Str::isUuid($id) ? $this->db()->selectOne("select * from {$table} where id = ? and deleted_at is null", [$id]) : null;

        return $row ?? throw ApiProblem::notFound($notFound);
    }

    /** Valida el valor según el tipo del parámetro (y su forma, si se conoce) y lo devuelve normalizado. */
    public function assertParameterValue(object $p, string $value): string
    {
        if (self::serverValue((string) $p->key) !== null && ($p->company_id ?? null) === null && trim($value) === 'por_definir') {
            return 'por_definir';   // vuelve al valor del servidor
        }
        $this->assertValue($p->value_type, $value);
        $value = trim($value);
        if (in_array($p->key, self::FAMILY_LIST_KEYS, true)) {
            $list = json_decode($value, true);
            $known = VulController::FAMILIES;
            if (! is_array($list) || ! array_is_list($list) || array_filter($list, fn ($f) => ! is_string($f) || ! isset($known[$f]))) {
                throw $this->validation('value', 'Elige familias de peligro del catálogo.');
            }
            $list = array_values(array_unique($list));
            sort($list);
            $value = json_encode($list);
        }

        if (in_array($p->key, AulaPlatform::TEXT_KEYS, true)) {
            $value = AulaPlatform::normalize($p->key, $value);
        }
        $own = CompanySettings::DEFS[$p->key] ?? [];
        if (($own['type'] ?? null) === 'choice' && ! isset($own['options'][$value])) {
            throw $this->validation('value', 'Escribe uno de estos valores: '.implode(', ', array_keys($own['options'])).'.');
        }
        [$min, $max] = self::RANGES[$p->key] ?? [$own['min'] ?? null, $own['max'] ?? null];
        if ($min !== null && $max !== null && ((int) $value < $min || (int) $value > $max)) {
            throw $this->validation('value', "Escribe un número entre {$min} y {$max}.");
        }

        return $value;
    }

    private function assertValue(string $type, string $value): void
    {
        $value = trim($value);
        $ok = match ($type) {
            'integer', 'hours', 'days', 'business_days', 'months', 'years' => preg_match('/^-?\d+$/', $value) === 1,
            'decimal' => is_numeric($value),
            'boolean' => in_array(strtolower($value), ['true', 'false'], true),
            'json' => json_validate($value),
            default => $value !== '',
        };
        if (! $ok) {
            $hint = match ($type) {
                'decimal' => 'un número (usa punto para decimales)',
                'boolean' => '«true» o «false»',
                'json' => 'un JSON válido',
                'text' => 'un texto',
                default => 'un número entero',
            };
            throw $this->validation('value', "El valor debe ser {$hint}.");
        }
    }

    private function conflict(string $detail): ApiProblem
    {
        return new ApiProblem(409, 'conflict', 'No se puede realizar la acción', $detail);
    }

    private function validation(string $field, string $message): ApiProblem
    {
        return new ApiProblem(422, 'validation_failed', 'Revisa los datos ingresados', $message, ['errors' => [$field => [$message]]]);
    }
}
