<?php

// El límite de uso «throttle:N,minutos» cuenta por ruta: visitar otras páginas públicas no gasta los envíos del reporte por QR,
// y cambiar el código de la dirección no da intentos nuevos.

it('abrir otras páginas públicas no gasta el límite del reporte por QR', function () {
    for ($i = 0; $i < 12; $i++) {
        $this->getJson('/api/v1/public/brand-by-host?host=demo.test')->assertOk();
    }

    $this->getJson('/api/v1/public/report/'.HUAYLAS_ID.'/codigo-que-no-existe')->assertNotFound();
});

it('cada ruta mantiene su propio límite aunque cambie el código de la dirección', function () {
    for ($i = 0; $i < 10; $i++) {
        $this->getJson('/api/v1/public/report/'.HUAYLAS_ID."/codigo-{$i}")->assertNotFound();
    }

    $this->getJson('/api/v1/public/report/'.HUAYLAS_ID.'/codigo-nuevo')->assertStatus(429);
});
