<?php

namespace Tests\Feature\Boveda;

use App\Models\BovedaEnlace;
use App\Models\BovedaNota;
use App\Models\BovedaPagina;
use App\Models\BovedaVersion;
use App\Services\Boveda\EditorNotas;
use App\Services\Boveda\RenderizadorNota;
use Tests\Support\PreparaPanelBoveda;
use Tests\TestCase;

/**
 * Panel de notas de la Bóveda (BovedaNotaController + EditorNotas). Ver docs/boveda/01-diseno.md §9.
 * SQLite en memoria, sin RefreshDatabase.
 */
class PanelNotasTest extends TestCase
{
    use PreparaPanelBoveda;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararPanelBoveda();
    }

    private function url(string $path = ''): string
    {
        return '/admin/boveda' . $path;
    }

    private function crearPorApi(array $datos, $user = null)
    {
        return $this->actingAs($user ?? $this->admin())->postJson($this->url('/notas'), $datos + [
            'boveda' => 'clientes',
            'contenido' => '',
            'frontmatter_yaml' => '',
        ]);
    }

    // ------------------------------------------------------------------ acceso

    public function test_invitado_no_entra(): void
    {
        $this->get($this->url())->assertRedirect();
        $this->getJson($this->url('/notas/table-data'))->assertUnauthorized();
        $this->postJson($this->url('/notas'), [])->assertUnauthorized();
    }

    public function test_rol_sin_modulo_boveda_recibe_403(): void
    {
        $nota = $this->notaClientes('20 Situaciones/A');
        $this->actingAs($this->adminConRol(['dashboard']));

        $this->get($this->url())->assertForbidden();
        $this->getJson($this->url('/notas/table-data'))->assertForbidden();
        $this->getJson($this->url('/notas/buscar?q=A'))->assertForbidden();
        $this->get($this->url('/notas/' . $nota->id))->assertForbidden();
        $this->getJson($this->url('/notas/' . $nota->id . '/versiones'))->assertForbidden();
        $this->putJson($this->url('/notas/' . $nota->id), ['version_base' => 1, 'contenido' => 'x'])->assertForbidden();
        $this->postJson($this->url('/notas'), ['boveda' => 'clientes', 'ruta' => 'X'])->assertForbidden();
        $this->postJson($this->url('/notas/' . $nota->id . '/archivar'))->assertForbidden();

        $this->assertSame(BovedaNota::ESTADO_ACTIVA, $nota->fresh()->estado);
    }

    public function test_rol_que_solo_ve_no_puede_crear_ni_editar(): void
    {
        $nota = $this->notaClientes('20 Situaciones/A');
        $this->actingAs($this->adminConRol(['boveda' => ['view' => true]]));

        $this->get($this->url())->assertOk();
        $this->getJson($this->url('/notas/table-data'))->assertOk();
        $this->get($this->url('/notas/' . $nota->id))->assertOk()->assertSee('solo puede ver');
        $this->getJson($this->url('/notas/' . $nota->id . '/versiones'))->assertOk();

        $this->putJson($this->url('/notas/' . $nota->id), ['version_base' => 1, 'contenido' => 'x'])->assertForbidden();
        $this->postJson($this->url('/notas/' . $nota->id . '/archivar'))->assertForbidden();
        $this->postJson($this->url('/notas/' . $nota->id . '/versiones/1/restaurar'))->assertForbidden();
        $this->get($this->url('/notas/crear'))->assertForbidden();
        $this->postJson($this->url('/notas'), ['boveda' => 'clientes', 'ruta' => 'X'])->assertForbidden();

        $this->assertSame('Texto', $nota->fresh()->contenido);
    }

    public function test_rol_con_crear_pero_sin_editar(): void
    {
        $nota = $this->notaClientes('20 Situaciones/A');
        $user = $this->adminConRol(['boveda' => ['view' => true, 'create' => true]]);

        $this->crearPorApi(['ruta' => '20 Situaciones/Nueva'], $user)->assertCreated();
        $this->actingAs($user)->putJson($this->url('/notas/' . $nota->id), ['version_base' => 1, 'contenido' => 'x'])->assertForbidden();
    }

    // ------------------------------------------------------------------ vistas

    public function test_index_y_editor_se_renderizan(): void
    {
        $nota = $this->notaClientes('20 Situaciones/Cotización', ['tipo' => 'situacion', 'aplica' => ['cotizacion']], "Hola <script>alert(1)</script>\n\nVer [[Otra]]");
        $this->actingAs($this->admin());

        $this->get($this->url())
            ->assertOk()
            ->assertViewIs('admin-ui.boveda.notas.index')
            ->assertSee('Notas de la Bóveda')
            ->assertSee('id="bv-notas-tabla"', false)
            ->assertSee(str_replace('/', '\\/', route('admin.boveda.notas.table-data')), false)
            ->assertSee('boveda/notas.js', false);

        $html = $this->get($this->url('/notas/' . $nota->id))
            ->assertOk()
            ->assertViewIs('admin-ui.boveda.notas.editor')
            ->assertSee('Cotización')
            ->assertSee('marked@12.0.2', false)
            ->assertSee('dompurify@3.1.6', false)
            ->assertSee('diff@5.2.0', false)
            ->getContent();

        // El contenido viaja en JSON escapado (sin </script> crudo).
        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);

        $this->get($this->url('/notas/crear?boveda=tecnica'))
            ->assertOk()
            ->assertViewIs('admin-ui.boveda.notas.editor')
            ->assertSee('Nueva nota')
            ->assertSee('bv-fm-marca', false);
    }

    public function test_editor_de_texto_manual_es_solo_lectura_y_lista_paginas(): void
    {
        $manual = $this->notaClientes('80 Texto de manuales/Manual X', ['tipo' => 'texto-manual'], 'Intro', ['boveda' => 'tecnica']);
        foreach (range(1, 30) as $n) {
            BovedaPagina::create(['nota_id' => $manual->id, 'numero' => $n, 'texto' => "Texto página {$n}"]);
        }
        $this->actingAs($this->admin());

        $this->get($this->url('/notas/' . $manual->id))
            ->assertOk()
            ->assertSee('solo se lee')
            ->assertSee('Páginas del manual')
            ->assertDontSee('id="bv-guardar"', false);

        $json = $this->getJson($this->url('/notas/' . $manual->id . '/paginas?desde=5&cantidad=3'))->assertOk()->json('data');
        $this->assertSame(30, $json['total']);
        $this->assertSame(30, $json['ultima']);
        $this->assertSame([5, 6, 7], array_column($json['paginas'], 'numero'));
        $this->assertSame('Texto página 5', $json['paginas'][0]['texto']);

        // Máximo 20 por petición.
        $json = $this->getJson($this->url('/notas/' . $manual->id . '/paginas?cantidad=500'))->json('data');
        $this->assertCount(20, $json['paginas']);

        // No se puede guardar desde el panel.
        $this->putJson($this->url('/notas/' . $manual->id), ['version_base' => 1, 'contenido' => 'cambio'])
            ->assertStatus(422)
            ->assertJsonPath('status', 'error');
        $this->assertSame('Intro', $manual->fresh()->contenido);
        $this->assertSame(1, $manual->fresh()->version);
    }

    // ------------------------------------------------------------------ tabla

    public function test_tabla_filtra_por_boveda_carpeta_tipo_estado_sensible_y_busca(): void
    {
        $a = $this->notaClientes('20 Situaciones/Cotizar', ['tipo' => 'situacion']);
        $b = $this->notaClientes('10 Reglas/Regla uno', ['tipo' => 'regla']);
        $c = $this->notaClientes('10 Equipos/UDC 100', ['tipo' => 'equipo'], 'x', ['boveda' => 'tecnica', 'sensible' => true, 'indexar' => false]);
        $d = $this->notaClientes('20 Situaciones/Vieja', ['tipo' => 'situacion'], 'x', ['estado' => 'archivada']);
        $this->actingAs($this->admin());

        $ids = fn (string $qs) => collect($this->getJson($this->url('/notas/table-data' . $qs))->assertOk()->json('rows'))->pluck('row_id')->sort()->values()->all();

        $this->assertSame([$a->id, $b->id, $c->id], $ids(''));
        $this->assertSame([$d->id], $ids('?filter=archivadas'));
        $this->assertSame([$a->id, $b->id, $c->id, $d->id], $ids('?filter=todas'));
        $this->assertSame([$a->id, $b->id], $ids('?boveda=clientes'));
        $this->assertSame([$c->id], $ids('?boveda=tecnica'));
        $this->assertSame([$a->id], $ids('?carpeta=' . urlencode('20 Situaciones')));
        $this->assertSame([$b->id], $ids('?tipo=regla'));
        $this->assertSame([$c->id], $ids('?sensible=si'));
        $this->assertSame([$a->id, $b->id], $ids('?sensible=no'));
        $this->assertSame([$a->id], $ids('?search=Cotiz'));
        $this->assertSame([$b->id], $ids('?search=' . urlencode('10 Reglas')));
        $this->assertSame([], $ids('?search=' . urlencode('100%')));

        $json = $this->getJson($this->url('/notas/table-data?boveda=tecnica'))->json();
        $celdas = $json['rows'][0]['cells'];
        $this->assertSame('UDC 100', $celdas['titulo']['value']);
        $this->assertSame('Sensible', $celdas['indexar']['label']);
        $this->assertSame('Abrir', $celdas['action'][0]['label']);
        $this->assertSame(route('admin.boveda.notas.show', $c->id), $celdas['action'][0]['url']);
        $this->assertSame(['activas' => 1, 'archivadas' => 0, 'todas' => 1], collect($json['filters'])->pluck('count', 'key')->all());
    }

    // ------------------------------------------------------------------ crear

    public function test_crear_nota_guarda_version_1_resuelve_enlaces_y_orden(): void
    {
        $destino = $this->notaClientes('10 Estilo/Tono', ['tipo' => 'estilo']);
        $user = $this->admin();

        $r = $this->crearPorApi([
            'ruta' => '20 Situaciones/Nueva situación.md',
            'frontmatter_yaml' => "tipo: situacion\naplica: [cotizacion]\npasar_a_humano: true",
            'contenido' => "Usa el [[Tono]] y revisa [[No existe]].\n",
        ], $user);

        $r->assertCreated()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('nota.version', 1)
            ->assertJsonPath('nota.ruta', '20 Situaciones/Nueva situación');

        $nota = BovedaNota::findOrFail($r->json('nota.id'));
        $this->assertSame('Nueva situación', $nota->titulo);
        $this->assertSame('20 Situaciones', $nota->carpeta);
        $this->assertSame('situacion', $nota->tipo);
        $this->assertSame(['cotizacion'], $nota->aplica);
        $this->assertTrue($nota->pasar_a_humano);
        $this->assertTrue($nota->indexar);
        $this->assertSame($r->json('redirect'), route('admin.boveda.notas.show', $nota->id));

        // Hash = el del .md completo (igual que si se importara el archivo exportado).
        $md = (new RenderizadorNota())->renderizar($nota->frontmatter, $nota->contenido);
        $this->assertSame((new RenderizadorNota())->hash($md), $nota->hash_contenido);

        $version = BovedaVersion::where('nota_id', $nota->id)->sole();
        $this->assertSame(1, $version->version);
        $this->assertSame(BovedaVersion::ORIGEN_PANEL, $version->origen);
        $this->assertSame($user->id, (int) $version->user_id);

        $enlaces = BovedaEnlace::where('origen_id', $nota->id)->orderBy('id')->get();
        $this->assertSame(['Tono', 'No existe'], $enlaces->pluck('destino_texto')->all());
        $this->assertSame($destino->id, $enlaces[0]->destino_id);
        $this->assertNull($enlaces[1]->destino_id);

        // Orden §4.4: estilo (rango 1) primero, situación (rango 4) después.
        $this->assertSame(10, $destino->fresh()->orden);
        $this->assertSame(41, $nota->orden);
    }

    public function test_crear_resuelve_enlaces_rotos_de_otras_notas(): void
    {
        $origen = $this->notaClientes('20 Situaciones/Origen');
        BovedaEnlace::create(['origen_id' => $origen->id, 'destino_texto' => 'Datos para cotizar', 'tipo' => 'nota']);

        $id = $this->crearPorApi(['ruta' => '30 Empresa/Datos para cotizar', 'frontmatter_yaml' => 'tipo: empresa'])->assertCreated()->json('nota.id');

        $this->assertSame($id, BovedaEnlace::where('origen_id', $origen->id)->value('destino_id'));
    }

    public function test_crear_valida_ruta_duplicada_carpeta_excluida_y_tipo(): void
    {
        $this->notaClientes('20 Situaciones/Existe');

        $this->crearPorApi(['ruta' => '20 situaciones/EXISTE'])
            ->assertStatus(422)->assertJsonPath('errors.ruta.0', 'Ya existe una nota con esa ruta en la bóveda (puede estar archivada).');
        $this->crearPorApi(['ruta' => 'Plantillas/Nueva'])->assertStatus(422)->assertJsonValidationErrors('ruta');
        $this->crearPorApi(['ruta' => '10 X/.obsidian/Nueva'])->assertStatus(422)->assertJsonValidationErrors('ruta');
        $this->crearPorApi(['ruta' => '../fuera'])->assertStatus(422)->assertJsonValidationErrors('ruta');
        $this->crearPorApi(['ruta' => 'Con [corchetes]'])->assertStatus(422)->assertJsonValidationErrors('ruta');
        $this->crearPorApi(['ruta' => ''])->assertStatus(422)->assertJsonValidationErrors('ruta');
        $this->crearPorApi(['ruta' => 'Manual', 'frontmatter_yaml' => 'tipo: texto-manual'])->assertStatus(422);
        $this->crearPorApi(['ruta' => 'A', 'boveda' => 'otra'])->assertStatus(422)->assertJsonValidationErrors('boveda');

        // Misma ruta en la otra bóveda sí se puede.
        $this->crearPorApi(['ruta' => '20 Situaciones/Existe', 'boveda' => 'tecnica'])->assertCreated();
        $this->assertSame(2, BovedaNota::where('titulo', 'Existe')->count());
    }

    // ------------------------------------------------------------------ guardar

    public function test_guardar_sube_version_y_registra_historial(): void
    {
        $user = $this->admin();
        $id = $this->crearPorApi(['ruta' => '20 Situaciones/A', 'frontmatter_yaml' => 'tipo: situacion', 'contenido' => 'Uno'], $user)->json('nota.id');

        $this->actingAs($user)->putJson($this->url('/notas/' . $id), [
            'version_base' => 1,
            'ruta' => '20 Situaciones/A',
            'frontmatter_yaml' => "tipo: regla\naplica: [cotizacion, soporte]",
            'contenido' => 'Dos',
        ])->assertOk()
            ->assertJsonPath('nota.version', 2)
            ->assertJsonPath('message', 'Guardado (versión 2).')
            ->assertJsonStructure(['enlaces' => ['salientes', 'entrantes']]);

        $nota = BovedaNota::findOrFail($id);
        $this->assertSame('Dos', $nota->contenido);
        $this->assertSame('regla', $nota->tipo);
        $this->assertSame(['cotizacion', 'soporte'], $nota->aplica);
        $this->assertSame(20, $nota->orden, 'regla = rango 2, única nota');
        $this->assertSame([1, 2], BovedaVersion::where('nota_id', $id)->orderBy('version')->pluck('version')->all());

        // Sin cambios: no sube la versión.
        $this->actingAs($user)->putJson($this->url('/notas/' . $id), [
            'version_base' => 2,
            'frontmatter_yaml' => "tipo: regla\naplica: [cotizacion, soporte]",
            'contenido' => 'Dos',
        ])->assertOk()->assertJsonPath('nota.version', 2)->assertJsonPath('message', 'Sin cambios: el contenido es igual a la versión actual.');
        $this->assertSame(2, BovedaVersion::where('nota_id', $id)->count());
    }

    public function test_conflicto_de_version_devuelve_409_sin_tocar_nada(): void
    {
        $user = $this->admin();
        $id = $this->crearPorApi(['ruta' => '20 Situaciones/A', 'contenido' => 'Uno'], $user)->json('nota.id');
        $this->actingAs($user)->putJson($this->url('/notas/' . $id), ['version_base' => 1, 'contenido' => 'Dos'])->assertOk();

        $this->actingAs($user)->putJson($this->url('/notas/' . $id), ['version_base' => 1, 'contenido' => 'Tres'])
            ->assertStatus(409)
            ->assertJsonPath('status', 'error')
            ->assertJsonPath('version_actual', 2);

        $this->assertSame('Dos', BovedaNota::find($id)->contenido);

        // El editor puede "guardar encima" mandando la versión actual.
        $this->actingAs($user)->putJson($this->url('/notas/' . $id), ['version_base' => 2, 'contenido' => 'Tres'])
            ->assertOk()->assertJsonPath('nota.version', 3);

        // version_base es obligatorio al guardar.
        $this->actingAs($user)->putJson($this->url('/notas/' . $id), ['contenido' => 'Cuatro'])->assertStatus(422)->assertJsonValidationErrors('version_base');
    }

    public function test_renombrar_no_sube_version_y_reresuelve_enlaces(): void
    {
        $user = $this->admin();
        $id = $this->crearPorApi(['ruta' => '20 Situaciones/Viejo', 'contenido' => 'x'], $user)->json('nota.id');
        $otra = $this->notaClientes('20 Situaciones/Otra');
        $porNombreViejo = BovedaEnlace::create(['origen_id' => $otra->id, 'destino_texto' => 'Viejo', 'tipo' => 'nota', 'destino_id' => $id]);
        $porNombreNuevo = BovedaEnlace::create(['origen_id' => $otra->id, 'destino_texto' => 'Nuevo', 'tipo' => 'nota']);

        $this->actingAs($user)->putJson($this->url('/notas/' . $id), ['version_base' => 1, 'ruta' => '20 Situaciones/Nuevo', 'contenido' => 'x'])
            ->assertOk()->assertJsonPath('message', 'Nota renombrada.')->assertJsonPath('nota.version', 1);

        $nota = BovedaNota::find($id);
        $this->assertSame('Nuevo', $nota->titulo);
        $this->assertSame(BovedaNota::hashRuta('20 Situaciones/Nuevo'), $nota->ruta_hash);
        $this->assertNull($porNombreViejo->fresh()->destino_id);
        $this->assertSame($id, $porNombreNuevo->fresh()->destino_id);

        // No se puede renombrar a una ruta ocupada.
        $this->actingAs($user)->putJson($this->url('/notas/' . $id), ['version_base' => 1, 'ruta' => '20 Situaciones/Otra', 'contenido' => 'x'])
            ->assertStatus(422)->assertJsonValidationErrors('ruta');
    }

    public function test_guardar_reemplaza_y_resuelve_los_enlaces_salientes(): void
    {
        $user = $this->admin();
        $a = $this->notaClientes('10 Estilo/A', ['tipo' => 'estilo']);
        $b = $this->notaClientes('10 Estilo/B', ['tipo' => 'estilo']);
        $id = $this->crearPorApi(['ruta' => '20 Situaciones/N', 'contenido' => 'Ver [[A]]'], $user)->json('nota.id');
        $this->assertSame([$a->id], BovedaEnlace::where('origen_id', $id)->pluck('destino_id')->all());

        $r = $this->actingAs($user)->putJson($this->url('/notas/' . $id), [
            'version_base' => 1,
            'frontmatter_yaml' => 'reemplazo: "[[A]]"',
            'contenido' => "Ver [[B|la B]] y `[[No cuenta]]`",
        ])->assertOk();

        $enlaces = BovedaEnlace::where('origen_id', $id)->orderBy('id')->get();
        $this->assertSame([[$b->id, 'nota', 'la B'], [$a->id, 'frontmatter', null]], $enlaces->map(fn ($e) => [$e->destino_id, $e->tipo, $e->alias])->all());
        $this->assertSame(['B', 'A'], array_column($r->json('enlaces.salientes'), 'titulo'));
        $this->assertSame([], $r->json('enlaces.entrantes'));
    }

    public function test_guardar_una_nota_importada_sin_tocarla_no_sube_version(): void
    {
        // Hash del archivo original (formato YAML distinto al que escribe FrontmatterWriter).
        $nota = $this->notaClientes('20 Situaciones/Importada', ['tipo' => 'situacion', 'aplica' => ['a']], "Cuerpo", ['hash_contenido' => hash('sha256', 'original')]);
        $user = $this->admin();
        $editor = new EditorNotas();

        $this->actingAs($user)->putJson($this->url('/notas/' . $nota->id), [
            'version_base' => 1,
            'ruta' => $nota->ruta,
            'frontmatter_yaml' => $editor->yamlDesdeFrontmatter($nota->frontmatter),
            'contenido' => $nota->contenido,
        ])->assertOk()->assertJsonPath('nota.version', 1);
        $this->assertSame(hash('sha256', 'original'), $nota->fresh()->hash_contenido);
        $this->assertSame(0, BovedaVersion::where('nota_id', $nota->id)->count());

        // Solo renombrar tampoco cambia el hash.
        $this->actingAs($user)->putJson($this->url('/notas/' . $nota->id), [
            'version_base' => 1,
            'ruta' => '20 Situaciones/Renombrada',
            'frontmatter_yaml' => $editor->yamlDesdeFrontmatter($nota->frontmatter),
            'contenido' => $nota->contenido,
        ])->assertOk()->assertJsonPath('nota.version', 1);
        $this->assertSame(hash('sha256', 'original'), $nota->fresh()->hash_contenido);
    }

    // ------------------------------------------------------------------ archivar / restaurar

    public function test_archivar_y_restaurar(): void
    {
        $user = $this->admin();
        $destino = $this->notaClientes('10 Estilo/Destino', ['tipo' => 'estilo']);
        $id = $this->crearPorApi(['ruta' => '20 Situaciones/Origen', 'frontmatter_yaml' => 'tipo: situacion', 'contenido' => 'Ver [[Destino]]'], $user)->json('nota.id');
        $enlace = BovedaEnlace::where('origen_id', $id)->sole();
        $this->assertSame($destino->id, $enlace->destino_id);

        $this->actingAs($user)->postJson($this->url('/notas/' . $destino->id . '/archivar'))
            ->assertOk()->assertJsonPath('nota.estado', 'archivada');
        $this->assertSame('archivada', $destino->fresh()->estado);
        $this->assertNull($enlace->fresh()->destino_id, 'el enlace a una archivada queda roto');
        $this->assertNull($destino->fresh()->orden);
        $this->assertSame(40, BovedaNota::find($id)->orden);

        // Archivada: no se edita.
        $this->actingAs($user)->putJson($this->url('/notas/' . $destino->id), ['version_base' => 1, 'contenido' => 'x'])
            ->assertStatus(422)->assertJsonPath('message', 'La nota está archivada. Restáurala antes de editarla.');

        $this->actingAs($user)->postJson($this->url('/notas/' . $destino->id . '/restaurar'))
            ->assertOk()->assertJsonPath('nota.estado', 'activa');
        $this->assertSame($destino->id, $enlace->fresh()->destino_id);
        $this->assertSame(10, $destino->fresh()->orden);
        $this->assertSame(41, BovedaNota::find($id)->orden);
    }

    // ------------------------------------------------------------------ versiones

    public function test_versiones_listar_mostrar_y_restaurar_crea_version_nueva(): void
    {
        $user = $this->admin();
        $id = $this->crearPorApi(['ruta' => '20 Situaciones/A', 'frontmatter_yaml' => 'tipo: situacion', 'contenido' => 'Uno'], $user)->json('nota.id');
        $this->actingAs($user)->putJson($this->url('/notas/' . $id), ['version_base' => 1, 'frontmatter_yaml' => 'tipo: regla', 'contenido' => 'Dos'])->assertOk();

        $lista = $this->actingAs($user)->getJson($this->url('/notas/' . $id . '/versiones'))->assertOk()->json();
        $this->assertSame(2, $lista['version_actual']);
        $this->assertSame([2, 1], array_column($lista['data'], 'version'));
        $this->assertSame('Panel', $lista['data'][0]['origen_label']);
        $this->assertSame('Admin Bóveda', $lista['data'][0]['user']);
        $this->assertTrue($lista['data'][0]['actual']);
        $this->assertSame(64, strlen($lista['data'][1]['hash']));

        $v1 = $this->actingAs($user)->getJson($this->url('/notas/' . $id . '/versiones/1'))->assertOk()->json('data');
        $this->assertSame('Uno', $v1['contenido']);
        $this->assertSame(['tipo' => 'situacion'], $v1['frontmatter']);
        $this->assertSame('tipo: situacion', $v1['frontmatter_yaml']);
        $this->assertSame("---\ntipo: situacion\n---\n\nUno\n", $v1['markdown']);
        $this->getJson($this->url('/notas/' . $id . '/versiones/9'))->assertNotFound();

        $this->actingAs($user)->postJson($this->url('/notas/' . $id . '/versiones/1/restaurar'), ['version_base' => 2])
            ->assertOk()->assertJsonPath('nota.version', 3)->assertJsonPath('message', 'Se restauró la versión 1 como versión 3.');

        $nota = BovedaNota::find($id);
        $this->assertSame('Uno', $nota->contenido);
        $this->assertSame('situacion', $nota->tipo);
        $v3 = BovedaVersion::where('nota_id', $id)->where('version', 3)->sole();
        $this->assertSame(BovedaVersion::ORIGEN_PANEL, $v3->origen);
        $this->assertSame(BovedaVersion::where('nota_id', $id)->where('version', 1)->value('hash_contenido'), $v3->hash_contenido);

        // Restaurar con una versión base vieja → 409.
        $this->actingAs($user)->postJson($this->url('/notas/' . $id . '/versiones/2/restaurar'), ['version_base' => 2])->assertStatus(409);
    }

    // ------------------------------------------------------------------ buscar y vista previa

    public function test_buscar_devuelve_notas_activas_de_la_boveda(): void
    {
        $a = $this->notaClientes('10 Estilo/Tono de Maximiliano', ['tipo' => 'estilo']);
        $b = $this->notaClientes('20 Situaciones/Maxi cotiza');
        $this->notaClientes('20 Situaciones/Max archivada', [], 'x', ['estado' => 'archivada']);
        $t = $this->notaClientes('10 Equipos/Max 3000', ['tipo' => 'equipo'], 'x', ['boveda' => 'tecnica']);
        foreach (range(1, 20) as $i) {
            $this->notaClientes("90 Relleno/Relleno max {$i}");
        }
        $this->actingAs($this->admin());

        $data = $this->getJson($this->url('/notas/buscar?boveda=clientes&q=maxi'))->assertOk()->json('data');
        $this->assertSame([$b->id, $a->id], array_column($data, 'id'), 'primero los que empiezan con el término');
        $this->assertSame(['id', 'titulo', 'ruta', 'tipo', 'url'], array_keys($data[0]));

        $this->assertSame([$t->id], array_column($this->getJson($this->url('/notas/buscar?boveda=tecnica&q=max'))->json('data'), 'id'));
        $this->assertCount(15, $this->getJson($this->url('/notas/buscar?boveda=clientes&q=max'))->json('data'));
        $this->assertSame([], $this->getJson($this->url('/notas/buscar?q=' . urlencode('%')))->json('data'));
    }

    public function test_vista_previa_escapa_html_y_enlaza_wikilinks(): void
    {
        $destino = $this->notaClientes('10 Estilo/Tono', ['tipo' => 'estilo']);
        $this->actingAs($this->admin());

        $md = "# Título\n\n<script>alert(1)</script> [x](javascript:alert(2))\n\nVer [[Tono|el tono]], [[No existe]] y [[90 Biblioteca/a.pdf#page=2|PDF]].\n\n```\n[[Tono]]\n```\n\n`[[Tono]]`";
        $html = $this->postJson($this->url('/notas/vista-previa'), ['contenido' => $md, 'boveda' => 'clientes'])
            ->assertOk()->json('html');

        $this->assertStringContainsString('<h1>Título</h1>', $html);
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringContainsString('&lt;script&gt;', $html);
        $this->assertStringNotContainsString('href="javascript:', $html);
        $html2 = $this->postJson($this->url('/notas/vista-previa'), ['contenido' => '[x](javascript:alert(2)) [y](https://ok.mx)', 'boveda' => 'clientes'])->json('html');
        $this->assertStringNotContainsString('javascript:', $html2);
        $this->assertStringContainsString('href="https://ok.mx"', $html2);
        $this->assertStringContainsString('<a class="bv-wikilink" href="' . route('admin.boveda.notas.show', $destino->id) . '">el tono</a>', $html);
        $this->assertStringContainsString('<span class="bv-wikilink is-roto" title="No existe: No existe">No existe</span>', $html);
        $this->assertStringContainsString('<span class="bv-wikilink is-externo"', $html);
        $this->assertStringContainsString("<code>[[Tono]]\n</code>", $html);
        $this->assertStringContainsString('<code>[[Tono]]</code>', $html);

        $this->postJson($this->url('/notas/vista-previa'), ['contenido' => 'x', 'boveda' => 'otra'])->assertStatus(422);
    }

    // ------------------------------------------------------------------ servicio

    public function test_servicio_guardar_sin_version_base_no_valida_conflicto_y_registra_origen(): void
    {
        $nota = $this->notaClientes('20 Situaciones/A', ['tipo' => 'situacion'], 'Uno', ['version' => 4]);
        $user = $this->admin();

        $editor = new EditorNotas();
        $guardada = $editor->guardar($nota, ['contenido' => 'Cambio de la IA'], $user, BovedaVersion::ORIGEN_PROPUESTA);

        $this->assertSame(5, $guardada->version);
        $this->assertSame(['tipo' => 'situacion'], $guardada->frontmatter, 'sin frontmatter en $datos se conserva el actual');
        $this->assertSame(BovedaVersion::ORIGEN_PROPUESTA, BovedaVersion::where('nota_id', $nota->id)->where('version', 5)->value('origen'));
    }
}
