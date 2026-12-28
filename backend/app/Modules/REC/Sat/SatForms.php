<?php

namespace App\Modules\REC\Sat;

/**
 * Los cuatro formularios de notificación del MTPE (Anexos del D.S. 006-2022-TR), con sus campos en el orden y con la numeración publicados
 * (en el Formulario 2 los números 31 y 32 se repiten: así salió en El Peruano).
 *
 * Cada campo: n (número), key, label, type (text, area, date, time, int, money, bool, code), table (tabla maestra), parent (campo del nivel superior),
 * optional (solo «N° de trabajadores» figura como no obligatorio), only (cuándo corresponde llenarlo), center (lo llena el centro médico) y
 * private (dato clínico: no se guarda ni se muestra, RN-ACC-10).
 */
final class SatForms
{
    public const BY_EVENT = ['fatal_accident' => 1, 'dangerous_incident' => 2, 'disabling_accident' => 3, 'minor_accident' => 3, 'occupational_disease' => 4];

    public const TITLES = [
        1 => 'Notificación de accidente de trabajo mortal',
        2 => 'Notificación de incidente peligroso',
        3 => 'Notificación de accidente de trabajo no mortal',
        4 => 'Notificación de enfermedad ocupacional',
    ];

    /** Quién presenta cada formulario (D.S. 005-2012-TR, art. 110). */
    public const PRESENTED_BY = [1 => 'employer', 2 => 'employer', 3 => 'medical_center', 4 => 'medical_center'];

    /** @return list<array{title: string, fields: list<array<string, mixed>>}> */
    public static function sections(int $form): array
    {
        return match ($form) {
            1, 3 => self::accident($form),
            2 => self::incident(),
            4 => self::disease(),
        };
    }

    /** @return array<string, array<string, mixed>> campos del formulario por clave */
    public static function fields(int $form): array
    {
        $out = [];
        foreach (self::sections($form) as $s) {
            foreach ($s['fields'] as $f) {
                $out[$f['key']] = $f;
            }
        }

        return $out;
    }

    /** @param array<string, mixed> $more */
    private static function f(string $n, string $key, string $label, string $type = 'text', array $more = []): array
    {
        return ['n' => $n, 'key' => $key, 'label' => $label, 'type' => $type] + $more;
    }

    private static function code(string $n, string $key, string $label, string $table, array $more = []): array
    {
        return self::f($n, $key, $label, 'code', ['table' => $table] + $more);
    }

    /**
     * Datos de una empresa: 13 campos seguidos. $numbers permite respetar la numeración repetida del Formulario 2.
     *
     * @param list<int> $numbers
     */
    private static function company(string $prefix, array $numbers, ?string $only = null): array
    {
        $more = $only ? ['only' => $only] : [];
        [$a, $b, $c, $d, $e, $f, $g, $h, $i, $j, $k, $l, $m] = array_map('strval', $numbers);

        return [
            self::f($a, "{$prefix}_ruc", 'RUC', 'text', $more + ['max' => 11]),
            self::f($b, "{$prefix}_name", 'Razón social', 'text', $more),
            self::f($c, "{$prefix}_address", 'Domicilio principal', 'text', $more),
            self::f($d, "{$prefix}_department", 'Departamento', 'text', $more),
            self::f($e, "{$prefix}_province", 'Provincia', 'text', $more),
            self::f($f, "{$prefix}_district", 'Distrito', 'text', $more),
            self::f($g, "{$prefix}_phone", 'N° de teléfono (fijo con código de provincia)', 'text', $more + ['max' => 20]),
            self::code($h, "{$prefix}_size", 'Tamaño de la empresa o entidad', '1', $more),
            self::f($i, "{$prefix}_headcount", 'N° de trabajadores', 'int', $more + ['optional' => true]),
            self::code($j, "{$prefix}_type", 'Tipo de empresa o entidad', '2', $more),
            self::f($k, "{$prefix}_ciiu", 'CIIU (tabla de SUNAT)', 'text', $more + ['max' => 6]),
            self::f($l, "{$prefix}_activity", 'Actividad económica', 'text', $more),
            self::f($m, "{$prefix}_risk", 'Realiza actividades de riesgo (Anexo 5 del D.S. 009-97-SA)', 'bool', $more),
        ];
    }

    /** Solo para accidentes o incidentes en una mina o referidos a hidrocarburos: no llevan número en el formulario. */
    private static function special(): array
    {
        return [
            self::f('', 'mine_name', 'Si ocurrió en una mina: nombre de la concesión minera y/o UEA', 'text', ['optional' => true]),
            self::f('', 'mine_code', 'Si ocurrió en una mina: código de la concesión minera', 'text', ['optional' => true, 'max' => 40]),
            self::f('', 'osinergmin_code', 'Hidrocarburos líquidos y gas natural: código OSINERGMIN', 'text', ['optional' => true, 'max' => 40]),
            self::f('', 'dgh_register', 'Hidrocarburos líquidos y gas natural: registro DGH', 'text', ['optional' => true, 'max' => 40]),
        ];
    }

    private static function accident(int $form): array
    {
        $sections = [
            ['title' => 'Presentación', 'fields' => [self::f('1', 'presented_on', 'Fecha de presentación', 'date')]],
            ['title' => 'I. Datos del empleador(a) del trabajador(a) accidentado(a)', 'fields' => self::company('emp', range(2, 14))],
            ['title' => 'II. Datos del accidente', 'fields' => [
                self::f('15', 'occurred_on', 'Fecha de ocurrencia', 'date'),
                self::f('16', 'occurred_time', 'Hora de ocurrencia', 'time'),
                self::f('17', 'injured_count', 'N° de trabajadores accidentados', 'int'),
                self::code('18', 'accident_type', 'Tipo del accidente', '14'),
                self::code('18.A', 'accident_subtype', 'Subgrupo del tipo de accidente', '14', ['parent' => 'accident_type']),
                self::f('19', 'description', 'Descripción del accidente', 'area'),
                self::code('20', 'agent', 'Agente causante', '15'),
                self::code('20.A', 'agent_sub1', 'Subgrupo 1 del agente causante', '15', ['parent' => 'agent']),
                self::code('20.B', 'agent_sub2', 'Subgrupo 2 del agente causante', '15', ['parent' => 'agent_sub1']),
            ]],
            ['title' => 'III. Lugar del accidente', 'fields' => [
                self::f('21', 'place_address', 'Dirección'),
                self::f('22', 'place_department', 'Departamento'),
                self::f('23', 'place_province', 'Provincia'),
                self::f('24', 'place_district', 'Distrito'),
                self::f('25', 'place_detail', 'Detalle del lugar de ocurrencia'),
                ...self::special(),
                self::f('', 'elsewhere', 'Al momento del accidente, el trabajador estaba destacado en las instalaciones de otra empresa', 'bool'),
            ]],
            ['title' => 'IV. Datos de la empresa o entidad donde ocurrió el accidente', 'fields' => self::company('loc', range(26, 38), 'elsewhere')],
            ['title' => 'V. Datos de la persona accidentada', 'fields' => [
                self::code('39', 'doc_type', 'Tipo de documento de identificación', '3'),
                self::f('40', 'doc_number', 'Número de documento', 'text', ['max' => 20]),
                self::f('41', 'nationality', 'Nacionalidad (solo personas extranjeras)', 'text', ['only' => 'foreign']),
                self::f('42', 'first_name', 'Nombres'),
                self::f('43', 'last_name1', 'Apellido paterno'),
                self::f('44', 'last_name2', 'Apellido materno'),
                self::code('45', 'sex', 'Sexo', '5'),
                self::f('46', 'age', 'Edad', 'int'),
                self::code('47', 'civil_status', 'Estado civil', '6'),
                self::f('48', 'home_address', 'Domicilio'),
                self::f('49', 'home_department', 'Departamento'),
                self::f('50', 'home_province', 'Provincia'),
                self::f('51', 'home_district', 'Distrito'),
                self::code('52', 'contract_type', 'Tipo de contrato', '9'),
                self::code('53', 'job_category', 'Categoría ocupacional', '8'),
                self::code('54', 'education', 'Grado de instrucción', '7'),
                self::f('55', 'area', 'Área'),
                self::f('56', 'position', 'Puesto de trabajo'),
                self::f('57', 'seniority', 'Antigüedad en el puesto (años, meses, días)'),
                self::code('58', 'shift', 'Turno de trabajo', '4'),
                self::f('59', 'hours_before', 'Horas trabajadas antes del accidente', 'text', ['max' => 10]),
                self::f('60', 'person_phone', 'N° de teléfono', 'text', ['max' => 20]),
            ]],
            ['title' => 'VI. Aseguramiento y atención médica', 'fields' => self::insurance(61, 62)],
        ];
        if ($form === 3) {
            $sections[6]['fields'][] = self::code('63', 'center_type', 'Tipo de centro médico asistencial que presta la atención', '16', ['center' => true]);
            $sections[] = ['title' => 'VII. Diagnóstico médico', 'fields' => [
                self::f('64', 'center_ruc', 'RUC del centro médico asistencial', 'text', ['center' => true, 'max' => 11]),
                self::f('65', 'center_name', 'Razón social del centro médico asistencial', 'text', ['center' => true]),
                self::f('66', 'is_minor', 'Accidente leve', 'bool', ['center' => true]),
                self::code('67', 'disability', 'Accidente incapacitante (67.1 a 67.4)', '21', ['center' => true]),
                self::f('68', 'rest_days', 'Días de descanso médico', 'int', ['center' => true]),
                self::f('69', 'became_fatal', 'Como consecuencia, accidente mortal', 'bool', ['center' => true]),
                self::f('70', 'death_on', 'Fecha de fallecimiento', 'date', ['center' => true, 'private' => true]),
                self::code('71', 'body_part', 'Parte del cuerpo afectada', '17', ['center' => true]),
                self::code('72', 'injury_nature', 'Naturaleza de la lesión', '18', ['center' => true]),
                self::f('73', 'diagnosis', 'Diagnóstico médico', 'area', ['center' => true, 'private' => true]),
                self::f('74', 'doctor_cmp', 'N° de colegiatura del médico', 'text', ['center' => true, 'private' => true]),
                self::f('75', 'doctor_name', 'Nombres y apellidos del médico tratante', 'text', ['center' => true, 'private' => true]),
            ]];
        }

        return $sections;
    }

    private static function insurance(int $health, int $sctr): array
    {
        return [
            self::code((string) $health, 'health_insurance', 'Seguro de salud', '10'),
            self::code("{$health}.1", 'eps_name', 'Nombre de la EPS', '11', ['only' => 'eps']),
            self::f((string) $sctr, 'has_sctr', '¿Cuenta con Seguro Complementario de Trabajo de Riesgo (SCTR)?', 'bool'),
            self::code("{$sctr}.1", 'sctr_health', 'SCTR salud', '12S', ['only' => 'sctr']),
            self::code("{$sctr}.2", 'sctr_pension', 'SCTR pensión', '12P', ['only' => 'sctr']),
        ];
    }

    private static function incident(): array
    {
        return [
            ['title' => 'Presentación', 'fields' => [self::f('1', 'presented_on', 'Fecha de presentación', 'date')]],
            ['title' => 'I. Datos del empleador(a)', 'fields' => self::company('emp', range(2, 14))],
            ['title' => 'II. Datos del incidente peligroso', 'fields' => [
                self::f('15', 'occurred_on', 'Fecha de ocurrencia', 'date'),
                self::f('16', 'occurred_time', 'Hora de ocurrencia', 'time'),
                self::code('17', 'incident_type', 'Tipo de incidente peligroso', '20'),
                self::f('18', 'description', 'Descripción del incidente peligroso', 'area'),
                self::f('19', 'material_damage', 'Daños materiales', 'area'),
                self::f('20', 'injured_count', 'N° de trabajadores(as) afectados(as)', 'int'),
                self::f('21', 'damage_amount', 'Cuantificación preliminar de daños materiales (S/)', 'money'),
            ]],
            ['title' => 'III. Lugar del incidente peligroso', 'fields' => [
                self::f('22', 'place_address', 'Dirección'),
                self::f('23', 'place_department', 'Departamento'),
                self::f('24', 'place_province', 'Provincia'),
                self::f('25', 'place_district', 'Distrito'),
                self::f('26', 'place_detail', 'Detalle del lugar de ocurrencia'),
                ...self::special(),
                self::f('', 'elsewhere', 'El incidente peligroso sucedió en una empresa contratista o en una empresa distinta al empleador principal', 'bool'),
            ]],
            ['title' => 'IV. Datos de la empresa o entidad donde ocurrió el incidente peligroso', 'fields' => self::company('loc', [27, 28, 29, 30, 31, 32, 31, 32, 33, 34, 35, 36, 37], 'elsewhere')],
        ];
    }

    private static function disease(): array
    {
        $center = fn (string $n, string $key, string $label, string $type = 'text') => self::f($n, $key, $label, $type, ['center' => true, 'private' => true]);

        return [
            ['title' => 'Presentación', 'fields' => [self::f('1', 'presented_on', 'Fecha de presentación', 'date')]],
            ['title' => 'I. Datos del empleador(a) del trabajador(a)', 'fields' => self::company('emp', range(2, 14))],
            ['title' => 'II. Datos del trabajador(a)', 'fields' => [
                self::code('15', 'doc_type', 'Tipo de documento de identificación', '3'),
                self::f('16', 'doc_number', 'Número de documento', 'text', ['max' => 20]),
                self::f('17', 'nationality', 'Nacionalidad (solo personas extranjeras)', 'text', ['only' => 'foreign']),
                self::f('18', 'first_name', 'Nombres'),
                self::f('19', 'last_name1', 'Apellido paterno'),
                self::f('20', 'last_name2', 'Apellido materno'),
                self::code('21', 'sex', 'Sexo', '5'),
                self::f('22', 'age', 'Edad', 'int'),
                self::code('23', 'civil_status', 'Estado civil', '6'),
                self::f('24', 'home_address', 'Domicilio'),
                self::f('25', 'home_department', 'Departamento'),
                self::f('26', 'home_province', 'Provincia'),
                self::f('27', 'home_district', 'Distrito'),
                self::code('28', 'job_category', 'Categoría ocupacional', '8'),
                self::code('29', 'contract_type', 'Tipo de contrato', '9'),
                self::code('30', 'education', 'Grado de instrucción', '7'),
                self::f('31', 'area', 'Área'),
                self::f('32', 'position', 'Puesto de trabajo'),
                self::f('33', 'hired_on', 'Fecha de inicio de la relación laboral', 'date'),
                self::f('34', 'ended_on', 'Fecha de fin de la relación laboral (si ya terminó)', 'date', ['only' => 'ended']),
            ]],
            ['title' => 'III. Aseguramiento', 'fields' => self::insurance(35, 36)],
            ['title' => 'IV. Datos de la empresa o entidad donde el(la) trabajador(a) ejecutaba labores', 'fields' => self::company('loc', range(37, 49))],
            // En la publicación esta sección lleva el número VII (no hay V ni VI).
            ['title' => 'VII. Datos de la(s) enfermedad(es) ocupacional(es)', 'fields' => [
                self::f('50', 'center_ruc', 'RUC del centro médico asistencial', 'text', ['center' => true, 'max' => 11]),
                self::f('51', 'center_name', 'Razón social del centro médico asistencial', 'text', ['center' => true]),
                self::code('52', 'center_type', 'Tipo de centro médico asistencial que presta la atención', '16', ['center' => true]),
                $center('53', 'dx1_type', 'Diagnóstico 1: tipo de diagnóstico (tabla 22)'),
                self::f('54', 'diagnosed_on', 'Diagnóstico 1: fecha de asignación del diagnóstico', 'date', ['center' => true]),
                $center('55', 'dx1_cause', 'Diagnóstico 1: causa de la enfermedad profesional u ocupacional (tabla 19)'),
                $center('56', 'dx1_cie', 'Diagnóstico 1: código CIE10'),
                $center('56.1', 'dx1_text', 'Diagnóstico 1: descripción de la enfermedad'),
                $center('57', 'dx1_related', 'Diagnóstico 1: afección relacionada al trabajo (sí o no)'),
                $center('58', 'dx1_doctor', 'Diagnóstico 1: apellidos y nombres del médico que diagnostica'),
                $center('59', 'dx1_cmp', 'Diagnóstico 1: N° de colegiatura del médico que diagnostica'),
                $center('60', 'dx2_type', 'Diagnóstico 2 (si lo hay): tipo de diagnóstico (tabla 22)'),
                $center('61', 'dx2_on', 'Diagnóstico 2: fecha de asignación del diagnóstico'),
                $center('62', 'dx2_cause', 'Diagnóstico 2: causa de la enfermedad profesional u ocupacional (tabla 19)'),
                $center('63', 'dx2_cie', 'Diagnóstico 2: código CIE10'),
                $center('63.1', 'dx2_text', 'Diagnóstico 2: descripción de la enfermedad'),
                $center('64', 'dx2_related', 'Diagnóstico 2: afección relacionada al trabajo (sí o no)'),
                $center('65', 'dx2_doctor', 'Diagnóstico 2: apellidos y nombres del médico que diagnostica'),
                $center('66', 'dx2_cmp', 'Diagnóstico 2: N° de colegiatura del médico que diagnostica'),
            ]],
        ];
    }
}
