<?php

namespace Tests\Support;

use App\Modules\REC\RecordsService;
use App\Modules\REC\Registry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * docs/12 §2: aislamiento multiempresa de un recurso de registros. Con la sesión de un usuario de la empresa A y un
 * registro real de la empresa B:
 *  - la lista y la exportación de A no lo traen;
 *  - pedir, editar o archivar su id responde 404;
 *  - editar un registro de A poniendo en una referencia una fila de B no se acepta ni se guarda.
 * Devuelve lo que pudo comprobar (para el mensaje de la prueba) o null si B no tiene filas de esa tabla.
 */
final class TenantIsolation
{
    /** @param array<string, string> $headersA encabezados de la sesión de A (con su empresa) */
    public static function assertIsolated(TestCase $t, string $module, string $table, array $headersA, string $companyA, string $companyB): ?array
    {
        $base = "/api/v1/records/{$module}/{$table}";
        $foreign = self::firstRow($companyB, $table) ?? self::make($companyB, $table);
        if (! $foreign) {
            return null;
        }
        $done = ['lista', 'exportación', 'detalle', 'edición', 'archivo'];

        $ids = fn (string $q) => collect($t->getJson("{$base}?per_page=100{$q}", $headersA)->assertOk()->json('data'))->pluck('id')->all();
        expect($ids(''))->not->toContain($foreign, "{$table}: la lista de A trae un registro de B");
        expect($ids('&export=1'))->not->toContain($foreign, "{$table}: la exportación de A trae un registro de B");

        $t->getJson("{$base}/{$foreign}", $headersA)->assertNotFound();
        // Sin permiso de editar o archivar, el «no permitido» llega antes de buscar el registro (no revela si existe).
        $perms = $t->getJson('/api/v1/me/permissions', $headersA)->assertOk()->json('data');
        $p = strtolower($module).".{$table}.";
        // Las tablas de la elección solo las mueve su proceso: nadie las edita ni archiva por formulario.
        $can = fn (string $do) => in_array($p.$do, $perms, true) && ! in_array($table, RecordsService::PROCESS_ONLY, true);
        $t->patchJson("{$base}/{$foreign}", [], $headersA)->assertStatus($can('update') ? 404 : 403);
        $t->deleteJson("{$base}/{$foreign}", [], $headersA)->assertStatus($can('delete') ? 404 : 403);
        expect(self::exists($companyB, $table, $foreign))->toBeTrue("{$table}: el registro de B cambió desde A");

        // Referencias: un registro de A no puede apuntar a una fila de B.
        $own = self::firstRow($companyA, $table) ?? self::make($companyA, $table);
        $res = Registry::resource($module, $table);
        foreach ($own ? $res['fields'] : [] as $f) {
            if ($f['type'] !== 'ref' || ! empty($f['readonly']) || ! isset($f['ref'])) {
                continue;
            }
            $target = self::firstRow($companyB, $f['ref']) ?? self::make($companyB, $f['ref']);
            if (! $target) {
                continue;
            }
            $r = $t->patchJson("{$base}/{$own}", [$f['name'] => $target], $headersA);
            expect($r->status())->not->toBe(200, "{$table}.{$f['name']}: A guardó una referencia a una fila de B");
            expect(self::value($companyA, $table, $own, $f['name']))->not->toBe($target);
            $done[] = "referencia {$f['name']}";
        }

        return $done;
    }

    private static function firstRow(string $company, string $table): ?string
    {
        return self::as($company, function () use ($table) {
            $soft = DB::selectOne('select 1 as ok from information_schema.columns where table_name = ? and column_name = ?', [$table, 'deleted_at']);
            $hasCompany = DB::selectOne('select 1 as ok from information_schema.columns where table_name = ? and column_name = ?', [$table, 'company_id']);
            if (! $hasCompany) {
                return null;   // catálogo global: no es de una empresa
            }

            return DB::selectOne("select id::text as id from {$table} where company_id = current_setting('app.company_id')::uuid".($soft ? ' and deleted_at is null' : '').' order by id limit 1')?->id;
        });
    }

    /**
     * Crea una fila mínima de la tabla en la empresa: llena las columnas obligatorias sin valor por defecto con un valor de
     * su tipo (la primera opción de su CHECK … IN, o una fila de la empresa en la tabla a la que apunta, creada si hace
     * falta). Dentro de un punto de guardado: si la base la rechaza (regla o disparador), no queda nada y devuelve null.
     */
    public static function make(string $company, string $table, int $depth = 0): ?string
    {
        if ($depth > 4) {
            return null;
        }

        return self::as($company, function () use ($company, $table, $depth) {
            if (! DB::selectOne("select 1 as ok from information_schema.columns where table_name = ? and column_name = 'company_id'", [$table])) {
                return null;
            }
            $cols = DB::select(
                "select c.column_name as name, c.data_type as type, c.udt_name as udt,
                        (select f.relname from pg_constraint k join pg_class f on f.oid = k.confrelid
                           join pg_attribute a on a.attrelid = k.conrelid and a.attnum = any(k.conkey)
                          where k.contype = 'f' and k.conrelid = (quote_ident(c.table_name))::regclass and a.attname = c.column_name
                            and f.relname <> c.table_name limit 1) as ref
                   from information_schema.columns c
                  where c.table_name = ? and c.table_schema = 'public' and c.is_nullable = 'NO' and c.column_default is null
                    and c.is_generated = 'NEVER' and c.column_name not in ('id', 'company_id')", [$table]);
            $checks = array_column(DB::select(
                "select pg_get_constraintdef(oid) as def from pg_constraint where conrelid = ?::regclass and contype = 'c'", [$table]), 'def');
            $values = ['company_id' => $company];
            foreach ($cols as $c) {
                $opt = null;
                foreach ($checks as $def) {
                    if (preg_match('/\(\(?'.preg_quote($c->name, '/').'\)?\s*=\s*ANY\s*\(?\(?ARRAY\[\s*\'([^\']+)\'/', $def, $m)) {
                        $opt = $m[1];
                        break;
                    }
                }
                $values[$c->name] = match (true) {
                    $opt !== null => $opt,
                    $c->ref !== null => self::firstRow($company, $c->ref) ?? self::make($company, $c->ref, $depth + 1),
                    $c->type === 'boolean' => 'false',
                    in_array($c->type, ['integer', 'smallint', 'bigint', 'numeric', 'double precision', 'real'], true) => '1',
                    $c->type === 'date' => now()->toDateString(),
                    str_starts_with($c->type, 'timestamp') => now()->toIso8601String(),
                    $c->type === 'uuid' => (string) Str::uuid(),
                    $c->type === 'jsonb' || $c->type === 'json' => '{}',
                    $c->type === 'ARRAY' => '{}',
                    $c->type === 'bytea' => '\\x00',
                    default => 'Aislamiento '.substr(md5($table.$c->name.microtime()), 0, 8),
                };
                if ($values[$c->name] === null) {
                    return null;
                }
            }
            DB::statement('savepoint iso_make');
            try {
                $id = DB::selectOne('insert into '.$table.' ('.implode(', ', array_keys($values)).') values ('.implode(', ', array_fill(0, count($values), '?')).') returning id::text as id',
                    array_values($values))?->id;
                DB::statement('release savepoint iso_make');

                return $id;
            } catch (\Throwable) {
                DB::statement('rollback to savepoint iso_make');

                return null;
            }
        });
    }

    private static function exists(string $company, string $table, string $id): bool
    {
        return self::as($company, fn () => (bool) DB::selectOne("select 1 as ok from {$table} where id = ?", [$id]));
    }

    private static function value(string $company, string $table, string $id, string $column): ?string
    {
        return self::as($company, fn () => DB::selectOne("select {$column}::text as v from {$table} where id = ?", [$id])?->v);
    }

    private static function as(string $company, callable $fn): mixed
    {
        $before = (string) DB::selectOne("select current_setting('app.company_id', true) as c")->c;
        DB::select("select set_config('app.company_id', ?, false)", [$company]);
        try {
            return $fn();
        } finally {
            DB::select("select set_config('app.company_id', ?, false)", [$before]);
        }
    }
}
