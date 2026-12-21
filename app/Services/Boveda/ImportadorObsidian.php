<?php

namespace App\Services\Boveda;

use App\Models\BovedaEnlace;
use App\Models\BovedaNota;
use App\Models\BovedaVersion;
use Collator;
use FilesystemIterator;
use Illuminate\Support\Facades\DB;
use Normalizer;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use Throwable;

/**
 * Importa una bóveda de Obsidian (carpeta con .md) a las tablas boveda_*.
 * Ver docs/boveda/01-diseno.md §4.3 y §4.4.
 *
 * Reanudable: lo que no cambió se detecta por hash y no se vuelve a escribir.
 */
class ImportadorObsidian
{
    private const PAGINAS_POR_LOTE = 200;
    private const BYTES_POR_LOTE = 1048576; // 1 MB (max_allowed_packet)
    private const ENLACES_POR_LOTE = 500;
    private const IDS_POR_LOTE = 500;

    /** Salvaguarda de archivado: más de este % de las activas… */
    private const ARCHIVADO_MAX_PORCENTAJE = 0.20;
    /** …y más de estas notas. */
    private const ARCHIVADO_MAX_NOTAS = 10;

    /** Rango de tipo para la regla de `orden` de clientes (§4.4). Otros = 9. */
    private const RANGOS_ORDEN = ['estilo' => 1, 'regla' => 2, 'empresa' => 3, 'situacion' => 4, 'ejemplo' => 5];
    private const RANGO_OTROS = 9;
    private const TIPOS_SIN_ORDEN = ['indice', 'plantilla'];

    private NotaParser $parser;

    public function __construct(?NotaParser $parser = null)
    {
        $this->parser = $parser ?? new NotaParser();
    }

    /**
     * @param array{dry_run?: bool, limite?: ?int, forzar?: bool, archivar_faltantes?: bool, forzar_archivado?: bool} $opciones
     */
    public function importar(string $boveda, string $rutaRaiz, array $opciones = []): ResultadoImportacion
    {
        $inicio = microtime(true);
        $opciones += [
            'dry_run' => false,
            'limite' => null,
            'forzar' => false,
            'archivar_faltantes' => true,
            'forzar_archivado' => false,
        ];
        $limite = $opciones['limite'] !== null && (int) $opciones['limite'] > 0 ? (int) $opciones['limite'] : null;

        $resultado = new ResultadoImportacion();
        $resultado->boveda = $boveda;
        $resultado->dryRun = (bool) $opciones['dry_run'];

        if (!in_array($boveda, BovedaNota::bovedas(), true)) {
            $resultado->fallo = "Bóveda inválida: \"{$boveda}\". Usa " . implode(' o ', BovedaNota::bovedas()) . '.';
            return $resultado;
        }

        $raiz = rtrim(str_replace('\\', '/', $rutaRaiz), '/');
        if ($raiz === '' || !is_dir($raiz)) {
            $resultado->fallo = "La carpeta no existe: {$rutaRaiz}";
            return $resultado;
        }

        // 1-2. Lista completa de rutas encontradas (antes de procesar nada).
        $archivos = $this->listarArchivos($raiz, $resultado);
        if ($archivos === []) {
            $resultado->fallo = "La carpeta no tiene ningún archivo .md importable: {$rutaRaiz}";
            return $resultado;
        }
        $resultado->encontradas = count($archivos);

        $aProcesar = $limite !== null ? array_slice($archivos, 0, $limite, true) : $archivos;

        if ($resultado->dryRun) {
            $this->simular($aProcesar, $archivos, $resultado);
        } else {
            $this->ejecutar($boveda, $aProcesar, $archivos, $resultado, $opciones, $limite);
        }

        $resultado->segundos = round(microtime(true) - $inicio, 2);

        return $resultado;
    }

    // ---------------------------------------------------------------------------------------
    // Recorrido de archivos
    // ---------------------------------------------------------------------------------------

    /**
     * .md importables, ordenados por ruta: [ruta_hash => ['ruta' => ..., 'path' => ...]].
     *
     * @return array<string, array{ruta: string, path: string}>
     */
    private function listarArchivos(string $raiz, ResultadoImportacion $resultado): array
    {
        $excluir = [];
        foreach ((array) config('boveda.excluir_carpetas', []) as $carpeta) {
            $excluir[mb_strtolower((string) $carpeta)] = true;
        }

        $iterador = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($raiz, FilesystemIterator::SKIP_DOTS | FilesystemIterator::UNIX_PATHS),
            RecursiveIteratorIterator::LEAVES_ONLY,
            RecursiveIteratorIterator::CATCH_GET_CHILD
        );

        $encontrados = [];
        $largoRaiz = strlen($raiz) + 1;

        foreach ($iterador as $archivo) {
            if (!$archivo->isFile()) {
                continue;
            }

            $relativa = substr(str_replace('\\', '/', $archivo->getPathname()), $largoRaiz);
            $segmentos = explode('/', $relativa);
            $nombre = array_pop($segmentos);
            $esMd = strcasecmp(substr($nombre, -3), '.md') === 0;

            $enExcluida = false;
            foreach ($segmentos as $segmento) {
                if (isset($excluir[mb_strtolower($segmento)])) {
                    $enExcluida = true;
                    break;
                }
            }

            if ($enExcluida) {
                if ($esMd) {
                    $resultado->excluidas++;
                }
                continue;
            }

            if (!$esMd) {
                if ($nombre !== '' && $nombre[0] !== '.') {
                    $resultado->excluidas++; // .base, .bat, imágenes…
                }
                continue;
            }

            $ruta = NotaParser::normalizarRuta($relativa);
            $hash = BovedaNota::hashRuta($ruta);
            if (isset($encontrados[$hash])) {
                $resultado->agregarError($ruta, 'Ruta duplicada (solo cambia en mayúsculas/minúsculas) con "' . $encontrados[$hash]['ruta'] . '". Se omite.');
                continue;
            }

            $encontrados[$hash] = ['ruta' => $ruta, 'path' => $archivo->getPathname()];
        }

        uasort($encontrados, fn (array $a, array $b) => strcmp($a['ruta'], $b['ruta']));

        return $encontrados;
    }

    private function leerYParsear(array $info): NotaParseada
    {
        $raw = @file_get_contents($info['path']);
        if ($raw === false) {
            throw new RuntimeException('No se pudo leer el archivo.');
        }

        return $this->parser->parse($info['ruta'], $raw);
    }

    // ---------------------------------------------------------------------------------------
    // Sensibles (§4.3 paso 3)
    // ---------------------------------------------------------------------------------------

    /** La ruta (relativa, sin .md) coincide con `patrones_sensibles` o está en `rutas_sensibles`. */
    public function esRutaSensible(string $ruta): bool
    {
        $ruta = NotaParser::normalizarRuta($ruta);

        foreach ((array) config('boveda.patrones_sensibles', []) as $patron) {
            if (@preg_match((string) $patron, $ruta) === 1) {
                return true;
            }
        }

        $clave = self::clave($ruta);
        foreach ((array) config('boveda.rutas_sensibles', []) as $exacta) {
            if (self::clave(NotaParser::normalizarRuta((string) $exacta)) === $clave) {
                return true;
            }
        }

        return false;
    }

    /** Texto de la página 1 con `COTIZACIÓN` y además `RFC` o `Cliente` (cotización con datos de cliente). */
    public function esContenidoSensible(?string $textoPagina1): bool
    {
        if ($textoPagina1 === null || $textoPagina1 === '') {
            return false;
        }

        return preg_match('/COTIZACI[ÓO]N/u', $textoPagina1) === 1
            && preg_match('/\bRFC\b|cliente/iu', $textoPagina1) === 1;
    }

    public function esSensible(NotaParseada $nota): bool
    {
        if ($this->esRutaSensible($nota->ruta)) {
            return true;
        }

        $pagina1 = $nota->paginas[1] ?? null;

        return $this->esContenidoSensible($pagina1);
    }

    // ---------------------------------------------------------------------------------------
    // dry-run (§4.3 paso 7): parsea y cuenta, sin tocar la BD
    // ---------------------------------------------------------------------------------------

    /**
     * @param array<string, array{ruta: string, path: string}> $aProcesar
     * @param array<string, array{ruta: string, path: string}> $todos
     */
    private function simular(array $aProcesar, array $todos, ResultadoImportacion $resultado): void
    {
        $pendientes = []; // "destino\x1Fcarpeta" => veces

        foreach ($aProcesar as $info) {
            try {
                $nota = $this->leerYParsear($info);
            } catch (Throwable $e) {
                $resultado->agregarError($info['ruta'], $e->getMessage());
                continue;
            }

            $this->contarNota($nota, $resultado);

            foreach ($nota->enlaces as $enlace) {
                if ($enlace['tipo'] !== BovedaEnlace::TIPO_EXTERNO) {
                    $clave = $enlace['destino'] . "\x1F" . ($nota->carpeta ?? '');
                    $pendientes[$clave] = ($pendientes[$clave] ?? 0) + 1;
                }
            }
        }

        // Enlaces rotos estimados contra todos los archivos encontrados (serían las notas activas).
        $candidatas = [];
        foreach ($todos as $hash => $info) {
            $pos = strrpos($info['ruta'], '/');
            $candidatas[] = (object) [
                'id' => $hash,
                'ruta' => $info['ruta'],
                'titulo' => $pos === false ? $info['ruta'] : substr($info['ruta'], $pos + 1),
                'carpeta' => $pos === false ? null : substr($info['ruta'], 0, (int) strpos($info['ruta'], '/')),
            ];
        }
        $resolver = $this->crearResolvedor($candidatas);

        foreach ($pendientes as $clave => $veces) {
            [$destino, $carpeta] = explode("\x1F", $clave, 2);
            if ($resolver($destino, $carpeta === '' ? null : $carpeta) === null) {
                $resultado->enlacesRotos += $veces;
            }
        }

        $resultado->avisos[] = 'Dry-run: no se escribió nada en la base de datos. nuevas/actualizadas/sin_cambios/archivadas no se calculan.';
    }

    private function contarNota(NotaParseada $nota, ResultadoImportacion $resultado): bool
    {
        $sensible = $this->esSensible($nota);

        $resultado->procesadas++;
        $resultado->paginas += count($nota->paginas);
        $resultado->enlaces += count($nota->enlaces);
        if ($sensible) {
            $resultado->sensibles++;
        }
        if ($nota->vacia) {
            $resultado->vacias++;
        }
        if ($sensible || $nota->vacia) {
            $resultado->noIndexables++;
        }

        return $sensible;
    }

    // ---------------------------------------------------------------------------------------
    // Importación real
    // ---------------------------------------------------------------------------------------

    /**
     * @param array<string, array{ruta: string, path: string}> $aProcesar
     * @param array<string, array{ruta: string, path: string}> $todos
     */
    private function ejecutar(string $boveda, array $aProcesar, array $todos, ResultadoImportacion $resultado, array $opciones, ?int $limite): void
    {
        $existentes = DB::table('boveda_notas')
            ->where('boveda', $boveda)
            ->get(['id', 'ruta', 'ruta_hash', 'hash_contenido', 'estado', 'version', 'indexar', 'sensible'])
            ->keyBy('ruta_hash');

        $forzar = (bool) $opciones['forzar'];

        foreach ($aProcesar as $hashRuta => $info) {
            try {
                $nota = $this->leerYParsear($info);
                $sensible = $this->esSensible($nota);
                $previa = $existentes[$hashRuta] ?? null;

                $desenlace = DB::transaction(fn () => $this->guardar($boveda, $hashRuta, $nota, $sensible, $previa, $forzar));
            } catch (Throwable $e) {
                $resultado->agregarError($info['ruta'], $e->getMessage());
                continue;
            }

            $this->contarNota($nota, $resultado);
            switch ($desenlace) {
                case 'nueva':
                    $resultado->nuevas++;
                    break;
                case 'actualizada':
                    $resultado->actualizadas++;
                    break;
                case 'reactivada':
                    $resultado->reactivadas++;
                    break;
                case 'reescrita':
                    $resultado->sinCambios++;
                    $resultado->reescritas++;
                    break;
                default:
                    $resultado->sinCambios++;
            }
            unset($nota);
        }

        // 6. Faltantes → archivada (antes de resolver, para que los enlaces a ellas se recalculen).
        $this->archivarFaltantes($boveda, $todos, $resultado, $opciones, $limite);

        // 5. Segunda pasada: destino_id de los enlaces.
        try {
            $this->resolverEnlaces($boveda);
        } catch (Throwable $e) {
            $resultado->agregarError('', 'Resolver enlaces: ' . $e->getMessage());
        }
        $resultado->enlacesRotos = $this->contarEnlacesRotos($boveda);

        // §4.4 Orden de clientes.
        if ($boveda === BovedaNota::BOVEDA_CLIENTES) {
            try {
                $this->recalcularOrden($boveda);
            } catch (Throwable $e) {
                $resultado->agregarError('', 'Recalcular orden: ' . $e->getMessage());
            }
        }
    }

    /**
     * Guarda una nota (dentro de su transacción). Devuelve: nueva | actualizada | reactivada | reescrita | sin_cambios.
     *
     * @param object|null $previa fila de boveda_notas (id, hash_contenido, estado, version, indexar, sensible, ruta)
     */
    private function guardar(string $boveda, string $hashRuta, NotaParseada $p, bool $sensible, ?object $previa, bool $forzar): string
    {
        $indexar = !$sensible && !$p->vacia;
        $ahora = now();

        $atributos = [
            'ruta' => mb_substr($p->ruta, 0, 600),
            'titulo' => mb_substr($p->titulo, 0, 255),
            'carpeta' => $p->carpeta,
            'tipo' => $p->tipo,
            'frontmatter' => $p->frontmatter === [] ? null : $p->frontmatter,
            'contenido' => $p->contenido,
            'aplica' => $p->aplica,
            'pasar_a_humano' => $p->pasarAHumano,
            'marca' => $p->marca,
            'modelo' => $p->modelo,
            'codigo' => $p->codigo,
            'modelos_norm' => $p->modelosNorm,
            'estado_comercial' => $p->estadoComercial,
            'indexar' => $indexar,
            'sensible' => $sensible,
            'estado' => BovedaNota::ESTADO_ACTIVA,
            'hash_contenido' => $p->hash,
            'importado_at' => $ahora,
        ];

        // Nueva → versión 1.
        if ($previa === null) {
            $nota = BovedaNota::create($atributos + ['boveda' => $boveda, 'ruta_hash' => $hashRuta, 'version' => 1]);
            $this->guardarVersion($nota->id, 1, $p);
            $this->reemplazarPaginas($nota->id, $p);
            $this->reemplazarEnlaces($nota->id, $p);

            return 'nueva';
        }

        // Cambió el contenido → versión + 1.
        if ($previa->hash_contenido !== $p->hash) {
            $version = (int) $previa->version + 1;
            $nota = BovedaNota::findOrFail($previa->id);
            $nota->fill($atributos);
            $nota->version = $version;
            $nota->save();
            $this->guardarVersion($nota->id, $version, $p);
            $this->reemplazarPaginas($nota->id, $p);
            $this->reemplazarEnlaces($nota->id, $p);

            return 'actualizada';
        }

        $estaba = $previa->estado;

        // Mismo hash + --forzar: reescribe todo sin subir versión.
        if ($forzar) {
            $nota = BovedaNota::findOrFail($previa->id);
            $nota->fill($atributos);
            $nota->save();
            $this->reemplazarPaginas($nota->id, $p);
            $this->reemplazarEnlaces($nota->id, $p);

            return $estaba === BovedaNota::ESTADO_ACTIVA ? 'reescrita' : 'reactivada';
        }

        // Mismo hash: solo se recalculan indexar/sensible (y se reactiva si estaba archivada).
        $cambios = [];
        if ((bool) $previa->indexar !== $indexar) {
            $cambios['indexar'] = $indexar;
        }
        if ((bool) $previa->sensible !== $sensible) {
            $cambios['sensible'] = $sensible;
        }
        if ($previa->ruta !== $atributos['ruta']) {
            $cambios['ruta'] = $atributos['ruta'];
            $cambios['titulo'] = $atributos['titulo'];
            $cambios['carpeta'] = $atributos['carpeta'];
        }
        if ($estaba !== BovedaNota::ESTADO_ACTIVA) {
            $cambios['estado'] = BovedaNota::ESTADO_ACTIVA;
            $cambios['importado_at'] = $ahora;
        }
        if ($cambios !== []) {
            $cambios['updated_at'] = $ahora;
            DB::table('boveda_notas')->where('id', $previa->id)->update($cambios);
        }

        return $estaba === BovedaNota::ESTADO_ACTIVA ? 'sin_cambios' : 'reactivada';
    }

    /** En texto-manual solo se versionan contenido y frontmatter, no las páginas (§2.4). */
    private function guardarVersion(int $notaId, int $version, NotaParseada $p): void
    {
        BovedaVersion::create([
            'nota_id' => $notaId,
            'version' => $version,
            'contenido' => $p->contenido,
            'frontmatter' => $p->frontmatter === [] ? null : $p->frontmatter,
            'hash_contenido' => $p->hash,
            'origen' => BovedaVersion::ORIGEN_IMPORTACION,
            'user_id' => null,
        ]);
    }

    /** Reemplaza las páginas en lotes de 200 filas o 1 MB (lo que llegue primero). */
    private function reemplazarPaginas(int $notaId, NotaParseada $p): void
    {
        DB::table('boveda_paginas')->where('nota_id', $notaId)->delete();

        if ($p->paginas === []) {
            return;
        }

        $ahora = now();
        $lote = [];
        $bytes = 0;

        foreach ($p->paginas as $numero => $texto) {
            $largo = strlen($texto);
            if ($lote !== [] && (count($lote) >= self::PAGINAS_POR_LOTE || $bytes + $largo > self::BYTES_POR_LOTE)) {
                DB::table('boveda_paginas')->insert($lote);
                $lote = [];
                $bytes = 0;
            }

            $lote[] = [
                'nota_id' => $notaId,
                'numero' => (int) $numero,
                'texto' => $texto,
                'created_at' => $ahora,
                'updated_at' => $ahora,
            ];
            $bytes += $largo;
        }

        if ($lote !== []) {
            DB::table('boveda_paginas')->insert($lote);
        }
    }

    /** Los enlaces de una nota se reemplazan completos; destino_id lo llena la segunda pasada. */
    private function reemplazarEnlaces(int $notaId, NotaParseada $p): void
    {
        DB::table('boveda_enlaces')->where('origen_id', $notaId)->delete();

        if ($p->enlaces === []) {
            return;
        }

        $ahora = now();
        $filas = [];
        foreach ($p->enlaces as $enlace) {
            $filas[] = [
                'origen_id' => $notaId,
                'destino_id' => null,
                'destino_texto' => $enlace['destino'],
                'alias' => $enlace['alias'],
                'ancla' => $enlace['ancla'],
                'tipo' => $enlace['tipo'],
                'campo' => $enlace['campo'],
                'created_at' => $ahora,
                'updated_at' => $ahora,
            ];
        }

        foreach (array_chunk($filas, self::ENLACES_POR_LOTE) as $lote) {
            DB::table('boveda_enlaces')->insert($lote);
        }
    }

    // ---------------------------------------------------------------------------------------
    // Faltantes (§4.3 paso 6)
    // ---------------------------------------------------------------------------------------

    /** @param array<string, array{ruta: string, path: string}> $todos */
    private function archivarFaltantes(string $boveda, array $todos, ResultadoImportacion $resultado, array $opciones, ?int $limite): void
    {
        if (!$opciones['archivar_faltantes']) {
            $resultado->avisos[] = 'No se archivaron faltantes (--sin-archivar).';
            return;
        }
        if ($limite !== null) {
            $resultado->avisos[] = 'No se archivaron faltantes: la corrida usó --limit (no se recorrió todo).';
            return;
        }
        if ($resultado->errores !== []) {
            $resultado->avisos[] = 'No se archivaron faltantes porque hubo errores.';
            return;
        }

        $activas = DB::table('boveda_notas')
            ->where('boveda', $boveda)
            ->where('estado', BovedaNota::ESTADO_ACTIVA)
            ->pluck('ruta_hash', 'id');

        $faltantes = [];
        foreach ($activas as $id => $hash) {
            if (!isset($todos[$hash])) {
                $faltantes[] = (int) $id;
            }
        }

        $n = count($faltantes);
        if ($n === 0) {
            return;
        }

        $total = count($activas);
        if ($n > self::ARCHIVADO_MAX_NOTAS && $n > $total * self::ARCHIVADO_MAX_PORCENTAJE && !$opciones['forzar_archivado']) {
            $resultado->archivadoBloqueado = true;
            $resultado->avisos[] = sprintf(
                'Salvaguarda: se archivarían %d de %d notas activas (%.0f %%). No se archivó nada; revisa la ruta o usa --forzar-archivado.',
                $n,
                $total,
                $n * 100 / max(1, $total)
            );
            return;
        }

        $ahora = now();
        foreach (array_chunk($faltantes, self::IDS_POR_LOTE) as $lote) {
            DB::table('boveda_notas')->whereIn('id', $lote)->update([
                'estado' => BovedaNota::ESTADO_ARCHIVADA,
                'updated_at' => $ahora,
            ]);
        }
        $resultado->archivadas = $n;
    }

    // ---------------------------------------------------------------------------------------
    // Segunda pasada: resolver enlaces (§4.3 paso 5)
    // ---------------------------------------------------------------------------------------

    /** Clave de comparación: minúsculas + NFC (en PHP, no con `=` de SQL que ignora acentos). */
    public static function clave(string $texto): string
    {
        return mb_strtolower(NotaParser::nfc($texto));
    }

    /**
     * Resolvedor de destinos sobre una lista de notas activas (objetos con id, ruta, titulo, carpeta).
     * Primero ruta exacta; si no, título. Desempate: misma carpeta que el origen, ruta más corta, alfabético.
     *
     * @param iterable<object> $notas
     * @return callable(string, ?string): (int|string|null)
     */
    private function crearResolvedor(iterable $notas): callable
    {
        $porRuta = [];
        $porTitulo = [];
        foreach ($notas as $n) {
            $porRuta[self::clave($n->ruta)] = $n;
            $porTitulo[self::clave($n->titulo)][] = $n;
        }

        $cache = [];

        return function (string $destino, ?string $carpetaOrigen) use ($porRuta, $porTitulo, &$cache) {
            $k = self::clave(NotaParser::normalizarRuta($destino));
            $kCarpeta = self::clave($carpetaOrigen ?? '');
            $claveCache = $k . "\x1F" . $kCarpeta;
            if (array_key_exists($claveCache, $cache)) {
                return $cache[$claveCache];
            }

            if (isset($porRuta[$k])) {
                return $cache[$claveCache] = $porRuta[$k]->id;
            }

            $pos = strrpos($k, '/');
            $base = $pos === false ? $k : substr($k, $pos + 1);
            $candidatas = $porTitulo[$base] ?? [];

            if ($pos !== false && $candidatas !== []) {
                // [[Sub/Nota]]: la ruta debe terminar en "/sub/nota".
                $sufijo = '/' . $k;
                $candidatas = array_values(array_filter(
                    $candidatas,
                    fn ($n) => substr(self::clave($n->ruta), -strlen($sufijo)) === $sufijo
                ));
            }

            if ($candidatas === []) {
                return $cache[$claveCache] = null;
            }

            if (count($candidatas) > 1) {
                usort($candidatas, function ($a, $b) use ($kCarpeta) {
                    $mismaA = self::clave($a->carpeta ?? '') === $kCarpeta ? 0 : 1;
                    $mismaB = self::clave($b->carpeta ?? '') === $kCarpeta ? 0 : 1;
                    if ($mismaA !== $mismaB) {
                        return $mismaA <=> $mismaB;
                    }
                    $largo = mb_strlen($a->ruta) <=> mb_strlen($b->ruta);
                    if ($largo !== 0) {
                        return $largo;
                    }

                    return strcmp(self::clave($a->ruta), self::clave($b->ruta));
                });
            }

            return $cache[$claveCache] = $candidatas[0]->id;
        };
    }

    /** Llena destino_id de los enlaces nota|frontmatter sin destino o que apuntan a una nota archivada. */
    private function resolverEnlaces(string $boveda): void
    {
        $activas = DB::table('boveda_notas')
            ->where('boveda', $boveda)
            ->where('estado', BovedaNota::ESTADO_ACTIVA)
            ->get(['id', 'ruta', 'titulo', 'carpeta']);
        $resolver = $this->crearResolvedor($activas);
        unset($activas);

        $asignar = []; // destino_id => [enlace ids]
        $anular = [];  // enlaces que apuntaban a una archivada y ya no tienen destino activo

        DB::table('boveda_enlaces as e')
            ->join('boveda_notas as o', 'o.id', '=', 'e.origen_id')
            ->leftJoin('boveda_notas as d', 'd.id', '=', 'e.destino_id')
            ->where('o.boveda', $boveda)
            ->whereIn('e.tipo', [BovedaEnlace::TIPO_NOTA, BovedaEnlace::TIPO_FRONTMATTER])
            ->where(function ($q) {
                $q->whereNull('e.destino_id')->orWhere('d.estado', '!=', BovedaNota::ESTADO_ACTIVA);
            })
            ->select(['e.id', 'e.destino_texto', 'e.destino_id', 'o.carpeta as origen_carpeta'])
            ->chunkById(2000, function ($filas) use ($resolver, &$asignar, &$anular) {
                foreach ($filas as $fila) {
                    $id = $resolver($fila->destino_texto, $fila->origen_carpeta);
                    if ($id !== null) {
                        $asignar[$id][] = $fila->id;
                    } elseif ($fila->destino_id !== null) {
                        $anular[] = $fila->id;
                    }
                }
            }, 'e.id', 'id');

        $ahora = now();
        foreach ($asignar as $destinoId => $ids) {
            foreach (array_chunk($ids, self::IDS_POR_LOTE) as $lote) {
                DB::table('boveda_enlaces')->whereIn('id', $lote)->update(['destino_id' => $destinoId, 'updated_at' => $ahora]);
            }
        }
        foreach (array_chunk($anular, self::IDS_POR_LOTE) as $lote) {
            DB::table('boveda_enlaces')->whereIn('id', $lote)->update(['destino_id' => null, 'updated_at' => $ahora]);
        }
    }

    /** Enlaces nota|frontmatter de notas activas de la bóveda que no apuntan a ninguna nota. */
    private function contarEnlacesRotos(string $boveda): int
    {
        return DB::table('boveda_enlaces as e')
            ->join('boveda_notas as o', 'o.id', '=', 'e.origen_id')
            ->where('o.boveda', $boveda)
            ->where('o.estado', BovedaNota::ESTADO_ACTIVA)
            ->whereIn('e.tipo', [BovedaEnlace::TIPO_NOTA, BovedaEnlace::TIPO_FRONTMATTER])
            ->whereNull('e.destino_id')
            ->count();
    }

    // ---------------------------------------------------------------------------------------
    // Orden de clientes (§4.4)
    // ---------------------------------------------------------------------------------------

    private function recalcularOrden(string $boveda): void
    {
        $notas = DB::table('boveda_notas')->where('boveda', $boveda)->get(['id', 'titulo', 'tipo', 'estado', 'orden']);

        $ordenables = [];
        $nuevos = [];
        foreach ($notas as $n) {
            $nuevos[$n->id] = null;
            if ($n->estado === BovedaNota::ESTADO_ACTIVA && !in_array($n->tipo, self::TIPOS_SIN_ORDEN, true)) {
                $ordenables[] = $n;
            }
        }

        $comparar = $this->comparadorTitulos();
        usort($ordenables, function ($a, $b) use ($comparar) {
            $r = $this->rango($a->tipo) <=> $this->rango($b->tipo);

            return $r !== 0 ? $r : $comparar($a->titulo, $b->titulo);
        });

        foreach ($ordenables as $i => $n) {
            $nuevos[$n->id] = $this->rango($n->tipo) * 10 + $i;
        }

        $ahora = now();
        foreach ($notas as $n) {
            $actual = $n->orden === null ? null : (int) $n->orden;
            if ($actual !== $nuevos[$n->id]) {
                DB::table('boveda_notas')->where('id', $n->id)->update(['orden' => $nuevos[$n->id], 'updated_at' => $ahora]);
            }
        }
    }

    private function rango(?string $tipo): int
    {
        return self::RANGOS_ORDEN[$tipo ?? ''] ?? self::RANGO_OTROS;
    }

    /** Collator('es_MX') si existe intl; si no, strcmp sobre minúsculas sin acentos. */
    private function comparadorTitulos(): callable
    {
        if (class_exists(Collator::class)) {
            $collator = new Collator('es_MX');

            return fn (string $a, string $b) => $collator->compare($a, $b) ?: strcmp($a, $b);
        }

        return fn (string $a, string $b) => strcmp(self::sinAcentos($a), self::sinAcentos($b)) ?: strcmp($a, $b);
    }

    private static function sinAcentos(string $texto): string
    {
        $texto = mb_strtolower($texto);
        if (class_exists(Normalizer::class)) {
            $nfd = Normalizer::normalize($texto, Normalizer::FORM_D);
            if (is_string($nfd)) {
                return preg_replace('/\p{Mn}+/u', '', $nfd) ?? $texto;
            }
        }

        return strtr($texto, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']);
    }
}
