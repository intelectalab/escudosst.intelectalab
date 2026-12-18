<?php

namespace App\Core\Support;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;

/** Re-cifra una columna con la llave de campos actual (FieldReencrypt), en segundo plano. */
class ReencryptColumnJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public int $timeout = 900;

    public function __construct(public string $table, public string $column, public bool $company)
    {
        $this->onQueue('default');   // docs/15 §2.2: cola general
    }

    public function handle(FieldReencrypt $reencrypt): void
    {
        $r = $reencrypt->column($this->table, $this->column, $this->company);
        Log::info('Re-cifrado de campo terminado', ['table' => $this->table, 'column' => $this->column] + $r);
    }
}
