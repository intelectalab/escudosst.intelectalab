<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Tres peligros base del kit 1.10 que faltaban: estar de pie 3 horas o más, puesto de teletrabajo sin acondicionar y aislamiento en teletrabajo. */
return new class extends Migration
{
    public $withinTransaction = false;   // Catálogo global: se escribe por la conexión de plataforma.

    public function up(): void
    {
        DB::connection('platform')->unprepared(<<<'SQL'
INSERT INTO hazard_catalog (company_id, code, hazard_family, hazard, risk, possible_consequence, source) VALUES
(NULL, 'PEL-ERG-05', 'ergonomic', 'Bipedestación prolongada (de pie 3 horas o más continuas)', 'Carga postural estática sin alternancia', 'Dolor lumbar, várices, desgaste articular', 'EscudoSST base v1'),
(NULL, 'PEL-ERG-06', 'ergonomic', 'Puesto de teletrabajo sin acondicionar', 'Postura forzada y trabajo prolongado con pantallas', 'Trastornos musculoesqueléticos, fatiga visual', 'EscudoSST base v1'),
(NULL, 'PEL-PSY-05', 'psychosocial', 'Aislamiento y desconexión difusa en teletrabajo', 'Exposición a factores de riesgo psicosocial del teletrabajo', 'Agotamiento, síntomas depresivos, ansiedad', 'EscudoSST base v1')
ON CONFLICT DO NOTHING;
SQL);
    }

    public function down(): void
    {
        DB::connection('platform')->delete("delete from hazard_catalog where company_id is null and code in ('PEL-ERG-05', 'PEL-ERG-06', 'PEL-PSY-05')");
    }
};
