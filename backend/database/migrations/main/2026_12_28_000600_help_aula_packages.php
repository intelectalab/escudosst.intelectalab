<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** Autoayuda de las reglas del aula, el consumo de video, los paquetes de cursos y las casillas electrónicas. Editable en Panel › Sitio web › Centro de ayuda. */
return new class extends Migration
{
    private const SLUG = 'reglas-del-aula-paquetes-de-cursos-y-casillas-electronicas';

    public function up(): void
    {
        $db = DB::connection('platform');
        $cat = $db->selectOne("select id from help_categories where slug = 'uso-de-los-modulos'")?->id;
        if (! $cat || $db->selectOne('select 1 as ok from help_articles where slug = ?', [self::SLUG])) {
            return;
        }
        $db->insert("insert into help_articles (category_id, title, slug, body, screen_code, status, published_at, sort_order) values (?, 'Reglas del aula, paquetes de cursos y casillas electrónicas', ?, ?, 'SCR-AUL-24', 'published', now(), 38)",
            [$cat, self::SLUG, <<<'TXT'
Aquí ves dónde cambiar las reglas de los cursos, qué paquetes puedes subir y cómo dejar registrada la revisión diaria de las casillas.

## Reglas del aula

- En Aula virtual › Ajustes cada empresa pone sus propios valores: intentos, espera entre intentos, nota y tiempo sin actividad. Si no pone ninguno, rige el valor general.
- El curso o la evaluación pueden tener su propio valor, y ese manda.

## Paquetes de cursos

- En Aula virtual › Paquetes SCORM subes el archivo .zip. Se aceptan SCORM 1.2 y 2004, cmi5, xAPI y AICC.
- Los paquetes cmi5 y xAPI informan lo que hace cada participante. Lo ves en «Declaraciones xAPI», con un código en lugar del nombre. Nadie puede cambiar esas declaraciones.
- Si tu empresa usa un LRS, conéctalo desde esa misma pantalla en «Conexión con LRS (opcional)». Si no usa uno, no hagas nada.

## Consumo de video

- En Aula virtual › Videos ves los minutos reproducidos por mes, curso y video.

## Casillas electrónicas

- En Alertas y notificaciones registras cada día hábil que revisaste las casillas. Queda con tu nombre, la fecha y la hora, y no se puede cambiar.
- Si el día termina sin revisión, el sistema avisa a gerencia.
TXT]);
        Cache::forget('chatbot:index');
    }

    public function down(): void
    {
        DB::connection('platform')->delete('delete from help_articles where slug = ?', [self::SLUG]);
    }
};
