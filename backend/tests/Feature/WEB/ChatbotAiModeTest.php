<?php

// Chatbot en modo IA (RN-WEB-76, criterios 58 y 59): responde solo con preguntas frecuentes y artículos de ayuda
// publicados y cita la fuente; si no está publicado no inventa y ofrece contacto o demo; al proveedor no le llegan
// correos ni teléfonos. Sin el Asistente IA encendido no se puede elegir el modo IA. Nada sale a internet (fake).

use App\Modules\IAA\AiProvider;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
    Mail::fake();
    Cache::flush();
    DB::connection('platform')->beginTransaction();
    $this->sent = [];
    $this->h = authHeaders(tokenFor(ADMIN_EMAIL));
    $this->base = ['enabled' => true, 'greeting' => 'Hola, ¿en qué te ayudo?', 'handoff_whatsapp' => true, 'ask_lead_after_messages' => 5];
    DB::connection('platform')->table('site_faqs')->insert(['question' => '¿Puedo exportar los reportes a Excel?', 'answer' => 'Sí, los reportes se descargan en Excel desde cada módulo.', 'status' => 'published', 'sort_order' => 1]);
});

afterEach(function () {
    AiProvider::fake(null);
    DB::connection('pgsql')->rollBack(0);
    DB::connection('platform')->rollBack(0);
});

function aiChat(string $body): array
{
    $secret = bin2hex(random_bytes(32));
    $conv = test()->postJson('/api/v1/public/chatbot/start', ['session' => $secret, 'path' => '/'])->assertCreated()->json('data.conversation_id');

    return [test()->postJson('/api/v1/public/chatbot/message', ['conversation_id' => $conv, 'session' => $secret, 'body' => $body])->assertOk()->json('data'), $conv];
}

it('sin el Asistente IA encendido no deja elegir el modo IA', function () {
    $this->patchJson('/api/v1/internal/site/chatbot/settings', $this->base + ['mode' => 'ai'], $this->h)->assertStatus(422)->assertJsonValidationErrors('mode');
    $this->patchJson('/api/v1/internal/site/chatbot/settings', $this->base, $this->h)->assertNoContent();
    expect($this->getJson('/api/v1/public/chatbot')->json('data.mode'))->toBe('guided');
});

it('responde con la fuente publicada y al proveedor no le llegan correo ni teléfono (criterio 59)', function () {
    AiProvider::fake(function (string $code, string $prompt) {
        $this->sent[] = $prompt;

        return ['found' => true, 'answer' => 'Sí, puedes descargar los reportes en Excel.', 'source' => 1];
    });
    $this->patchJson('/api/v1/internal/site/chatbot/settings', $this->base + ['mode' => 'ai'], $this->h)->assertNoContent();
    expect($this->getJson('/api/v1/public/chatbot')->json('data.mode'))->toBe('ai');

    [$r, $conv] = aiChat('Soy ana.perez@correo.pe, cel 987 654 321: ¿se puede exportar a Excel?');
    expect($r['reply'])->toBe('Sí, puedes descargar los reportes en Excel.')
        ->and($r['card']['label'])->toContain('Pregunta frecuente')
        ->and($this->sent)->toHaveCount(1)
        ->and($this->sent[0])->not->toContain('ana.perez@correo.pe')->not->toContain('987 654 321')->toContain('Excel');
    expect((bool) DB::connection('platform')->selectOne("select used_ai from chatbot_messages where conversation_id = ? and sender = 'bot'", [$conv])->used_ai)->toBeTrue();
});

it('si lo publicado no responde, no inventa y ofrece contacto o demo (criterio 58)', function () {
    AiProvider::fake(fn () => ['found' => false, 'answer' => '', 'source' => 0]);
    $this->patchJson('/api/v1/internal/site/chatbot/settings', $this->base + ['mode' => 'ai'], $this->h)->assertNoContent();

    [$r] = aiChat('¿Puedo exportar a Excel con descuento especial?');
    expect($r['result'])->toBe('no_match')->and($r['reply'])->toContain('demo')->and($r['ask_lead'])->toBeTrue();

    // Sin ninguna fuente parecida ni siquiera se llama al proveedor.
    AiProvider::fake(fn () => throw new RuntimeException('no debía llamarse'));
    [$r] = aiChat('receta de ceviche');
    expect($r['result'])->toBe('no_match');
});
