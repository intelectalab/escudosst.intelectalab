<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** Autoayuda del Aula virtual: foros, videos propios y paquetes SCORM. El equipo la sigue editando en Panel › Sitio web › Centro de ayuda. */
return new class extends Migration
{
    private const SLUG = 'foros-videos-y-paquetes-del-aula-virtual';

    public function up(): void
    {
        // help_* tienen RLS solo para el rol de la plataforma: se escribe con esa conexión.
        $db = DB::connection('platform');
        $cat = $db->selectOne("select id from help_categories where slug = 'uso-de-los-modulos'")?->id;
        if (! $cat || $db->selectOne('select 1 as ok from help_articles where slug = ?', [self::SLUG])) {
            return;
        }
        $db->insert("insert into help_articles (category_id, title, slug, body, screen_code, status, published_at, sort_order) values (?, 'Foros, videos y paquetes del Aula virtual', ?, ?, 'SCR-AUL-01', 'published', now(), 36)",
            [$cat, self::SLUG, <<<'TXT'
En el Aula virtual puedes conversar con los participantes, subir tus propios videos y usar cursos hechos con otra herramienta.

## Foros

- Abre un curso y entra a la pestaña «Foros». Con «Nuevo foro» creas uno; con «Configurar» eliges la moderación y el plazo para responder.
- El participante escribe desde «Mis foros». El capacitador ve en «Mis cursos» las consultas sin responder.

## Videos propios

- Tu empresa necesita una cuenta en un proveedor de video: Vimeo, Bunny Stream, Cloudflare Stream, Mux o un almacenamiento propio.
- En Aula virtual › Videos presiona «Conectar una cuenta», pega los datos que te da el proveedor y luego «Probar conexión».
- Con «Subir video» el archivo va directo a tu proveedor. Cuando diga «Listo», agrégalo a un curso: Contenido › «Modo edición» › «Agregar elemento» › Video.
- Si no tienes cuenta, puedes seguir pegando un enlace de Vimeo en la lección.

## Paquetes SCORM

- Un paquete es un archivo .zip con un curso hecho en otra herramienta (por ejemplo Articulate, iSpring o Captivate).
- Súbelo en Aula virtual › Paquetes SCORM. Si tiene un error, ahí mismo se explica.
- Con «Probar» lo ves como participante, sin guardar nada. Con «Seguimiento» ves el avance y la nota de cada persona.
- Si no aparece «Probar», EscudoSST aún no tiene configurado el dominio donde se abren los paquetes: el curso que use uno se queda en borrador.

## Para completar una lección

Un video se completa al verlo casi entero; adelantarlo no suma. Las horas salen del tiempo que mide el aula, no del que declara un paquete.
TXT]);
        Cache::forget('chatbot:index');
    }

    public function down(): void
    {
        DB::connection('platform')->delete('delete from help_articles where slug = ?', [self::SLUG]);
    }
};
