<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** Norma y autoayuda de la ficha de accidentes para el MTPE. El artículo se edita en Panel › Sitio web › Centro de ayuda. */
return new class extends Migration
{
    private const SLUG = 'ficha-de-accidentes-para-el-ministerio';

    public function up(): void
    {
        $db = DB::connection('platform');
        $db->insert("insert into legal_norms (norm_type, number, title, issuing_entity, published_on, scope, status)
                     select 'supreme_decree', '006-2022-TR', 'Modifica el Reglamento de la Ley 29783 y aprueba los formularios de notificación de accidentes de trabajo, incidentes peligrosos y enfermedades ocupacionales', 'MTPE', date '2022-04-28', 'general', 'current'
                      where not exists (select 1 from legal_norms where company_id is null and number = '006-2022-TR')");
        $cat = $db->selectOne("select id from help_categories where slug = 'uso-de-los-modulos'")?->id;
        if (! $cat || $db->selectOne('select 1 as ok from help_articles where slug = ?', [self::SLUG])) {
            return;
        }
        $db->insert("insert into help_articles (category_id, title, slug, body, screen_code, status, published_at, sort_order) values (?, 'Ficha de accidentes para el Ministerio de Trabajo', ?, ?, 'SCR-ACC-07', 'published', now(), 51)",
            [$cat, self::SLUG, <<<'TXT'
La ficha junta los datos del evento en el mismo orden del formulario del Ministerio de Trabajo, para que los copies en su sistema (SAT) sin buscarlos.

## Cómo se abre

- En Accidentes, incidentes y enfermedades abre el evento y pulsa «Ficha para el Ministerio».
- Sale para accidente mortal, incidente peligroso, accidente leve o incapacitante y enfermedad ocupacional. Un incidente común no se notifica.
- Si hay varias personas accidentadas, elige una arriba: cada persona lleva su ficha.

## Cómo se llena

- Los datos de la empresa, la sede, el evento y la persona ya vienen puestos. Si uno está mal, usa el enlace «Se corrige en».
- «Propuesto por el sistema» es un dato que debes revisar. Puedes cambiarlo.
- Arriba está la lista de lo que falta. Pulsa un dato para ir a llenarlo y al final pulsa «Guardar ficha».
- Lo que respondes de la empresa se propone en la siguiente ficha.

## Si el Ministerio cambia el formulario

- El equipo de EscudoSST publica la versión nueva y las fichas sin notificar la usan desde su fecha.
- Una ficha ya notificada conserva la versión con la que se notificó.

## Para notificar

- Pulsa «Copiar» junto a cada dato y pégalo en el SAT, o abre «Ver PDF».
- La ficha no se envía sola. Después de notificar pulsa «Registrar notificación» y pon la fecha, la hora y el número, o adjunta la constancia. Con eso el plazo deja de correr.

## La parte médica

- El accidente no mortal y la enfermedad ocupacional los presenta el centro médico. Entrégale la ficha con tus datos.
- El diagnóstico y los datos del médico salen en blanco: el sistema no los guarda.
TXT]);
        Cache::forget('chatbot:index');
    }

    public function down(): void
    {
        DB::connection('platform')->delete('delete from help_articles where slug = ?', [self::SLUG]);
    }
};
