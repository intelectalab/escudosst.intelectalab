<?php

use App\Modules\AUL\Invoicing\ManualInvoiceProvider;
use App\Modules\AUL\Invoicing\NubefactInvoiceProvider;
use App\Modules\AUL\Payments\CulqiGateway;
use App\Modules\AUL\Payments\FakeGateway;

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
        // La pasarela de prueba aprueba cualquier pago: nunca en producción.
        'fake' => env('APP_ENV') !== 'production' ? FakeGateway::class : null,
        'culqi' => env('VTA_CULQI_ENABLED', false) ? CulqiGateway::class : null,
    ]),

    // código del proveedor => clase que implementa App\Modules\AUL\Invoicing\ElectronicInvoiceProvider
    'einvoice_drivers' => array_filter([
        'manual' => ManualInvoiceProvider::class,
        'nubefact' => env('VTA_NUBEFACT_ENABLED', false) ? NubefactInvoiceProvider::class : null,
    ]),
];
