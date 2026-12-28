<?php

namespace App\Modules\REC\Sat;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Una versión de los formularios del MTPE con sus listas de códigos (RN-ACC-16). La versión 1 es la del D.S. 006-2022-TR y vive en el código
 * (SatForms y SatTables); las siguientes las escribe el Dueño en Catálogos globales › Formularios MTPE (sat_form_versions).
 *
 * Contenido: forms[1..4] = {title, presented_by, sections: [{title, fields: [campo de SatForms + off]}]}, tables[código] = {name, rows: [{c, l, p?, off?}]}.
 * «off» es una pregunta u opción oculta: sigue en la versión para poder mostrarla otra vez, pero no sale en la ficha.
 */
final class SatFormSet
{
    public const BASE_NORM = 'D.S. 006-2022-TR';

    /** @var array<string, array<string, array{c: string, l: string, p?: string}>> opciones visibles por lista y código */
    private array $rows = [];

    /** @var array<int, array<string, array<string, mixed>>> */
    private array $fields = [];

    /** @param array<string, mixed> $content */
    public function __construct(public readonly array $content, public readonly string $norm = self::BASE_NORM, public readonly int $number = 1) {}

    public static function base(): self
    {
        return new self(self::baseContent());
    }

    /** Versión que rige en un momento (ahora, si no se indica). */
    public static function at(\DateTimeInterface|string|null $when = null): self
    {
        $r = DB::selectOne("select version_no, norm, content from sat_form_versions where status = 'published' and effective_at <= ?::timestamptz order by effective_at desc, version_no desc limit 1",
            [Carbon::parse($when ?? now())->toIso8601String()]);

        return $r ? self::fromRow($r) : self::base();
    }

    public static function fromRow(object $r): self
    {
        return new self(json_decode($r->content, true, 512, JSON_THROW_ON_ERROR), $r->norm, (int) $r->version_no);
    }

    /** @return array<string, mixed> */
    public static function baseContent(): array
    {
        $forms = [];
        $names = ['13' => 'Consecuencia del accidente', '19' => 'Causa de la enfermedad ocupacional', '22' => 'Tipo de diagnóstico', '14' => 'Tipo de accidente', '15' => 'Agente causante'];
        foreach (array_keys(SatForms::TITLES) as $n) {
            $sections = SatForms::sections($n);
            foreach ($sections as $s) {
                foreach ($s['fields'] as $f) {
                    if (isset($f['table'])) {
                        $names[$f['table']] ??= $f['label'];
                    }
                }
            }
            $forms[$n] = ['title' => SatForms::TITLES[$n], 'presented_by' => SatForms::PRESENTED_BY[$n], 'sections' => $sections];
        }
        $tables = [];
        foreach (SatTables::all() as $code => $rows) {
            $tables[$code] = ['name' => $names[$code] ?? "Tabla {$code}", 'rows' => $rows];
        }

        return ['forms' => $forms, 'tables' => $tables];
    }

    public function title(int $form): string
    {
        return $this->content['forms'][$form]['title'];
    }

    public function presentedBy(int $form): string
    {
        return $this->content['forms'][$form]['presented_by'];
    }

    /** Preguntas visibles; un subgrupo no sale si se ocultó su grupo. @return list<array{title: string, fields: list<array<string, mixed>>}> */
    public function sections(int $form): array
    {
        $off = [];
        foreach ($this->content['forms'][$form]['sections'] as $s) {
            foreach ($s['fields'] as $f) {
                if (($f['off'] ?? false)) {
                    $off[$f['key']] = true;
                }
            }
        }
        $out = [];
        foreach ($this->content['forms'][$form]['sections'] as $s) {
            $fields = [];
            foreach ($s['fields'] as $f) {
                if (isset($off[$f['key']]) || isset($f['parent'], $off[$f['parent']])) {
                    $off[$f['key']] = true;

                    continue;
                }
                $fields[] = $f;
            }
            if ($fields) {
                $out[] = ['title' => $s['title'], 'fields' => $fields];
            }
        }

        return $out;
    }

    /** @return array<string, array<string, mixed>> */
    public function fields(int $form): array
    {
        return $this->fields[$form] ??= array_column(array_merge(...array_column($this->sections($form), 'fields')), null, 'key');
    }

    /** Opciones visibles de una lista; al ocultar un grupo se ocultan sus subgrupos. @return list<array{c: string, l: string, p?: string}> */
    public function options(string $table): array
    {
        return array_values($this->index($table));
    }

    /** @return array<string, array{c: string, l: string, p?: string}> */
    private function index(string $table): array
    {
        if (! isset($this->rows[$table])) {
            $all = array_column($this->content['tables'][$table]['rows'] ?? [], null, 'c');
            $visible = function (array $r) use (&$visible, $all): bool {
                return ! ($r['off'] ?? false) && (! isset($r['p']) || (isset($all[$r['p']]) && $visible($all[$r['p']])));
            };
            $this->rows[$table] = array_map(fn ($r) => array_diff_key($r, ['off' => 1]), array_filter($all, $visible));
        }

        return $this->rows[$table];
    }

    /** @return array{c: string, l: string, p?: string}|null */
    public function find(string $table, ?string $code): ?array
    {
        return $code === null ? null : ($this->index($table)[$code] ?? null);
    }

    public function label(string $table, ?string $code): ?string
    {
        $r = $this->find($table, $code);

        return $r ? "{$r['c']} · {$r['l']}" : null;
    }

    public function hasChildren(string $table, ?string $code): bool
    {
        return $code !== null && in_array($code, array_map('strval', array_column($this->index($table), 'p')), true);
    }

    /** El formulario sin datos, para revisarlo antes de publicar. @return array<string, mixed> */
    public function blank(int $form): array
    {
        return ['blank' => true, 'form' => ['number' => $form, 'title' => $this->title($form), 'presented_by' => $this->presentedBy($form), 'norm' => $this->norm], 'missing' => [], 'notification' => null,
            'event' => ['code' => "formulario-{$form}"],
            'sections' => array_map(fn ($s) => ['title' => $s['title'], 'fields' => array_map(fn ($f) => ['n' => $f['n'], 'label' => $f['label'], 'text' => null, 'applies' => true,
                'center' => $f['center'] ?? false, 'required' => false, 'optional' => $f['optional'] ?? false], $s['fields'])], $this->sections($form))];
    }
}
