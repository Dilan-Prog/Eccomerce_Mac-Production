<?php

namespace Tests\Feature\Boveda;

use App\Models\BovedaNota;
use App\Models\BovedaVersion;
use App\Services\Boveda\ExportadorObsidian;
use App\Services\Boveda\ImportadorObsidian;
use App\Services\Boveda\ZipSimple;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use InvalidArgumentException;
use Tests\Support\CreatesBovedaTables;
use Tests\Support\LeeZip;
use Tests\TestCase;
use ZipArchive;

/**
 * Exportador a Obsidian (docs/boveda/01-diseno.md §9.3): .md por nota activa, ida y vuelta con el
 * importador (todo sin_cambios), rutas seguras, nombres con acentos y .zip (ZipArchive o ZipSimple).
 */
class ExportadorObsidianTest extends TestCase
{
    use CreatesBovedaTables;
    use LeeZip;

    /** @var string[] */
    private array $temporales = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepareBovedaTables();
        config(['boveda.exportar_dir' => $this->temporal()]);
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
        $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'boveda_exp_' . bin2hex(random_bytes(6));
        $this->temporales[] = $dir;

        return $dir;
    }

    private function importarFixture(string $boveda): void
    {
        $r = (new ImportadorObsidian())->importar($boveda, base_path("tests/fixtures/boveda/{$boveda}"));
        $this->assertNull($r->fallo);
        $this->assertSame([], $r->errores);
    }

    /** @return array<string, string> ruta relativa sin .md => contenido */
    private function leerCarpeta(string $dir): array
    {
        $archivos = [];
        $largo = strlen(str_replace('\\', '/', $dir)) + 1;
        foreach (File::allFiles($dir) as $f) {
            $rel = substr(str_replace('\\', '/', $f->getPathname()), $largo);
            $archivos[$rel] = File::get($f->getPathname());
        }
        ksort($archivos);

        return $archivos;
    }

    // ------------------------------------------------------------------ exportar

    public function test_exporta_una_md_por_nota_activa_con_acentos_y_sensibles(): void
    {
        $this->importarFixture('tecnica');
        BovedaNota::query()->where('ruta', '10 Equipos/501302')->update(['estado' => BovedaNota::ESTADO_ARCHIVADA]);

        $destino = $this->temporal();
        $r = (new ExportadorObsidian())->exportar('tecnica', $destino);

        $activas = BovedaNota::query()->where('boveda', 'tecnica')->where('estado', 'activa')->count();
        $this->assertSame($activas, $r['notas']);
        $this->assertSame(0, $r['omitidas']);
        $this->assertSame([], $r['errores']);
        $this->assertGreaterThan(0, $r['sensibles'], 'Las sensibles también se exportan (es interno).');
        $this->assertGreaterThan(0, $r['paginas']);

        $archivos = $this->leerCarpeta($destino);
        $this->assertCount($activas, $archivos);
        $this->assertArrayHasKey('20 Categorías/Controladores.md', $archivos, 'Nombre con acento (UTF-8 en Windows).');
        $this->assertFileExists($destino . '/20 Categorías/Controladores.md');
        $this->assertArrayHasKey('80 Texto de manuales/GUIAS DE SELECCION HPS - ENRAF - Price list V13.md', $archivos);
        $this->assertArrayNotHasKey('10 Equipos/501302.md', $archivos, 'Las archivadas no se exportan.');
        $this->assertArrayNotHasKey('_sistema/Notas internas.md', $archivos);

        $manual = $archivos['80 Texto de manuales/Controladores - DC2500 - UDC2500 Controller Specification.md'];
        $this->assertStringContainsString('## Pág. 1', $manual);
        $this->assertStringContainsString('~~~~text', $manual);
    }

    public function test_ida_y_vuelta_tecnica_reimportar_lo_exportado_queda_sin_cambios(): void
    {
        $this->importarFixture('tecnica');
        $versiones = BovedaVersion::query()->count();
        $rotos = (new ImportadorObsidian())->importar('tecnica', base_path('tests/fixtures/boveda/tecnica'))->enlacesRotos;

        $destino = $this->temporal();
        $export = (new ExportadorObsidian())->exportar('tecnica', $destino);

        $r = (new ImportadorObsidian())->importar('tecnica', $destino);

        $this->assertSame([], $r->errores);
        $this->assertSame($export['notas'], $r->encontradas);
        $this->assertSame(0, $r->nuevas);
        $this->assertSame(0, $r->actualizadas);
        $this->assertSame(0, $r->archivadas);
        $this->assertSame(0, $r->conflictos);
        $this->assertSame($export['notas'], $r->sinCambios);
        $this->assertGreaterThan(0, $r->equivalentes, 'Algunas notas cambian de formato YAML pero no de contenido.');
        $this->assertSame($rotos, $r->enlacesRotos);
        $this->assertSame($versiones, BovedaVersion::query()->count(), 'No se crean versiones nuevas.');

        // La segunda vez ya coincide el hash (se guardó el del archivo exportado).
        $r2 = (new ImportadorObsidian())->importar('tecnica', $destino);
        $this->assertSame(0, $r2->equivalentes);
        $this->assertSame($export['notas'], $r2->sinCambios);

        // Y volver a la carpeta original de Obsidian tampoco cambia nada.
        $r3 = (new ImportadorObsidian())->importar('tecnica', base_path('tests/fixtures/boveda/tecnica'));
        $this->assertSame(0, $r3->actualizadas);
        $this->assertSame(0, $r3->nuevas);
    }

    public function test_ida_y_vuelta_clientes_y_dry_run_igual(): void
    {
        $this->importarFixture('clientes');
        $ordenAntes = BovedaNota::query()->where('boveda', 'clientes')->orderBy('id')->pluck('orden', 'ruta')->all();

        $destino = $this->temporal();
        $export = (new ExportadorObsidian())->exportar('clientes', $destino);

        $dry = (new ImportadorObsidian())->importar('clientes', $destino, ['dry_run' => true]);
        $original = (new ImportadorObsidian())->importar('clientes', base_path('tests/fixtures/boveda/clientes'), ['dry_run' => true]);
        $this->assertSame($original->procesadas, $dry->procesadas);
        $this->assertSame($original->enlaces, $dry->enlaces);
        $this->assertSame($original->enlacesRotos, $dry->enlacesRotos);
        $this->assertSame(0, $dry->conflictos);

        $r = (new ImportadorObsidian())->importar('clientes', $destino);
        $this->assertSame($export['notas'], $r->sinCambios);
        $this->assertSame(0, $r->actualizadas + $r->nuevas + $r->archivadas + $r->conflictos);
        $this->assertSame($ordenAntes, BovedaNota::query()->where('boveda', 'clientes')->orderBy('id')->pluck('orden', 'ruta')->all());
    }

    // ------------------------------------------------------------------ rutas seguras

    public function test_ruta_segura(): void
    {
        $this->assertSame('20 Categorías/Controladores', ExportadorObsidian::rutaSegura('20 Categorías/Controladores'));
        $this->assertSame('a/b', ExportadorObsidian::rutaSegura('a\\b'));

        foreach (['', '..', '../x', 'a/../../x', 'a/./b', '/etc/passwd', '\\\\server\\x', 'C:/Windows/x', 'C:x', 'a//b', 'a/ /b', "a\0b", 'a/b?', 'x:y'] as $mala) {
            $this->assertNull(ExportadorObsidian::rutaSegura($mala), "Debió rechazar: {$mala}");
        }
    }

    public function test_nota_con_ruta_peligrosa_se_omite_y_no_escribe_fuera(): void
    {
        $this->importarFixture('clientes');
        $nota = BovedaNota::query()->where('boveda', 'clientes')->firstOrFail();
        DB::table('boveda_notas')->where('id', $nota->id)->update(['ruta' => '../../fuera']);

        $base = $this->temporal();
        $destino = $base . '/a/b';
        $r = (new ExportadorObsidian())->exportar('clientes', $destino);

        $this->assertSame(1, $r['omitidas']);
        $this->assertStringContainsString('../../fuera', $r['errores'][0]);
        $this->assertFileDoesNotExist($base . '/fuera.md');
    }

    public function test_boveda_invalida(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new ExportadorObsidian())->exportar('otra', $this->temporal());
    }

    // ------------------------------------------------------------------ zip

    public function test_zip_simple_abre_y_coincide_con_la_carpeta(): void
    {
        $this->importarFixture('tecnica');
        $exportador = new ExportadorObsidian();

        $carpeta = $this->temporal();
        $exportador->exportar('tecnica', $carpeta);
        $esperado = $this->leerCarpeta($carpeta);

        $zip = $exportador->zip('tecnica', false);
        $this->assertFileExists($zip);
        $this->assertStringStartsWith(str_replace('\\', '/', config('boveda.exportar_dir')), str_replace('\\', '/', $zip));
        $this->assertMatchesRegularExpression('/boveda-tecnica-\d{8}-\d{6}-[0-9a-f]{8}\.zip$/', $zip);

        $entradas = $this->leerZip(File::get($zip));
        $this->assertSame(array_keys($esperado), array_keys($entradas));
        foreach ($entradas as $nombre => $e) {
            $this->assertTrue($e['utf8'], "Falta la bandera UTF-8 en {$nombre}.");
            $this->assertSame(8, $e['metodo']);
            $this->assertSame($esperado[$nombre], $e['contenido'], "Contenido distinto en {$nombre}.");
        }
        $this->assertArrayHasKey('20 Categorías/Controladores.md', $entradas);

        // No quedan carpetas temporales, solo el zip.
        $restos = array_map('basename', File::directories(config('boveda.exportar_dir')));
        $this->assertSame([], $restos);
    }

    public function test_zip_con_ziparchive_si_existe(): void
    {
        if (!class_exists(ZipArchive::class)) {
            $this->markTestSkipped('Este PHP no trae la extensión zip (se usa ZipSimple).');
        }

        $this->importarFixture('clientes');
        $zip = (new ExportadorObsidian())->zip('clientes', true);
        $za = new ZipArchive();
        $this->assertTrue($za->open($zip) === true);
        $this->assertSame(BovedaNota::query()->where('boveda', 'clientes')->where('estado', 'activa')->count(), $za->numFiles);
        $za->close();
        $this->assertNotEmpty($this->leerZip(File::get($zip)));
    }

    public function test_zip_simple_archivo_grande_y_vacio(): void
    {
        $dir = $this->temporal();
        File::ensureDirectoryExists($dir);
        $grande = str_repeat("Línea de manual con texto repetido 0123456789\n", 80000) . random_bytes(300000);
        File::put($dir . '/grande.bin', $grande);

        $zip = new ZipSimple($dir . '/prueba.zip');
        $zip->agregarArchivo($dir . '/grande.bin', 'carpeta/grande.bin');
        $zip->agregarTexto('vacío.md', '');
        $zip->agregarTexto('ñandú/nota.md', "# Hola\n");
        $this->assertSame(3, $zip->cerrar());

        $entradas = $this->leerZip(File::get($dir . '/prueba.zip'));
        $this->assertSame(['carpeta/grande.bin', 'vacío.md', 'ñandú/nota.md'], array_keys($entradas));
        $this->assertSame($grande, $entradas['carpeta/grande.bin']['contenido']);
        $this->assertSame('', $entradas['vacío.md']['contenido']);
    }

    public function test_limpia_exportaciones_de_mas_de_un_dia(): void
    {
        $dir = config('boveda.exportar_dir');
        File::ensureDirectoryExists($dir . '/boveda-tecnica-viejo');
        File::put($dir . '/boveda-clientes-viejo.zip', 'x');
        File::put($dir . '/boveda-clientes-nuevo.zip', 'x');
        File::put($dir . '/otro-archivo.zip', 'x');
        $hace2dias = time() - 2 * 86400;
        touch($dir . '/boveda-clientes-viejo.zip', $hace2dias);
        touch($dir . '/boveda-tecnica-viejo', $hace2dias);
        touch($dir . '/otro-archivo.zip', $hace2dias);

        $this->assertSame(2, (new ExportadorObsidian())->limpiarViejos());
        $this->assertFileDoesNotExist($dir . '/boveda-clientes-viejo.zip');
        $this->assertDirectoryDoesNotExist($dir . '/boveda-tecnica-viejo');
        $this->assertFileExists($dir . '/boveda-clientes-nuevo.zip');
        $this->assertFileExists($dir . '/otro-archivo.zip', 'Solo borra lo que empieza con "boveda-".');
    }

    // ------------------------------------------------------------------ comando

    public function test_comando_boveda_exportar(): void
    {
        $this->importarFixture('clientes');
        $destino = $this->temporal();

        $this->artisan('boveda:exportar', ['boveda' => 'clientes', 'destino' => $destino])
            ->expectsOutputToContain('Listo.')
            ->assertExitCode(0);
        $this->assertFileExists($destino . '/10 Reglas/Cuándo pasar a humano.md');

        $carpetaZip = $this->temporal();
        $this->artisan('boveda:exportar', ['boveda' => 'clientes', 'destino' => $carpetaZip, '--zip' => true])
            ->expectsOutputToContain('Zip:')
            ->assertExitCode(0);
        $zips = glob($carpetaZip . '/boveda-clientes-*.zip');
        $this->assertCount(1, $zips);
        $this->assertArrayHasKey('10 Reglas/Cuándo pasar a humano.md', $this->leerZip(File::get($zips[0])));

        $this->artisan('boveda:exportar', ['boveda' => 'clientes'])->assertExitCode(1);
        $this->artisan('boveda:exportar', ['boveda' => 'nada', 'destino' => $destino])->assertExitCode(1);
    }
}
