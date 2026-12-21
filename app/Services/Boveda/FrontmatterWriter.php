<?php

namespace App\Services\Boveda;

/**
 * Convierte un frontmatter (array) de vuelta a YAML simple compatible con Obsidian y con
 * FrontmatterParser (ida y vuelta). Ver docs/boveda/01-diseno.md §9.
 *
 * - Escalares: true/false, números, strings (con comillas dobles solo si hace falta).
 * - Listas de escalares: en línea `[a, "b c"]` si caben en 100 caracteres; si no, en bloque `- x`.
 * - Arreglos asociativos anidados: JSON en línea (YAML lo acepta como flow mapping).
 * - Las líneas que el parser no entendió (`_crudo`) se escriben tal cual al final.
 */
class FrontmatterWriter
{
    public function escribir(array $frontmatter): string
    {
        if ($frontmatter === []) {
            return '';
        }

        $crudo = $frontmatter[FrontmatterParser::CLAVE_CRUDO] ?? [];
        unset($frontmatter[FrontmatterParser::CLAVE_CRUDO]);

        $lineas = ['---'];
        foreach ($frontmatter as $clave => $valor) {
            $clave = (string) $clave;
            if (is_array($valor) && array_is_list($valor) && $this->todosEscalares($valor)) {
                if ($valor === []) {
                    $lineas[] = "{$clave}: []";
                    continue;
                }
                $enLinea = '[' . implode(', ', array_map(fn ($v) => $this->escalar($v, true), $valor)) . ']';
                if (mb_strlen($enLinea) <= 100) {
                    $lineas[] = "{$clave}: {$enLinea}";
                } else {
                    $lineas[] = "{$clave}:";
                    foreach ($valor as $v) {
                        $lineas[] = '  - ' . $this->escalar($v, false);
                    }
                }
            } elseif (is_array($valor)) {
                $lineas[] = "{$clave}: " . json_encode($valor, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            } else {
                $lineas[] = "{$clave}: " . $this->escalar($valor, false);
            }
        }

        foreach ((array) $crudo as $linea) {
            $lineas[] = (string) $linea;
        }

        $lineas[] = '---';

        return implode("\n", $lineas) . "\n";
    }

    private function todosEscalares(array $lista): bool
    {
        foreach ($lista as $v) {
            if (is_array($v) || is_object($v)) {
                return false;
            }
        }

        return true;
    }

    /** @param mixed $valor */
    private function escalar($valor, bool $enLista): string
    {
        if ($valor === null) {
            return '';
        }
        if (is_bool($valor)) {
            return $valor ? 'true' : 'false';
        }
        if (is_int($valor) || is_float($valor)) {
            return (string) $valor;
        }

        $s = (string) $valor;
        if ($this->necesitaComillas($s, $enLista)) {
            return '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $s) . '"';
        }

        return $s;
    }

    private function necesitaComillas(string $s, bool $enLista): bool
    {
        if ($s === '' || trim($s) !== $s) {
            return true;
        }
        // Se leería como otro tipo (bool, null o número).
        if (preg_match('/^(true|false|yes|no|null|~)$/i', $s) || is_numeric($s)) {
            return true;
        }
        // Empieza con un indicador YAML o contiene ": " / " #".
        if (preg_match('/^[\[\]{}>|*&!%@`\'"#,\-?:]/u', $s) || str_contains($s, ': ') || str_contains($s, ' #')) {
            return true;
        }
        if ($enLista && (str_contains($s, ',') || str_contains($s, ']') || str_contains($s, '['))) {
            return true;
        }

        return false;
    }
}
