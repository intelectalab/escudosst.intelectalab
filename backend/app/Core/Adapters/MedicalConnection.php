<?php

namespace App\Core\Adapters;

use App\Core\Contracts\MedicalRepository;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;

/** MedicalRepository sobre la conexión «medical» de config/database.php (base médica aparte). */
final class MedicalConnection implements MedicalRepository
{
    public function db(): ConnectionInterface
    {
        return DB::connection('medical');
    }

    public function transaction(callable $fn): mixed
    {
        return DB::connection('medical')->transaction($fn);
    }
}
