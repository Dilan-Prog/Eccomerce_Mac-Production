<?php

namespace Tests\Feature\Boveda;

use App\Models\BovedaEnlace;
use App\Models\BovedaNota;
use App\Models\BovedaPagina;
use App\Models\BovedaVersion;
use App\Services\Boveda\ImportadorObsidian;
use App\Services\Boveda\NotaParseada;
use App\Services\Boveda\NotaParser;
use App\Services\Boveda\ResultadoImportacion;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Tests\Support\CreatesBovedaTables;
use Tests\TestCase;

/**
 * Importador de Obsidian contra las mini bóvedas de tests/fixtures/boveda (docs/boveda/01-diseno.md §4.3-4.5).
 * Cada prueba trabaja sobre una copia temporal para poder modificar y borrar archivos.
 */
class ImportadorObsidianTest extends TestCase
{
    use CreatesBovedaTables;

    private const TECNICA_MD = 12;
    private const CLIENTES_MD = 10;
    private const TECNICA_ROTOS = 3;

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

    private function copia(string $boveda): string
    {
        $destino = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'boveda_test_' . bin2hex(random_bytes(6));
        $this->assertTrue(File::copyDirectory(base_path("tests/fixtures/boveda/{$boveda}"), $destino));
        $this->temporales[] = $destino;

        return $destino;
    }

    private function importar(string $boveda, string $dir, array $opciones = [], ?NotaParser $parser = null): ResultadoImportacion
    {
        return (new ImportadorObsidian($parser))->importar($boveda, $dir, $opciones);
    }

    private function nota(string $ruta, string $boveda = BovedaNota::BOVEDA_TECNICA): BovedaNota
    {
        return BovedaNota::query()
            ->where('boveda', $boveda)
            ->where('ruta_hash', BovedaNota::hashRuta($ruta))
            ->firstOrFail();
    }

    private function enlace(BovedaNota $origen, string $destinoTexto, ?string $tipo = null): BovedaEnlace
    {
        $q = BovedaEnlace::query()->where('origen_id', $origen->id)->where('destino_texto', $destinoTexto);
        if ($tipo !== null) {
            $q->where('tipo', $tipo);
        }

        return $q->firstOrFail();
    }

    // -------------------------------------------------------------------------------------------

    public function test_primera_importacion_tecnica(): void
    {
        $r = $this->importar('tecnica', $this->copia('tecnica'));

        $this->assertSame([], $r->errores);
        $this->assertNull($r->fallo);
        $this->assertSame(self::TECNICA_MD, $r->encontradas);
        $this->assertSame(self::TECNICA_MD, $r->nuevas);
        $this->assertSame(0, $r->actualizadas + $r->sinCambios + $r->archivadas);
        $this->assertSame(2, $r->excluidas, '_sistema/Notas internas.md + Equipos.base');
        $this->assertSame(2, $r->sensibles);
        $this->assertSame(1, $r->vacias);
        $this->assertSame(3, $r->noIndexables);
        $this->assertSame(8, $r->paginas);
        $this->assertSame(self::TECNICA_ROTOS, $r->enlacesRotos);

        $this->assertSame(self::TECNICA_MD, BovedaNota::count());
        $this->assertSame(self::TECNICA_MD, BovedaVersion::where('version', 1)->where('origen', BovedaVersion::ORIGEN_IMPORTACION)->count());
        $this->assertSame(0, BovedaNota::where('ruta', 'like', '_sistema%')->count());

        $udc = $this->nota('10 Equipos/Honeywell UDC2500');
        $this->assertSame('Honeywell UDC2500', $udc->titulo);
        $this->assertSame('10 Equipos', $udc->carpeta);
        $this->assertSame('equipo', $udc->tipo);
        $this->assertSame('Honeywell', $udc->marca);
        $this->assertSame('UDC2500', $udc->modelo);
        $this->assertSame(',udc2500,dc2500,', $udc->modelos_norm);
        $this->assertSame('reemplazado por UDC2800', $udc->estado_comercial);
        $this->assertSame('[[Honeywell DC2800]]', $udc->frontmatter['reemplazo']);
        $this->assertSame(1, $udc->version);
        $this->assertTrue($udc->indexar);
        $this->assertFalse($udc->sensible);
        $this->assertSame(BovedaNota::ESTADO_ACTIVA, $udc->estado);
        $this->assertStringStartsWith('# Honeywell UDC2500', $udc->contenido);

        $inicio = $this->nota('Inicio');
        $this->assertNull($inicio->carpeta);
        $this->assertSame('indice', $inicio->tipo);

        $vacia = $this->nota('10 Equipos/501302');
        $this->assertFalse($vacia->indexar);
        $this->assertFalse($vacia->sensible);
        $this->assertSame('', $vacia->contenido);
    }

    public function test_paginas_de_texto_de_manual(): void
    {
        $this->importar('tecnica', $this->copia('tecnica'));

        $spec = $this->nota('80 Texto de manuales/Controladores - DC2500 - UDC2500 Controller Specification');
        $this->assertSame('texto-manual', $spec->tipo);
        $this->assertSame([1, 2, 3], $spec->paginas->pluck('numero')->all());
        $this->assertStringNotContainsString('Pág.', $spec->contenido);
        $this->assertStringContainsString('Page 1 of 3', $spec->paginas[0]->texto);
        $this->assertStringNotContainsString('~~~~', $spec->paginas[0]->texto);
        $this->assertStringContainsString('## Pág. 99', $spec->paginas[1]->texto, 'Dentro del fence no es encabezado');
        $this->assertStringContainsString('## Otro encabezado', $spec->paginas[1]->texto);
        $this->assertSame('Ordering information.', $spec->paginas[2]->texto);

        $hc900 = $this->nota('80 Texto de manuales/6) Modular Systems - HC 900 Hybrid Controller - Check out the New R630 HC900 Release');
        $this->assertSame([1, 2], $hc900->paginas->pluck('numero')->all());
        $this->assertSame('New R630 release notes.', $hc900->paginas[1]->texto);

        // La versión de un texto-manual guarda contenido + frontmatter, no las páginas.
        $version = $spec->versiones()->first();
        $this->assertStringNotContainsString('Ordering information', $version->contenido);
        $this->assertSame('texto-manual', $version->frontmatter['tipo']);
    }

    public function test_enlaces_resueltos_externos_frontmatter_y_rotos(): void
    {
        $this->importar('tecnica', $this->copia('tecnica'));

        $udc = $this->nota('10 Equipos/Honeywell UDC2500');
        $dc2800 = $this->nota('10 Equipos/Honeywell DC2800');
        $spec = $this->nota('80 Texto de manuales/Controladores - DC2500 - UDC2500 Controller Specification');
        $inicio = $this->nota('Inicio');
        $controladores = $this->nota('20 Categorías/Controladores');
        $fichaEquipos = $this->nota('10 Equipos/Ficha duplicada');
        $fichaCategorias = $this->nota('20 Categorías/Ficha duplicada');

        // reemplazo: "[[Honeywell DC2800]]" en el frontmatter.
        $reemplazo = $this->enlace($udc, 'Honeywell DC2800', BovedaEnlace::TIPO_FRONTMATTER);
        $this->assertSame('reemplazo', $reemplazo->campo);
        $this->assertSame($dc2800->id, $reemplazo->destino_id);
        $this->assertSame($dc2800->id, $this->enlace($udc, 'Honeywell DC2800', BovedaEnlace::TIPO_NOTA)->destino_id);

        // 90 Biblioteca/… = externo, sin destino.
        $externos = BovedaEnlace::where('origen_id', $udc->id)->where('tipo', BovedaEnlace::TIPO_EXTERNO)->get();
        $this->assertCount(3, $externos);
        $this->assertTrue($externos->every(fn ($e) => $e->destino_id === null));

        // Por ruta exacta y roto.
        $this->assertSame($spec->id, $this->enlace($udc, '80 Texto de manuales/Controladores - DC2500 - UDC2500 Controller Specification')->destino_id);
        $roto = $this->enlace($udc, '80 Texto de manuales/Controladores - DC2500 - manual no extraido');
        $this->assertNull($roto->destino_id);
        $this->assertSame('buscar texto', $roto->alias);

        // Por título, con desempate: misma carpeta del origen; si no, la ruta más corta.
        $this->assertSame($fichaCategorias->id, $this->enlace($controladores, 'Ficha duplicada')->destino_id);
        $this->assertSame($fichaEquipos->id, $this->enlace($inicio, 'Ficha duplicada')->destino_id);
        $this->assertSame($controladores->id, $this->enlace($inicio, 'Controladores')->destino_id);

        // Embed ![[X]] cuenta; [[#ancla]], fences, código en línea y %% %% no.
        $this->assertSame($udc->id, $this->enlace($dc2800, 'Honeywell UDC2500')->destino_id);
        $this->assertEqualsCanonicalizing(
            ['Honeywell UDC2500', 'Nota que no existe'],
            BovedaEnlace::where('origen_id', $dc2800->id)->pluck('destino_texto')->all()
        );
        $this->assertNull($this->enlace($inicio, '10 Equipos/Equipos.base')->destino_id);

        // Los encabezados de página no generan enlaces; el texto agregado entre páginas sí.
        $this->assertSame(0, BovedaEnlace::where('ancla', 'like', 'page=%')->count());
        $this->assertSame($udc->id, $this->enlace($spec, 'Honeywell UDC2500')->destino_id);
        $this->assertSame(0, BovedaEnlace::where('destino_texto', 'No es enlace')->count());

        // Entrantes: Inicio, el embed de DC2800 y el texto agregado del manual (_sistema no se importa).
        $this->assertSame(3, $udc->enlacesEntrantes()->where('tipo', '!=', BovedaEnlace::TIPO_EXTERNO)->count());
    }

    public function test_reimportar_sin_cambios_y_forzar(): void
    {
        $dir = $this->copia('tecnica');
        $this->importar('tecnica', $dir);

        $r = $this->importar('tecnica', $dir);
        $this->assertSame([], $r->errores);
        $this->assertSame(0, $r->nuevas);
        $this->assertSame(0, $r->actualizadas);
        $this->assertSame(self::TECNICA_MD, $r->sinCambios);
        $this->assertSame(self::TECNICA_ROTOS, $r->enlacesRotos);
        $this->assertSame(self::TECNICA_MD, BovedaVersion::count());

        $enlacesAntes = BovedaEnlace::count();
        $r = $this->importar('tecnica', $dir, ['forzar' => true]);
        $this->assertSame(self::TECNICA_MD, $r->reescritas);
        $this->assertSame(self::TECNICA_MD, BovedaVersion::count(), '--forzar no crea versiones');
        $this->assertSame(1, (int) BovedaNota::max('version'));
        $this->assertSame(8, BovedaPagina::count());
        $this->assertSame($enlacesAntes, BovedaEnlace::count());
        $this->assertSame(self::TECNICA_ROTOS, $r->enlacesRotos);
    }

    public function test_cambio_de_contenido_sube_version(): void
    {
        $dir = $this->copia('tecnica');
        $this->importar('tecnica', $dir);

        $ruta = $dir . '/10 Equipos/Honeywell UDC2500.md';
        file_put_contents($ruta, str_replace('Controlador de un lazo', 'Controlador de un lazo (editado)', file_get_contents($ruta)));
        $manual = $dir . '/80 Texto de manuales/Controladores - DC2500 - UDC2500 Controller Specification.md';
        file_put_contents($manual, str_replace('Ordering information.', 'Ordering information v2.', file_get_contents($manual)));

        $r = $this->importar('tecnica', $dir);

        $this->assertSame([], $r->errores);
        $this->assertSame(2, $r->actualizadas);
        $this->assertSame(self::TECNICA_MD - 2, $r->sinCambios);

        $udc = $this->nota('10 Equipos/Honeywell UDC2500');
        $this->assertSame(2, $udc->version);
        $this->assertSame([2, 1], $udc->versiones->pluck('version')->all());
        $v2 = $udc->versiones->first();
        $this->assertSame(BovedaVersion::ORIGEN_IMPORTACION, $v2->origen);
        $this->assertStringContainsString('(editado)', $v2->contenido);
        $this->assertSame($udc->hash_contenido, $v2->hash_contenido);

        $spec = $this->nota('80 Texto de manuales/Controladores - DC2500 - UDC2500 Controller Specification');
        $this->assertSame(2, $spec->version);
        $this->assertSame('Ordering information v2.', $spec->paginas()->where('numero', 3)->value('texto'));
        $this->assertSame(3, $spec->paginas()->count());

        // Los enlaces se reemplazaron y se volvieron a resolver.
        $this->assertSame(
            $this->nota('10 Equipos/Honeywell DC2800')->id,
            $this->enlace($udc, 'Honeywell DC2800', BovedaEnlace::TIPO_FRONTMATTER)->destino_id
        );
    }

    public function test_archiva_faltantes_y_reactiva_con_el_mismo_hash(): void
    {
        $dir = $this->copia('tecnica');
        $this->importar('tecnica', $dir);

        $ruta = $dir . '/10 Equipos/Honeywell DC2800.md';
        $original = file_get_contents($ruta);
        unlink($ruta);

        $r = $this->importar('tecnica', $dir);
        $this->assertSame([], $r->errores);
        $this->assertSame(1, $r->archivadas);
        $dc2800 = $this->nota('10 Equipos/Honeywell DC2800');
        $this->assertSame(BovedaNota::ESTADO_ARCHIVADA, $dc2800->estado);

        // Los enlaces que apuntaban a la archivada quedan sin destino (cuerpo + reemplazo).
        $udc = $this->nota('10 Equipos/Honeywell UDC2500');
        $this->assertNull($this->enlace($udc, 'Honeywell DC2800', BovedaEnlace::TIPO_FRONTMATTER)->destino_id);
        // +2 (cuerpo y reemplazo de UDC2500) −1 (el roto de DC2800 ya no cuenta: su origen está archivado).
        $this->assertSame(self::TECNICA_ROTOS + 1, $r->enlacesRotos);

        // Vuelve con el mismo contenido → se reactiva sin subir versión.
        file_put_contents($ruta, $original);
        $r = $this->importar('tecnica', $dir);

        $this->assertSame(1, $r->reactivadas);
        $this->assertSame(0, $r->nuevas + $r->actualizadas);
        $dc2800->refresh();
        $this->assertSame(BovedaNota::ESTADO_ACTIVA, $dc2800->estado);
        $this->assertSame(1, $dc2800->version);
        $this->assertSame(1, $dc2800->versiones()->count());
        $this->assertSame($dc2800->id, $this->enlace($udc, 'Honeywell DC2800', BovedaEnlace::TIPO_FRONTMATTER)->destino_id);
        $this->assertSame(self::TECNICA_ROTOS, $r->enlacesRotos);
    }

    public function test_salvaguarda_del_20_por_ciento(): void
    {
        $dir = $this->copia('tecnica');
        File::makeDirectory($dir . '/30 Extra');
        for ($i = 1; $i <= 15; $i++) {
            file_put_contents($dir . "/30 Extra/Nota {$i}.md", "---\ntipo: equipo\n---\n# Nota {$i}\n");
        }

        $r = $this->importar('tecnica', $dir);
        $this->assertSame(self::TECNICA_MD + 15, $r->nuevas);

        File::deleteDirectory($dir . '/30 Extra');

        // 15 de 27 (> 10 notas y > 20 %): no archiva nada y lo reporta.
        $r = $this->importar('tecnica', $dir);
        $this->assertSame(0, $r->archivadas);
        $this->assertTrue($r->archivadoBloqueado);
        $this->assertStringContainsString('Salvaguarda', implode(' ', $r->avisos));
        $this->assertSame(self::TECNICA_MD + 15, BovedaNota::activas()->count());

        // --forzar-archivado lo permite.
        $r = $this->importar('tecnica', $dir, ['forzar_archivado' => true]);
        $this->assertSame(15, $r->archivadas);
        $this->assertSame(self::TECNICA_MD, BovedaNota::activas()->count());
    }

    public function test_sin_archivar_y_limite_no_archivan(): void
    {
        $dir = $this->copia('tecnica');
        $this->importar('tecnica', $dir);
        unlink($dir . '/20 Categorías/Ficha duplicada.md');

        $r = $this->importar('tecnica', $dir, ['archivar_faltantes' => false]);
        $this->assertSame(0, $r->archivadas);

        $r = $this->importar('tecnica', $dir, ['limite' => 3]);
        $this->assertSame(3, $r->procesadas);
        $this->assertSame(0, $r->archivadas);
        $this->assertSame(BovedaNota::ESTADO_ACTIVA, $this->nota('20 Categorías/Ficha duplicada')->estado);
    }

    public function test_error_en_un_archivo_no_detiene_ni_archiva(): void
    {
        $dir = $this->copia('tecnica');
        $this->importar('tecnica', $dir);
        unlink($dir . '/20 Categorías/Ficha duplicada.md');
        file_put_contents($dir . '/Nueva.md', "# Nueva\n");

        $parserQueFalla = new class () extends NotaParser {
            public function parse(string $rutaRelativa, string $raw): NotaParseada
            {
                if (NotaParser::normalizarRuta($rutaRelativa) === '20 Categorías/Controladores') {
                    throw new RuntimeException('falla simulada');
                }

                return parent::parse($rutaRelativa, $raw);
            }
        };

        $r = $this->importar('tecnica', $dir, [], $parserQueFalla);

        $this->assertCount(1, $r->errores);
        $this->assertStringContainsString('20 Categorías/Controladores: falla simulada', $r->errores[0]);
        $this->assertSame(1, $r->nuevas, 'Los demás archivos sí se procesan');
        $this->assertSame(0, $r->archivadas);
        $this->assertStringContainsString('hubo errores', implode(' ', $r->avisos));
        $this->assertSame(BovedaNota::ESTADO_ACTIVA, $this->nota('20 Categorías/Ficha duplicada')->estado);
        $this->assertTrue($r->tieneErrores());
    }

    public function test_sensibles_se_recalculan_en_cada_corrida(): void
    {
        $dir = $this->copia('tecnica');
        $this->importar('tecnica', $dir);

        $enraf = $this->nota('80 Texto de manuales/GUIAS DE SELECCION HPS - ENRAF - Price list V13');
        $this->assertTrue($enraf->sensible);
        $this->assertFalse($enraf->indexar);

        $herramientas = $this->nota('80 Texto de manuales/4) Flujo - Herramientas de Cotizacion - FlowProductSelection');
        $this->assertFalse($herramientas->sensible);
        $this->assertTrue($herramientas->indexar);

        $cotizacion = $this->nota('80 Texto de manuales/Formato de cotizacion de ejemplo');
        $this->assertTrue($cotizacion->sensible, 'Página 1 con COTIZACIÓN + Cliente');
        $this->assertFalse($cotizacion->indexar);

        // Si cambia la config, se recalcula aunque el hash no cambie.
        config(['boveda.patrones_sensibles' => []]);
        $r = $this->importar('tecnica', $dir);
        $this->assertSame(self::TECNICA_MD, $r->sinCambios);
        $this->assertSame(1, $r->sensibles);
        $enraf->refresh();
        $this->assertFalse($enraf->sensible);
        $this->assertTrue($enraf->indexar);
        $this->assertSame(1, $enraf->version);
    }

    public function test_clientes_orden_aplica_y_pasar_a_humano(): void
    {
        $r = $this->importar('clientes', $this->copia('clientes'));

        $this->assertSame([], $r->errores);
        $this->assertSame(self::CLIENTES_MD, $r->nuevas);
        $this->assertSame(1, $r->excluidas, 'Plantillas/');
        $this->assertSame(0, $r->enlacesRotos);

        $orden = BovedaNota::deBoveda('clientes')->pluck('orden', 'titulo')->all();
        $this->assertSame([
            'Frases base' => 10,
            'Tono de Maximiliano' => 11,
            'Cuándo pasar a humano' => 22,
            'Reglas firmes' => 23,
            'Datos de la empresa' => 34,
            'Agradecimiento y cierre' => 45,
            'Cotización completa' => 46,
            'Saludo o primer contacto sin producto' => 47,
            'Conversaciones modelo' => 58,
            'Inicio' => null,
        ], array_merge(array_fill_keys([
            'Frases base', 'Tono de Maximiliano', 'Cuándo pasar a humano', 'Reglas firmes', 'Datos de la empresa',
            'Agradecimiento y cierre', 'Cotización completa', 'Saludo o primer contacto sin producto', 'Conversaciones modelo', 'Inicio',
        ], 'falta'), $orden));

        $cotizacion = $this->nota('20 Situaciones/Cotización completa', 'clientes');
        $this->assertSame(['cotizacion', 'refaccion'], $cotizacion->aplica);
        $this->assertTrue($cotizacion->pasar_a_humano);
        $this->assertSame('20 Situaciones', $cotizacion->carpeta);

        $cierre = $this->nota('20 Situaciones/Agradecimiento y cierre', 'clientes');
        $this->assertSame(['cierre', 'agradecimiento'], $cierre->aplica);
        $this->assertFalse($cierre->pasar_a_humano);

        // Las bóvedas no se mezclan: importar clientes no archiva técnica y viceversa.
        $this->importar('tecnica', $this->copia('tecnica'));
        $this->assertSame(self::CLIENTES_MD, BovedaNota::deBoveda('clientes')->activas()->count());
    }

    public function test_orden_se_recalcula_al_archivar(): void
    {
        $dir = $this->copia('clientes');
        $this->importar('clientes', $dir);
        unlink($dir . '/00 Estilo/Frases base.md');

        $r = $this->importar('clientes', $dir);

        $this->assertSame(1, $r->archivadas);
        $this->assertNull($this->nota('00 Estilo/Frases base', 'clientes')->orden);
        $this->assertSame(10, $this->nota('00 Estilo/Tono de Maximiliano', 'clientes')->orden);
        $this->assertSame(21, $this->nota('10 Reglas/Cuándo pasar a humano', 'clientes')->orden);
    }

    public function test_dry_run_no_escribe_nada(): void
    {
        DB::enableQueryLog();
        $r = $this->importar('tecnica', $this->copia('tecnica'), ['dry_run' => true]);
        $consultas = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertSame([], $consultas, 'El dry-run no debe tocar la BD');
        $this->assertSame([], $r->errores);
        $this->assertSame(self::TECNICA_MD, $r->procesadas);
        $this->assertSame(2, $r->sensibles);
        $this->assertSame(8, $r->paginas);
        $this->assertSame(self::TECNICA_ROTOS, $r->enlacesRotos);
        $this->assertSame(0, $r->nuevas);
        $this->assertSame(0, BovedaNota::count());
        $this->assertSame(0, BovedaEnlace::count());
    }

    public function test_carpeta_inexistente_o_sin_md_falla_sin_tocar_nada(): void
    {
        $r = $this->importar('tecnica', sys_get_temp_dir() . '/no-existe-' . bin2hex(random_bytes(4)));
        $this->assertNotNull($r->fallo);
        $this->assertTrue($r->tieneErrores());

        $dir = $this->copia('tecnica');
        $this->importar('tecnica', $dir);

        // Una carpeta con solo .obsidian y _sistema: no hay .md importables → no archiva todo.
        $vacia = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'boveda_test_' . bin2hex(random_bytes(6));
        $this->temporales[] = $vacia;
        File::copyDirectory($dir . '/.obsidian', $vacia . '/.obsidian');
        File::copyDirectory($dir . '/_sistema', $vacia . '/_sistema');

        $r = $this->importar('tecnica', $vacia);
        $this->assertStringContainsString('.md', (string) $r->fallo);
        $this->assertSame(self::TECNICA_MD, BovedaNota::activas()->count());

        $r = $this->importar('otra', $dir);
        $this->assertStringContainsString('Bóveda inválida', (string) $r->fallo);
    }

    public function test_comando_codigos_de_salida(): void
    {
        $dir = $this->copia('tecnica');

        $this->artisan('boveda:importar', ['boveda' => 'tecnica', 'ruta' => $dir, '--dry-run' => true])
            ->expectsOutputToContain('Dry-run')
            ->assertExitCode(0);
        $this->assertSame(0, BovedaNota::count());

        $this->artisan('boveda:importar', ['boveda' => 'tecnica', 'ruta' => $dir])->assertExitCode(0);
        $this->assertSame(self::TECNICA_MD, BovedaNota::count());

        $this->artisan('boveda:importar', ['boveda' => 'otra', 'ruta' => $dir])->assertExitCode(1);
        $this->artisan('boveda:importar', ['boveda' => 'tecnica', 'ruta' => $dir . '/no-existe'])->assertExitCode(1);
        $this->artisan('boveda:importar', ['boveda' => 'tecnica', 'ruta' => $dir, '--limit' => 'abc'])->assertExitCode(1);

        $parserQueFalla = new class () extends NotaParser {
            public function parse(string $rutaRelativa, string $raw): NotaParseada
            {
                throw new RuntimeException('falla simulada');
            }
        };
        $this->app->instance(ImportadorObsidian::class, new ImportadorObsidian($parserQueFalla));

        $this->artisan('boveda:importar', ['boveda' => 'tecnica', 'ruta' => $dir])
            ->expectsOutputToContain('falla simulada')
            ->assertExitCode(1);
    }
}
