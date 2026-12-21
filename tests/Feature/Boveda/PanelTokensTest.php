<?php

namespace Tests\Feature\Boveda;

use App\Models\MarketingApiToken;
use App\Models\Role;
use App\Models\RoleModulePermission;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Tests\Support\CreatesBovedaTables;
use Tests\Support\InteractsWithAttributionTestMode;
use Tests\TestCase;

/**
 * Tokens de la Bóveda en la pantalla unificada Integraciones → n8n (MarketingApiTokenController,
 * tabla común marketing_api_tokens, usos boveda_lectura / boveda_propuestas). Ver docs/boveda/01-diseno.md §11.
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

    /** Admin con rol propio y el módulo indicado con las acciones dadas. */
    private function adminConModulo(string $modulo, array $acciones): User
    {
        $role = Role::create(['name' => 'Rol ' . uniqid(), 'slug' => 'rol-' . uniqid(), 'is_system' => false]);
        RoleModulePermission::create(['role_id' => $role->id, 'module_key' => 'dashboard', 'can_access' => true]);
        $permiso = ['role_id' => $role->id, 'module_key' => $modulo, 'can_access' => true];
        foreach (RoleModulePermission::GRANULAR_ACTIONS as $accion) {
            $permiso['can_' . $accion] = in_array($accion, $acciones, true);
        }
        RoleModulePermission::create($permiso);

        return User::factory()->create(['role' => 'admin', 'role_id' => $role->id]);
    }

    private function apiClientes(string $bearer)
    {
        return $this->call('GET', '/api/boveda/clientes/notas', [], [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $bearer,
            'HTTP_ACCEPT' => '*/*',
        ]);
    }

    public function test_la_pantalla_unificada_muestra_los_cuatro_usos_y_la_api_de_la_boveda(): void
    {
        MarketingApiToken::generar('n8n Kommo', MarketingApiToken::SCOPE_BOVEDA_LECTURA);
        MarketingApiToken::generar('Correos', MarketingApiToken::SCOPE_MARKETING);
        $this->actingAs($this->admin());

        $this->get('/admin/marketing-tokens')
            ->assertOk()
            ->assertSee('Integraciones — n8n')
            ->assertSee('API de la Bóveda (agente de WhatsApp)')
            ->assertSee('API de atribución (Google Ads)')
            ->assertSee(url('/api/boveda/clientes/notas'), false)
            ->assertSee('Header Auth');

        $this->get('/admin/marketing-tokens/create-fragment')
            ->assertOk()
            ->assertSee('value="boveda_lectura"', false)
            ->assertSee('value="boveda_propuestas"', false)
            ->assertSee('value="marketing"', false)
            ->assertSee('value="attribution"', false)
            ->assertSee('name="expires_at"', false);

        $tabla = $this->getJson('/admin/marketing-tokens/table-data?filter=boveda')->assertOk();
        $tabla->assertJsonPath('total', 1)
            ->assertJsonPath('rows.0.cells.name', 'n8n Kommo')
            ->assertJsonPath('rows.0.cells.scope.label', 'Bóveda (lectura)')
            ->assertJsonPath('rows.0.cells.expires_at', 'No vence')
            ->assertJsonPath('rows.0.cells.status.label', 'Activo');

        $this->getJson('/admin/marketing-tokens/table-data')->assertJsonPath('total', 2);
    }

    public function test_la_ruta_vieja_de_tokens_de_la_boveda_redirige(): void
    {
        $this->actingAs($this->admin())
            ->get('/admin/boveda/tokens')
            ->assertRedirect('/admin/marketing-tokens?filter=boveda');
    }

    public function test_el_sidebar_tiene_integraciones_y_ya_no_el_menu_de_tokens_de_la_boveda(): void
    {
        $html = $this->actingAs($this->admin())->get('/admin/marketing-tokens')->assertOk()->getContent();

        $this->assertStringContainsString('<span>Integraciones</span>', $html);
        $this->assertStringNotContainsString('Tokens API (n8n)', $html);
        $this->assertStringNotContainsString('Integración (n8n)', $html);
    }

    public function test_crear_token_de_boveda_desde_la_pantalla_unificada_y_usarlo(): void
    {
        $this->actingAs($this->admin());

        $respuesta = $this->postJson('/admin/marketing-tokens', [
            'name' => 'n8n Kommo',
            'scope' => MarketingApiToken::SCOPE_BOVEDA_PROPUESTAS,
            'expires_at' => now()->addMonth()->format('Y-m-d'),
        ])->assertOk()->assertJsonPath('status', 'success');

        $secreto = $respuesta->json('reveal_secret');
        $this->assertMatchesRegularExpression('/^bv_[a-z0-9]{16}\.[A-Za-z0-9]{40}$/', $secreto);

        $token = MarketingApiToken::query()->where('key_id', explode('.', $secreto)[0])->firstOrFail();
        $this->assertSame(MarketingApiToken::SCOPE_BOVEDA_PROPUESTAS, $token->scope);
        $this->assertSame(now()->addMonth()->endOfDay()->format('Y-m-d H:i:s'), $token->expires_at->format('Y-m-d H:i:s'));

        // La tabla nunca vuelve a mostrar el secreto: solo los últimos 4.
        $tabla = $this->getJson('/admin/marketing-tokens/table-data')->assertOk();
        $this->assertStringNotContainsString(explode('.', $secreto)[1], $tabla->getContent());

        // Abre la Bóveda; no abre marketing.
        $this->apiClientes($secreto)->assertOk()->assertExactJson([]);
        $this->assertNotNull($token->fresh()->last_used_at);
        $this->getJson('/api/marketing/customers', ['Authorization' => 'Bearer ' . $secreto])->assertStatus(401);

        // Revocar desde Editar → 401.
        $this->putJson("/admin/marketing-tokens/{$token->id}", ['name' => 'n8n Kommo', 'status' => 0])->assertOk();
        $this->apiClientes($secreto)->assertStatus(401)->assertJsonPath('message', 'Token inválido o revocado.');
    }

    public function test_un_token_de_marketing_creado_aqui_sigue_con_formato_mk(): void
    {
        $secreto = $this->actingAs($this->admin())
            ->postJson('/admin/marketing-tokens', ['name' => 'Correos', 'scope' => 'marketing'])
            ->assertOk()
            ->json('reveal_secret');

        $this->assertMatchesRegularExpression('/^mk_[A-Za-z0-9]{16}\.[A-Za-z0-9]{40}$/', $secreto);
        $this->apiClientes($secreto)->assertStatus(401);
    }

    public function test_vencimiento_al_crear_y_al_editar(): void
    {
        $this->actingAs($this->admin());

        $this->postJson('/admin/marketing-tokens', ['name' => 'x', 'scope' => 'boveda_lectura', 'expires_at' => now()->format('Y-m-d')])
            ->assertStatus(422)->assertJsonValidationErrors('expires_at');
        $this->postJson('/admin/marketing-tokens', ['name' => 'x', 'scope' => 'boveda_lectura', 'expires_at' => '31/12/2030'])
            ->assertStatus(422)->assertJsonValidationErrors('expires_at');
        $this->assertSame(0, MarketingApiToken::count());

        $this->postJson('/admin/marketing-tokens', ['name' => 'sin vencimiento', 'scope' => 'boveda_lectura'])->assertOk();
        $token = MarketingApiToken::query()->firstOrFail();
        $this->assertNull($token->expires_at);

        // Poner fecha, luego quitarla.
        $this->putJson("/admin/marketing-tokens/{$token->id}", ['name' => 'x', 'status' => 1, 'expires_at' => '2099-06-30'])->assertOk();
        $this->assertSame('2099-06-30 23:59:59', $token->fresh()->expires_at->format('Y-m-d H:i:s'));
        $this->putJson("/admin/marketing-tokens/{$token->id}", ['name' => 'x', 'status' => 1, 'expires_at' => ''])->assertOk();
        $this->assertNull($token->fresh()->expires_at);

        // Un token vencido se puede renombrar o revocar sin tocar su fecha; una fecha nueva en el pasado no.
        $token->forceFill(['expires_at' => now()->subDays(2)])->save();
        $fecha = $token->fresh()->expires_at->format('Y-m-d');
        $this->getJson('/admin/marketing-tokens/table-data')->assertJsonPath('rows.0.cells.status.label', 'Vencido');
        $this->putJson("/admin/marketing-tokens/{$token->id}", ['name' => 'renombrado', 'status' => 0, 'expires_at' => $fecha])->assertOk();
        $this->putJson("/admin/marketing-tokens/{$token->id}", ['name' => 'y', 'status' => 1, 'expires_at' => now()->subDay()->format('Y-m-d')])
            ->assertStatus(422);
    }

    public function test_los_tokens_dependen_del_permiso_de_integraciones_no_del_de_la_boveda(): void
    {
        $this->actingAs($this->adminConModulo('boveda', ['view', 'create', 'edit', 'delete', 'export']));
        $this->getJson('/admin/marketing-tokens/table-data')->assertForbidden();
        $this->postJson('/admin/marketing-tokens', ['name' => 'x', 'scope' => 'boveda_lectura'])->assertForbidden();

        $this->actingAs($this->adminConModulo('marketing-integracion', ['view', 'create']));
        $this->getJson('/admin/marketing-tokens/table-data')->assertOk();
        $this->postJson('/admin/marketing-tokens', ['name' => 'x', 'scope' => 'boveda_lectura'])->assertOk();
    }

    public function test_la_migracion_pasa_los_tokens_viejos_de_la_boveda_y_siguen_funcionando(): void
    {
        // Simula una staging que ya tenía boveda_api_tokens con un token y una propuesta suya.
        Schema::dropIfExists('boveda_api_tokens');
        (require database_path('migrations/2026_12_21_100005_create_boveda_api_tokens_table.php'))->up();
        MarketingApiToken::generar('ya existente', MarketingApiToken::SCOPE_MARKETING); // ocupa el id 1 de la tabla común

        $keyId = 'bv_viejo0000000001';
        $secret = str_repeat('a', 40);
        DB::table('boveda_api_tokens')->insert([
            'id' => 1, 'name' => 'n8n viejo', 'key_id' => $keyId, 'secret_hash' => bcrypt($secret),
            'secret_last_four' => 'aaaa', 'scope' => 'propuestas', 'status' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $propuestaId = DB::table('boveda_propuestas')->insertGetId([
            'boveda' => 'clientes', 'titulo' => 'X', 'contenido' => 'Y', 'estado' => 'pendiente', 'token_id' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        (require database_path('migrations/2026_12_21_100007_unificar_tokens_n8n.php'))->up();

        $this->assertFalse(Schema::hasTable('boveda_api_tokens'));
        $nuevo = MarketingApiToken::query()->where('key_id', $keyId)->firstOrFail();
        $this->assertSame(MarketingApiToken::SCOPE_BOVEDA_PROPUESTAS, $nuevo->scope);
        $this->assertNotSame(1, $nuevo->id);
        $this->assertSame($nuevo->id, (int) DB::table('boveda_propuestas')->where('id', $propuestaId)->value('token_id'));
        $this->apiClientes("{$keyId}.{$secret}")->assertOk();
    }
}
