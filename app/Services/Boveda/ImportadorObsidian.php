<?php

namespace App\Services\Boveda;

use App\Models\BovedaEnlace;
use App\Models\BovedaNota;
use App\Models\BovedaVersion;
use FilesystemIterator;
use Illuminate\Support\Facades\DB;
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

    private NotaParser $parser;

    public function __construct(?NotaParser $parser = null)
    {
        $this->parser = $parser ?? new NotaParser();
    }

    /**
     * `sobrescribir_panel`: sin esta opción, las notas cuya última versión vino del panel o de una
     * propuesta no se sobrescriben ni se archivan (se cuentan en `conflictos`). Ver §9.3.
     * `conflictos_en_dry_run`: el dry-run también cuenta los conflictos (lee la BD, sin escribir). Por
     * defecto el dry-run no toca la BD; el comando y el panel lo activan.
     *
     * @param array{dry_run?: bool, limite?: ?int, forzar?: bool, archivar_faltantes?: bool, forzar_archivado?: bool, sobrescribir_panel?: bool, conflictos_en_dry_run?: bool} $opciones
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
            'sobrescribir_panel' => false,
            'conflictos_en_dry_run' => false,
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
            if ($opciones['conflictos_en_dry_run']) {
                $this->simularConflictos($boveda, $aProcesar, $resultado, (bool) $opciones['sobrescribir_panel']);
            }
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

    /**
     * Dry-run: cuenta los conflictos (§9.3) leyendo la BD solo para las pocas notas editadas en la web.
     * Si las tablas no existen (dry-run antes de migrar) se avisa y se sigue.
     *
     * @param array<string, array{ruta: string, path: string}> $aProcesar
     */
    private function simularConflictos(string $boveda, array $aProcesar, ResultadoImportacion $resultado, bool $sobrescribirPanel): void
    {
        if ($sobrescribirPanel) {
            return;
        }

        try {
            $editadas = $this->notasEditadasEnWeb($boveda);
        } catch (Throwable $e) {
            $resultado->avisos[] = 'Dry-run: no se pudieron revisar conflictos con la base de datos (' . $e->getMessage() . ').';
            return;
        }

        foreach ($editadas as $hashRuta => $fila) {
            if (!isset($aProcesar[$hashRuta])) {
                continue;
            }
            try {
                $nota = $this->leerYParsear($aProcesar[$hashRuta]);
                $cambioEnObsidian = $fila->hash_importado === null || $fila->hash_importado !== $nota->hash;
                if ($cambioEnObsidian && $fila->hash_contenido !== $nota->hash && !$this->mismoContenido((int) $fila->id, $nota)) {
                    $resultado->agregarConflicto($nota->ruta, 'cambió en Obsidian y también en la web (' . $fila->origen . ').');
                }
            } catch (Throwable $e) {
                // El error de lectura ya lo reportó simular().
            }
        }
    }

    /**
     * Notas de la bóveda cuya versión actual vino del panel o de una propuesta: [ruta_hash => fila].
     *
     * `hash_importado` = hash de la última versión que vino de una importación (null si nació en la web):
     * si el archivo sigue igual a esa versión, no cambió en Obsidian y no es un conflicto.
     *
     * @return array<string, object> fila con id, ruta, ruta_hash, hash_contenido, estado, origen, hash_importado
     */
    private function notasEditadasEnWeb(string $boveda): array
    {
        $filas = DB::table('boveda_notas as n')
            ->join('boveda_versiones as v', function ($join) {
                $join->on('v.nota_id', '=', 'n.id')->on('v.version', '=', 'n.version');
            })
            ->where('n.boveda', $boveda)
            ->whereIn('v.origen', [BovedaVersion::ORIGEN_PANEL, BovedaVersion::ORIGEN_PROPUESTA])
            ->get(['n.id', 'n.ruta', 'n.ruta_hash', 'n.hash_contenido', 'n.estado', 'v.origen'])
            ->keyBy('id')
            ->all();

        foreach ($filas as $fila) {
            $fila->hash_importado = null;
        }
        foreach (array_chunk(array_keys($filas), self::IDS_POR_LOTE) as $lote) {
            $importadas = DB::table('boveda_versiones')
                ->whereIn('nota_id', $lote)
                ->where('origen', BovedaVersion::ORIGEN_IMPORTACION)
                ->orderBy('version')
                ->get(['nota_id', 'hash_contenido']);
            foreach ($importadas as $v) {
                $filas[$v->nota_id]->hash_importado = $v->hash_contenido; // la última gana
            }
        }

        $porRuta = [];
        foreach ($filas as $fila) {
            $porRuta[$fila->ruta_hash] = $fila;
        }

        return $porRuta;
    }

    /**
     * ¿El archivo tiene el mismo contenido que la BD aunque el hash sea distinto? Pasa con un .md
     * exportado desde la web (RenderizadorNota reescribe el YAML con otro formato). Compara
     * frontmatter, cuerpo y páginas (en streaming). Solo se llama cuando el hash no coincide.
     */
    private function mismoContenido(int $notaId, NotaParseada $p): bool
    {
        $fila = DB::table('boveda_notas')->where('id', $notaId)->first(['frontmatter', 'contenido']);
        if ($fila === null || (string) $fila->contenido !== $p->contenido) {
            return false;
        }

        $fmBd = $fila->frontmatter === null ? [] : json_decode((string) $fila->frontmatter, true);
        $fmArchivo = $p->frontmatter === [] ? [] : json_decode((string) json_encode($p->frontmatter), true);
        if (!is_array($fmBd) || $fmBd != $fmArchivo) {
            return false;
        }

        $paginas = $p->paginas;
        ksort($paginas);
        $esperadas = count($paginas);
        $hashArchivo = hash_init('sha256');
        foreach ($paginas as $numero => $texto) {
            hash_update($hashArchivo, (int) $numero . "\0" . $texto . "\0");
        }

        $vistas = 0;
        $hashBd = hash_init('sha256');
        foreach (DB::table('boveda_paginas')->where('nota_id', $notaId)->orderBy('numero')->select(['numero', 'texto'])->cursor() as $pagina) {
            if (++$vistas > $esperadas) {
                return false;
            }
            hash_update($hashBd, (int) $pagina->numero . "\0" . $pagina->texto . "\0");
        }

        return $vistas === $esperadas && hash_final($hashBd) === hash_final($hashArchivo);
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

        // §9.3 Conflicto al reimportar: la web es la fuente principal de las notas editadas ahí.
        $editadasWeb = $opciones['sobrescribir_panel'] ? [] : $this->notasEditadasEnWeb($boveda);

        foreach ($aProcesar as $hashRuta => $info) {
            try {
                $nota = $this->leerYParsear($info);
                $sensible = $this->esSensible($nota);
                $previa = $existentes[$hashRuta] ?? null;
                $editadaWeb = $editadasWeb[$hashRuta] ?? null;

                $desenlace = DB::transaction(fn () => $this->guardar($boveda, $hashRuta, $nota, $sensible, $previa, $forzar, $editadaWeb));
            } catch (Throwable $e) {
                $resultado->agregarError($info['ruta'], $e->getMessage());
                continue;
            }

            $this->contarNota($nota, $resultado);
            switch ($desenlace) {
                case 'conflicto':
                    $resultado->agregarConflicto($nota->ruta, 'cambió en Obsidian y también en la web (' . $editadasWeb[$hashRuta]->origen . '). Se conservó la versión de la web.');
                    break;
                case 'web_mas_reciente':
                    $resultado->sinCambios++;
                    break;
                case 'equivalente':
                    $resultado->sinCambios++;
                    $resultado->equivalentes++;
                    break;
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
        $this->archivarFaltantes($boveda, $todos, $resultado, $opciones, $limite, $editadasWeb);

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
     * Guarda una nota (dentro de su transacción). Devuelve: nueva | actualizada | reactivada | reescrita |
     * sin_cambios | equivalente (hash distinto, mismo contenido) | conflicto (cambió en Obsidian y en la web; no
     * se tocó, §9.3) | web_mas_reciente (se editó en la web y el archivo sigue como en la última importación).
     *
     * @param object|null $previa fila de boveda_notas (id, hash_contenido, estado, version, indexar, sensible, ruta)
     * @param object|null $editadaWeb fila de notasEditadasEnWeb() si su versión actual vino de la web (y no se pidió sobrescribir_panel)
     */
    private function guardar(string $boveda, string $hashRuta, NotaParseada $p, bool $sensible, ?object $previa, bool $forzar, ?object $editadaWeb = null): string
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

        // Hash distinto pero mismo contenido (ej. .md exportado desde la web): no es un cambio.
        $equivalente = $previa->hash_contenido !== $p->hash && $this->mismoContenido((int) $previa->id, $p);

        // Cambió el contenido → versión + 1, salvo que la versión actual venga de la web (§9.3).
        if ($previa->hash_contenido !== $p->hash && !$equivalente) {
            if ($editadaWeb !== null) {
                // Si el archivo es igual a la última importación, solo cambió la web: no hay conflicto.
                return $editadaWeb->hash_importado === $p->hash ? 'web_mas_reciente' : 'conflicto';
            }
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

        // Archivada desde el panel (su versión actual vino de la web): el reimport no la reactiva (§9.3).
        if ($estaba !== BovedaNota::ESTADO_ACTIVA && $editadaWeb !== null) {
            return 'web_mas_reciente';
        }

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
        if ($equivalente) {
            // Se guarda el hash del archivo para que la próxima corrida no vuelva a comparar.
            $cambios['hash_contenido'] = $p->hash;
        }
        if ($cambios !== []) {
            $cambios['updated_at'] = $ahora;
            DB::table('boveda_notas')->where('id', $previa->id)->update($cambios);
        }

        if ($estaba !== BovedaNota::ESTADO_ACTIVA) {
            return 'reactivada';
        }

        return $equivalente ? 'equivalente' : 'sin_cambios';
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

    /**
     * @param array<string, array{ruta: string, path: string}> $todos
     * @param array<string, object> $editadasWeb notas cuya versión actual vino de la web: no se archivan (§9.3)
     */
    private function archivarFaltantes(string $boveda, array $todos, ResultadoImportacion $resultado, array $opciones, ?int $limite, array $editadasWeb = []): void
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
            if (isset($todos[$hash])) {
                continue;
            }
            if (isset($editadasWeb[$hash])) {
                // Creada o editada en la web y no existe en la carpeta: la web manda.
                $resultado->agregarConflicto($editadasWeb[$hash]->ruta, 'no existe en la carpeta pero se editó en la web (' . $editadasWeb[$hash]->origen . '). No se archivó.');
                continue;
            }
            $faltantes[] = (int) $id;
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
        return (new ResolvedorEnlaces())->crear($notas);
    }

    /** Llena destino_id de los enlaces nota|frontmatter sin destino o que apuntan a una nota archivada. */
    private function resolverEnlaces(string $boveda): void
    {
        (new ResolvedorEnlaces())->resolver($boveda);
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
        (new OrdenClientes())->recalcular($boveda);
    }
}
