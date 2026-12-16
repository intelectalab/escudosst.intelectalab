<?php

// RN-OFF-06: la foto guardada sin conexión se sube por partes y, si se corta la señal, se retoma desde lo que llegó.

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
    $this->h = authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);
});

function ruPng(): string
{
    $im = imagecreatetruecolor(40, 30);
    imagefill($im, 0, 0, imagecolorallocate($im, 200, 40, 40));
    ob_start();
    imagepng($im);

    return (string) ob_get_clean();
}

it('sube una foto por partes, retoma tras un corte y la guarda como cualquier archivo', function () {
    $png = ruPng();
    $half = intdiv(strlen($png), 2);
    $id = $this->postJson('/api/v1/files/uploads', ['name' => 'foto.png', 'type' => 'image/png', 'size' => strlen($png), 'module' => 'INC'], $this->h)
        ->assertCreated()->assertJsonPath('data.received', 0)->json('data.id');

    $put = fn (int $offset, string $bytes) => $this->call('PUT', "/api/v1/files/uploads/{$id}?offset={$offset}", [], [], [],
        $this->transformHeadersToServerVars($this->h + ['Content-Type' => 'application/octet-stream']), $bytes);
    $put(0, substr($png, 0, $half))->assertOk()->assertJsonPath('data.received', $half);
    // Se cortó la señal: la app pregunta cuánto llegó y no reenvía lo ya recibido.
    $this->getJson("/api/v1/files/uploads/{$id}", $this->h)->assertOk()->assertJsonPath('data.received', $half);
    $put(0, substr($png, 0, $half))->assertStatus(409)->assertJsonPath('received', $half);
    $this->postJson("/api/v1/files/uploads/{$id}/complete", [], $this->h)->assertStatus(409);
    $put($half, substr($png, $half))->assertOk()->assertJsonPath('data.received', strlen($png));

    $f = $this->postJson("/api/v1/files/uploads/{$id}/complete", [], $this->h)->assertCreated()->json('data');
    expect($f['mime_type'])->toBe('image/png')->and($f['original_name'])->toBe('foto.png');
    $this->get("/api/v1/files/{$f['id']}", $this->h)->assertOk();
    $this->getJson("/api/v1/files/uploads/{$id}", $this->h)->assertNotFound();
});

it('rechaza un archivo más grande que el máximo y una subida de otro usuario', function () {
    $this->postJson('/api/v1/files/uploads', ['name' => 'x.png', 'type' => 'image/png', 'size' => 500 * 1024 * 1024], $this->h)->assertStatus(422);
    $id = $this->postJson('/api/v1/files/uploads', ['name' => 'x.png', 'type' => 'image/png', 'size' => 10], $this->h)->assertCreated()->json('data.id');
    $this->getJson("/api/v1/files/uploads/{$id}", authHeaders(tokenFor(ADMIN_EMAIL), HUAYLAS_ID))->assertNotFound();
});
