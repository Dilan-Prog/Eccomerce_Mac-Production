<?php

namespace Tests\Feature\Boveda;

use App\Models\MarketingApiToken;
use App\Models\BovedaNota;
use App\Models\BovedaPropuesta;
use App\Models\BovedaVersion;
use Tests\Support\PreparaPanelBoveda;
use Tests\TestCase;

/**
 * Revisión de propuestas de la IA (BovedaPropuestaController + AprobadorPropuestas).
 * Ver docs/boveda/01-diseno.md §9.3. SQLite en memoria, sin RefreshDatabase.
 */
class PanelPropuestasTest extends TestCase
{
    use PreparaPanelBoveda;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararPanelBoveda();
    }

    private function url(string $path = ''): string
    {
        return '/admin/boveda/propuestas' . $path;
    }

    private function propuesta(array $atributos = []): BovedaPropuesta
    {
        return BovedaPropuesta::factory()->create($atributos);
    }

    // ------------------------------------------------------------------ acceso

    public function test_permisos(): void
    {
        $p = $this->propuesta();

        $this->getJson($this->url('/table-data'))->assertUnauthorized();

        $this->actingAs($this->adminConRol(['dashboard']));
        $this->get($this->url())->assertForbidden();
        $this->get($this->url('/' . $p->id))->assertForbidden();
        $this->postJson($this->url('/' . $p->id . '/aprobar'))->assertForbidden();

        $this->actingAs($this->adminConRol(['boveda' => ['view' => true, 'create' => true]]));
        $this->get($this->url())->assertOk();
        $this->get($this->url('/' . $p->id))->assertOk()->assertDontSee('id="bv-prop-aprobar"', false);
        $this->postJson($this->url('/' . $p->id . '/aprobar'))->assertForbidden();
        $this->postJson($this->url('/' . $p->id . '/rechazar'))->assertForbidden();

        $this->assertSame(BovedaPropuesta::ESTADO_PENDIENTE, $p->fresh()->estado);
        $this->assertSame(0, BovedaNota::count());
    }

    // ------------------------------------------------------------------ tabla y vistas

    public function test_tabla_muestra_pendientes_por_defecto_y_filtra_por_boveda(): void
    {
        $token = MarketingApiToken::generar('n8n agente', MarketingApiToken::SCOPE_BOVEDA_PROPUESTAS)['token'];
        $nota = $this->notaClientes('20 Situaciones/A', ['tipo' => 'situacion'], 'x', ['version' => 3]);
        $p1 = $this->propuesta(['titulo' => 'Mejorar A', 'nota_id' => $nota->id, 'version_base' => 2, 'token_id' => $token->id, 'motivo' => 'El cliente preguntó por plazos']);
        $p2 = $this->propuesta(['titulo' => 'Nueva técnica', 'boveda' => 'tecnica', 'ruta_sugerida' => '10 Equipos/X']);
        $p3 = $this->propuesta(['titulo' => 'Vieja', 'estado' => 'rechazada']);
        $this->actingAs($this->admin());

        $json = $this->getJson($this->url('/table-data'))->assertOk()->json();
        $this->assertSame('pendientes', $json['active_filter']);
        $this->assertEqualsCanonicalizing([$p1->id, $p2->id], array_column($json['rows'], 'row_id'));
        $this->assertSame(['pendientes' => 2, 'aprobadas' => 0, 'rechazadas' => 1, 'todas' => 3], collect($json['filters'])->pluck('count', 'key')->all());

        $fila = collect($json['rows'])->firstWhere('row_id', $p1->id)['cells'];
        $this->assertSame('Mejorar A', $fila['titulo']['value']);
        $this->assertSame('El cliente preguntó por plazos', $fila['titulo']['subtext']);
        $this->assertSame('A', $fila['nota_id']['value']);
        $this->assertSame('La nota cambió (v2 → v3)', $fila['nota_id']['subtext']);
        $this->assertSame('n8n agente', $fila['token_id']);
        $this->assertSame('Pendiente', $fila['estado']['label']);
        $this->assertSame('Revisar', $fila['action'][0]['label']);
        $this->assertSame('Nota nueva', collect($json['rows'])->firstWhere('row_id', $p2->id)['cells']['nota_id']['value']);

        $this->assertSame([$p2->id], array_column($this->getJson($this->url('/table-data?boveda=tecnica'))->json('rows'), 'row_id'));
        $this->assertSame([$p3->id], array_column($this->getJson($this->url('/table-data?filter=rechazadas'))->json('rows'), 'row_id'));
        $this->assertSame([$p1->id], array_column($this->getJson($this->url('/table-data?search=plazos'))->json('rows'), 'row_id'));
    }

    public function test_index_y_revision_se_renderizan_con_aviso_de_conflicto(): void
    {
        $nota = $this->notaClientes('20 Situaciones/A', ['tipo' => 'situacion'], 'Actual', ['version' => 3]);
        $p = $this->propuesta([
            'titulo' => 'Mejorar <b>A</b>',
            'nota_id' => $nota->id,
            'version_base' => 2,
            'contenido' => 'Propuesto </script><script>alert(1)</script>',
            'contexto' => ['lead_id' => 55, 'mensaje' => '<img src=x onerror=alert(2)>'],
        ]);
        $this->actingAs($this->admin());

        $this->get($this->url())
            ->assertOk()
            ->assertViewIs('admin-ui.boveda.propuestas.index')
            ->assertSee('Propuestas de la IA')
            ->assertSee('boveda/propuestas.js', false);

        $html = $this->get($this->url('/' . $p->id))
            ->assertOk()
            ->assertViewIs('admin-ui.boveda.propuestas.show')
            ->assertSee('La nota cambió desde que la IA hizo esta propuesta')
            ->assertSee('diff@5.2.0', false)
            ->assertSee('id="bv-prop-aprobar"', false)
            ->assertViewHas('config', fn ($c) => $c['conflicto'] === true
                && $c['actual']['contenido'] === 'Actual'
                && $c['propuesta']['frontmatter_yaml'] === 'tipo: situacion'
                && $c['ruta'] === '20 Situaciones/A')
            ->getContent();

        $this->assertStringNotContainsString('<b>A</b>', $html);
        $this->assertStringNotContainsString('<script>alert(1)', $html);
        $this->assertStringNotContainsString('<img src=x', $html);
    }

    // ------------------------------------------------------------------ aprobar

    public function test_aprobar_cambio_a_nota_existente_con_contenido_editado(): void
    {
        $user = $this->admin();
        $nota = $this->notaClientes('20 Situaciones/A', ['tipo' => 'situacion', 'aplica' => ['cotizacion']], 'Actual', ['version' => 2]);
        $p = $this->propuesta(['nota_id' => $nota->id, 'version_base' => 2, 'contenido' => 'Texto de la IA']);

        $this->actingAs($user)->postJson($this->url('/' . $p->id . '/aprobar'), [
            'contenido' => 'Texto de la IA, corregido',
            'comentario' => 'Ajusté el tono',
        ])->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('nota_id', $nota->id)
            ->assertJsonPath('version', 3)
            ->assertJsonPath('redirect', route('admin.boveda.notas.show', $nota->id));

        $nota->refresh();
        $this->assertSame('Texto de la IA, corregido', $nota->contenido);
        $this->assertSame(['tipo' => 'situacion', 'aplica' => ['cotizacion']], $nota->frontmatter, 'sin frontmatter propuesto se conserva');
        $version = BovedaVersion::where('nota_id', $nota->id)->where('version', 3)->sole();
        $this->assertSame(BovedaVersion::ORIGEN_PROPUESTA, $version->origen);
        $this->assertSame($user->id, (int) $version->user_id);

        $p->refresh();
        $this->assertSame(BovedaPropuesta::ESTADO_APROBADA, $p->estado);
        $this->assertSame($user->id, (int) $p->revisado_por);
        $this->assertNotNull($p->revisado_at);
        $this->assertSame('Ajusté el tono', $p->comentario_revision);

        // Ya revisada: no se vuelve a aplicar.
        $this->actingAs($user)->postJson($this->url('/' . $p->id . '/aprobar'))->assertStatus(409)->assertJsonPath('message', 'Esta propuesta ya fue aprobada.');
        $this->actingAs($user)->postJson($this->url('/' . $p->id . '/rechazar'))->assertStatus(409);
        $this->assertSame(3, $nota->fresh()->version);
    }

    public function test_aprobar_con_conflicto_igual_se_aplica(): void
    {
        $nota = $this->notaClientes('20 Situaciones/A', ['tipo' => 'situacion'], 'Actual', ['version' => 5]);
        $p = $this->propuesta(['nota_id' => $nota->id, 'version_base' => 2, 'contenido' => 'Nuevo']);

        $this->actingAs($this->admin())->postJson($this->url('/' . $p->id . '/aprobar'))->assertOk()->assertJsonPath('version', 6);
        $this->assertSame('Nuevo', $nota->fresh()->contenido);
    }

    public function test_aprobar_nota_nueva_en_ruta_sugerida_o_en_entrada(): void
    {
        $user = $this->admin();
        $destino = $this->notaClientes('10 Estilo/Tono', ['tipo' => 'estilo']);
        $p1 = $this->propuesta([
            'titulo' => 'Garantías',
            'ruta_sugerida' => '20 Situaciones/Garantías',
            'frontmatter' => ['tipo' => 'situacion', 'aplica' => ['soporte']],
            'contenido' => 'Responde con el [[Tono]].',
        ]);

        $id = $this->actingAs($user)->postJson($this->url('/' . $p1->id . '/aprobar'))->assertOk()->json('nota_id');
        $nota = BovedaNota::findOrFail($id);
        $this->assertSame('20 Situaciones/Garantías', $nota->ruta);
        $this->assertSame(1, $nota->version);
        $this->assertSame(['soporte'], $nota->aplica);
        $this->assertSame($destino->id, $nota->enlacesSalientes()->value('destino_id'));
        $this->assertNotNull($nota->orden);
        $this->assertSame(BovedaVersion::ORIGEN_PROPUESTA, $nota->versiones()->value('origen'));
        $this->assertSame($id, $p1->fresh()->nota_id);

        // Sin ruta sugerida → "00 Entrada/{titulo}" sin caracteres inválidos; frontmatter dentro del contenido.
        $p2 = $this->propuesta(['titulo' => '¿Qué hacer? / caso: urgente', 'contenido' => "---\ntipo: regla\n---\nCuerpo de la regla"]);
        $id2 = $this->actingAs($user)->postJson($this->url('/' . $p2->id . '/aprobar'))->assertOk()->json('nota_id');
        $nota2 = BovedaNota::findOrFail($id2);
        $this->assertSame('00 Entrada/¿Qué hacer- - caso- urgente', $nota2->ruta);
        $this->assertSame('regla', $nota2->tipo);
        $this->assertSame('Cuerpo de la regla', $nota2->contenido);

        // Ruta indicada en la pantalla + frontmatter editado.
        $p3 = $this->propuesta(['titulo' => 'Otra', 'boveda' => 'tecnica']);
        $id3 = $this->actingAs($user)->postJson($this->url('/' . $p3->id . '/aprobar'), [
            'ruta' => '10 Equipos/Honeywell X1',
            'frontmatter_yaml' => "tipo: equipo\nmarca: Honeywell\nmodelo: X-1",
            'contenido' => 'Ficha',
        ])->assertOk()->json('nota_id');
        $nota3 = BovedaNota::findOrFail($id3);
        $this->assertSame('tecnica', $nota3->boveda);
        $this->assertSame('Honeywell', $nota3->marca);
        $this->assertSame(',x1,', $nota3->modelos_norm);
    }

    public function test_aprobar_nota_nueva_con_ruta_ocupada_da_422_y_queda_pendiente(): void
    {
        $this->notaClientes('20 Situaciones/Existe');
        $p = $this->propuesta(['ruta_sugerida' => '20 Situaciones/Existe']);

        $this->actingAs($this->admin())->postJson($this->url('/' . $p->id . '/aprobar'))
            ->assertStatus(422)->assertJsonValidationErrors('ruta');
        $this->assertSame(BovedaPropuesta::ESTADO_PENDIENTE, $p->fresh()->estado);
        $this->assertSame(1, BovedaNota::count());
    }

    public function test_propuesta_sobre_texto_manual_no_se_aprueba(): void
    {
        $manual = $this->notaClientes('80 Texto de manuales/M', ['tipo' => 'texto-manual'], 'Intro', ['boveda' => 'tecnica']);
        $p = $this->propuesta(['nota_id' => $manual->id, 'boveda' => 'tecnica', 'contenido' => 'Cambio']);
        $this->actingAs($this->admin());

        $this->get($this->url('/' . $p->id))->assertOk()->assertSee('solo se puede rechazar')->assertDontSee('id="bv-prop-aprobar"', false);
        $this->postJson($this->url('/' . $p->id . '/aprobar'))->assertStatus(422);
        $this->assertSame(BovedaPropuesta::ESTADO_PENDIENTE, $p->fresh()->estado);
        $this->assertSame('Intro', $manual->fresh()->contenido);
    }

    // ------------------------------------------------------------------ rechazar

    public function test_rechazar_con_comentario(): void
    {
        $user = $this->admin();
        $nota = $this->notaClientes('20 Situaciones/A', ['tipo' => 'situacion'], 'Actual');
        $p = $this->propuesta(['nota_id' => $nota->id, 'contenido' => 'Malo']);

        $this->actingAs($user)->postJson($this->url('/' . $p->id . '/rechazar'), ['comentario' => 'No aplica'])
            ->assertOk()->assertJsonPath('status', 'success')->assertJsonPath('redirect', route('admin.boveda.propuestas.index'));

        $p->refresh();
        $this->assertSame(BovedaPropuesta::ESTADO_RECHAZADA, $p->estado);
        $this->assertSame('No aplica', $p->comentario_revision);
        $this->assertSame($user->id, (int) $p->revisado_por);
        $this->assertSame('Actual', $nota->fresh()->contenido);
        $this->assertSame(1, $nota->fresh()->version);

        $this->get($this->url('/' . $p->id))->assertOk()->assertSee('Rechazada')->assertSee('No aplica')->assertDontSee('id="bv-prop-rechazar"', false);
    }
}
