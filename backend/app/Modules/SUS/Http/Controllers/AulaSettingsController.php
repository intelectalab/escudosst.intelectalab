<?php

namespace App\Modules\SUS\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\AUL\AulaPlatform;
use App\Modules\AUL\Scorm\ContentDomain;
use App\Modules\AUL\Video\VideoProviders;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Panel › Proveedores y claves › Aula virtual: dominio de los paquetes SCORM, proveedor de video, tamaño máximo y meses de los foros.
 *  GET  /internal/aula
 *  PUT  /internal/aula          {content_domain, video_provider, video_max_mb, forum_months, xapi_months} (vacío = apagado)
 *  POST /internal/aula/check    comprueba desde internet que el dominio llega a este servidor
 */
class AulaSettingsController extends Controller
{
    public function show(): JsonResponse
    {
        $v = array_map(fn ($k) => AulaPlatform::get($k), AulaPlatform::KEYS);

        return response()->json(['data' => [
            'content_domain' => $v['content_domain'], 'video_provider' => $v['video_provider'],
            'video_max_mb' => is_numeric($v['video_max_mb']) ? (int) $v['video_max_mb'] : null,
            'forum_months' => is_numeric($v['forum_months']) ? (int) $v['forum_months'] : null,
            'xapi_months' => is_numeric($v['xapi_months']) ? (int) $v['xapi_months'] : null,
            'providers' => VideoProviders::NAMES, 'check' => ContentDomain::lastCheck(),
            'app_host' => ContentDomain::systemHosts()[0] ?? null,
        ]]);
    }

    public function update(Request $request): JsonResponse
    {
        $d = $request->validate([
            'content_domain' => ['present', 'nullable', 'string', 'max:160'],
            'video_provider' => ['present', 'nullable', 'string', 'max:40'],
            'video_max_mb' => ['present', 'nullable', 'integer', 'between:1,20480'],
            'forum_months' => ['present', 'nullable', 'integer', 'between:1,240'],
            'xapi_months' => ['present', 'nullable', 'integer', 'between:1,240'],
        ], ['video_max_mb.between' => 'Escribe un número entre 1 y 20480 MB.', 'forum_months.between' => 'Escribe un número entre 1 y 240 meses.',
            'video_max_mb.integer' => 'Escribe un número entero.', 'forum_months.integer' => 'Escribe un número entero.',
            'xapi_months.between' => 'Escribe un número entre 1 y 240 meses.', 'xapi_months.integer' => 'Escribe un número entero.']);
        $values = [];
        foreach (AulaPlatform::KEYS as $field => $key) {
            $raw = trim((string) ($d[$field] ?? ''));
            $values[$key] = in_array($key, AulaPlatform::TEXT_KEYS, true) ? AulaPlatform::normalize($key, $raw) : ($raw === '' ? AulaPlatform::UNSET : $raw);
        }
        foreach ($values as $key => $value) {
            AulaPlatform::set($key, $value, (string) $request->user()->id);
        }

        return $this->show();
    }

    public function check(): JsonResponse
    {
        return response()->json(['data' => ContentDomain::check()]);
    }
}
