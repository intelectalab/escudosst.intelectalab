<?php

// El buscador de las listas («Buscar por código, nombre o texto…») encuentra los registros por el nombre de su trabajador.

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
});

it('busca por el nombre del trabajador en las listas que lo muestran', function () {
    $h = authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);
    $last = 'Buscable'.substr(uniqid(), -6);
    $worker = $this->postJson('/api/v1/records/TRB/workers', ['document_number' => '9'.random_int(1000000, 9999999), 'first_name' => 'Persona', 'paternal_last_name' => $last], $h)
        ->assertCreated()->json('data.id');
    $action = $this->postJson('/api/v1/records/ACR/corrective_actions', ['source_type' => 'other', 'action_type' => 'corrective', 'title' => 'Señalizar la ruta', 'description' => 'Prueba',
        'due_on' => now()->addDays(5)->toDateString(), 'priority' => 'medium', 'responsible_worker_id' => $worker], $h)->assertCreated()->json('data.id');

    $this->getJson('/api/v1/records/ACR/corrective_actions?q='.$last, $h)->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $action);
    $this->getJson('/api/v1/records/ACR/corrective_actions?q='.$last.'x', $h)->assertOk()->assertJsonPath('meta.total', 0);
});
