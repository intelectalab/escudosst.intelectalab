<?php

namespace App\Core\Support;

use App\Modules\SUS\Services\AccountsService;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Re-cifrado de los campos sensibles con la llave de campos actual (docs/10 §3: «rotación… re-cifrado por cola»).
 *
 * - Encuentra solas las columnas con valores cifrados (empiezan con FieldCipher::PREFIX) leyendo con el rol de copias
 *   (solo lectura, ve todas las empresas): no hay lista que mantener cuando aparece un campo cifrado nuevo.
 * - Cada columna se re-cifra en un trabajo de la cola (ReencryptColumnJob): empresa por empresa con su contexto (RLS)
 *   o, en las tablas de la plataforma (sin company_id), con la conexión de la plataforma. Solo cambia los valores que no
 *   están ya con la llave actual; la actualización exige que el valor siga igual (si alguien lo cambió, se deja).
 * - Las filas inalterables por diseño (la base las protege) se cuentan aparte y conservan su cifrado anterior: por eso
 *   una llave anterior solo se quita de FIELD_PREVIOUS_KEYS cuando «pending» llega a 0.
 */
final class FieldReencrypt
{
    public function __construct(private AccountsService $accounts) {}

    /**
     * Columnas con valores cifrados y cuántos no están con la llave actual.
     *
     * @return list<array{table:string, column:string, company:bool, encrypted:int, pending:int}>
     */
    public function scan(): array
    {
        $scan = $this->scanConnection();
        $cols = $scan->select("select c.table_name as t, c.column_name as c,
                                      exists (select 1 from information_schema.columns k where k.table_schema = 'public' and k.table_name = c.table_name and k.column_name = 'company_id') as company,
                                      exists (select 1 from information_schema.columns k where k.table_schema = 'public' and k.table_name = c.table_name and k.column_name = 'id') as has_id
                                 from information_schema.columns c
                                 join information_schema.tables t on t.table_schema = c.table_schema and t.table_name = c.table_name and t.table_type = 'BASE TABLE'
                                where c.table_schema = 'public' and c.data_type in ('text', 'character varying')
                                order by 1, 2");
        $out = [];
        foreach ($cols as $c) {
            if (! $c->has_id) {
                continue;
            }
            $values = $scan->select(sprintf('select %s as v from %s where %s like ?', self::q($c->c), self::q($c->t), self::q($c->c)), [FieldCipher::PREFIX.'%']);
            if (! $values) {
                continue;
            }
            $pending = count(array_filter($values, fn ($r) => ! FieldCipher::isCurrent((string) $r->v)));
            $out[] = ['table' => $c->t, 'column' => $c->c, 'company' => (bool) $c->company, 'encrypted' => count($values), 'pending' => $pending];
        }

        return $out;
    }

    /**
     * Re-cifra una columna con la llave actual.
     *
     * @return array{updated:int, unchanged:int, immutable:int, unreadable:int}
     */
    public function column(string $table, string $column, bool $company): array
    {
        $total = ['updated' => 0, 'unchanged' => 0, 'immutable' => 0, 'unreadable' => 0];
        if (! FieldCipher::configured()) {
            return $total;
        }
        $add = function (array $r) use (&$total) {
            foreach ($r as $k => $v) {
                $total[$k] += $v;
            }
        };
        if ($company) {
            foreach (DB::connection('platform')->select('select id from companies order by id') as $co) {
                $add($this->accounts->withCompany($co->id, fn (ConnectionInterface $db) => $this->rows($db, $table, $column)));
            }
        } else {
            $db = DB::connection('platform');
            $add($db->transaction(fn () => $this->rows($db, $table, $column)));
        }
        if ($total['updated'] || $total['immutable'] || $total['unreadable']) {
            $this->accounts->audit(null, 'fields_reencrypted', $table, null, ['column' => $column] + $total);
        }

        return $total;
    }

    /** @return array{updated:int, unchanged:int, immutable:int, unreadable:int} */
    private function rows(ConnectionInterface $db, string $table, string $column): array
    {
        $out = ['updated' => 0, 'unchanged' => 0, 'immutable' => 0, 'unreadable' => 0];
        $rows = $db->select(sprintf('select id, %s as v from %s where %s like ?', self::q($column), self::q($table), self::q($column)), [FieldCipher::PREFIX.'%']);
        foreach ($rows as $r) {
            $old = (string) $r->v;
            if (FieldCipher::isCurrent($old)) {
                $out['unchanged']++;

                continue;
            }
            try {
                $plain = FieldCipher::decrypt($old);
            } catch (\Throwable) {
                $out['unreadable']++;   // cifrado con otra llave (no es un campo de esta base) o dañado: no se toca

                continue;
            }
            try {
                $db->transaction(function () use ($db, $table, $column, $r, $old, $plain, &$out) {
                    $out['updated'] += $db->update(sprintf('update %s set %s = ? where id = ? and %s = ?', self::q($table), self::q($column), self::q($column)),
                        [FieldCipher::encrypt($plain), $r->id, $old]);
                });
            } catch (QueryException $e) {
                $out['immutable']++;
                Log::info('Campo cifrado sin re-cifrar (la base no deja cambiar la fila)', ['table' => $table, 'column' => $column, 'id' => $r->id, 'error' => mb_substr($e->getMessage(), 0, 200)]);
            }
        }

        return $out;
    }

    /** Conexión de solo lectura que ve todas las empresas (rol de copias), solo para encontrar las columnas cifradas. */
    private function scanConnection(): ConnectionInterface
    {
        if (! config('database.connections.fields_scan')) {
            config(['database.connections.fields_scan' => array_merge(config('database.connections.pgsql'), [
                'username' => config('escudo.backups.db_username'),
                'password' => config('escudo.backups.db_password'),
            ])]);
        }

        return DB::connection('fields_scan');
    }

    private static function q(string $identifier): string
    {
        return '"'.str_replace('"', '""', $identifier).'"';
    }
}
