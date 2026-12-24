<?php

// Prueba rápida después del despliegue (deploy/escudo.sh smoke): todo bien sale con 0 y una llave faltante con 1.

it('la prueba rápida pasa con las bases, Redis, archivos y llaves en orden', function () {
    config(['escudo.fields.key' => 'k', 'escudo.medical.field_key' => 'base64:'.base64_encode(random_bytes(32)), 'escudo.backups.key' => 'k', 'escudo.backups.medical_key' => 'k']);

    $this->artisan('escudo:smoke')
        ->expectsOutputToContain('OK     Base médica separada')
        ->expectsOutputToContain('OK     Migraciones de la base principal al día')
        ->expectsOutputToContain('Prueba rápida: todo bien.')
        ->assertSuccessful();
});

it('la prueba rápida falla y dice qué llave falta', function () {
    config(['escudo.fields.key' => 'k', 'escudo.medical.field_key' => null, 'escudo.backups.key' => 'k', 'escudo.backups.medical_key' => 'k']);

    $this->artisan('escudo:smoke')
        ->expectsOutputToContain('faltan: MEDICAL_FIELD_KEY')
        ->assertFailed();
});
