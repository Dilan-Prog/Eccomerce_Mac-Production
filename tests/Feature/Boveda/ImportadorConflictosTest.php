<?php

namespace Tests\Feature\Boveda;

use App\Models\BovedaNota;
use App\Models\BovedaVersion;
use App\Services\Boveda\ExportadorObsidian;
use App\Services\Boveda\ImportadorObsidian;
use App\Services\Boveda\RenderizadorNota;
use App\Services\Boveda\ResultadoImportacion;
use Illuminate\Support\Facades\File;
use Tests\Support\CreatesBovedaTables;
use Tests\TestCase;

/**
 * Regla "Conflicto al reimportar" (docs/boveda/01-diseno.md §9.3): lo editado en la web (panel o
 * propuesta) no se sobrescribe ni se archiva al reimportar, salvo `sobrescribir_panel`.
 */
class ImportadorConflictosTest extends TestCase
{
    use CreatesBovedaTables;

    private const RUTA = '10 Reglas/Reglas firmes';

    /** @var string[] */
    private array $temporales = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepareBovedaTables();
    }

    protected function tearDown(): void
    {
        foreach ($this->temporales as $dir) {
            File::deleteDirectory($dir);
        }
        parent::tearDown();
    }

    private function copia(): string
    {
        $destino = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'boveda_conf_' . bin2hex(random_bytes(6));
        $this->assertTrue(File::copyDirectory(base_path('tests/fixtures/boveda/clientes'), $destino));
        $this->temporales[] = $destino;

        return $destino;
    }

    private function importar(string $dir, array $opciones = []): ResultadoImportacion
    {
        $r = (new ImportadorObsidian())->importar('clientes', $dir, $opciones);
        $this->assertNull($r->fallo);
        $this->assertSame([], $r->errores);

        return $r;
    }

    private function nota(string $ruta = self::RUTA): BovedaNota
    {
        return BovedaNota::query()->where('boveda', 'clientes')->where('ruta_hash', BovedaNota::hashRuta($ruta))->firstOrFail();
    }

    /** Simula lo que hará EditorNotas: nuevo contenido, versión + 1, BovedaVersion con origen web. */
    private function editarEnWeb(BovedaNota $nota, string $contenido, string $origen = BovedaVersion::ORIGEN_PANEL): void
    {
        $md = (new RenderizadorNota())->renderizar($nota->frontmatter, $contenido);
        $nota->contenido = $contenido;
        $nota->version = $nota->version + 1;
        $nota->hash_contenido = (new RenderizadorNota())->hash($md);
        $nota->save();

        BovedaVersion::create([
            'nota_id' => $nota->id,
            'version' => $nota->version,
            'contenido' => $contenido,
            'frontmatter' => $nota->frontmatter,
            'hash_contenido' => $nota->hash_contenido,
            'origen' => $origen,
            'user_id' => null,
        ]);
    }

    private function cambiarArchivo(string $dir, string $ruta = self::RUTA): void
    {
        $path = $dir . '/' . $ruta . '.md';
        File::put($path, File::get($path) . "\n\nLínea agregada en Obsidian.\n");
    }

    // ------------------------------------------------------------------ pruebas

    public function test_cambio_en_obsidian_y_en_la_web_es_conflicto_y_no_se_sobrescribe(): void
    {
        $dir = $this->copia();
        $total = $this->importar($dir)->procesadas;
        $this->editarEnWeb($this->nota(), "Contenido escrito en la web.\n");
        $this->cambiarArchivo($dir);

        $r = $this->importar($dir);

        $this->assertSame(1, $r->conflictos);
        $this->assertSame(0, $r->actualizadas);
        $this->assertSame($total - 1, $r->sinCambios);
        $this->assertStringStartsWith(self::RUTA . ':', $r->listaConflictos[0]);
        $this->assertSame(1, $r->contadores()['conflictos']);

        $nota = $this->nota();
        $this->assertSame("Contenido escrito en la web.\n", $nota->contenido);
        $this->assertSame(2, $nota->version);
        $this->assertSame(BovedaNota::ESTADO_ACTIVA, $nota->estado);
        $this->assertSame(2, BovedaVersion::query()->where('nota_id', $nota->id)->count());
    }

    public function test_propuesta_aprobada_tambien_se_protege(): void
    {
        $dir = $this->copia();
        $this->importar($dir);
        $this->editarEnWeb($this->nota(), "Desde una propuesta.\n", BovedaVersion::ORIGEN_PROPUESTA);
        $this->cambiarArchivo($dir);

        $r = $this->importar($dir);
        $this->assertSame(1, $r->conflictos);
        $this->assertStringContainsString('propuesta', $r->listaConflictos[0]);
        $this->assertSame("Desde una propuesta.\n", $this->nota()->contenido);
    }

    public function test_si_el_archivo_no_cambio_desde_la_importacion_no_es_conflicto(): void
    {
        $dir = $this->copia();
        $total = $this->importar($dir)->procesadas;
        $this->editarEnWeb($this->nota(), "Solo cambió la web.\n");

        $r = $this->importar($dir);

        $this->assertSame(0, $r->conflictos);
        $this->assertSame(0, $r->actualizadas);
        $this->assertSame($total, $r->sinCambios);
        $this->assertSame("Solo cambió la web.\n", $this->nota()->contenido);
        $this->assertSame(2, $this->nota()->version);
    }

    public function test_sobrescribir_panel_pisa_la_version_de_la_web(): void
    {
        $dir = $this->copia();
        $this->importar($dir);
        $this->editarEnWeb($this->nota(), "Contenido escrito en la web.\n");
        $this->cambiarArchivo($dir);

        $r = $this->importar($dir, ['sobrescribir_panel' => true]);

        $this->assertSame(0, $r->conflictos);
        $this->assertSame(1, $r->actualizadas);
        $nota = $this->nota();
        $this->assertSame(3, $nota->version);
        $this->assertStringContainsString('Línea agregada en Obsidian.', $nota->contenido);
        $this->assertSame(BovedaVersion::ORIGEN_IMPORTACION, BovedaVersion::query()->where('nota_id', $nota->id)->where('version', 3)->value('origen'));

        // Ya no está protegida: la siguiente importación es normal.
        $this->assertSame(0, $this->importar($dir)->conflictos);
    }

    public function test_dry_run_detecta_conflictos_sin_escribir(): void
    {
        $dir = $this->copia();
        $this->importar($dir);
        $this->editarEnWeb($this->nota(), "Contenido escrito en la web.\n");
        $this->editarEnWeb($this->nota('00 Estilo/Frases base'), "Otra edición web.\n");
        $this->cambiarArchivo($dir);

        $r = $this->importar($dir, ['dry_run' => true, 'conflictos_en_dry_run' => true]);
        $this->assertSame(1, $r->conflictos, 'Solo la que cambió en los dos lados.');
        $this->assertSame("Contenido escrito en la web.\n", $this->nota()->contenido);

        $this->assertSame(0, $this->importar($dir, ['dry_run' => true, 'conflictos_en_dry_run' => true, 'sobrescribir_panel' => true])->conflictos);
    }

    public function test_nota_editada_en_la_web_que_no_esta_en_la_carpeta_no_se_archiva(): void
    {
        $dir = $this->copia();
        $this->importar($dir);
        $this->editarEnWeb($this->nota(), "Contenido escrito en la web.\n");
        File::delete($dir . '/' . self::RUTA . '.md');
        File::delete($dir . '/00 Estilo/Frases base.md'); // esta sí se archiva (no se editó en la web)

        $r = $this->importar($dir);
        $this->assertSame(1, $r->archivadas);
        $this->assertSame(1, $r->conflictos);
        $this->assertStringContainsString('no existe en la carpeta', $r->listaConflictos[0]);
        $this->assertSame(BovedaNota::ESTADO_ACTIVA, $this->nota()->estado);
        $this->assertSame(BovedaNota::ESTADO_ARCHIVADA, $this->nota('00 Estilo/Frases base')->estado);

        $r = $this->importar($dir, ['sobrescribir_panel' => true]);
        $this->assertSame(1, $r->archivadas);
        $this->assertSame(BovedaNota::ESTADO_ARCHIVADA, $this->nota()->estado);
    }

    public function test_exportar_lo_editado_en_la_web_y_reimportarlo_no_es_conflicto(): void
    {
        $dir = $this->copia();
        $this->importar($dir);
        $this->editarEnWeb($this->nota(), "Contenido escrito en la web.\n");

        $destino = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'boveda_conf_exp_' . bin2hex(random_bytes(6));
        $this->temporales[] = $destino;
        (new ExportadorObsidian())->exportar('clientes', $destino);

        $r = $this->importar($destino);
        $this->assertSame(0, $r->conflictos);
        $this->assertSame(0, $r->actualizadas);
        $this->assertSame($r->procesadas, $r->sinCambios);
        $this->assertSame(2, $this->nota()->version);
    }

    public function test_comando_muestra_conflictos_y_acepta_sobrescribir_panel(): void
    {
        $dir = $this->copia();
        $this->importar($dir);
        $this->editarEnWeb($this->nota(), "Contenido escrito en la web.\n");
        $this->cambiarArchivo($dir);

        $this->artisan('boveda:importar', ['boveda' => 'clientes', 'ruta' => $dir])
            ->expectsOutputToContain('Conflictos')
            ->expectsOutputToContain(self::RUTA)
            ->assertExitCode(0);
        $this->assertSame(2, $this->nota()->version);

        $this->artisan('boveda:importar', ['boveda' => 'clientes', 'ruta' => $dir, '--sobrescribir-panel' => true])
            ->assertExitCode(0);
        $this->assertSame(3, $this->nota()->version);
    }

    public function test_nota_archivada_desde_el_panel_no_se_reactiva_al_reimportar(): void
    {
        $dir = $this->copia();
        $this->importar($dir);

        (new \App\Services\Boveda\EditorNotas())->archivar($this->nota());
        $this->assertSame(BovedaNota::ESTADO_ARCHIVADA, $this->nota()->estado);

        $this->importar($dir);
        $this->assertSame(BovedaNota::ESTADO_ARCHIVADA, $this->nota()->estado, 'El reimport no debe reactivar lo archivado en la web.');

        $this->importar($dir, ['sobrescribir_panel' => true]);
        $this->assertSame(BovedaNota::ESTADO_ACTIVA, $this->nota()->estado);
    }
}
