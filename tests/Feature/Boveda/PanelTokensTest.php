<?php

namespace Tests\Feature\Boveda;

use App\Models\BovedaApiToken;
use App\Models\Role;
use App\Models\RoleModulePermission;
use App\Models\User;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Tests\Support\CreatesBovedaTables;
use Tests\Support\InteractsWithAttributionTestMode;
use Tests\TestCase;

/**
 * Panel Bóveda → Tokens API (Backend\BovedaTokenController). Ver docs/boveda/01-diseno.md §9.
 */
class PanelTokensTest extends TestCase
{
    use CreatesBovedaTables;
    use InteractsWithAttributionTestMode;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepareAdminUsersTables();
        if (!Schema::hasColumn('role_module_permissions', 'can_view')) {
            (require database_path('migrations/2026_08_26_130000_add_granular_actions_to_role_module_permissions_table.php'))->up();
        }
        $this->prepareBovedaTables();
        RateLimiter::clear('boveda-api:127.0.0.1');
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => 'admin']);
    }

    /** Admin con rol propio: módulo boveda con las acciones indicadas (o sin el módulo si $modulo = false). */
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

    private function apiClientes(string $bearer)
    {
        return $this->call('GET', '/api/boveda/clientes/notas', [], [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $bearer,
            'HTTP_ACCEPT' => '*/*',
        ]);
    }

    // ------------------------------------------------------------------ acceso

    public function test_invitado_y_no_admin_no_entran(): void
    {
        $this->get('/admin/boveda/tokens')->assertRedirect();

        $usuario = User::factory()->create(['role' => 'user']);
        $this->actingAs($usuario)->get('/admin/boveda/tokens')->assertStatus(302);
    }

    public function test_admin_completo_ve_la_pantalla_y_la_tabla(): void
    {
        BovedaApiToken::generar('n8n Kommo', BovedaApiToken::SCOPE_LECTURA);

        $this->actingAs($this->admin())
            ->get('/admin/boveda/tokens')
            ->assertOk()
            ->assertViewIs('admin-ui.boveda.tokens.index')
            ->assertSee('Crear token')
            ->assertSee('Lectura y propuestas')
            ->assertSee('Header Auth')
            ->assertSee(url('/api/boveda/clientes/notas'), false)
            ->assertSee('admin-ui/js/boveda/tokens.js', false)
            ->assertSee('admin-ui/css/components/boveda-herramientas.css', false);

        $this->getJson('/admin/boveda/tokens/table-data')
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('rows.0.cells.name', 'n8n Kommo')
            ->assertJsonPath('rows.0.cells.scope.label', 'Solo lectura')
            ->assertJsonPath('rows.0.cells.status.label', 'Activo')
            ->assertJsonPath('rows.0.cells.expires_at', 'No vence')
            ->assertJsonPath('rows.0.cells.action.0.label', 'Revocar')
            ->assertJsonPath('rows.0.cells.action.1.label', 'Eliminar')
            ->assertJsonMissingPath('rows.0.cells.secret_hash');
    }

    public function test_rol_sin_modulo_boveda_recibe_403(): void
    {
        $token = BovedaApiToken::generar('x')['token'];
        $this->actingAs($this->adminRestringido([], false));

        $this->get('/admin/boveda/tokens')->assertForbidden();
        $this->getJson('/admin/boveda/tokens/table-data')->assertForbidden();
        $this->postJson('/admin/boveda/tokens', ['name' => 'a', 'scope' => 'lectura'])->assertForbidden();
        $this->postJson("/admin/boveda/tokens/{$token->id}/revocar")->assertForbidden();
        $this->deleteJson("/admin/boveda/tokens/{$token->id}")->assertForbidden();
        $this->assertSame(1, BovedaApiToken::count());
        $this->assertTrue($token->fresh()->status);
    }

    public function test_rol_solo_ver_no_crea_revoca_ni_borra(): void
    {
        $token = BovedaApiToken::generar('x')['token'];
        $this->actingAs($this->adminRestringido(['view']));

        $this->get('/admin/boveda/tokens')->assertOk()->assertDontSee('id="bv-token-form"', false);
        $this->getJson('/admin/boveda/tokens/table-data')->assertOk();
        $this->postJson('/admin/boveda/tokens', ['name' => 'a', 'scope' => 'lectura'])->assertForbidden();
        $this->postJson("/admin/boveda/tokens/{$token->id}/revocar")->assertForbidden();
        $this->deleteJson("/admin/boveda/tokens/{$token->id}")->assertForbidden();
        $this->assertSame(1, BovedaApiToken::count());
    }

    public function test_permisos_por_accion(): void
    {
        $a = BovedaApiToken::generar('a')['token'];
        $b = BovedaApiToken::generar('b')['token'];

        $this->actingAs($this->adminRestringido(['create']));
        $this->postJson('/admin/boveda/tokens', ['name' => 'nuevo', 'scope' => 'lectura'])->assertOk();

        $this->actingAs($this->adminRestringido(['edit']));
        $this->postJson("/admin/boveda/tokens/{$a->id}/revocar")->assertOk();
        $this->deleteJson("/admin/boveda/tokens/{$b->id}")->assertForbidden();

        $this->actingAs($this->adminRestringido(['delete']));
        $this->deleteJson("/admin/boveda/tokens/{$b->id}")->assertOk();
        $this->assertNull(BovedaApiToken::find($b->id));
    }

    // ------------------------------------------------------------------ crear / usar / revocar

    public function test_crear_muestra_el_secreto_una_vez_y_autentica_la_api(): void
    {
        $this->actingAs($this->admin());

        $respuesta = $this->postJson('/admin/boveda/tokens', [
            'name' => 'n8n Kommo',
            'scope' => BovedaApiToken::SCOPE_PROPUESTAS,
            'expires_at' => now()->addMonth()->format('Y-m-d'),
        ])->assertOk()->assertJsonPath('status', 'success');

        $secreto = $respuesta->json('data.token');
        $keyId = $respuesta->json('data.key_id');
        $this->assertMatchesRegularExpression('/^bv_[a-z0-9]{16}\.[A-Za-z0-9]{40}$/', $secreto);
        $this->assertStringStartsWith($keyId . '.', $secreto);

        $token = BovedaApiToken::query()->where('key_id', $keyId)->firstOrFail();
        $this->assertSame('propuestas', $token->scope);
        $this->assertSame(now()->addMonth()->endOfDay()->format('Y-m-d H:i:s'), $token->expires_at->format('Y-m-d H:i:s'));
        $this->assertNotSame($secreto, $token->secret_hash);

        // La tabla nunca vuelve a mostrar el secreto: solo los últimos 4.
        $tabla = $this->getJson('/admin/boveda/tokens/table-data')->assertOk();
        $this->assertStringNotContainsString(explode('.', $secreto)[1], $tabla->getContent());
        $tabla->assertJsonPath('rows.0.cells.secret_last_four', '••••' . substr($secreto, -4));

        // Autentica la API de n8n.
        $this->apiClientes($secreto)->assertOk()->assertExactJson([]);
        $this->assertNotNull($token->fresh()->last_used_at);

        // Revocar → 401.
        $this->postJson("/admin/boveda/tokens/{$token->id}/revocar")->assertOk()->assertJsonPath('status', 'success');
        $this->assertFalse($token->fresh()->status);
        $this->apiClientes($secreto)->assertStatus(401)->assertJsonPath('message', 'Token inválido o revocado.');

        $this->getJson('/admin/boveda/tokens/table-data?filter=revocados')
            ->assertJsonPath('total', 1)
            ->assertJsonPath('rows.0.cells.status.label', 'Revocado')
            ->assertJsonPath('rows.0.cells.action.0.label', 'Eliminar');

        // Eliminar.
        $this->deleteJson("/admin/boveda/tokens/{$token->id}")->assertOk();
        $this->assertSame(0, BovedaApiToken::count());
    }

    public function test_validacion_al_crear(): void
    {
        $this->actingAs($this->admin());

        $this->postJson('/admin/boveda/tokens', ['scope' => 'lectura'])->assertStatus(422)->assertJsonValidationErrors('name');
        $this->postJson('/admin/boveda/tokens', ['name' => 'x', 'scope' => 'admin'])->assertStatus(422)->assertJsonValidationErrors('scope');
        $this->postJson('/admin/boveda/tokens', ['name' => 'x', 'scope' => 'lectura', 'expires_at' => now()->format('Y-m-d')])
            ->assertStatus(422)->assertJsonValidationErrors('expires_at');
        $this->postJson('/admin/boveda/tokens', ['name' => 'x', 'scope' => 'lectura', 'expires_at' => '31/12/2030'])
            ->assertStatus(422)->assertJsonValidationErrors('expires_at');
        $this->assertSame(0, BovedaApiToken::count());

        $this->postJson('/admin/boveda/tokens', ['name' => 'sin vencimiento', 'scope' => 'lectura'])->assertOk();
        $this->assertNull(BovedaApiToken::query()->firstOrFail()->expires_at);
    }

    public function test_token_vencido_se_ve_como_vencido(): void
    {
        $token = BovedaApiToken::generar('viejo')['token'];
        $token->expires_at = now()->subDay();
        $token->save();

        $this->actingAs($this->admin())
            ->getJson('/admin/boveda/tokens/table-data')
            ->assertJsonPath('rows.0.cells.status.label', 'Vencido');
    }

    public function test_rutas_de_escritura_no_aceptan_get(): void
    {
        $token = BovedaApiToken::generar('x')['token'];
        $this->actingAs($this->admin());

        $this->get("/admin/boveda/tokens/{$token->id}/revocar")->assertStatus(405);
        $this->postJson('/admin/boveda/tokens/999/revocar')->assertNotFound();
        $this->deleteJson('/admin/boveda/tokens/999')->assertNotFound();
    }
}
