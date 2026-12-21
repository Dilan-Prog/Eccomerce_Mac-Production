<?php

namespace App\Services\Boveda;

/**
 * Convierte el cuerpo de una nota de Obsidian al texto plano que recibe el agente de n8n,
 * igual que lo hacía la Data Table "Boveda-Clientes" (ver docs/boveda/01-diseno.md §5):
 *
 * - `[[X]]` → `X`, `[[X|Y]]` → `Y`, `[[X#ancla|Y]]` → `Y`, `[[X#ancla]]` → `X`, `![[X]]` → `X`.
 * - Callouts: `> [!warning] Título` → `> WARNING: Título` (sin título: `> WARNING:`).
 * - Se quitan las líneas que solo son una cerca `~~~~` (o `~~~~text`).
 *
 * Puro: sin BD ni configuración. Procesa línea por línea (nada de regex `/s` sobre todo el texto).
 */
final class ContenidoParaAgente
{
    public static function convertir(?string $contenido): string
    {
        if ($contenido === null || $contenido === '') {
            return '';
        }

        $texto = str_replace(["\r\n", "\r"], "\n", $contenido);
        if (str_starts_with($texto, "\u{FEFF}")) {
            $texto = substr($texto, 3);
        }

        $salida = [];
        foreach (explode("\n", $texto) as $linea) {
            // Cercas de bloque con tildes (~~~~ / ~~~~text): se quita la línea completa.
            if (preg_match('/^\s*~{3,}[\w\-]*\s*$/u', $linea)) {
                continue;
            }

            $linea = self::callout($linea);
            $salida[] = self::wikilinks($linea);
        }

        return trim(implode("\n", $salida));
    }

    /** `> [!tipo] Título` → `> TIPO: Título`. Tolera `[!tipo]+` / `[!tipo]-` (plegables) y citas anidadas. */
    private static function callout(string $linea): string
    {
        if (!preg_match('/^(\s*(?:>\s*)+)\[!([^\]\s]+)\][+\-]?[ \t]*(.*)$/u', $linea, $m)) {
            return $linea;
        }

        $prefijo = rtrim($m[1]) . ' ';
        $tipo = mb_strtoupper($m[2]);
        $titulo = trim($m[3]);

        return $prefijo . $tipo . ':' . ($titulo !== '' ? ' ' . $titulo : '');
    }

    /** Reemplaza `![[…]]` y `[[…]]` por su alias o, si no hay, por el destino sin ancla. */
    public static function wikilinks(string $linea): string
    {
        if (!str_contains($linea, '[[')) {
            return $linea;
        }

        return preg_replace_callback('/!?\[\[([^\[\]]*)\]\]/u', function (array $m) {
            $interior = $m[1];
            $alias = null;
            $barra = strpos($interior, '|');
            if ($barra !== false) {
                $alias = trim(substr($interior, $barra + 1));
                $interior = substr($interior, 0, $barra);
            }
            if ($alias !== null && $alias !== '') {
                return $alias;
            }

            $gato = strpos($interior, '#');
            $destino = trim($gato === false ? $interior : substr($interior, 0, $gato));
            if ($destino === '' && $gato !== false) {
                // [[#Encabezado]]: solo ancla; se deja el texto del ancla.
                return trim(substr($interior, $gato + 1));
            }

            return $destino;
        }, $linea) ?? $linea;
    }
}
