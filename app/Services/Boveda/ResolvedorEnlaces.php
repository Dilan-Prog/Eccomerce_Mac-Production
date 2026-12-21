<?php

namespace App\Services\Boveda;

use App\Models\BovedaEnlace;
use App\Models\BovedaNota;
use Illuminate\Support\Facades\DB;

/**
 * Resolución de `destino_id` de los enlaces [[wikilink]] (§4.3 paso 5).
 * La comparten el importador (segunda pasada) y el panel (EditorNotas), para que una nota
 * guardada desde la web quede enlazada exactamente igual que si se hubiera importado.
 *
 * La comparación se hace en PHP con minúsculas + NFC (no con `=` de SQL, que bajo
 * utf8mb4_unicode_ci ignora acentos): primero por ruta exacta; si no, por título.
 * Desempate: misma carpeta que el origen, ruta más corta, orden alfabético. Solo notas activas.
 */
class ResolvedorEnlaces
{
    private const IDS_POR_LOTE = 500;

    /** Clave de comparación: minúsculas + NFC. */
    public static function clave(string $texto): string
    {
        return mb_strtolower(NotaParser::nfc($texto));
    }

    /**
     * Resolvedor de destinos sobre una lista de notas activas (objetos con id, ruta, titulo, carpeta).
     *
     * @param iterable<object> $notas
     * @return callable(string, ?string): (int|string|null)
     */
    public function crear(iterable $notas): callable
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

    /** Resolvedor con todas las notas activas de una bóveda. */
    public function paraBoveda(string $boveda): callable
    {
        return $this->crear(
            DB::table('boveda_notas')
                ->where('boveda', $boveda)
                ->where('estado', BovedaNota::ESTADO_ACTIVA)
                ->get(['id', 'ruta', 'titulo', 'carpeta'])
        );
    }

    /** Llena destino_id de los enlaces nota|frontmatter sin destino o que apuntan a una nota archivada. */
    public function resolver(string $boveda): void
    {
        $resolver = $this->paraBoveda($boveda);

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
}
