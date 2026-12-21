<?php

namespace Tests\Feature\Boveda;

use App\Models\BovedaEnlace;
use App\Models\BovedaNota;
use App\Models\Role;
use App\Models\RoleModulePermission;
use App\Models\User;
use App\Services\Boveda\GrafoBoveda;
use Tests\Support\CreatesBovedaTables;
use Tests\Support\InteractsWithAttributionTestMode;
use Tests\TestCase;

/**
 * Grafo de la Bóveda: servicio GrafoBoveda y BovedaGrafoController. Ver docs/boveda/01-diseno.md §9.3.
 * SQLite en memoria (sin RefreshDatabase).
 *
 * Grafo de prueba (técnica salvo K):
 *   A (equipo, 10 Equipos) ─x3→ C (categoría)      [2 wikilinks + 1 frontmatter = 1 arista, peso 3]
 *   B (equipo, 10 Equipos/Sub) → C
 *   C → S (equipo sensible)
 *   A → M (texto-manual)       A → X (archivada)     A → [[roto]]     A → A (auto-enlace)
 *   K (clientes, situación) sin enlaces
 */
class GrafoBovedaTest extends TestCase
{
    use CreatesBovedaTables;
    use InteractsWithAttributionTestMode;

    /** @var array<string, BovedaNota> */
    private array $n = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepareAdminUsersTables();
        $this->prepareBovedaTables();
        $this->sembrar();
    }

    // ------------------------------------------------------------------ ayudas

    private function nota(string $titulo, array $attrs = []): BovedaNota
    {
        $carpeta = $attrs['carpeta'] ?? '10 Equipos';
        $boveda = $attrs['boveda'] ?? BovedaNota::BOVEDA_TECNICA;
        $ruta = ($carpeta ? $carpeta . '/' : '') . $titulo;

        return BovedaNota::factory()->create(array_merge([
            'boveda' => $boveda,
            'titulo' => $titulo,
            'ruta' => $ruta,
            'ruta_hash' => BovedaNota::hashRuta($ruta),
            'carpeta' => $carpeta,
            'tipo' => 'equipo',
        ], $attrs));
    }

    private function enlace(BovedaNota $origen, ?BovedaNota $destino, string $tipo = BovedaEnlace::TIPO_NOTA): void
    {
        BovedaEnlace::create([
            'origen_id' => $origen->id,
            'destino_id' => $destino?->id,
            'destino_texto' => $destino?->titulo ?? 'Nota que no existe',
            'tipo' => $tipo,
            'campo' => $tipo === BovedaEnlace::TIPO_FRONTMATTER ? 'categoria' : null,
        ]);
    }

    private function sembrar(): void
    {
        $this->n['A'] = $this->nota('Quemador A');
        $this->n['B'] = $this->nota('Quemador B', ['carpeta' => '10 Equipos/Sub']);
        $this->n['C'] = $this->nota('Quemadores', ['carpeta' => '20 Categorías', 'tipo' => 'categoria']);
        $this->n['M'] = $this->nota('Manual A p1', ['carpeta' => '80 Texto de manuales', 'tipo' => GrafoBoveda::TIPO_MANUAL]);
        $this->n['X'] = $this->nota('Quemador viejo', ['estado' => BovedaNota::ESTADO_ARCHIVADA]);
        $this->n['S'] = $this->nota('Claves de servicio', ['sensible' => true, 'indexar' => false]);
        $this->n['K'] = $this->nota('Cliente enojado', [
            'boveda' => BovedaNota::BOVEDA_CLIENTES, 'carpeta' => '20 Situaciones', 'tipo' => 'situacion',
        ]);

        $this->enlace($this->n['A'], $this->n['C']);
        $this->enlace($this->n['A'], $this->n['C']);
        $this->enlace($this->n['A'], $this->n['C'], BovedaEnlace::TIPO_FRONTMATTER);
        $this->enlace($this->n['B'], $this->n['C']);
        $this->enlace($this->n['C'], $this->n['S']);
        $this->enlace($this->n['A'], $this->n['M']);
        $this->enlace($this->n['A'], $this->n['X']);
        $this->enlace($this->n['A'], null);
        $this->enlace($this->n['A'], $this->n['A']);
    }

    private function datos(array $filtros = []): array
    {
        return app(GrafoBoveda::class)->datos($filtros);
    }

    /** Letras de los nodos devueltos, ordenadas. */
    private function letras(array $data): array
    {
        $porId = [];
        foreach ($this->n as $letra => $nota) {
            $porId[$nota->id] = $letra;
        }
        $res = array_map(fn ($n) => $porId[$n['id']], $data['nodos']);
        sort($res);

        return $res;
    }

    private function nodo(array $data, string $letra): ?array
    {
        foreach ($data['nodos'] as $n) {
            if ($n['id'] === $this->n[$letra]->id) {
                return $n;
            }
        }

        return null;
    }

    private function restrictedAdmin(array $modules): User
    {
        $role = Role::create(['name' => 'Editor ' . uniqid(), 'slug' => 'editor-' . uniqid(), 'is_system' => false]);
        foreach ($modules as $module) {
            RoleModulePermission::create(['role_id' => $role->id, 'module_key' => $module, 'can_access' => true]);
        }

        return User::factory()->create(['role' => 'admin', 'role_id' => $role->id]);
    }

    // ------------------------------------------------------------------ servicio

    public function test_grafo_completo_excluye_archivadas_rotos_manuales_y_auto_enlaces(): void
    {
        $d = $this->datos();

        $this->assertSame(['A', 'B', 'C', 'K', 'S'], $this->letras($d));
        $this->assertSame(5, $d['total_nodos']);
        $this->assertFalse($d['recortado']);
        $this->assertNull($d['centro']);
        $this->assertCount(3, $d['aristas']);
        $this->assertSame(3, $d['total_aristas']);

        $a = $this->nodo($d, 'A');
        $this->assertSame(['id', 'titulo', 'tipo', 'carpeta', 'boveda', 'grado', 'sensible'], array_keys($a));
        $this->assertSame('Quemador A', $a['titulo']);
        $this->assertSame('tecnica', $a['boveda']);
        $this->assertSame(1, $a['grado']);
        $this->assertSame(3, $this->nodo($d, 'C')['grado']);
        $this->assertSame(0, $this->nodo($d, 'K')['grado']);
        $this->assertTrue($this->nodo($d, 'S')['sensible']);
        $this->assertFalse($a['sensible']);
    }

    public function test_aristas_paralelas_se_juntan_con_peso(): void
    {
        $d = $this->datos();
        $ac = array_values(array_filter($d['aristas'], fn ($e) => $e['origen'] === $this->n['A']->id && $e['destino'] === $this->n['C']->id));

        $this->assertCount(1, $ac);
        $this->assertSame(3, $ac[0]['peso']);
        $this->assertSame('nota', $ac[0]['tipo']);
        $this->assertSame(['origen', 'destino', 'tipo', 'peso'], array_keys($ac[0]));
    }

    public function test_incluir_manuales(): void
    {
        $d = $this->datos(['incluir_manuales' => true]);
        $this->assertSame(['A', 'B', 'C', 'K', 'M', 'S'], $this->letras($d));
        $this->assertCount(4, $d['aristas']);
        $this->assertSame(2, $this->nodo($d, 'A')['grado']);

        // Pedir el tipo texto-manual también los incluye.
        $this->assertSame(['M'], $this->letras($this->datos(['tipo' => GrafoBoveda::TIPO_MANUAL])));
        // String "0" del query string = no incluir.
        $this->assertNotContains('M', $this->letras($this->datos(['incluir_manuales' => '0'])));
    }

    public function test_filtros_boveda_tipo_y_carpeta(): void
    {
        $this->assertSame(['K'], $this->letras($this->datos(['boveda' => 'clientes'])));
        $this->assertSame(['C'], $this->letras($this->datos(['tipo' => 'categoria'])));
        $this->assertSame(['C'], $this->letras($this->datos(['boveda' => 'tecnica', 'carpeta' => '20 Categorías/'])));

        // La carpeta incluye subcarpetas ("10 Equipos" ⊃ "10 Equipos/Sub"), pero no "10 Equipos viejos".
        $this->n['O'] = $this->nota('Otra', ['carpeta' => '10 Equipos viejos']);
        $d = $this->datos(['carpeta' => '10 Equipos']);
        $this->assertSame(['A', 'B', 'S'], $this->letras($d));
        $this->assertSame([], $d['aristas']);

        // Varios tipos (array o lista separada por comas).
        $this->assertSame(['A', 'B', 'C', 'O', 'S'], $this->letras($this->datos(['tipo' => 'categoria,equipo'])));
        $this->assertSame(['A', 'B', 'C', 'O', 'S'], $this->letras($this->datos(['tipo' => ['categoria', 'equipo']])));

        // Bóveda inválida = sin filtro.
        $this->assertSame(6, $this->datos(['boveda' => 'otra'])['total_nodos']);
    }

    public function test_centro_y_profundidad(): void
    {
        $d1 = $this->datos(['centro' => $this->n['A']->id]);
        $this->assertSame(['A', 'C'], $this->letras($d1));
        $this->assertSame($this->n['A']->id, $d1['centro']);
        $this->assertCount(1, $d1['aristas']);

        // Profundidad 2 recorre en ambas direcciones: A → C ← B y C → S.
        $d2 = $this->datos(['centro' => $this->n['A']->id, 'profundidad' => 2]);
        $this->assertSame(['A', 'B', 'C', 'S'], $this->letras($d2));
        $this->assertCount(3, $d2['aristas']);

        // Profundidad fuera de rango se acota a 1–2.
        $this->assertSame(['A', 'B', 'C', 'S'], $this->letras($this->datos(['centro' => $this->n['A']->id, 'profundidad' => 9])));
        $this->assertSame(['A', 'C'], $this->letras($this->datos(['centro' => $this->n['A']->id, 'profundidad' => 0])));

        // Sin ningún otro filtro (con manuales): el centro no debe dejar fuera al resto (regresión).
        $d3 = $this->datos(['centro' => $this->n['A']->id, 'profundidad' => 2, 'incluir_manuales' => true]);
        $this->assertSame(['A', 'B', 'C', 'M', 'S'], $this->letras($d3));

        // Desde S (entrante): S ← C.
        $this->assertSame(['C', 'S'], $this->letras($this->datos(['centro' => $this->n['S']->id])));
    }

    public function test_centro_siempre_se_incluye_aunque_no_cumpla_filtros(): void
    {
        // M es texto-manual (excluido por defecto) pero es el centro.
        $d = $this->datos(['centro' => $this->n['M']->id]);
        $this->assertSame(['A', 'M'], $this->letras($d));

        // Filtro de tipo que no incluye al centro.
        $d = $this->datos(['centro' => $this->n['C']->id, 'tipo' => 'equipo']);
        $this->assertSame(['A', 'B', 'C', 'S'], $this->letras($d));
    }

    public function test_centro_archivado_o_inexistente_devuelve_vacio(): void
    {
        foreach ([$this->n['X']->id, 999999] as $id) {
            $d = $this->datos(['centro' => $id]);
            $this->assertSame([], $d['nodos']);
            $this->assertSame([], $d['aristas']);
            $this->assertNull($d['centro']);
        }
    }

    public function test_max_nodos_conserva_los_de_mayor_grado(): void
    {
        $d = $this->datos(['max_nodos' => 2]);
        // C (grado 3) y, en empate de grado 1, el id menor (A).
        $this->assertSame(['A', 'C'], $this->letras($d));
        $this->assertTrue($d['recortado']);
        $this->assertSame(5, $d['total_nodos']);
        $this->assertCount(1, $d['aristas']);
        // El grado reportado es el del grafo filtrado, antes del recorte.
        $this->assertSame(3, $this->nodo($d, 'C')['grado']);
    }

    public function test_max_nodos_siempre_conserva_el_centro(): void
    {
        // B tiene grado 1 y C grado 3: aun con max 1, se queda el centro.
        $d = $this->datos(['centro' => $this->n['B']->id, 'profundidad' => 2, 'max_nodos' => 1]);
        $this->assertSame(['B'], $this->letras($d));
        $this->assertTrue($d['recortado']);
        $this->assertSame(4, $d['total_nodos']);
        $this->assertSame([], $d['aristas']);

        // Con centro, primero los más cercanos (C a distancia 1) aunque A/S tengan el mismo grado o más.
        $d = $this->datos(['centro' => $this->n['B']->id, 'profundidad' => 2, 'max_nodos' => 2]);
        $this->assertSame(['B', 'C'], $this->letras($d));
    }

    public function test_max_nodos_por_defecto_y_limite(): void
    {
        $g = app(GrafoBoveda::class);
        $this->assertSame(400, $g->normalizar([])['max_nodos']);
        $this->assertSame(1500, $g->normalizar(['max_nodos' => 99999])['max_nodos']);
        $this->assertSame(400, $g->normalizar(['max_nodos' => 0])['max_nodos']);
    }

    // ------------------------------------------------------------------ controlador

    public function test_datos_json_para_admin(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $res = $this->actingAs($admin)->getJson('/admin/boveda/grafo/datos?boveda=tecnica&incluir_manuales=1');
        $res->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.total_nodos', 5)
            ->assertJsonPath('data.recortado', false)
            ->assertJsonStructure(['data' => [
                'nodos' => [['id', 'titulo', 'tipo', 'carpeta', 'boveda', 'grado', 'sensible']],
                'aristas' => [['origen', 'destino', 'tipo', 'peso']],
                'total_nodos', 'recortado', 'centro',
            ]]);

        $this->actingAs($admin)->getJson('/admin/boveda/grafo/datos?centro=' . $this->n['A']->id . '&profundidad=2&max_nodos=3')
            ->assertOk()
            ->assertJsonPath('data.centro', $this->n['A']->id)
            ->assertJsonPath('data.recortado', true)
            ->assertJsonCount(3, 'data.nodos');
    }

    public function test_datos_valida_filtros_y_centro(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)->getJson('/admin/boveda/grafo/datos?profundidad=3')->assertStatus(422);
        $this->actingAs($admin)->getJson('/admin/boveda/grafo/datos?boveda=otra')->assertStatus(422);
        $this->actingAs($admin)->getJson('/admin/boveda/grafo/datos?max_nodos=5000')->assertStatus(422);
        $this->actingAs($admin)->getJson('/admin/boveda/grafo/datos?centro=abc')->assertStatus(422);

        $this->actingAs($admin)->getJson('/admin/boveda/grafo/datos?centro=' . $this->n['X']->id)
            ->assertNotFound()
            ->assertJsonPath('status', 'error');
    }

    public function test_rol_sin_modulo_boveda_recibe_403(): void
    {
        $user = $this->restrictedAdmin(['web-leads']);

        $this->actingAs($user)->getJson('/admin/boveda/grafo/datos')->assertForbidden();
        $this->actingAs($user)->get('/admin/boveda/grafo')->assertForbidden();
    }

    public function test_invitado_no_entra(): void
    {
        $this->get('/admin/boveda/grafo')->assertRedirect();
        $this->getJson('/admin/boveda/grafo/datos')->assertUnauthorized();
    }

    public function test_index_renderiza_la_vista_con_opciones(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $res = $this->actingAs($admin)->get('/admin/boveda/grafo?centro=' . $this->n['A']->id);
        $res->assertOk()
            ->assertViewIs('admin-ui.boveda.grafo.index')
            ->assertSee('Grafo de la Bóveda')
            ->assertSee('cytoscape@3.30.2', false)
            ->assertSee('admin-ui/js/boveda/grafo.js', false)
            ->assertSee('boveda-grafo.css', false);

        $grafo = $res->viewData('grafo');
        $this->assertSame(route('admin.boveda.grafo.datos'), $grafo['datosUrl']);
        $this->assertSame(['clientes', 'tecnica'], $grafo['opciones']['bovedas']);
        $this->assertContains('10 Equipos/Sub', $grafo['opciones']['carpetas']['tecnica']);
        $this->assertSame(['20 Situaciones'], $grafo['opciones']['carpetas']['clientes']);
        $this->assertSame(['categoria', 'equipo', 'situacion', 'texto-manual'], $grafo['opciones']['tipos']);
        $this->assertSame((string) $this->n['A']->id, $grafo['filtros']['centro']);
        $this->assertStringContainsString($grafo['notaMarcador'], $grafo['notaUrl']);
    }
}
