<?php

// Editor tipo Word (components/ui/RichTextEditor.tsx) y su limpieza en el servidor (App\Core\Support\RichText):
// el HTML peligroso se quita al guardar y al mostrar, y los textos simples de antes siguen viéndose bien.
// También: enlaces nuevos del menú de la cabecera (Sectores, Consultoras, Recursos) por defecto.

use App\Core\Support\RichText;
use App\Modules\WEB\Mail\NewsletterIssueMail;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
    DB::connection('platform')->beginTransaction();
});

afterEach(function () {
    DB::connection('pgsql')->rollBack(0);
    DB::connection('platform')->rollBack(0);
});

const RT_DANGER = '<h2 style="position:fixed;inset:0">Título</h2><p class="ql-align-center fixed inset-0" onclick="robar()">Hola <strong>equipo</strong>'
    .'<script>alert(1)</script> <u>sub</u> <em>cur</em></p><a href="javascript:alert(1)">malo</a> <a href="https://www.gob.pe" target="_top">bueno</a>'
    .'<img src="https://ejemplo.pe/a.png" onerror="robar()"><img src="data:image/png;base64,AAAA"><iframe src="https://x.pe"></iframe>'
    .'<ul><li>uno</li></ul><svg onload="robar()"><circle/></svg><style>body{display:none}</style>';

it('quita scripts, eventos, estilos, marcos y enlaces javascript: y deja el formato del editor', function () {
    $c = RichText::clean(RT_DANGER);
    expect($c)->not->toContain('<script')->not->toContain('alert(')->not->toContain('onclick')->not->toContain('onerror')
        ->not->toContain('javascript:')->not->toContain('<iframe')->not->toContain('<svg')->not->toContain('<style')
        ->not->toContain('style=')->not->toContain('data:image')->not->toContain('fixed')->not->toContain('_top')
        ->toContain('<h2>Título</h2>')->toContain('<p class="ql-align-center">')->toContain('<strong>equipo</strong>')
        ->toContain('<u>sub</u>')->toContain('<em>cur</em>')->toContain('<ul><li>uno</li></ul>')
        ->toContain('href="https://www.gob.pe"')->toContain('rel="noopener noreferrer nofollow"')
        ->toContain('src="https://ejemplo.pe/a.png"');
});

it('convierte el texto simple de antes a párrafos, títulos y listas escapados', function () {
    $old = "## Antes de empezar\n\nNecesitas ser administrador & tener <permiso>.\nSegunda línea.\n\n- Entra a Usuarios\n- Pulsa «Invitar»\n\n> Ojo con los plazos";
    expect(RichText::isHtml($old))->toBeFalse()
        ->and(RichText::clean($old))->toBe('<h2>Antes de empezar</h2><p>Necesitas ser administrador &amp; tener &lt;permiso&gt;.<br />Segunda línea.</p>'
            .'<ul><li>Entra a Usuarios</li><li>Pulsa «Invitar»</li></ul><blockquote>Ojo con los plazos</blockquote>')
        ->and(RichText::forDisplay($old))->toBe($old)   // en pantalla lo arma el renderizador de siempre
        ->and(RichText::toText('<h2>T</h2><ul><li>a</li><li>b</li></ul><p>x &amp; y</p>'))->toBe("T\n- a\n- b\nx & y")
        ->and(RichText::excerpt('<p>Uno <strong>dos</strong> tres</p>', 200))->toBe('Uno dos tres');
});

it('el artículo de ayuda escrito con el editor se guarda y se publica limpio; el de texto simple sigue igual', function () {
    $h = authHeaders(tokenFor(ADMIN_EMAIL));
    $cat = $this->postJson('/api/v1/internal/site/help/categories', ['name' => 'Editor', 'icon' => 'play', 'status' => 'active'], $h)->assertCreated()->json('data.id');
    $rich = $this->postJson('/api/v1/internal/site/help/articles', ['category_id' => $cat, 'title' => 'Artículo con formato', 'body' => RT_DANGER.'<p>Texto suficiente para el mínimo.</p>'], $h)
        ->assertCreated()->json('data.id');
    $plain = $this->postJson('/api/v1/internal/site/help/articles', ['category_id' => $cat, 'title' => 'Artículo de texto simple', 'body' => "## Pasos\n\n- Entra a Usuarios\n- Pulsa «Invitar»"], $h)
        ->assertCreated()->json('data.id');
    // El mínimo se cuenta en texto visible: etiquetas vacías no bastan.
    $this->postJson('/api/v1/internal/site/help/articles', ['category_id' => $cat, 'title' => 'Artículo vacío', 'body' => '<p><strong> </strong></p><p><br></p>'], $h)
        ->assertStatus(422)->assertJsonValidationErrors('body');

    $saved = DB::connection('platform')->selectOne('select body from help_articles where id = ?', [$rich])->body;
    expect($saved)->not->toContain('<script')->not->toContain('onclick')->not->toContain('javascript:')->toContain('<strong>equipo</strong>');
    expect(DB::connection('platform')->selectOne('select body from help_articles where id = ?', [$plain])->body)->toBe("## Pasos\n\n- Entra a Usuarios\n- Pulsa «Invitar»");

    // Aunque alguien deje HTML peligroso directo en la base, el sitio lo entrega limpio.
    DB::connection('platform')->update('update help_articles set body = ? where id = ?', [RT_DANGER, $rich]);
    foreach ([$rich, $plain] as $id) {
        $this->postJson("/api/v1/internal/site/help/articles/{$id}/publish", [], $h)->assertNoContent();
    }
    $pub = $this->getJson('/api/v1/public/help/articles/articulo-con-formato')->assertOk()->json('data.body');
    expect($pub)->not->toContain('<script')->not->toContain('onclick')->not->toContain('javascript:')->toContain('<h2>Título</h2>');
    expect($this->getJson('/api/v1/public/help/articles/articulo-de-texto-simple')->json('data.body'))->toBe("## Pasos\n\n- Entra a Usuarios\n- Pulsa «Invitar»");
    $list = collect($this->getJson('/api/v1/public/help/articles?categoria=editor')->json('data'));
    expect($list->firstWhere('slug', 'articulo-con-formato')['excerpt'])->not->toContain('<');
});

it('el boletín con formato sale en el correo con estilos en línea y sin nada peligroso; el de antes, por bloques', function () {
    $b = NewsletterIssueMail::blocks(RT_DANGER);
    expect($b)->toHaveCount(1)->and($b[0]['t'])->toBe('html')
        ->and($b[0]['html'])->not->toContain('<script')->not->toContain('onclick')->not->toContain('javascript:')
        ->toContain('<h2 style="margin:22px 0 8px;font-size:17px;color:#0d3b6e;">Título</h2>')
        ->toContain('text-align:center;')
        ->and($b[0]['text'])->not->toContain('<');
    expect(NewsletterIssueMail::blocks("## Qué cambió\n\n- Punto 1\n- Punto 2"))->toBe([['t' => 'h', 'text' => 'Qué cambió'], ['t' => 'ul', 'items' => ['Punto 1', 'Punto 2']]]);
});

it('la novedad del producto con formato se guarda limpia y su resumen es texto plano', function () {
    $h = authHeaders(tokenFor(ADMIN_EMAIL));
    $id = $this->postJson('/api/v1/internal/site/product-updates', ['title' => 'Nueva barra de formato', 'body' => RT_DANGER.'<p>Ahora puedes escribir con formato.</p>', 'category' => 'new'], $h)
        ->assertCreated()->json('data.id');
    $saved = DB::connection('platform')->selectOne('select body from product_updates where id = ?', [$id])->body;
    expect($saved)->not->toContain('<script')->not->toContain('javascript:')->toContain('<strong>equipo</strong>');
});

it('las columnas *_html de los registros (documentos, políticas, RISST…) se guardan limpias', function () {
    $h = authHeaders(tokenFor(PROFESIONAL_EMAIL), ANDINAS_ID);
    DB::select("select set_config('app.company_id', ?, false)", [ANDINAS_ID]);
    $cat = DB::selectOne('select id from document_categories where company_id is null limit 1')->id;
    $doc = $this->postJson('/api/v1/records/DOC/documents', ['category_id' => $cat, 'code' => 'RT-01', 'title' => 'Documento con formato'], $h)->assertCreated()->json('data.id');
    $v = $this->postJson('/api/v1/records/DOC/document_versions', ['document_id' => $doc, 'content_html' => RT_DANGER, 'change_summary' => 'Primera emisión'], $h)
        ->assertCreated()->json('data.id');
    $html = $this->getJson("/api/v1/records/DOC/document_versions/{$v}", $h)->assertOk()->json('data.content_html');
    expect($html)->not->toContain('<script')->not->toContain('onclick')->not->toContain('javascript:')->not->toContain('<iframe')
        ->toContain('<strong>equipo</strong>')->toContain('<ul><li>uno</li></ul>');
});

it('el menú por defecto enlaza Sectores y Recursos, y «Consultoras» solo cuando su página está publicada', function () {
    $db = DB::connection('platform');
    $db->update("update site_menus set deleted_at = now() where location = 'header' and deleted_at is null");
    $db->update("update site_pages set status = 'draft' where slug = 'consultoras'");
    $site = $this->getJson('/api/v1/public/site')->assertOk()->json('data');
    expect(collect($site['menu'])->pluck('label')->all())->toBe(['Cómo funciona', 'Planes', 'Sectores', 'Recursos', 'Contacto'])
        ->and($site['optional']['consultancies'])->toBeFalse();   // sin publicar: ni en el menú ni en el pie

    $h = authHeaders(tokenFor(ADMIN_EMAIL));
    $page = collect($this->getJson('/api/v1/internal/site/pages', $h)->json('data'))->firstWhere('slug', 'consultoras');
    $this->postJson("/api/v1/internal/site/pages/{$page['id']}/publish", [], $h)->assertNoContent();
    $site = $this->getJson('/api/v1/public/site')->assertOk()->json('data');
    expect(collect($site['menu'])->pluck('label')->all())->toBe(['Cómo funciona', 'Planes', 'Sectores', 'Consultoras', 'Recursos', 'Contacto'])
        ->and($site['optional']['consultancies'])->toBeTrue();
    $pages = collect($this->getJson('/api/v1/internal/site/menu', $h)->assertOk()->json('pages'))->pluck('url');
    expect($pages)->toContain('/consultoras')->toContain('/integraciones')->toContain('/novedades')->toContain('/webinars');
});
