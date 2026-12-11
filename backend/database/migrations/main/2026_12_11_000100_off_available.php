<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * La app móvil offline (OFF) ya funciona completa (incluida la observación de conducta sin señal, OBS-03): vuelve a estar
 * disponible para la venta, como dice docs/03 §6 («En V1: Sí»). La migración del 10/11 la había dejado «Próximamente».
 * Las respuestas del sitio que decían «Próximamente» se actualizan solo si siguen con el texto original (no se pisa lo que
 * el equipo editó en Panel › Sitio web). Esas tablas tienen RLS solo para el rol de la plataforma: se escriben por esa conexión.
 * Se corre con el rol dueño: php artisan migrate --database=pgsql_owner
 */
return new class extends Migration
{
    private const TEXTS = [
        ['site_faqs', 'question', '¿Qué complementos hay?',
            'Puedes agregar a tu plan: Asistente IA, Paquetes sectoriales, Sistema integrado ISO, Medio ambiente (SSOMA), Gestión del cambio y Homologación de proveedores. La app móvil sin conexión aparece como «Próximamente»: todavía no se vende. Los detalles están en la página de complementos.',
            'Puedes agregar a tu plan: App móvil sin conexión, Asistente IA, Paquetes sectoriales, Sistema integrado ISO, Medio ambiente (SSOMA), Gestión del cambio y Homologación de proveedores. Los detalles están en la página de complementos.'],
        ['site_faqs', 'question', '¿Funciona sin internet?',
            'Todavía no. La app móvil sin conexión es un complemento que aparece como «Próximamente» y aún no se vende. Hoy EscudoSST se usa desde el navegador de la computadora o del celular, con internet.',
            self::OFFLINE],
        ['chatbot_intents', 'name', 'App sin conexión',
            'La app móvil sin conexión es un complemento que aparece como «Próximamente»: todavía no se vende ni se activa en las cuentas. Hoy EscudoSST se usa desde el navegador de la computadora o del celular, con internet.',
            self::OFFLINE],
    ];

    private const OFFLINE = 'Sí, con el complemento App móvil sin conexión. En zonas sin señal puedes registrar inspecciones, ATS, charlas de 5 minutos, reportes de actos y condiciones, entregas de EPP, asistencias a capacitaciones y simulacros, eventos, observaciones de conducta y el PETAR en campo. Lo registrado se guarda cifrado en el equipo y se envía solo al volver la señal. Los datos médicos nunca se guardan en el equipo.';

    public function up(): void
    {
        DB::update("update addons set available_in_v1 = true where code = 'OFF'");
        foreach (self::TEXTS as [$table, $key, $value, $old, $new]) {
            DB::connection('platform')->update("update {$table} set answer = ?, updated_at = now() where {$key} = ? and answer = ? and deleted_at is null", [$new, $value, $old]);
        }
    }

    public function down(): void
    {
        DB::update("update addons set available_in_v1 = false where code = 'OFF'");
        foreach (self::TEXTS as [$table, $key, $value, $old, $new]) {
            DB::connection('platform')->update("update {$table} set answer = ?, updated_at = now() where {$key} = ? and answer = ? and deleted_at is null", [$old, $value, $new]);
        }
    }
};
