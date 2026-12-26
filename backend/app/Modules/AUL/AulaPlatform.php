<?php

namespace App\Modules\AUL;

use App\Core\Http\ApiProblem;
use App\Modules\AUL\Scorm\ContentDomain;
use App\Modules\AUL\Video\VideoProviders;
use App\Modules\SUS\Services\AccountsService;
use Illuminate\Support\Facades\DB;

/**
 * Ajustes del aula virtual que fija el Dueño en Panel › Proveedores y claves (M-AUL P-108, P-110, P-117, P-118 y P-126): dominio de los
 * paquetes, proveedor de video que se propone, tamaño máximo de un video y meses que se guardan los foros archivados y las declaraciones xAPI.
 * Se guardan en legal_parameters (fila global). Vacío = «por_definir»: la función queda apagada, sin un valor inventado.
 */
final class AulaPlatform
{
    public const UNSET = 'por_definir';

    public const KEYS = ['content_domain' => 'aul.scorm_content_domain', 'video_provider' => 'aul.video_provider_default',
        'video_max_mb' => 'aul.video_upload_max_mb', 'forum_months' => 'aul.forum_retention_months', 'xapi_months' => 'aul.xapi_statement_retention_months'];

    /** Los que son un texto con forma propia (también se revisan al cambiarlos en Catálogos globales). */
    public const TEXT_KEYS = ['aul.scorm_content_domain', 'aul.video_provider_default'];

    /** Valor global vigente; null si está por definir. */
    public static function get(string $key): ?string
    {
        $v = trim((string) DB::selectOne('select value from legal_parameters where key = ? and company_id is null and valid_from <= current_date
                and (valid_to is null or valid_to >= current_date) and deleted_at is null order by valid_from desc limit 1', [$key])?->value);

        return $v === '' || $v === self::UNSET ? null : $v;
    }

    /** Revisa y deja en su forma final el dominio o el proveedor. */
    public static function normalize(string $key, string $value): string
    {
        $value = strtolower(trim($value));
        if ($value === '' || $value === self::UNSET) {
            return self::UNSET;
        }
        if ($key === 'aul.video_provider_default') {
            if (! isset(VideoProviders::NAMES[$value])) {
                throw self::invalid('video_provider', 'Elige un proveedor de la lista.');
            }

            return $value;
        }
        $value = rtrim((string) preg_replace('#^https?://#', '', $value), '/');
        if (! preg_match('/^(?=.{4,120}$)([a-z0-9]([a-z0-9\-]{0,61}[a-z0-9])?\.)+[a-z]{2,}$/', $value)) {
            throw self::invalid('content_domain', 'Escribe solo el dominio, por ejemplo: paquetes-midominio.com');
        }
        if (in_array($value, ContentDomain::systemHosts(), true)) {
            throw self::invalid('content_domain', 'Ese es el dominio del sistema. Los paquetes necesitan otro, porque su contenido es de terceros.');
        }
        if (DB::connection('platform')->selectOne('select 1 as ok from white_label_settings where custom_domain = ? and deleted_at is null', [$value])) {
            throw self::invalid('content_domain', 'Ese dominio lo usa la marca de una consultora: elige otro.');
        }

        return $value;
    }

    /** Fija el valor global desde hoy; el anterior queda con su vigencia. Devuelve si cambió. */
    public static function set(string $key, string $value, string $actor): bool
    {
        $db = DB::connection('platform');
        $before = self::get($key) ?? self::UNSET;
        if ($before === $value) {
            return false;
        }
        $db->transaction(function () use ($db, $key, $value, $actor, $before) {
            $p = $db->selectOne('select * from legal_parameters where key = ? and company_id is null and deleted_at is null order by valid_from desc limit 1 for update', [$key]);
            $db->update('update legal_parameters set valid_to = current_date - 1, updated_by = ? where key = ? and company_id is null and deleted_at is null and valid_from < current_date and (valid_to is null or valid_to >= current_date)', [$actor, $key]);
            // Un cambio el mismo día corrige el valor de hoy.
            if ($db->update('update legal_parameters set value = ?, valid_to = null, updated_by = ? where key = ? and company_id is null and deleted_at is null and valid_from = current_date', [$value, $actor, $key]) === 0) {
                $db->insert("insert into legal_parameters (company_id, key, value, value_type, unit, description, source, valid_from, to_confirm, created_by) values (null, ?, ?, ?, ?, ?, 'panel', current_date, true, ?)",
                    [$key, $value, $p->value_type ?? 'text', $p->unit ?? null, $p->description ?? $key, $actor]);
            }
            app(AccountsService::class)->audit($actor, 'aula_platform_setting', 'legal_parameters', null, ['key' => $key, 'before' => $before, 'after' => $value]);
        });
        ContentDomain::forget();

        return true;
    }

    private static function invalid(string $field, string $msg): ApiProblem
    {
        return new ApiProblem(422, 'validation_failed', 'Revisa los datos', $msg, ['errors' => [$field => [$msg]]]);
    }
}
