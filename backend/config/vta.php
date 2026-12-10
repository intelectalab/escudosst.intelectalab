<?php

/*
| Venta de cursos (M-VTA): implementaciones registradas de los contratos de pasarela y de comprobantes.
| La pasarela y el proveedor de comprobantes (OSE) están por definir (M-VTA §14, docs/13 DA-24 y DA-25). Ya están hechos
| los conectores de Culqi y de Nubefact, pero apagados: se habilitan con VTA_CULQI_ENABLED=1 y VTA_NUBEFACT_ENABLED=1 en el
| servidor después de probarlos. Mientras tanto el cobro real sigue con el pago manual y los comprobantes se emiten a mano
| (se emiten fuera del sistema y se cargan aquí); las empresas ya pueden guardar sus llaves y su cuenta.
*/
return [
    // proveedor de payment_gateways (culqi, niubiz, izipay, mercadopago, fake) => clase que implementa App\Modules\AUL\Payments\PaymentGateway
    'payment_drivers' => array_filter([
        'fake' => App\Modules\AUL\Payments\FakeGateway::class,
        'culqi' => env('VTA_CULQI_ENABLED', false) ? App\Modules\AUL\Payments\CulqiGateway::class : null,
    ]),

    // código del proveedor => clase que implementa App\Modules\AUL\Invoicing\ElectronicInvoiceProvider
    'einvoice_drivers' => array_filter([
        'manual' => App\Modules\AUL\Invoicing\ManualInvoiceProvider::class,
        'nubefact' => env('VTA_NUBEFACT_ENABLED', false) ? App\Modules\AUL\Invoicing\NubefactInvoiceProvider::class : null,
    ]),
];
