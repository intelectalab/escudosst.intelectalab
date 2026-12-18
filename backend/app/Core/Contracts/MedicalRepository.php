<?php

namespace App\Core\Contracts;

use Illuminate\Database\ConnectionInterface;

/**
 * Acceso a la base médica separada (docs/01 §2.1 y docs/10 §4): conexión «medical» (DigitalOcean en producción). Los
 * módulos que leen o escriben datos de salud lo piden aquí y nunca a la conexión directa.
 */
interface MedicalRepository
{
    public function db(): ConnectionInterface;

    /** Ejecuta $fn dentro de una transacción de la base médica. */
    public function transaction(callable $fn): mixed;
}
