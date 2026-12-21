<?php

namespace App\Services\Boveda;

use App\Models\BovedaNota;
use Collator;
use Illuminate\Support\Facades\DB;
use Normalizer;

/**
 * Regla de `orden` de la bóveda de clientes (§4.4), igual que la Data Table de n8n.
 * La comparten el importador y el panel (EditorNotas).
 *
 * - Se ordenan las notas activas por rango de tipo y luego por título.
 * - orden = rango * 10 + índice global (0-based). `indice` y `plantilla` no entran (orden = null).
 */
class OrdenClientes
{
    /** Rango de tipo. Otros = 9. */
    public const RANGOS = ['estilo' => 1, 'regla' => 2, 'empresa' => 3, 'situacion' => 4, 'ejemplo' => 5];
    public const RANGO_OTROS = 9;
    public const TIPOS_SIN_ORDEN = ['indice', 'plantilla'];

    public function recalcular(string $boveda): void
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

    public function rango(?string $tipo): int
    {
        return self::RANGOS[$tipo ?? ''] ?? self::RANGO_OTROS;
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
