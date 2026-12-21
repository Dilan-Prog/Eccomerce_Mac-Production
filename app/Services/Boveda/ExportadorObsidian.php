<?php

namespace App\Services\Boveda;

use App\Models\BovedaNota;
use FilesystemIterator;
use Illuminate\Support\Facades\File;
use InvalidArgumentException;
use RuntimeException;
use Throwable;
use ZipArchive;

/**
 * Exporta una bóveda de la BD a archivos .md compatibles con Obsidian (y con el importador).
 * Ver docs/boveda/01-diseno.md §9.3.
 *
 * - Escribe `{ruta}.md` por cada nota ACTIVA (incluidas las sensibles: el export es interno).
 * - Usa RenderizadorNota::renderizarNota (las páginas de manual se leen con cursor).
 * - Las notas se recorren por lotes (lazyById): no carga la bóveda completa en memoria.
 * - Al reimportar la carpeta exportada todo sale "sin_cambios" (el importador compara el contenido
 *   cuando el hash del archivo no coincide; ver ImportadorObsidian::mismoContenido).
 */
class ExportadorObsidian
{
    private const NOTAS_POR_LOTE = 100;
    private const PREFIJO_ARCHIVOS = 'boveda-';
    private const SEGUNDOS_VIEJO = 86400;

    private RenderizadorNota $renderizador;

    /** Contadores de la última exportación (también los usa zip()). */
    public array $ultimoResultado = [];

    public function __construct(?RenderizadorNota $renderizador = null)
    {
        $this->renderizador = $renderizador ?? new RenderizadorNota();
    }

    /**
     * @return array{boveda: string, destino: string, notas: int, paginas: int, carpetas: int, bytes: int, sensibles: int, omitidas: int, errores: string[], segundos: float}
     */
    public function exportar(string $boveda, string $destino): array
    {
        $this->validarBoveda($boveda);

        $inicio = microtime(true);
        $destino = rtrim(str_replace('\\', '/', $destino), '/');
        if ($destino === '') {
            throw new InvalidArgumentException('Falta la carpeta de destino.');
        }
        if (file_exists($destino) && !is_dir($destino)) {
            throw new InvalidArgumentException("El destino existe y no es una carpeta: {$destino}");
        }
        if (!is_dir($destino) && !@mkdir($destino, 0775, true) && !is_dir($destino)) {
            throw new RuntimeException("No se pudo crear la carpeta: {$destino}");
        }

        $r = [
            'boveda' => $boveda,
            'destino' => $destino,
            'notas' => 0,
            'paginas' => 0,
            'carpetas' => 0,
            'bytes' => 0,
            'sensibles' => 0,
            'omitidas' => 0,
            'errores' => [],
            'segundos' => 0.0,
        ];
        $carpetasCreadas = [];

        $consulta = BovedaNota::query()
            ->where('boveda', $boveda)
            ->where('estado', BovedaNota::ESTADO_ACTIVA)
            ->withCount('paginas');

        foreach ($consulta->lazyById(self::NOTAS_POR_LOTE) as $nota) {
            /** @var BovedaNota $nota */
            $relativa = self::rutaSegura((string) $nota->ruta);
            if ($relativa === null) {
                $r['omitidas']++;
                $r['errores'][] = "{$nota->ruta}: ruta no válida para un archivo; se omitió.";
                continue;
            }

            try {
                $archivo = $destino . '/' . $relativa . '.md';
                $carpeta = dirname($archivo);
                if (!isset($carpetasCreadas[$carpeta])) {
                    if (!is_dir($carpeta) && !@mkdir($carpeta, 0775, true) && !is_dir($carpeta)) {
                        throw new RuntimeException('No se pudo crear la carpeta.');
                    }
                    $carpetasCreadas[$carpeta] = true;
                }

                $md = $this->renderizador->renderizarNota($nota);
                if (@file_put_contents($archivo, $md) === false) {
                    throw new RuntimeException('No se pudo escribir el archivo.');
                }

                $r['notas']++;
                $r['bytes'] += strlen($md);
                if ($nota->tipo === NotaParser::TIPO_TEXTO_MANUAL) {
                    $r['paginas'] += (int) $nota->paginas_count;
                }
                if ($nota->sensible) {
                    $r['sensibles']++;
                }
                unset($md);
            } catch (Throwable $e) {
                $r['omitidas']++;
                $r['errores'][] = "{$nota->ruta}: {$e->getMessage()}";
            }
        }

        $r['carpetas'] = count(array_filter(array_keys($carpetasCreadas), fn ($c) => $c !== $destino));
        $r['segundos'] = round(microtime(true) - $inicio, 2);

        return $this->ultimoResultado = $r;
    }

    /**
     * Arma un .zip de la bóveda en config('boveda.exportar_dir') y devuelve su ruta.
     * Usa ZipArchive si existe; si no, ZipSimple. Borra exportaciones de más de un día.
     *
     * @param bool|null $usarZipArchive null = automático (para pruebas se puede forzar false)
     */
    public function zip(string $boveda, ?bool $usarZipArchive = null): string
    {
        $this->validarBoveda($boveda);

        $dir = rtrim(str_replace('\\', '/', (string) config('boveda.exportar_dir')), '/');
        if ($dir === '') {
            throw new RuntimeException('Falta config("boveda.exportar_dir").');
        }
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new RuntimeException("No se pudo crear la carpeta de exportación: {$dir}");
        }

        $this->limpiarViejos($dir);

        $base = self::PREFIJO_ARCHIVOS . $boveda . '-' . date('Ymd-His') . '-' . bin2hex(random_bytes(4));
        $temporal = $dir . '/' . $base;
        $zipPath = $dir . '/' . $base . '.zip';

        try {
            $this->exportar($boveda, $temporal);

            $archivos = $this->listarArchivos($temporal);
            $usarZipArchive ??= class_exists(ZipArchive::class);

            if ($usarZipArchive) {
                $zip = new ZipArchive();
                if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                    throw new RuntimeException("No se pudo crear el zip: {$zipPath}");
                }
                foreach ($archivos as $relativa => $completa) {
                    $zip->addFile($completa, $relativa);
                }
                if (!$zip->close()) {
                    throw new RuntimeException('No se pudo cerrar el zip.');
                }
            } else {
                $zip = new ZipSimple($zipPath);
                foreach ($archivos as $relativa => $completa) {
                    $zip->agregarArchivo($completa, $relativa);
                }
                $zip->cerrar();
            }
        } catch (Throwable $e) {
            @unlink($zipPath);
            throw $e;
        } finally {
            File::deleteDirectory($temporal);
        }

        return $zipPath;
    }

    /**
     * Ruta relativa segura para escribir en disco (sin "..", sin rutas absolutas, sin unidad de Windows
     * ni caracteres que Windows no acepta). null si no se puede usar.
     */
    public static function rutaSegura(string $ruta): ?string
    {
        $ruta = str_replace('\\', '/', trim($ruta));
        if ($ruta === '' || str_starts_with($ruta, '/') || preg_match('#^[A-Za-z]:#', $ruta)) {
            return null;
        }
        if (preg_match('/[\x00-\x1F<>:"|?*]/u', $ruta) || !mb_check_encoding($ruta, 'UTF-8')) {
            return null;
        }

        $segmentos = explode('/', $ruta);
        foreach ($segmentos as $segmento) {
            if (trim($segmento) === '' || trim($segmento, '.') === '') {
                return null;
            }
        }

        return implode('/', $segmentos);
    }

    /** Borra exportaciones (zip y carpetas temporales) de más de un día. */
    public function limpiarViejos(?string $dir = null): int
    {
        $dir ??= (string) config('boveda.exportar_dir');
        if ($dir === '' || !is_dir($dir)) {
            return 0;
        }

        $limite = time() - self::SEGUNDOS_VIEJO;
        $borrados = 0;
        foreach (new FilesystemIterator($dir, FilesystemIterator::SKIP_DOTS) as $item) {
            if (!str_starts_with($item->getFilename(), self::PREFIJO_ARCHIVOS) || $item->getMTime() >= $limite) {
                continue;
            }
            $ok = $item->isDir() ? File::deleteDirectory($item->getPathname()) : @unlink($item->getPathname());
            if ($ok) {
                $borrados++;
            }
        }

        return $borrados;
    }

    /** @return array<string, string> ruta relativa (con /) => ruta completa, ordenadas */
    private function listarArchivos(string $raiz): array
    {
        $lista = [];
        $largo = strlen($raiz) + 1;
        $iterador = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($raiz, FilesystemIterator::SKIP_DOTS | FilesystemIterator::UNIX_PATHS)
        );
        foreach ($iterador as $archivo) {
            if ($archivo->isFile()) {
                $completa = str_replace('\\', '/', $archivo->getPathname());
                $lista[substr($completa, $largo)] = $completa;
            }
        }
        ksort($lista, SORT_STRING);

        return $lista;
    }

    private function validarBoveda(string $boveda): void
    {
        if (!in_array($boveda, BovedaNota::bovedas(), true)) {
            throw new InvalidArgumentException("Bóveda inválida: \"{$boveda}\". Usa " . implode(' o ', BovedaNota::bovedas()) . '.');
        }
    }
}
