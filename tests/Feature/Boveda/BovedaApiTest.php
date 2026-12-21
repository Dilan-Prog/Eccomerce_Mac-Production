<?php

namespace Tests\Feature\Boveda;

use App\Models\MarketingApiToken;
use App\Models\BovedaEnlace;
use App\Models\BovedaNota;
use App\Models\BovedaPagina;
use App\Models\BovedaPropuesta;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use Tests\Support\CreatesBovedaTables;
use Tests\TestCase;

/**
 * API privada /api/boveda/* para n8n. Ver docs/boveda/01-diseno.md §5 y §6.
 * SQLite en memoria (sin RefreshDatabase): la búsqueda por texto usa el camino LIKE.
 * Las peticiones van SIN `Accept: application/json` salvo que se diga lo contrario: n8n no siempre lo manda.
 */
class BovedaApiTest extends TestCase
{
    use CreatesBovedaTables;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepareBovedaTables();
        RateLimiter::clear('boveda-api:127.0.0.1');
    }

    // ------------------------------------------------------------------ ayudas

    private function bearer(string $scope = MarketingApiToken::SCOPE_BOVEDA_LECTURA): string
    {
        return MarketingApiToken::generar('prueba', $scope)['secreto'];
    }

    /** GET sin cabecera Accept. */
    private function getApi(string $uri, ?string $bearer = null): TestResponse
    {
        $server = ['HTTP_ACCEPT' => '*/*'];
        if ($bearer !== null) {
            $server['HTTP_AUTHORIZATION'] = 'Bearer ' . $bearer;
        }

        return $this->call('GET', $uri, [], [], [], $server);
    }

    /** POST con cuerpo JSON pero SIN cabecera Accept (como un nodo HTTP de n8n mal configurado). */
    private function postApi(string $uri, array $cuerpo, ?string $bearer = null): TestResponse
    {
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => '*/*'];
        if ($bearer !== null) {
            $server['HTTP_AUTHORIZATION'] = 'Bearer ' . $bearer;
        }

        return $this->call('POST', $uri, [], [], [], $server, json_encode($cuerpo));
    }

    private function notaCliente(string $titulo, array $extra = []): BovedaNota
    {
        $ruta = ($extra['carpeta'] ?? '20 Situaciones') . '/' . $titulo;

        return BovedaNota::factory()->create(array_merge([
            'boveda' => BovedaNota::BOVEDA_CLIENTES,
            'titulo' => $titulo,
            'ruta' => $ruta,
            'ruta_hash' => BovedaNota::hashRuta($ruta),
        ], $extra));
    }

    private function ficha(string $titulo, string $modelo, array $extra = []): BovedaNota
    {
        $ruta = '10 Equipos/' . $titulo;

        return BovedaNota::factory()->equipo($modelo)->create(array_merge([
            'titulo' => $titulo,
            'ruta' => $ruta,
            'ruta_hash' => BovedaNota::hashRuta($ruta),
            'modelos_norm' => BovedaNota::normalizarModelos($modelo, $extra['codigo'] ?? null),
        ], $extra));
    }

    // ------------------------------------------------------------------ autenticación

    public function test_401_sin_token_token_malo_revocado_o_vencido(): void
    {
        $esperado = ['status' => 'error', 'message' => 'Token inválido o revocado.'];

        $this->getApi('/api/boveda/clientes/notas')->assertStatus(401)->assertExactJson($esperado);
        $this->getApi('/api/boveda/clientes/notas', 'bv_noexiste.secreto')->assertStatus(401)->assertExactJson($esperado);
        $this->getApi('/api/boveda/clientes/notas', 'sinpunto')->assertStatus(401);

        ['token' => $token, 'secreto' => $secreto] = MarketingApiToken::generar('revocado', MarketingApiToken::SCOPE_BOVEDA_LECTURA);
        $this->getApi('/api/boveda/clientes/notas', $token->key_id . '.otro-secreto')->assertStatus(401);
        $token->forceFill(['status' => false])->save();
        $this->getApi('/api/boveda/clientes/notas', $secreto)->assertStatus(401)->assertExactJson($esperado);

        ['token' => $vencido, 'secreto' => $secretoVencido] = MarketingApiToken::generar('vencido', MarketingApiToken::SCOPE_BOVEDA_LECTURA);
        $vencido->forceFill(['expires_at' => now()->subMinute()])->save();
        $this->getApi('/api/boveda/clientes/notas', $secretoVencido)->assertStatus(401)->assertExactJson($esperado);

        // Un token de otro uso de la tabla común (Email Marketing, Atribución) no abre la Bóveda.
        foreach ([MarketingApiToken::SCOPE_MARKETING, MarketingApiToken::SCOPE_ATTRIBUTION] as $otroUso) {
            $this->getApi('/api/boveda/clientes/notas', MarketingApiToken::generar('otro', $otroUso)['secreto'])->assertStatus(401)->assertExactJson($esperado);
        }
    }

    public function test_token_valido_marca_ultimo_uso(): void
    {
        ['token' => $token, 'secreto' => $secreto] = MarketingApiToken::generar('n8n', MarketingApiToken::SCOPE_BOVEDA_LECTURA);
        $this->assertNull($token->last_used_at);

        $this->getApi('/api/boveda/clientes/notas', $secreto)->assertOk();

        $this->assertNotNull($token->fresh()->last_used_at);
    }

    public function test_403_token_de_lectura_en_post_de_propuestas(): void
    {
        $this->postApi('/api/boveda/propuestas', ['boveda' => 'clientes', 'titulo' => 'X', 'contenido' => 'Y'], $this->bearer())
            ->assertStatus(403)
            ->assertExactJson(['status' => 'error', 'message' => 'El token no tiene permiso para esta acción.']);

        $this->assertSame(0, BovedaPropuesta::query()->count());
    }

    public function test_token_de_propuestas_tambien_lee(): void
    {
        $this->getApi('/api/boveda/clientes/notas', $this->bearer(MarketingApiToken::SCOPE_BOVEDA_PROPUESTAS))->assertOk();
    }

    // ------------------------------------------------------------------ clientes/notas

    public function test_clientes_notas_formato_exacto_orden_y_exclusiones(): void
    {
        $this->notaCliente('Reglas firmes', ['tipo' => 'regla', 'orden' => 25, 'contenido' => "# Reglas\n\nVer [[Cotización completa|la cotización]]."]);
        $this->notaCliente('Frases base', ['tipo' => 'estilo', 'orden' => 10, 'contenido' => "> [!warning] PENDIENTE\n> Cambiar.\n\nRelacionado: [[Tono de Maximiliano]]"]);
        $this->notaCliente('Cotización completa', [
            'tipo' => 'situacion', 'orden' => 48, 'aplica' => ['cotizacion', 'refaccion'], 'pasar_a_humano' => true,
            'contenido' => "~~~~text\nTexto\n~~~~",
        ]);
        $this->notaCliente('Agradecimiento', ['tipo' => 'situacion', 'orden' => 48, 'aplica' => ['otro']]); // mismo orden: desempata por título

        // Excluidas.
        $this->notaCliente('Inicio', ['tipo' => 'indice', 'orden' => 1, 'carpeta' => null]);
        $this->notaCliente('Nueva situación', ['tipo' => 'plantilla', 'orden' => 2, 'carpeta' => 'Plantillas']);
        $this->notaCliente('Vieja', ['tipo' => 'situacion', 'orden' => 3, 'estado' => BovedaNota::ESTADO_ARCHIVADA]);
        $this->notaCliente('Vacía', ['tipo' => 'situacion', 'orden' => 4, 'indexar' => false]);
        $this->ficha('Honeywell UDC2500', 'UDC2500', ['orden' => 5]); // otra bóveda

        $respuesta = $this->getApi('/api/boveda/clientes/notas', $this->bearer())->assertOk();
        $datos = $respuesta->json();

        $this->assertIsArray($datos);
        $this->assertArrayNotHasKey('status', $datos, 'Debe ser un arreglo plano, sin {status, data}.');
        $this->assertSame(['Frases base', 'Reglas firmes', 'Agradecimiento', 'Cotización completa'], array_column($datos, 'nota'));

        foreach ($datos as $fila) {
            $this->assertSame(['nota', 'tipo', 'aplica', 'pasar_a_humano', 'orden', 'contenido'], array_keys($fila));
            $this->assertIsString($fila['nota']);
            $this->assertIsString($fila['tipo']);
            $this->assertIsString($fila['aplica']);
            $this->assertContains($fila['pasar_a_humano'], ['true', 'false']);
            $this->assertIsInt($fila['orden']);
            $this->assertIsString($fila['contenido']);
        }

        $porNota = array_column($datos, null, 'nota');
        $this->assertSame([
            'nota' => 'Cotización completa',
            'tipo' => 'situacion',
            'aplica' => 'cotizacion, refaccion',
            'pasar_a_humano' => 'true',
            'orden' => 48,
            'contenido' => 'Texto',
        ], $porNota['Cotización completa']);
        $this->assertSame('', $porNota['Frases base']['aplica']);
        $this->assertSame('false', $porNota['Frases base']['pasar_a_humano']);
        $this->assertSame("> WARNING: PENDIENTE\n> Cambiar.\n\nRelacionado: Tono de Maximiliano", $porNota['Frases base']['contenido']);
        $this->assertSame("# Reglas\n\nVer la cotización.", $porNota['Reglas firmes']['contenido']);

        // El JSON crudo es un arreglo.
        $this->assertStringStartsWith('[', $respuesta->getContent());
    }

    public function test_clientes_notas_filtros_tipo_y_aplica(): void
    {
        $this->notaCliente('Tono', ['tipo' => 'estilo', 'orden' => 10]);
        $this->notaCliente('Cotización completa', ['tipo' => 'situacion', 'orden' => 48, 'aplica' => ['cotizacion', 'refaccion']]);
        $this->notaCliente('Pide factura', ['tipo' => 'situacion', 'orden' => 52, 'aplica' => ['Cotizacion']]);
        $this->notaCliente('Seguimiento', ['tipo' => 'situacion', 'orden' => 60, 'aplica' => ['seguimiento_pedido']]);
        $this->notaCliente('Parcial', ['tipo' => 'situacion', 'orden' => 61, 'aplica' => ['cotizacion_formal']]);
        $bearer = $this->bearer();

        $this->assertSame(
            ['Cotización completa', 'Pide factura', 'Seguimiento', 'Parcial'],
            array_column($this->getApi('/api/boveda/clientes/notas?tipo=situacion', $bearer)->assertOk()->json(), 'nota')
        );

        // Token exacto (sin mayúsculas) o sin `aplica`; "cotizacion_formal" no cuenta como "cotizacion".
        $this->assertSame(
            ['Tono', 'Cotización completa', 'Pide factura'],
            array_column($this->getApi('/api/boveda/clientes/notas?aplica=cotizacion', $bearer)->assertOk()->json(), 'nota')
        );

        $this->assertSame([], $this->getApi('/api/boveda/clientes/notas?tipo=nada', $bearer)->assertOk()->json());
    }

    // ------------------------------------------------------------------ tecnica/buscar

    public function test_buscar_por_modelo(): void
    {
        $udc = $this->ficha('Honeywell UDC2500', 'UDC2500', [
            'frontmatter' => ['tipo' => 'equipo', 'reemplazo' => '[[Honeywell UDC2800|UDC2800]]'],
            'estado_comercial' => 'Descontinuado',
            'contenido' => 'Controlador universal UDC2500 de 1/4 DIN.',
        ]);
        $mm = $this->ficha('McDonnell Miller S-92-93', 'S-92-93');
        $lista = $this->ficha('Honeywell DC1000', 'DC1010, DC1020 / DC1030', ['codigo' => 'DC1040']);
        $bearer = $this->bearer();

        $datos = $this->getApi('/api/boveda/tecnica/buscar?modelo=udc-2500', $bearer)->assertOk()->assertJsonPath('status', 'success')->json('data');
        $this->assertCount(1, $datos);
        $this->assertSame([
            'nota_id', 'titulo', 'ruta', 'tipo', 'marca', 'modelo', 'codigo', 'estado_comercial',
            'reemplazo', 'pagina', 'fragmento', 'coincidencia',
        ], array_keys($datos[0]));
        $this->assertSame($udc->id, $datos[0]['nota_id']);
        $this->assertSame('modelo', $datos[0]['coincidencia']);
        $this->assertSame('UDC2800', $datos[0]['reemplazo']);
        $this->assertSame('Descontinuado', $datos[0]['estado_comercial']);
        $this->assertNull($datos[0]['pagina']);
        $this->assertStringContainsString('UDC2500', $datos[0]['fragmento']);

        $this->assertSame($mm->id, $this->getApi('/api/boveda/tecnica/buscar?modelo=S-92-93', $bearer)->json('data.0.nota_id'));
        $this->assertSame($mm->id, $this->getApi('/api/boveda/tecnica/buscar?modelo=s9293', $bearer)->json('data.0.nota_id'));
        $this->assertSame($lista->id, $this->getApi('/api/boveda/tecnica/buscar?modelo=DC1030', $bearer)->json('data.0.nota_id'));
        $this->assertSame($lista->id, $this->getApi('/api/boveda/tecnica/buscar?modelo=DC1040', $bearer)->json('data.0.nota_id'));
        // Modelo dentro del texto libre q.
        $this->assertSame('modelo', $this->getApi('/api/boveda/tecnica/buscar?q=manual+DC1020', $bearer)->json('data.0.coincidencia'));
        // Prefijo de un modelo NO es modelo exacto: solo entra por el título ("Honeywell DC1000").
        $this->assertSame(
            [['nota_id' => $lista->id, 'coincidencia' => 'titulo']],
            array_map(fn ($r) => ['nota_id' => $r['nota_id'], 'coincidencia' => $r['coincidencia']],
                $this->getApi('/api/boveda/tecnica/buscar?modelo=DC10', $bearer)->json('data'))
        );
        $this->assertSame([], $this->getApi('/api/boveda/tecnica/buscar?modelo=DC104', $bearer)->json('data'));
    }

    public function test_buscar_por_titulo_y_texto_en_paginas_con_like(): void
    {
        $ficha = $this->ficha('Honeywell UDC2500', 'UDC2500', ['contenido' => 'Controlador con alarma de lazo.']);
        $manual = BovedaNota::factory()->create([
            'boveda' => BovedaNota::BOVEDA_TECNICA,
            'titulo' => 'Manual Flame Safeguard',
            'ruta' => '80 Texto de manuales/Manual Flame Safeguard',
            'ruta_hash' => BovedaNota::hashRuta('80 Texto de manuales/Manual Flame Safeguard'),
            'tipo' => 'texto-manual',
            'contenido' => 'Introducción del manual.',
        ]);
        $relleno = str_repeat('palabra ', 200);
        BovedaPagina::factory()->create(['nota_id' => $manual->id, 'numero' => 1, 'texto' => 'Índice general.']);
        BovedaPagina::factory()->create(['nota_id' => $manual->id, 'numero' => 7, 'texto' => $relleno . 'El código de falla 100% purga indica error de purga. ' . $relleno]);
        BovedaPagina::factory()->create(['nota_id' => $manual->id, 'numero' => 9, 'texto' => 'Otra vez: falla 100% purga.']);
        $bearer = $this->bearer();

        // Título.
        $titulo = $this->getApi('/api/boveda/tecnica/buscar?q=flame', $bearer)->assertOk()->json('data');
        $this->assertSame($manual->id, $titulo[0]['nota_id']);
        $this->assertSame('titulo', $titulo[0]['coincidencia']);

        // Texto en el contenido de la nota.
        $texto = $this->getApi('/api/boveda/tecnica/buscar?q=alarma+de+lazo', $bearer)->json('data');
        $this->assertSame($ficha->id, $texto[0]['nota_id']);
        $this->assertSame('texto', $texto[0]['coincidencia']);
        $this->assertNull($texto[0]['pagina']);

        // Texto en páginas: una sola fila por nota (la primera página que coincide), con fragmento acotado.
        $pagina = $this->getApi('/api/boveda/tecnica/buscar?q=' . urlencode('falla 100% purga'), $bearer)->json('data');
        $this->assertCount(1, $pagina);
        $this->assertSame($manual->id, $pagina[0]['nota_id']);
        $this->assertSame(7, $pagina[0]['pagina']);
        $this->assertSame('texto', $pagina[0]['coincidencia']);
        $this->assertStringContainsString('falla 100% purga', $pagina[0]['fragmento']);
        $this->assertLessThanOrEqual(602, mb_strlen($pagina[0]['fragmento']));
        $this->assertStringStartsWith('…', $pagina[0]['fragmento']);
        $this->assertStringEndsWith('…', $pagina[0]['fragmento']);

        // % y _ son literales (LIKE … ESCAPE '!').
        $this->assertSame([], $this->getApi('/api/boveda/tecnica/buscar?q=' . urlencode('falla 1_0%'), $bearer)->json('data'));
    }

    public function test_buscar_excluye_sensibles_archivadas_y_otra_boveda(): void
    {
        $this->ficha('Honeywell Price list', 'UDC2500', ['indexar' => false, 'sensible' => true, 'contenido' => 'precio secreto']);
        $this->ficha('Honeywell UDC2500 vieja', 'UDC2500', ['estado' => BovedaNota::ESTADO_ARCHIVADA, 'contenido' => 'precio secreto']);
        $this->notaCliente('Precio secreto clientes', ['contenido' => 'precio secreto']);
        $sensible = BovedaNota::factory()->sensible()->create([
            'boveda' => BovedaNota::BOVEDA_TECNICA, 'titulo' => 'Cotización cliente',
            'ruta' => '80 Texto de manuales/Cotización cliente', 'ruta_hash' => BovedaNota::hashRuta('80 Texto de manuales/Cotización cliente'),
        ]);
        BovedaPagina::factory()->create(['nota_id' => $sensible->id, 'numero' => 1, 'texto' => 'precio secreto RFC']);
        $bearer = $this->bearer();

        $this->assertSame([], $this->getApi('/api/boveda/tecnica/buscar?modelo=UDC2500', $bearer)->assertOk()->json('data'));
        $this->assertSame([], $this->getApi('/api/boveda/tecnica/buscar?q=precio+secreto', $bearer)->assertOk()->json('data'));
        $this->assertSame([], $this->getApi('/api/boveda/tecnica/buscar?q=Price', $bearer)->assertOk()->json('data'));
    }

    public function test_buscar_filtros_marca_y_tipo(): void
    {
        $this->ficha('Honeywell UDC2500', 'UDC2500');
        $this->ficha('Bray UDC2500', 'UDC2500', ['marca' => 'Bray']);
        $bearer = $this->bearer();

        $datos = $this->getApi('/api/boveda/tecnica/buscar?modelo=UDC2500&marca=bray', $bearer)->json('data');
        $this->assertSame(['Bray UDC2500'], array_column($datos, 'titulo'));
        $this->assertSame([], $this->getApi('/api/boveda/tecnica/buscar?modelo=UDC2500&tipo=categoria', $bearer)->json('data'));
    }

    public function test_buscar_422_sin_q_ni_modelo_aunque_no_mande_accept(): void
    {
        $respuesta = $this->getApi('/api/boveda/tecnica/buscar', $this->bearer());

        $respuesta->assertStatus(422)->assertHeader('Content-Type', 'application/json');
        $this->assertSame('error', $respuesta->json('status'));
        $this->assertArrayHasKey('q', $respuesta->json('errors'));

        $this->getApi('/api/boveda/tecnica/buscar?q=x&limite=abc', $this->bearer())->assertStatus(422);
    }

    public function test_buscar_respeta_limite_y_tope(): void
    {
        for ($i = 1; $i <= 30; $i++) {
            $this->ficha("Válvula serie {$i}", "VS{$i}");
        }
        $bearer = $this->bearer();

        $this->assertCount(8, $this->getApi('/api/boveda/tecnica/buscar?q=serie', $bearer)->json('data'));
        $this->assertCount(3, $this->getApi('/api/boveda/tecnica/buscar?q=serie&limite=3', $bearer)->json('data'));
        $this->assertCount(25, $this->getApi('/api/boveda/tecnica/buscar?q=serie&limite=500', $bearer)->json('data'));
    }

    public function test_buscar_un_resultado_por_nota_con_la_mejor_coincidencia(): void
    {
        $nota = $this->ficha('Honeywell UDC2500', 'UDC2500', ['contenido' => 'El UDC2500 es un controlador.']);

        $datos = $this->getApi('/api/boveda/tecnica/buscar?q=UDC2500', $this->bearer())->json('data');

        $this->assertCount(1, $datos);
        $this->assertSame($nota->id, $datos[0]['nota_id']);
        $this->assertSame('modelo', $datos[0]['coincidencia']);
    }

    // ------------------------------------------------------------------ notas/{id}

    public function test_nota_con_enlaces_filtrados(): void
    {
        $nota = $this->ficha('Honeywell UDC2500', 'UDC2500', ['frontmatter' => ['tipo' => 'equipo', 'reemplazo' => '[[Honeywell UDC2800]]']]);
        $activa = $this->ficha('Honeywell UDC2800', 'UDC2800');
        $archivada = $this->ficha('Honeywell UDC2000', 'UDC2000', ['estado' => BovedaNota::ESTADO_ARCHIVADA]);
        $sensible = $this->ficha('Honeywell Pricebook', 'PB1', ['indexar' => false, 'sensible' => true]);
        $categoria = $this->ficha('Controladores', 'X1');

        $enlace = fn (int $origen, ?int $destino, string $texto, array $extra = []) => BovedaEnlace::create(array_merge([
            'origen_id' => $origen, 'destino_id' => $destino, 'destino_texto' => $texto, 'tipo' => BovedaEnlace::TIPO_NOTA,
        ], $extra));

        $enlace($nota->id, $activa->id, 'Honeywell UDC2800', ['tipo' => BovedaEnlace::TIPO_FRONTMATTER, 'campo' => 'reemplazo']);
        $enlace($nota->id, $archivada->id, 'Honeywell UDC2000');
        $enlace($nota->id, $sensible->id, 'Honeywell Pricebook');
        $enlace($nota->id, null, '90 Biblioteca/Honeywell/UDC2500.pdf', ['tipo' => BovedaEnlace::TIPO_EXTERNO, 'alias' => 'Manual PDF', 'ancla' => 'page=3']);
        $enlace($nota->id, null, '90 Biblioteca/otro.pdf', ['tipo' => BovedaEnlace::TIPO_EXTERNO]);
        // Entrantes: dos veces la misma categoría (una fila), una archivada y una sensible (omitidas).
        $enlace($categoria->id, $nota->id, 'Honeywell UDC2500');
        $enlace($categoria->id, $nota->id, 'Honeywell UDC2500', ['alias' => 'UDC']);
        $enlace($archivada->id, $nota->id, 'Honeywell UDC2500');
        $enlace($sensible->id, $nota->id, 'Honeywell UDC2500');

        $datos = $this->getApi("/api/boveda/notas/{$nota->id}", $this->bearer())->assertOk()->assertJsonPath('status', 'success')->json('data');

        $this->assertSame(
            ['id', 'boveda', 'ruta', 'titulo', 'tipo', 'frontmatter', 'contenido', 'version', 'enlaces_salientes', 'enlaces_entrantes'],
            array_keys($datos)
        );
        $this->assertSame('[[Honeywell UDC2800]]', $datos['frontmatter']['reemplazo']);
        $this->assertSame([
            ['destino_id' => $activa->id, 'titulo' => 'Honeywell UDC2800', 'alias' => null, 'tipo' => 'frontmatter'],
            ['destino_id' => null, 'titulo' => 'Manual PDF', 'alias' => 'Manual PDF', 'tipo' => 'externo'],
            ['destino_id' => null, 'titulo' => '90 Biblioteca/otro.pdf', 'alias' => null, 'tipo' => 'externo'],
        ], $datos['enlaces_salientes']);
        $this->assertSame([['origen_id' => $categoria->id, 'titulo' => 'Controladores']], $datos['enlaces_entrantes']);
    }

    public function test_nota_404_en_json_sin_accept(): void
    {
        $bearer = $this->bearer();
        $archivada = $this->ficha('Vieja', 'V1', ['estado' => BovedaNota::ESTADO_ARCHIVADA]);
        $sensible = $this->ficha('Price list', 'P1', ['indexar' => false, 'sensible' => true]);

        foreach ([999999, $archivada->id, $sensible->id] as $id) {
            $this->getApi("/api/boveda/notas/{$id}", $bearer)
                ->assertStatus(404)
                ->assertHeader('Content-Type', 'application/json')
                ->assertExactJson(['status' => 'error', 'message' => 'Nota no encontrada.']);
        }

        // Id no numérico: la ruta no existe (whereNumber), pero igual responde JSON.
        $respuesta = $this->getApi('/api/boveda/notas/abc', $bearer)->assertStatus(404)->assertHeader('Content-Type', 'application/json');
        $this->assertIsArray($respuesta->json());
        $this->getApi('/api/boveda/notas/99999999999999999999999', $bearer)->assertStatus(404);
    }

    // ------------------------------------------------------------------ notas/{id}/paginas/{numero}

    public function test_pagina_y_404(): void
    {
        $bearer = $this->bearer();
        $manual = $this->ficha('Manual UDC', 'UDC1', ['tipo' => 'texto-manual']);
        BovedaPagina::factory()->create(['nota_id' => $manual->id, 'numero' => 3, 'texto' => 'Texto de la página 3']);
        $sensible = $this->ficha('Cotización 0083', 'Q1', ['indexar' => false, 'sensible' => true]);
        BovedaPagina::factory()->create(['nota_id' => $sensible->id, 'numero' => 1, 'texto' => 'RFC del cliente']);
        $archivada = $this->ficha('Manual viejo', 'MV1', ['estado' => BovedaNota::ESTADO_ARCHIVADA]);
        BovedaPagina::factory()->create(['nota_id' => $archivada->id, 'numero' => 1, 'texto' => 'viejo']);

        $this->getApi("/api/boveda/notas/{$manual->id}/paginas/3", $bearer)
            ->assertOk()
            ->assertExactJson(['status' => 'success', 'data' => ['nota_id' => $manual->id, 'numero' => 3, 'texto' => 'Texto de la página 3']]);

        $this->getApi("/api/boveda/notas/{$manual->id}/paginas/4", $bearer)->assertStatus(404)->assertJsonPath('status', 'error');
        $this->getApi("/api/boveda/notas/{$sensible->id}/paginas/1", $bearer)->assertStatus(404)->assertJsonMissing(['texto' => 'RFC del cliente']);
        $this->getApi("/api/boveda/notas/{$archivada->id}/paginas/1", $bearer)->assertStatus(404);
    }

    // ------------------------------------------------------------------ propuestas

    public function test_propuesta_201_guarda_token_y_version_base(): void
    {
        ['token' => $token, 'secreto' => $secreto] = MarketingApiToken::generar('n8n', MarketingApiToken::SCOPE_BOVEDA_PROPUESTAS);
        $nota = $this->notaCliente('Cotización completa', ['version' => 4]);

        $respuesta = $this->postApi('/api/boveda/propuestas', [
            'boveda' => 'clientes',
            'nota_id' => $nota->id,
            'titulo' => 'Cotización completa',
            'contenido' => 'Nuevo texto propuesto',
            'frontmatter' => ['tipo' => 'situacion', 'aplica' => ['cotizacion']],
            'motivo' => 'El cliente preguntó por tiempos de entrega.',
            'contexto' => ['lead_id' => 123, 'mensaje' => 'hola'],
        ], $secreto);

        $respuesta->assertStatus(201);
        $id = $respuesta->json('data.id');
        $respuesta->assertExactJson(['status' => 'success', 'data' => ['id' => $id, 'estado' => 'pendiente']]);

        $propuesta = BovedaPropuesta::query()->findOrFail($id);
        $this->assertSame($token->id, (int) $propuesta->token_id);
        $this->assertSame(4, $propuesta->version_base);
        $this->assertSame($nota->id, (int) $propuesta->nota_id);
        $this->assertSame(BovedaPropuesta::ESTADO_PENDIENTE, $propuesta->estado);
        $this->assertSame(['lead_id' => 123, 'mensaje' => 'hola'], $propuesta->contexto);
        $this->assertSame(['tipo' => 'situacion', 'aplica' => ['cotizacion']], $propuesta->frontmatter);

        // Nota nueva (sin nota_id).
        $nueva = $this->postApi('/api/boveda/propuestas', ['boveda' => 'tecnica', 'titulo' => 'Nueva', 'contenido' => 'x'], $secreto)->assertStatus(201);
        $this->assertNull(BovedaPropuesta::query()->findOrFail($nueva->json('data.id'))->version_base);
    }

    public function test_propuesta_422_en_json_sin_accept(): void
    {
        $secreto = $this->bearer(MarketingApiToken::SCOPE_BOVEDA_PROPUESTAS);

        $respuesta = $this->postApi('/api/boveda/propuestas', ['boveda' => 'otra', 'contenido' => ''], $secreto);
        $respuesta->assertStatus(422)->assertHeader('Content-Type', 'application/json');
        $this->assertSame('error', $respuesta->json('status'));
        $this->assertEqualsCanonicalizing(['boveda', 'titulo', 'contenido'], array_keys($respuesta->json('errors')));

        $base = ['boveda' => 'clientes', 'titulo' => 'T', 'contenido' => 'C'];
        $this->postApi('/api/boveda/propuestas', array_merge($base, ['titulo' => str_repeat('a', 256)]), $secreto)->assertStatus(422);
        $this->postApi('/api/boveda/propuestas', array_merge($base, ['contenido' => str_repeat('a', 200001)]), $secreto)->assertStatus(422);
        $this->postApi('/api/boveda/propuestas', array_merge($base, ['motivo' => str_repeat('a', 5001)]), $secreto)->assertStatus(422);
        $this->postApi('/api/boveda/propuestas', array_merge($base, ['frontmatter' => 'texto']), $secreto)->assertStatus(422);
        $this->postApi('/api/boveda/propuestas', array_merge($base, ['contexto' => ['conversacion' => str_repeat('a', 20001)]]), $secreto)
            ->assertStatus(422)->assertJsonValidationErrors('contexto');
    }

    public function test_propuesta_nota_id_invalida_mismo_mensaje_que_inexistente(): void
    {
        $secreto = $this->bearer(MarketingApiToken::SCOPE_BOVEDA_PROPUESTAS);
        $archivada = $this->notaCliente('Vieja', ['estado' => BovedaNota::ESTADO_ARCHIVADA]);
        $sensible = $this->ficha('Price list', 'P1', ['indexar' => false, 'sensible' => true]);
        $tecnica = $this->ficha('Honeywell UDC2500', 'UDC2500');

        $mensajes = [];
        foreach ([999999, $archivada->id, $sensible->id, $tecnica->id] as $notaId) {
            $respuesta = $this->postApi('/api/boveda/propuestas', [
                'boveda' => 'clientes', 'nota_id' => $notaId, 'titulo' => 'T', 'contenido' => 'C',
            ], $secreto)->assertStatus(422);
            $mensajes[] = $respuesta->json('errors.nota_id.0');
        }

        $this->assertCount(1, array_unique($mensajes));
        $this->assertSame('La nota indicada no existe o no está disponible.', $mensajes[0]);
        $this->assertSame(0, BovedaPropuesta::query()->count());
    }

    // ------------------------------------------------------------------ throttle

    public function test_429_en_json_cuando_se_pasa_el_limite(): void
    {
        config(['boveda.api.por_minuto' => 2]);

        // El throttle va ANTES del token: también frena a quien prueba tokens a ciegas.
        $this->getApi('/api/boveda/clientes/notas')->assertStatus(401);
        $this->getApi('/api/boveda/clientes/notas')->assertStatus(401);
        $this->getApi('/api/boveda/clientes/notas', $this->bearer())
            ->assertStatus(429)
            ->assertHeader('Content-Type', 'application/json')
            ->assertHeader('Retry-After')
            ->assertExactJson(['status' => 'error', 'message' => 'Demasiadas solicitudes.']);
    }

    // ------------------------------------------------------------------ comando boveda:token

    public function test_comando_crea_y_revoca_token(): void
    {
        $this->artisan('boveda:token', ['nombre' => 'n8n Kommo', '--scope' => 'propuestas', '--expira' => '+30 days'])
            ->expectsOutputToContain('NO se vuelve a mostrar')
            ->assertSuccessful();

        $token = MarketingApiToken::query()->where('name', 'n8n Kommo')->firstOrFail();
        $this->assertSame('boveda_propuestas', $token->scope);
        $this->assertTrue($token->status);
        $this->assertTrue($token->expires_at->between(now()->addDays(29), now()->addDays(31)));
        $this->assertStringStartsWith('bv_', $token->key_id);

        $this->artisan('boveda:token', ['nombre' => 'fecha', '--expira' => '2099-06-30'])->assertSuccessful();
        $this->assertSame('2099-06-30 23:59:59', MarketingApiToken::query()->where('name', 'fecha')->firstOrFail()->expires_at->format('Y-m-d H:i:s'));
        $this->assertSame('boveda_lectura', MarketingApiToken::query()->where('name', 'fecha')->firstOrFail()->scope);

        $this->artisan('boveda:token', ['--revocar' => $token->key_id])->assertSuccessful();
        $this->assertFalse($token->fresh()->status);

        $this->artisan('boveda:token', ['nombre' => 'malo', '--scope' => 'admin'])->assertFailed();
        $this->artisan('boveda:token', ['nombre' => 'pasado', '--expira' => '2001-01-01'])->assertFailed();
        $this->artisan('boveda:token', ['nombre' => 'invalida', '--expira' => '2027-02-31'])->assertFailed();
        $this->artisan('boveda:token')->assertFailed();
        $this->artisan('boveda:token', ['--revocar' => 'bv_noexiste'])->assertFailed();
        $this->assertSame(2, MarketingApiToken::query()->count());
    }

    public function test_comando_muestra_un_token_que_funciona(): void
    {
        $this->assertSame(0, Artisan::call('boveda:token', ['nombre' => 'n8n']));
        $this->assertSame(1, preg_match('/\b(bv_[a-z0-9]{16}\.[A-Za-z0-9]{40})\b/', Artisan::output(), $m));

        $this->getApi('/api/boveda/clientes/notas', $m[1])->assertOk();
        $this->assertArrayNotHasKey('secret_hash', MarketingApiToken::query()->firstOrFail()->toArray());
    }
}
