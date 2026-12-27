<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** Autoayuda del seguimiento de paquetes, la nota del paquete, el tablero del capacitador y los videos. Editable en Panel › Sitio web › Centro de ayuda. */
return new class extends Migration
{
    private const SLUG = 'nota-de-los-paquetes-tablero-del-capacitador-y-videos';

    public function up(): void
    {
        $db = DB::connection('platform');
        $cat = $db->selectOne("select id from help_categories where slug = 'uso-de-los-modulos'")?->id;
        if (! $cat || $db->selectOne('select 1 as ok from help_articles where slug = ?', [self::SLUG])) {
            return;
        }
        $db->insert("insert into help_articles (category_id, title, slug, body, screen_code, status, published_at, sort_order) values (?, 'Nota de los paquetes, tablero del capacitador y videos', ?, ?, 'SCR-AUL-33', 'published', now(), 39)",
            [$cat, self::SLUG, <<<'TXT'
Aquí ves cómo cuenta la nota de un paquete, dónde mirar cómo va cada curso y qué puedes hacer con los videos.

## Nota del paquete

- Si el paquete trae su propia evaluación, su nota se pasa a la escala del curso y se compara con la nota mínima del curso.
- Al agregar la lección decides si esa nota cuenta y cuánto pesa. Después lo cambias con el botón «Nota» de la lección, mientras el curso no tenga matriculados.
- Si el participante no llega a la nota mínima, puede empezar un intento nuevo desde la misma lección.

## Seguimiento de un paquete

- En Aula virtual › Paquetes SCORM abre «Seguimiento». Ahí ves los guardados rechazados con su motivo y puedes bajar todo en Excel.
- Si un paquete falla muchas veces al guardar, el sistema avisa al capacitador del curso. El número de fallas se cambia en Aula virtual › Ajustes.

## Tablero del capacitador

- En Aula virtual › Mis cursos ves por curso el avance, la aprobación, la aprobación al primer intento, el tiempo real, quién no empezó y quién dejó de avanzar. También se descarga en Excel.

## Videos

- En la pestaña Configuración de un curso eliges su cuenta de video y si los videos se pueden descargar. Si no eliges nada, rige lo que diga la empresa.
- En Aula virtual › Videos puedes reintentar un video que falló y archivar los que ya no usas. Un video archivado sigue funcionando en los cursos que lo tienen.
TXT]);
        Cache::forget('chatbot:index');
    }

    public function down(): void
    {
        DB::connection('platform')->delete('delete from help_articles where slug = ?', [self::SLUG]);
    }
};
