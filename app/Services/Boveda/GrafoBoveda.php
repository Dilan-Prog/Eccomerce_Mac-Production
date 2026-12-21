<?php

namespace App\Services\Boveda;

use App\Models\BovedaNota;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Datos del grafo de notas de la Bóveda para el panel (Cytoscape). Ver docs/boveda/01-diseno.md §9.3.
 *
 * datos($filtros) → [
 *   'nodos'        => [{id, titulo, tipo, carpeta, boveda, grado, sensible}],
 *   'aristas'      => [{origen, destino, tipo, peso}],
 *   'total_nodos'  => nodos que cumplen los filtros ANTES del recorte,
 *   'total_aristas'=> aristas entre los nodos devueltos,
 *   'recortado'    => true si se aplicó max_nodos,
 *   'centro'       => id de la nota central (o null),
 * ]
 *
 * Reglas:
 *  - Solo notas activas y enlaces resueltos (destino_id no nulo) entre dos nodos del resultado; sin auto-enlaces.
 *  - Aristas paralelas (mismo origen → destino, de [[…]] repetidos o del frontmatter) se juntan en una con `peso`.
 *    El tipo que queda es "nota" si alguno lo era (MAX alfabético: nota > frontmatter).
 *  - `grado` = aristas (ya juntadas, ambas direcciones) del nodo dentro del grafo filtrado, calculado antes del recorte.
 *  - Las notas `texto-manual` (≈900 páginas de manuales) se excluyen salvo `incluir_manuales`.
 *  - `centro` + `profundidad` (1–2): vecindario BFS en ambas direcciones. El centro siempre se incluye,
 *    aunque no cumpla los filtros de tipo/carpeta/bóveda.
 *  - `max_nodos` (default 400, máx. 1500): si hay más, se quedan los de mayor grado (con centro: primero los
 *    más cercanos, luego por grado). El centro nunca se recorta.
 *
 * Eficiencia (≈1,000 notas / ≈7,000 enlaces): una consulta de nodos con columnas mínimas (sin contenido) y una
 * consulta de aristas ya agrupada en SQL (GROUP BY origen, destino). Grados y BFS se calculan en memoria sobre
 * las aristas agrupadas.
 */
class GrafoBoveda
{
    public const TIPO_MANUAL = 'texto-manual';
    public const SIN_TIPO = 'sin-tipo';

    public const MAX_NODOS_DEFECTO = 400;
    public const MAX_NODOS_LIMITE = 1500;

    /**
     * @param array{boveda?:?string,carpeta?:?string,tipo?:string|string[]|null,centro?:int|string|null,
     *              profundidad?:int|string|null,incluir_manuales?:bool|string|int|null,max_nodos?:int|string|null} $filtros
     */
    public function datos(array $filtros = []): array
    {
        $f = $this->normalizar($filtros);

        $vacio = [
            'nodos' => [],
            'aristas' => [],
            'total_nodos' => 0,
            'total_aristas' => 0,
            'recortado' => false,
            'centro' => null,
        ];

        // El centro debe existir y estar activo.
        if ($f['centro'] !== null) {
            $existe = DB::table('boveda_notas')
                ->where('id', $f['centro'])
                ->where('estado', BovedaNota::ESTADO_ACTIVA)
                ->exists();
            if (!$existe) {
                return $vacio;
            }
        }

        // 1) Nodos candidatos (columnas mínimas).
        $filas = $this->consultaNodos($f)
            ->select(['id', 'titulo', 'tipo', 'carpeta', 'boveda', 'sensible'])
            ->get();

        if ($filas->isEmpty()) {
            return $vacio;
        }

        /** @var array<int, array> $nodos */
        $nodos = [];
        foreach ($filas as $fila) {
            $id = (int) $fila->id;
            $nodos[$id] = [
                'id' => $id,
                'titulo' => (string) $fila->titulo,
                'tipo' => $fila->tipo !== null ? (string) $fila->tipo : null,
                'carpeta' => $fila->carpeta !== null ? (string) $fila->carpeta : null,
                'boveda' => (string) $fila->boveda,
                'grado' => 0,
                'sensible' => (bool) $fila->sensible,
            ];
        }

        // 2) Aristas resueltas entre candidatos, agrupadas en SQL (dedupe de paralelas).
        $aristas = [];
        foreach ($this->consultaAristas($f)->get() as $fila) {
            $o = (int) $fila->origen_id;
            $d = (int) $fila->destino_id;
            if (!isset($nodos[$o], $nodos[$d])) {
                continue; // defensa: el subquery ya lo garantiza
            }
            $aristas[] = ['origen' => $o, 'destino' => $d, 'tipo' => (string) $fila->tipo, 'peso' => (int) $fila->peso];
        }

        // 3) Vecindario BFS desde el centro.
        $distancias = null;
        if ($f['centro'] !== null) {
            $distancias = $this->bfs($f['centro'], $aristas, $f['profundidad']);
            $nodos = array_intersect_key($nodos, $distancias);
            $aristas = array_values(array_filter(
                $aristas,
                fn (array $a) => isset($distancias[$a['origen']], $distancias[$a['destino']])
            ));
        }

        // 4) Grados dentro del grafo filtrado.
        foreach ($aristas as $a) {
            $nodos[$a['origen']]['grado']++;
            $nodos[$a['destino']]['grado']++;
        }

        $total = count($nodos);
        $recortado = false;

        // 5) Recorte a max_nodos.
        if ($total > $f['max_nodos']) {
            $recortado = true;
            $centro = $f['centro'];
            $lista = array_values($nodos);
            usort($lista, function (array $a, array $b) use ($centro, $distancias) {
                if ($centro !== null) {
                    if ($a['id'] === $centro) {
                        return -1;
                    }
                    if ($b['id'] === $centro) {
                        return 1;
                    }
                    $cmp = ($distancias[$a['id']] ?? PHP_INT_MAX) <=> ($distancias[$b['id']] ?? PHP_INT_MAX);
                    if ($cmp !== 0) {
                        return $cmp;
                    }
                }

                return [$b['grado'], $a['id']] <=> [$a['grado'], $b['id']];
            });
            $nodos = [];
            foreach (array_slice($lista, 0, $f['max_nodos']) as $n) {
                $nodos[$n['id']] = $n;
            }
            $aristas = array_values(array_filter(
                $aristas,
                fn (array $a) => isset($nodos[$a['origen']], $nodos[$a['destino']])
            ));
        }

        ksort($nodos);

        return [
            'nodos' => array_values($nodos),
            'aristas' => $aristas,
            'total_nodos' => $total,
            'total_aristas' => count($aristas),
            'recortado' => $recortado,
            'centro' => $f['centro'],
        ];
    }

    /** Filtros saneados con sus valores por defecto. */
    public function normalizar(array $filtros): array
    {
        $boveda = $filtros['boveda'] ?? null;
        $boveda = is_string($boveda) && in_array($boveda, BovedaNota::bovedas(), true) ? $boveda : null;

        $carpeta = $filtros['carpeta'] ?? null;
        $carpeta = is_string($carpeta) && trim($carpeta) !== '' ? trim($carpeta, " \t/") : null;

        $tipos = $filtros['tipo'] ?? null;
        if (is_string($tipos)) {
            $tipos = $tipos === '' ? [] : explode(',', $tipos);
        }
        $tipos = is_array($tipos)
            ? array_values(array_unique(array_filter(array_map(fn ($t) => trim((string) $t), $tipos), fn ($t) => $t !== '')))
            : [];

        $centro = $filtros['centro'] ?? null;
        $centro = is_numeric($centro) && (int) $centro > 0 ? (int) $centro : null;

        $profundidad = (int) ($filtros['profundidad'] ?? 1);
        $profundidad = max(1, min(2, $profundidad));

        $maxNodos = (int) ($filtros['max_nodos'] ?? self::MAX_NODOS_DEFECTO);
        $maxNodos = $maxNodos <= 0 ? self::MAX_NODOS_DEFECTO : min(self::MAX_NODOS_LIMITE, $maxNodos);

        $incluirManuales = filter_var($filtros['incluir_manuales'] ?? false, FILTER_VALIDATE_BOOLEAN);

        // Pedir explícitamente el tipo texto-manual equivale a incluir manuales.
        if (in_array(self::TIPO_MANUAL, $tipos, true)) {
            $incluirManuales = true;
        }

        return [
            'boveda' => $boveda,
            'carpeta' => $carpeta,
            'tipos' => $tipos,
            'centro' => $centro,
            'profundidad' => $profundidad,
            'max_nodos' => $maxNodos,
            'incluir_manuales' => $incluirManuales,
        ];
    }

    /** Notas activas que cumplen los filtros (o son el centro). Sin select: lo pone quien la usa. */
    private function consultaNodos(array $f): Builder
    {
        $q = DB::table('boveda_notas')->where('estado', BovedaNota::ESTADO_ACTIVA);

        $filtrar = function (Builder $w) use ($f) {
            if ($f['boveda'] !== null) {
                $w->where('boveda', $f['boveda']);
            }
            if ($f['carpeta'] !== null) {
                // La carpeta y sus subcarpetas ("10 Equipos" incluye "10 Equipos/Quemadores").
                $carpeta = $f['carpeta'];
                $w->where(function (Builder $c) use ($carpeta) {
                    $c->where('carpeta', $carpeta)
                        ->orWhere('carpeta', 'like', addcslashes($carpeta, '%_\\') . '/%');
                });
            }
            if ($f['tipos'] !== []) {
                $conTipo = array_values(array_diff($f['tipos'], [self::SIN_TIPO]));
                $sinTipo = in_array(self::SIN_TIPO, $f['tipos'], true);
                $w->where(function (Builder $t) use ($conTipo, $sinTipo) {
                    if ($conTipo !== []) {
                        $t->whereIn('tipo', $conTipo);
                    }
                    if ($sinTipo) {
                        $t->orWhereNull('tipo');
                    }
                });
            }
            if (!$f['incluir_manuales']) {
                $w->where(function (Builder $m) {
                    $m->whereNull('tipo')->orWhere('tipo', '!=', self::TIPO_MANUAL);
                });
            }
        };

        // Ojo: un where(closure) vacío desaparece; con "(vacío) OR id = centro" quedaría SOLO el centro.
        $condiciones = DB::table('boveda_notas');
        $filtrar($condiciones);
        if ($condiciones->wheres === []) {
            return $q;
        }

        if ($f['centro'] !== null) {
            $centro = $f['centro'];
            $q->where(function (Builder $w) use ($condiciones, $centro) {
                $w->addNestedWhereQuery($condiciones)->orWhere('id', $centro);
            });
        } else {
            $q->addNestedWhereQuery($condiciones);
        }

        return $q;
    }

    /** Aristas resueltas entre candidatos, agrupadas por (origen, destino). */
    private function consultaAristas(array $f): Builder
    {
        $ids = fn () => $this->consultaNodos($f)->select('id');

        return DB::table('boveda_enlaces')
            ->select(['origen_id', 'destino_id'])
            ->selectRaw('MAX(tipo) as tipo, COUNT(*) as peso')
            ->whereNotNull('destino_id')
            ->whereColumn('origen_id', '!=', 'destino_id')
            ->whereIn('origen_id', $ids())
            ->whereIn('destino_id', $ids())
            ->groupBy('origen_id', 'destino_id');
    }

    /**
     * Distancia (0..profundidad) de cada nodo alcanzable desde el centro, en ambas direcciones.
     *
     * @param  array<int, array{origen:int,destino:int}>  $aristas
     * @return array<int, int>
     */
    private function bfs(int $centro, array $aristas, int $profundidad): array
    {
        $vecinos = [];
        foreach ($aristas as $a) {
            $vecinos[$a['origen']][$a['destino']] = true;
            $vecinos[$a['destino']][$a['origen']] = true;
        }

        $dist = [$centro => 0];
        $frontera = [$centro];
        for ($nivel = 1; $nivel <= $profundidad && $frontera !== []; $nivel++) {
            $siguiente = [];
            foreach ($frontera as $id) {
                foreach (array_keys($vecinos[$id] ?? []) as $v) {
                    if (!isset($dist[$v])) {
                        $dist[$v] = $nivel;
                        $siguiente[] = $v;
                    }
                }
            }
            $frontera = $siguiente;
        }

        return $dist;
    }
}
