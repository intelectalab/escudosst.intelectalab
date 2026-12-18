<?php

// docs/10 §2 y §3: llave propia de los campos (AES-256-GCM), lectura de lo cifrado antes con APP_KEY y rotación.

use App\Core\Support\FieldCipher;
use App\Core\Support\FieldReencrypt;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

function fcKey(): string
{
    return 'base64:'.base64_encode(random_bytes(32));
}

afterEach(function () {
    FieldCipher::reset();
});

it('cifra con la llave de campos en AES-256-GCM, no con la de sesiones', function () {
    config(['escudo.fields.key' => fcKey(), 'escudo.fields.previous_keys' => '']);
    $enc = FieldCipher::encrypt('70123456');

    expect(str_starts_with($enc, FieldCipher::PREFIX))->toBeTrue()
        ->and(json_decode(base64_decode($enc), true)['tag'] ?? '')->not->toBe('')   // GCM lleva etiqueta de autenticación
        ->and(FieldCipher::decrypt($enc))->toBe('70123456')
        ->and(fn () => Crypt::decryptString($enc))->toThrow(Exception::class);
});

it('sigue leyendo lo cifrado antes con APP_KEY y lo marca para re-cifrar', function () {
    $old = Crypt::encryptString('987654321');
    config(['escudo.fields.key' => fcKey(), 'escudo.fields.previous_keys' => '']);

    expect(FieldCipher::decrypt($old))->toBe('987654321')
        ->and(FieldCipher::isCurrent($old))->toBeFalse()
        ->and(FieldCipher::isCurrent(FieldCipher::encrypt('x')))->toBeTrue();
});

it('al rotar, lee con la llave anterior y el re-cifrado pasa los valores a la nueva', function () {
    $vieja = fcKey();
    config(['escudo.fields.key' => $vieja]);
    DB::select("select set_config('app.company_id', ?, false)", [ANDINAS_ID]);
    $dni = (string) random_int(10000000, 99999999);
    $w = DB::selectOne("insert into workers (company_id, document_number, document_number_hash, first_name, paternal_last_name, status, phone_e164)
                        values (?, ?, ?, 'Prueba', 'Cifrado', 'active', ?) returning id",
        [ANDINAS_ID, FieldCipher::encrypt($dni), hash('sha256', 'fc'.$dni), FieldCipher::encrypt('+51987654321')])->id;

    config(['escudo.fields.key' => fcKey(), 'escudo.fields.previous_keys' => $vieja]);
    $antes = DB::selectOne('select phone_e164 from workers where id = ?', [$w])->phone_e164;
    expect(FieldCipher::decrypt($antes))->toBe('+51987654321')->and(FieldCipher::isCurrent($antes))->toBeFalse();

    $r = app(FieldReencrypt::class)->column('workers', 'phone_e164', true);
    DB::select("select set_config('app.company_id', ?, false)", [ANDINAS_ID]);
    $despues = DB::selectOne('select phone_e164 from workers where id = ?', [$w])->phone_e164;

    expect($r['updated'])->toBeGreaterThanOrEqual(1)
        ->and(FieldCipher::isCurrent($despues))->toBeTrue()
        ->and(FieldCipher::decrypt($despues))->toBe('+51987654321');

    // Sin la llave anterior, lo re-cifrado se sigue leyendo.
    config(['escudo.fields.previous_keys' => '']);
    expect(FieldCipher::decrypt($despues))->toBe('+51987654321');
    DB::select("select set_config('app.company_id', '', false)");
});

it('rechaza una llave de campos que no tiene 32 bytes', function () {
    config(['escudo.fields.key' => 'base64:'.base64_encode('corta')]);
    expect(fn () => FieldCipher::encrypt('x'))->toThrow(RuntimeException::class);
});
