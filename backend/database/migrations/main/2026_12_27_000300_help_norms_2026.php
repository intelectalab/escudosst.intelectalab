<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** Autoayuda de las normas de 2026: radiación solar, descanso sentado, teletrabajo y monitoreo psicosocial. Editable en Panel › Sitio web › Centro de ayuda. */
return new class extends Migration
{
    private const SLUG = 'normas-2026-radiacion-solar-descanso-sentado-y-teletrabajo';

    public function up(): void
    {
        $db = DB::connection('platform');
        $cat = $db->selectOne("select id from help_categories where slug = 'uso-de-los-modulos'")?->id;
        if (! $cat || $db->selectOne('select 1 as ok from help_articles where slug = ?', [self::SLUG])) {
            return;
        }
        $db->insert("insert into help_articles (category_id, title, slug, body, screen_code, status, published_at, sort_order) values (?, 'Normas de 2026: radiación solar, descanso sentado y teletrabajo', ?, ?, 'SCR-PSI-01', 'published', now(), 37)",
            [$cat, self::SLUG, <<<'TXT'
Estas normas cambian lo que se registra en el IPERC, en el programa anual, en el reglamento interno y en Psicosocial y ergonomía.

## Radiación solar (D.S. 003-2026-SA)

- En la fila del IPERC elige del catálogo el peligro «Radiación solar UV» e indica si la exposición es baja, media o alta.
- Con exposición alta aparece sola la rotación periódica del personal como control obligatorio. Todos los controles de esa fila necesitan un responsable.
- Al aprobar la matriz, los puestos con exposición alta reciben la capacitación. Los puestos expuestos muestran sus exámenes en Exámenes médicos.
- En el programa anual marca «Es al aire libre» y escribe el horario. Si cae en la franja de mayor radiación, cambia la hora o explica el motivo. La franja de la Sierra se usa en las sedes cuya región natural es «Sierra».

## Descanso sentado (Ley 32721)

- En Psicosocial y ergonomía › Descanso sentado declara cuántas horas seguidas está de pie cada puesto y cómo descansa sentado.
- Con «Verificar» programas una inspección. Si algo no cumple, describe el hallazgo: el puesto queda en incumplimiento hasta que lo cierres.
- El reglamento interno debe incluir la cláusula de descanso sentado. La marcas en la versión nueva, junto con las demás secciones.

## Teletrabajo (R.M. 051-2026-TR)

- En Psicosocial y ergonomía › Teletrabajo elige al trabajador, sube el formulario oficial y escribe la instrucción.
- El trabajador confirma desde su app que recibió la instrucción y recién entonces envía el formulario lleno.
- Si evalúas su espacio, el sistema te pide avisar con la anticipación mínima. Un riesgo alto crea una acción con responsable y fecha.

## Monitoreo psicosocial

- Cierra la encuesta y elige la sesión del Comité SST donde presentaste los resultados: queda anotada en el acta.
- Registra las medidas de mejora con responsable y fecha. Se siguen en Acciones correctivas.
TXT]);
        Cache::forget('chatbot:index');
    }

    public function down(): void
    {
        DB::connection('platform')->delete('delete from help_articles where slug = ?', [self::SLUG]);
    }
};
