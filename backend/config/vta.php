<?php

/*
| Venta de cursos (M-VTA): implementaciones registradas de los contratos de pasarela y de comprobantes.
| La pasarela y el proveedor de comprobantes (OSE) están por definir (M-VTA §14, docs/13 DA-24 y DA-25): mientras no se
| integre uno, solo está el simulador «fake» (modo de pruebas, no cobra dinero real); el cobro real sigue con el pago
| manual y los comprobantes se emiten con la implementación manual (se emiten fuera del sistema y se cargan aquí).
*/
return [
    // proveedor de payment_gateways (culqi, niubiz, izipay, mercadopago, fake) => clase que implementa App\Modules\AUL\Payments\PaymentGateway
    'payment_drivers' => [
        'fake' => App\Modules\AUL\Payments\FakeGateway::class,
    ],

    // código del proveedor => clase que implementa App\Modules\AUL\Invoicing\ElectronicInvoiceProvider
    'einvoice_drivers' => [
        'manual' => App\Modules\AUL\Invoicing\ManualInvoiceProvider::class,
    ],
];
