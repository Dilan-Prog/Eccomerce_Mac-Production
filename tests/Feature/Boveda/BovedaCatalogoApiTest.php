<?php

namespace Tests\Feature\Boveda;

use App\Models\MarketingApiToken;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Tests\Support\CreatesBovedaTables;
use Tests\TestCase;

/**
 * GET /api/boveda/catalogo/buscar: ¿Mac del Norte maneja este producto? (para el agente de WhatsApp en n8n).
 * SQLite en memoria; las tablas del catálogo se crean aquí con solo las columnas que hacen falta
 * (más precios y existencias, para comprobar que NUNCA salen en la respuesta).
 */
class BovedaCatalogoApiTest extends TestCase
{
    use CreatesBovedaTables;

    private const URI = '/api/boveda/catalogo/buscar';

    /** Llaves que jamás deben aparecer en un producto de la respuesta. */
    private const PROHIBIDAS = [
        'price', 'offert_price', 'aspel_price', 'aspel_price_tier', 'price_personalizated',
        'aspel_offert_price', 'aspel_offert_price_tier', 'price_offert_personalizated',
        'qty', 'qty_aspel', 'qty_personalizated', 'precio', 'existencia', 'stock',
    ];

    private int $marcaCarrier;
    private int $marcaHitachi;
    private int $categoria;
    private int $subcategoria;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepareBovedaTables();
        RateLimiter::clear('boveda-api:127.0.0.1');

        foreach (['products', 'brands', 'categories', 'subcategories'] as $tabla) {
            Schema::dropIfExists($tabla);
        }
        Schema::create('brands', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->boolean('status')->default(true);
        });
        Schema::create('categories', function (Blueprint $t) {
            $t->id();
            $t->string('name');
        });
        Schema::create('subcategories', function (Blueprint $t) {
            $t->id();
            $t->integer('category_id');
            $t->string('name');
        });
        Schema::create('products', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('slug');
            $t->integer('category_id');
            $t->integer('sub_category_id')->nullable();
            $t->integer('brand_id');
            $t->integer('qty')->default(0);
            $t->integer('qty_aspel')->nullable();
            $t->text('short_description');
            $t->text('url_PDF')->nullable();
            $t->string('sku')->nullable();
            $t->string('productModel')->nullable();
            $t->double('price')->nullable();
            $t->double('offert_price')->nullable();
            $t->double('aspel_price')->nullable();
            $t->boolean('status');
            $t->integer('is_approved')->default(0);
        });

        $this->marcaCarrier = DB::table('brands')->insertGetId(['name' => 'Carrier', 'status' => 1]);
        $this->marcaHitachi = DB::table('brands')->insertGetId(['name' => 'Hitachi', 'status' => 1]);
        DB::table('brands')->insert(['name' => 'Inactiva Marca', 'status' => 0]);
        $this->categoria = DB::table('categories')->insertGetId(['name' => 'Aire acondicionado']);
        $this->subcategoria = DB::table('subcategories')->insertGetId(['category_id' => $this->categoria, 'name' => 'Minisplit']);
    }

    // ------------------------------------------------------------------ ayudas

    private function bearer(): string
    {
        return MarketingApiToken::generar('prueba', MarketingApiToken::SCOPE_BOVEDA_LECTURA)['secreto'];
    }

    /** GET sin cabecera Accept (n8n no siempre la manda). */
    private function getApi(string $uri, ?string $bearer = null): TestResponse
    {
        $server = ['HTTP_ACCEPT' => '*/*'];
        if ($bearer !== null) {
            $server['HTTP_AUTHORIZATION'] = 'Bearer ' . $bearer;
        }

        return $this->call('GET', $uri, [], [], [], $server);
    }

    private function buscar(string $q, ?int $limite = null): TestResponse
    {
        $query = ['q' => $q];
        if ($limite !== null) {
            $query['limite'] = $limite;
        }

        return $this->getApi(self::URI . '?' . http_build_query($query), $this->bearer());
    }

    private function producto(string $nombre, array $extra = []): int
    {
        return DB::table('products')->insertGetId(array_merge([
            'name' => $nombre,
            'slug' => \Illuminate\Support\Str::slug($nombre),
            'category_id' => $this->categoria,
            'sub_category_id' => $this->subcategoria,
            'brand_id' => $this->marcaCarrier,
            'qty' => 7,
            'qty_aspel' => 3,
            'short_description' => '<p>Descripción <strong>corta</strong></p>',
            'url_PDF' => null,
            'sku' => null,
            'productModel' => null,
            'price' => 12345.5,
            'offert_price' => 9999.0,
            'aspel_price' => 11111.0,
            'status' => 1,
            'is_approved' => 1,
        ], $extra));
    }

    private function ids(TestResponse $r): array
    {
        return array_column($r->json('data'), 'id');
    }

    // ------------------------------------------------------------------ pruebas

    public function test_401_sin_token_o_token_malo(): void
    {
        $esperado = ['status' => 'error', 'message' => 'Token inválido o revocado.'];

        $this->getApi(self::URI . '?q=carrier')->assertStatus(401)->assertExactJson($esperado);
        $this->getApi(self::URI . '?q=carrier', 'bv_noexiste.secreto')->assertStatus(401)->assertExactJson($esperado);
        $this->getApi(self::URI . '?q=carrier', MarketingApiToken::generar('otro', MarketingApiToken::SCOPE_MARKETING)['secreto'])
            ->assertStatus(401);
    }

    public function test_422_validacion_en_json(): void
    {
        $bearer = $this->bearer();

        foreach ([
            '' => 'q',
            '?q=' => 'q',
            '?q=a' => 'q',
            '?q=' . str_repeat('x', 121) => 'q',
            '?q=carrier&limite=0' => 'limite',
            '?q=carrier&limite=26' => 'limite',
            '?q=carrier&limite=abc' => 'limite',
        ] as $query => $campo) {
            $this->getApi(self::URI . $query, $bearer)
                ->assertStatus(422)
                ->assertHeader('Content-Type', 'application/json')
                ->assertJsonPath('status', 'error')
                ->assertJsonValidationErrors([$campo]);
        }
    }

    public function test_encuentra_por_modelo_con_guiones_espacios_y_mayusculas(): void
    {
        $id = $this->producto('Minisplit Inverter 2 TR', ['productModel' => 'CSR-25AA', 'sku' => 'CAR-CSR25AA-220']);
        $this->producto('Otro equipo', ['productModel' => 'XYZ-100']);

        foreach (['CSR-25AA', 'csr25aa', 'CSR 25AA', 'csr-25-aa', 'Carrier csr25aa'] as $q) {
            $r = $this->buscar($q)->assertOk();
            $this->assertSame([$id], $this->ids($r), "q = $q");
            $r->assertJsonPath('total', 1)->assertJsonPath('marcas', []);
        }

        // Por SKU, también sin guiones.
        $this->assertSame([$id], $this->ids($this->buscar('car csr25aa 220')));
    }

    public function test_forma_de_la_respuesta_y_sin_precios_ni_existencias(): void
    {
        $id = $this->producto('Minisplit Inverter 2 TR', [
            'slug' => 'minisplit-inverter-2-tr',
            'productModel' => 'CSR-25AA',
            'sku' => 'CAR-1',
            'url_PDF' => 'https://ejemplo.test/ficha.pdf',
            'short_description' => '<p>Equipo&nbsp;<b>eficiente</b><br>de ' . str_repeat('alta ', 100) . '</p>',
        ]);

        $r = $this->buscar('csr25aa')->assertOk();
        $r->assertJsonStructure(['status', 'data' => [['id', 'nombre', 'sku', 'modelo', 'marca', 'categoria', 'subcategoria', 'descripcion_corta', 'url', 'url_pdf']], 'total', 'marcas']);

        $p = $r->json('data.0');
        $this->assertSame(['id', 'nombre', 'sku', 'modelo', 'marca', 'categoria', 'subcategoria', 'descripcion_corta', 'url', 'url_pdf'], array_keys($p));
        $this->assertSame($id, $p['id']);
        $this->assertSame('Minisplit Inverter 2 TR', $p['nombre']);
        $this->assertSame('CAR-1', $p['sku']);
        $this->assertSame('CSR-25AA', $p['modelo']);
        $this->assertSame('Carrier', $p['marca']);
        $this->assertSame('Aire acondicionado', $p['categoria']);
        $this->assertSame('Minisplit', $p['subcategoria']);
        $this->assertSame(route('product-detail', ['slug' => 'minisplit-inverter-2-tr']), $p['url']);
        $this->assertStringEndsWith('/product-detail/minisplit-inverter-2-tr', $p['url']);
        $this->assertSame('https://ejemplo.test/ficha.pdf', $p['url_pdf']);
        $this->assertStringStartsWith('Equipo eficiente de alta', $p['descripcion_corta']);
        $this->assertStringNotContainsString('<', $p['descripcion_corta']);
        $this->assertLessThanOrEqual(300, mb_strlen($p['descripcion_corta']));

        foreach (self::PROHIBIDAS as $llave) {
            $this->assertArrayNotHasKey($llave, $p);
        }
        $cuerpo = $r->getContent();
        foreach (['12345', '9999', '11111'] as $precio) {
            $this->assertStringNotContainsString($precio, $cuerpo);
        }
    }

    public function test_encuentra_por_marca(): void
    {
        $a = $this->producto('Minisplit Hitachi 1 TR', ['brand_id' => $this->marcaHitachi, 'productModel' => 'RAK-12']);
        $b = $this->producto('Condensadora 3 TR', ['brand_id' => $this->marcaHitachi, 'productModel' => 'RAS-36']);
        $this->producto('Minisplit Carrier', ['productModel' => 'CSR-25AA']);

        $r = $this->buscar('hitachi')->assertOk()->assertJsonPath('total', 2);
        $this->assertEqualsCanonicalizing([$a, $b], $this->ids($r));

        // Marca + palabra del nombre: todas las palabras deben coincidir (en cualquier campo).
        $this->assertSame([$b], $this->ids($this->buscar('Hitachi condensadora')));
    }

    public function test_marcas_cuando_no_hay_producto(): void
    {
        $this->producto('Minisplit Hitachi 1 TR', ['brand_id' => $this->marcaHitachi, 'productModel' => 'RAK-12']);

        $r = $this->buscar('Hitachi ZZZ-999')->assertOk();
        $r->assertJsonPath('data', [])->assertJsonPath('total', 0);
        $this->assertSame([['id' => $this->marcaHitachi, 'nombre' => 'Hitachi']], $r->json('marcas'));

        // Marcas inactivas no se anuncian; sin coincidencias, marcas vacío.
        $this->buscar('Inactiva')->assertOk()->assertJsonPath('marcas', []);
        $this->buscar('nadaqueverr')->assertOk()->assertExactJson(['status' => 'success', 'data' => [], 'total' => 0, 'marcas' => []]);

        // Con productos, marcas va vacío.
        $this->buscar('Hitachi RAK12')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('marcas', []);
    }

    public function test_excluye_productos_inactivos_o_sin_aprobar(): void
    {
        $activo = $this->producto('Compresor scroll activo', ['productModel' => 'ZR-61']);
        $this->producto('Compresor scroll inactivo', ['productModel' => 'ZR-61B', 'status' => 0]);
        $this->producto('Compresor scroll sin aprobar', ['productModel' => 'ZR-61C', 'is_approved' => 0]);

        $r = $this->buscar('compresor scroll')->assertOk();
        $this->assertSame([$activo], $this->ids($r));
        $r->assertJsonPath('total', 1);
    }

    public function test_modelo_exacto_primero_y_limite(): void
    {
        $porNombre = $this->producto('Aaa kit para CSR25AA', ['productModel' => 'KIT-1']);
        $contiene = $this->producto('Bbb equipo', ['productModel' => 'CSR-25AA-X']);
        $exacto = $this->producto('Zzz equipo', ['productModel' => 'CSR-25AA']);

        $this->assertSame([$exacto, $contiene, $porNombre], $this->ids($this->buscar('csr 25aa')));

        for ($i = 1; $i <= 14; $i++) {
            $this->producto("Filtro lavable $i", ['productModel' => "FL-$i"]);
        }

        $this->buscar('filtro')->assertOk()->assertJsonCount(10, 'data')->assertJsonPath('total', 14);
        $this->buscar('filtro', 3)->assertOk()->assertJsonCount(3, 'data')->assertJsonPath('total', 14);
        $this->buscar('filtro', 25)->assertOk()->assertJsonCount(14, 'data');
    }
}
