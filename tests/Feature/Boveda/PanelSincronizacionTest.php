<?php

namespace Tests\Feature\Boveda;

use App\Models\BovedaNota;
use App\Models\BovedaPropuesta;
use App\Models\BovedaVersion;
use App\Models\Role;
use App\Models\RoleModulePermission;
use App\Models\User;
use App\Services\Boveda\RenderizadorNota;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Tests\Support\CreatesBovedaTables;
use Tests\Support\InteractsWithAttributionTestMode;
use Tests\Support\LeeZip;
use Tests\TestCase;

/**
 * Panel Bóveda → Sincronizar (Backend\BovedaSincronizacionController): resumen, importar desde la
 * carpeta del servidor y exportar .zip. Ver docs/boveda/01-diseno.md §9.
 */
class PanelSincronizacionTest extends TestCase
{
    use CreatesBovedaTables;
    use InteractsWithAttributionTestMode;
    use LeeZip;

    /** @var string[] */
    private array $temporales = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepareAdminUsersTables();
        if (!Schema::hasColumn('role_module_permissions', 'can_view')) {
            (require database_path('migrations/2026_08_26_130000_add_granular_actions_to_role_module_permissions_table.php'))->up();
        }
        $this->prepareBovedaTables();

        config([
            'boveda.rutas.clientes' => $this->copiaClientes(),
            'boveda.rutas.tecnica' => null,
            'boveda.exportar_dir' => $this->temporal(),
        ]);
    }

    protected function tearDown(): void
    {
        foreach ($this->temporales as $dir) {
            File::deleteDirectory($dir);
        }
        parent::tearDown();
    }

    private function temporal(): string
    {
        $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'boveda_panel_' . bin2hex(random_bytes(6));
        $this->temporales[] = $dir;

        return $dir;
    }

    private function copiaClientes(): string
    {
        $dir = $this->temporal();
        $this->assertTrue(File::copyDirectory(base_path('tests/fixtures/boveda/clientes'), $dir));

        return $dir;
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => 'admin']);
    }

    private function adminRestringido(array $acciones, bool $modulo = true): User
    {
        $role = Role::create(['name' => 'Rol ' . uniqid(), 'slug' => 'rol-' . uniqid(), 'is_system' => false]);
        RoleModulePermission::create(['role_id' => $role->id, 'module_key' => 'dashboard', 'can_access' => true]);
        if ($modulo) {
            $permiso = ['role_id' => $role->id, 'module_key' => 'boveda', 'can_access' => true];
            foreach (RoleModulePermission::GRANULAR_ACTIONS as $accion) {
                $permiso['can_' . $accion] = in_array($accion, $acciones, true);
            }
            RoleModulePermission::create($permiso);
        }

        return User::factory()->create(['role' => 'admin', 'role_id' => $role->id]);
    }

    // ------------------------------------------------------------------ acceso

    public function test_rol_sin_modulo_recibe_403_y_no_importa(): void
    {
        $this->actingAs($this->adminRestringido([], false));

        $this->get('/admin/boveda/sincronizar')->assertForbidden();
        $this->postJson('/admin/boveda/importar', ['boveda' => 'clientes'])->assertForbidden();
        $this->get('/admin/boveda/exportar?boveda=clientes')->assertForbidden();
        $this->assertSame(0, BovedaNota::count());
    }

    public function test_rol_solo_ver_no_importa_ni_exporta(): void
    {
        $this->actingAs($this->adminRestringido(['view']));

        $this->get('/admin/boveda/sincronizar')
            ->assertOk()
            ->assertDontSee('id="bv-importar-form"', false)
            ->assertDontSee('data-bv-exportar', false);
        $this->postJson('/admin/boveda/importar', ['boveda' => 'clientes'])->assertForbidden();
        $this->get('/admin/boveda/exportar?boveda=clientes')->assertForbidden();
        $this->assertSame(0, BovedaNota::count());
    }

    public function test_permiso_edit_importa_y_export_exporta(): void
    {
        $this->actingAs($this->adminRestringido(['edit']));
        $this->postJson('/admin/boveda/importar', ['boveda' => 'clientes'])->assertOk();
        $this->get('/admin/boveda/exportar?boveda=clientes')->assertForbidden();

        $this->actingAs($this->adminRestringido(['export']));
        $this->get('/admin/boveda/exportar?boveda=clientes')->assertOk();
        $this->postJson('/admin/boveda/importar', ['boveda' => 'clientes'])->assertForbidden();
    }

    // ------------------------------------------------------------------ pantalla

    public function test_pantalla_muestra_resumen_y_comando_si_no_hay_carpeta(): void
    {
        $this->actingAs($this->admin())->postJson('/admin/boveda/importar', ['boveda' => 'clientes'])->assertOk();
        BovedaPropuesta::create([
            'boveda' => 'clientes',
            'titulo' => 'Nueva regla',
            'contenido' => 'x',
            'estado' => BovedaPropuesta::ESTADO_PENDIENTE,
        ]);

        $this->get('/admin/boveda/sincronizar')
            ->assertOk()
            ->assertViewIs('admin-ui.boveda.sincronizar.index')
            ->assertViewHas('bovedas', function (array $b) {
                return $b['clientes']['activas'] === BovedaNota::query()->where('boveda', 'clientes')->where('estado', 'activa')->count()
                    && $b['clientes']['activas'] > 0
                    && $b['clientes']['propuestas_pendientes'] === 1
                    && $b['clientes']['importable'] === true
                    && $b['clientes']['ultima_importacion'] !== null
                    && $b['tecnica']['importable'] === false
                    && $b['tecnica']['activas'] === 0;
            })
            ->assertSee('Importar desde Obsidian')
            ->assertSee('php artisan boveda:importar tecnica', false)
            ->assertSee('BOVEDA_RUTA_TECNICA')
            ->assertSee(route('admin.boveda.exportar', ['boveda' => 'clientes']), false)
            ->assertSee('admin-ui/js/boveda/sincronizar.js', false);
    }

    // ------------------------------------------------------------------ importar

    public function test_importar_dry_run_y_real_desde_la_carpeta_configurada(): void
    {
        $this->actingAs($this->admin());

        $dry = $this->postJson('/admin/boveda/importar', ['boveda' => 'clientes', 'dry_run' => true])
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.dry_run', true);
        $this->assertGreaterThan(0, $dry->json('data.contadores.procesadas'));
        $this->assertSame(0, BovedaNota::count(), 'El dry-run no escribe.');

        $real = $this->postJson('/admin/boveda/importar', ['boveda' => 'clientes'])
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.dry_run', false)
            ->assertJsonPath('data.contadores.errores', 0)
            ->assertJsonPath('data.contadores.conflictos', 0);
        $nuevas = $real->json('data.contadores.nuevas');
        $this->assertGreaterThan(0, $nuevas);
        $this->assertSame($nuevas, BovedaNota::count());
        $this->assertSame($nuevas, $real->json('data.resumen.activas'));

        $this->postJson('/admin/boveda/importar', ['boveda' => 'clientes'])
            ->assertOk()
            ->assertJsonPath('data.contadores.sin_cambios', $nuevas)
            ->assertJsonPath('data.contadores.nuevas', 0);
    }

    public function test_importar_respeta_conflictos_y_sobrescribir_panel(): void
    {
        $this->actingAs($this->admin());
        $this->postJson('/admin/boveda/importar', ['boveda' => 'clientes'])->assertOk();

        // Edición en la web + cambio en Obsidian.
        $nota = BovedaNota::query()->where('ruta', '10 Reglas/Reglas firmes')->firstOrFail();
        $md = (new RenderizadorNota())->renderizar($nota->frontmatter, "Desde la web.\n");
        $nota->forceFill(['contenido' => "Desde la web.\n", 'version' => 2, 'hash_contenido' => (new RenderizadorNota())->hash($md)])->save();
        BovedaVersion::create(['nota_id' => $nota->id, 'version' => 2, 'contenido' => "Desde la web.\n", 'hash_contenido' => $nota->hash_contenido, 'origen' => 'panel']);
        $archivo = config('boveda.rutas.clientes') . '/10 Reglas/Reglas firmes.md';
        File::append($archivo, "\nCambio en Obsidian.\n");

        $this->postJson('/admin/boveda/importar', ['boveda' => 'clientes'])
            ->assertOk()
            ->assertJsonPath('data.contadores.conflictos', 1)
            ->assertJsonPath('data.conflictos.0', fn ($v) => str_starts_with($v, '10 Reglas/Reglas firmes:'));
        $this->assertSame("Desde la web.\n", $nota->fresh()->contenido);

        $this->postJson('/admin/boveda/importar', ['boveda' => 'clientes', 'sobrescribir_panel' => true])
            ->assertOk()
            ->assertJsonPath('data.contadores.conflictos', 0)
            ->assertJsonPath('data.contadores.actualizadas', 1);
        $this->assertStringContainsString('Cambio en Obsidian.', $nota->fresh()->contenido);
    }

    public function test_importar_sin_carpeta_configurada_o_inexistente_da_422(): void
    {
        $this->actingAs($this->admin());

        $this->postJson('/admin/boveda/importar', ['boveda' => 'tecnica'])
            ->assertStatus(422)
            ->assertJsonPath('status', 'error')
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'php artisan boveda:importar tecnica'));

        config(['boveda.rutas.clientes' => sys_get_temp_dir() . '/no-existe-' . uniqid()]);
        $this->postJson('/admin/boveda/importar', ['boveda' => 'clientes'])->assertStatus(422);

        $this->postJson('/admin/boveda/importar', ['boveda' => 'otra'])->assertStatus(422)->assertJsonValidationErrors('boveda');
        $this->get('/admin/boveda/importar')->assertStatus(405);
        $this->assertSame(0, BovedaNota::count());
    }

    public function test_importar_con_carpeta_sin_md_reporta_el_fallo(): void
    {
        $vacia = $this->temporal();
        File::ensureDirectoryExists($vacia);
        config(['boveda.rutas.clientes' => $vacia]);

        $this->actingAs($this->admin())
            ->postJson('/admin/boveda/importar', ['boveda' => 'clientes'])
            ->assertStatus(422)
            ->assertJsonPath('status', 'error')
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'no tiene ningún archivo .md'));
    }

    // ------------------------------------------------------------------ exportar

    public function test_exportar_descarga_un_zip_valido_y_lo_borra(): void
    {
        $this->actingAs($this->admin());
        $this->postJson('/admin/boveda/importar', ['boveda' => 'clientes'])->assertOk();

        $respuesta = $this->get('/admin/boveda/exportar?boveda=clientes');
        $respuesta->assertOk();
        $respuesta->assertHeader('Content-Type', 'application/zip');
        $this->assertMatchesRegularExpression(
            '/attachment; filename=boveda-clientes-\d{8}-\d{6}\.zip/',
            (string) $respuesta->headers->get('Content-Disposition')
        );

        $archivo = $respuesta->baseResponse->getFile()->getPathname();
        $binario = File::get($archivo);
        $respuesta->sendContent(); // envía y dispara deleteFileAfterSend
        $this->assertFileDoesNotExist($archivo, 'El zip se borra después de enviarlo.');

        $entradas = $this->leerZip($binario);
        $activas = BovedaNota::query()->where('boveda', 'clientes')->where('estado', 'activa')->count();
        $this->assertCount($activas, $entradas);
        $this->assertArrayHasKey('10 Reglas/Cuándo pasar a humano.md', $entradas);
    }

    public function test_exportar_boveda_invalida_da_404(): void
    {
        $this->actingAs($this->admin())->getJson('/admin/boveda/exportar?boveda=otra')->assertNotFound();
        $this->getJson('/admin/boveda/exportar')->assertNotFound();
    }
}
