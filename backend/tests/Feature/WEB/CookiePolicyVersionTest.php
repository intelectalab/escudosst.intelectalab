<?php

use App\Core\Support\LegalParams;
use Illuminate\Support\Str;

// RN-WEB-19: el sitio conoce la versión vigente de la Política de cookies (y la vigencia del consentimiento) para volver
// a pedirlo cuando cambia; el consentimiento guardado responde con la versión aceptada.

it('informa la versión vigente de la política de cookies y la que quedó aceptada', function () {
    $p = $this->getJson('/api/v1/public/cookie-consent/policy')->assertOk()->json('data');
    expect($p['policy_version'])->toBeString()->not->toBe('')
        ->and(array_key_exists('validity_months', $p))->toBeTrue();
    // Mientras el parámetro no esté definido (por_definir), el consentimiento no vence por tiempo.
    if (LegalParams::text('web.cookie_consent_validity', '') === 'por_definir') {
        expect($p['validity_months'])->toBeNull();
    }

    $saved = $this->postJson('/api/v1/public/cookie-consent', [
        'visitor_id' => (string) Str::uuid(), 'action' => 'reject_all', 'categories' => [],
    ])->assertCreated()->json('data');
    expect($saved['policy_version'])->toBe($p['policy_version']);
});
