<?php

namespace App\Modules\REC\Rules;

use App\Modules\AUL\Payments\Gateways;

/**
 * Venta de cursos (M-VTA); la imagen de la oferta la valida VtaOfferRules:
 *  - RN-VTA-04/05, pasarela desde la pestaña genérica: solo se activa una pasarela integrada y con sus llaves guardadas como
 *    referencia cifrada (eso se hace en «Pasarela de pagos», PUT /vta/gateway); el simulador solo en modo de pruebas.
 */
class VtaRules extends RecordRules
{
    public function prepare(string $op, array $res, array &$values, ?object $current, array &$extra): void
    {
        if ($res['table'] === 'payment_gateways') {
            $this->gateway($values, $current);
        }
    }

    private function gateway(array $values, ?object $current): void
    {
        $provider = $this->value($values, $current, 'provider');
        if ($provider === 'fake' && $this->value($values, $current, 'mode') !== 'test') {
            $this->fail('mode', 'El simulador solo funciona en modo de pruebas: no cobra dinero real.');
        }
        if (filter_var($this->value($values, $current, 'is_active'), FILTER_VALIDATE_BOOLEAN)) {
            if (! Gateways::integrated($provider)) {
                $this->fail('is_active', 'Esa pasarela aún no está integrada en EscudoSST: el pago en línea no se puede activar. Cobra con pago manual.');
            }
            if (! $current?->secrets_enc) {
                $this->fail('is_active', 'Configura y activa la pasarela desde «Pasarela de pagos», donde se guardan sus llaves de forma segura.');
            }
        }
    }
}
