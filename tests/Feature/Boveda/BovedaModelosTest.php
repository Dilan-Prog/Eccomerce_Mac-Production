<?php

namespace Tests\Feature\Boveda;

use App\Models\BovedaApiToken;
use App\Models\BovedaEnlace;
use App\Models\BovedaNota;
use App\Models\BovedaPagina;
use App\Models\BovedaPropuesta;
use Tests\Support\CreatesBovedaTables;
use Tests\TestCase;

/** Las migraciones boveda_* corren en SQLite y los modelos/relaciones funcionan. */
class BovedaModelosTest extends TestCase
{
    use CreatesBovedaTables;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepareBovedaTables();
    }

    public function test_relaciones_basicas(): void
    {
        $ficha = BovedaNota::factory()->equipo('UDC2500')->create();
        $reemplazo = BovedaNota::factory()->equipo('DC2800')->create();
        BovedaPagina::factory()->create(['nota_id' => $ficha->id, 'numero' => 1]);
        BovedaEnlace::create([
            'origen_id' => $ficha->id, 'destino_id' => $reemplazo->id,
            'destino_texto' => 'Honeywell DC2800', 'tipo' => BovedaEnlace::TIPO_FRONTMATTER, 'campo' => 'reemplazo',
        ]);

        $this->assertCount(1, $ficha->paginas);
        $this->assertSame($reemplazo->id, $ficha->enlacesSalientes->first()->destino_id);
        $this->assertSame($ficha->id, $reemplazo->enlacesEntrantes->first()->origen_id);
        $this->assertTrue($ficha->esIndexable());
        $this->assertFalse(BovedaNota::factory()->sensible()->create()->esIndexable());
        $this->assertSame(2, BovedaNota::query()->indexables()->deBoveda(BovedaNota::BOVEDA_TECNICA)->count());
    }

    public function test_token_generar_validar_y_scope(): void
    {
        ['token' => $token, 'secreto' => $secreto] = BovedaApiToken::generar('n8n', BovedaApiToken::SCOPE_LECTURA);

        $this->assertStringStartsWith('bv_', $secreto);
        $this->assertNotNull(BovedaApiToken::findActiveByBearer($secreto));
        $this->assertNull(BovedaApiToken::findActiveByBearer($token->key_id . '.otro'));
        $this->assertTrue($token->permite(null));
        $this->assertFalse($token->permite(BovedaApiToken::SCOPE_PROPUESTAS));

        $token->update(['expires_at' => now()->subMinute()]);
        $this->assertNull(BovedaApiToken::findActiveByBearer($secreto));
    }

    public function test_propuesta_con_token(): void
    {
        ['token' => $token] = BovedaApiToken::generar('n8n', BovedaApiToken::SCOPE_PROPUESTAS);
        $propuesta = BovedaPropuesta::factory()->create(['token_id' => $token->id]);

        $this->assertSame(BovedaPropuesta::ESTADO_PENDIENTE, $propuesta->fresh()->estado);
        $this->assertSame($token->id, $propuesta->token->id);
        $this->assertTrue($token->permite(BovedaApiToken::SCOPE_LECTURA));
    }
}
