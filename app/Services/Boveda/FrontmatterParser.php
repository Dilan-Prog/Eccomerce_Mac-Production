<?php

namespace App\Services\Boveda;

use Throwable;

/**
 * Lector propio del frontmatter YAML de las notas de Obsidian (subconjunto simple).
 * Ver docs/boveda/01-diseno.md §4.1.
 *
 * - Detecta el bloque `---` … `---` al inicio; tolera BOM y CRLF.
 * - Soporta `clave: valor`, cadenas con comillas simples o dobles, booleanos, null, números,
 *   listas en línea `[a, "b c"]` y listas en bloque (`- x`).
 * - Una línea que no entiende se guarda cruda en `_crudo` (lista). Nunca lanza excepción.
 *
 * Puro: no usa la BD ni el contenedor.
 */
class FrontmatterParser
{
    /** Clave donde se guardan las líneas que no se pudieron interpretar. */
    public const CLAVE_CRUDO = '_crudo';

    /**
     * @return array{frontmatter: array<string, mixed>, cuerpo: string}
     */
    public function parse(string $raw): array
    {
        try {
            return $this->parseInterno($raw);
        } catch (Throwable $e) {
            return ['frontmatter' => [], 'cuerpo' => self::normalizarSaltos($raw)];
        }
    }

    /** Quita el BOM y convierte CRLF / CR sueltos a LF. */
    public static function normalizarSaltos(string $texto): string
    {
        if (strncmp($texto, "\xEF\xBB\xBF", 3) === 0) {
            $texto = substr($texto, 3);
        }

        if (strpos($texto, "\r") !== false) {
            $texto = str_replace(["\r\n", "\r"], "\n", $texto);
        }

        return $texto;
    }

    /**
     * @return array{frontmatter: array<string, mixed>, cuerpo: string}
     */
    private function parseInterno(string $raw): array
    {
        $texto = self::normalizarSaltos($raw);

        // Primera línea debe ser exactamente "---" (se toleran espacios al final).
        $finPrimera = strpos($texto, "\n");
        $primera = $finPrimera === false ? $texto : substr($texto, 0, $finPrimera);
        if ($finPrimera === false || rtrim($primera) !== '---') {
            return ['frontmatter' => [], 'cuerpo' => $texto];
        }

        // Busca la línea de cierre "---" (o "...") recorriendo línea por línea.
        $lineas = [];
        $pos = $finPrimera + 1;
        $largo = strlen($texto);
        $cierre = null;
        while ($pos <= $largo) {
            $fin = strpos($texto, "\n", $pos);
            $linea = $fin === false ? substr($texto, $pos) : substr($texto, $pos, $fin - $pos);
            $siguiente = $fin === false ? $largo : $fin + 1;

            $recortada = rtrim($linea);
            if ($recortada === '---' || $recortada === '...') {
                $cierre = $siguiente;
                break;
            }

            $lineas[] = $linea;
            if ($fin === false) {
                break;
            }
            $pos = $siguiente;
        }

        if ($cierre === null) {
            // Sin cierre: no es frontmatter, todo es cuerpo.
            return ['frontmatter' => [], 'cuerpo' => $texto];
        }

        return [
            'frontmatter' => $this->parseLineas($lineas),
            'cuerpo' => (string) substr($texto, $cierre),
        ];
    }

    /**
     * @param string[] $lineas
     * @return array<string, mixed>
     */
    private function parseLineas(array $lineas): array
    {
        $datos = [];
        $claveLista = null;   // clave abierta esperando elementos "- x"
        $ultimaClave = null;  // para continuar cadenas en varias líneas

        foreach ($lineas as $linea) {
            if (trim($linea) === '' || preg_match('/^\s*#/', $linea)) {
                continue;
            }

            // Elemento de lista en bloque.
            if (preg_match('/^\s*-(?:\s+(.*))?$/u', $linea, $m)) {
                if ($claveLista !== null) {
                    if (!is_array($datos[$claveLista])) {
                        $datos[$claveLista] = [];
                    }
                    $datos[$claveLista][] = $this->parseValor(isset($m[1]) ? trim($m[1]) : '', false);
                    continue;
                }
                $datos[self::CLAVE_CRUDO][] = $linea;
                continue;
            }

            // clave: valor (la clave no empieza con espacio).
            if (preg_match('/^([^\s:#\-][^:]*?|"[^"]+"|\'[^\']+\'):(?:\s+(.*)|\s*)$/u', $linea, $m)) {
                $clave = trim($m[1], " \t\"'");
                $valor = isset($m[2]) ? trim($m[2]) : '';

                if ($valor === '') {
                    $datos[$clave] = null;
                    $claveLista = $clave;
                } else {
                    $datos[$clave] = $this->parseValor($valor, true);
                    $claveLista = null;
                }
                $ultimaClave = $clave;
                continue;
            }

            // Continuación indentada de un valor de texto (cadena en varias líneas).
            if ($ultimaClave !== null && preg_match('/^\s+\S/', $linea) && (is_string($datos[$ultimaClave] ?? null))) {
                $datos[$ultimaClave] .= ' ' . trim($linea);
                continue;
            }

            $datos[self::CLAVE_CRUDO][] = $linea;
            $claveLista = null;
        }

        return $datos;
    }

    /**
     * Convierte un valor escalar o una lista en línea.
     *
     * @return mixed
     */
    private function parseValor(string $valor, bool $permitirLista)
    {
        if ($valor === '') {
            return null;
        }

        $primero = $valor[0];
        $ultimo = substr($valor, -1);

        // Cadena entre comillas dobles: "…" (con escapes básicos).
        if ($primero === '"' && $ultimo === '"' && strlen($valor) >= 2) {
            $interior = substr($valor, 1, -1);
            if (!preg_match('/(?<!\\\\)"/', $interior)) {
                return strtr($interior, ['\\"' => '"', '\\\\' => '\\', '\\n' => "\n", '\\t' => "\t"]);
            }
        }

        // Cadena entre comillas simples: '…' ('' = comilla).
        if ($primero === "'" && $ultimo === "'" && strlen($valor) >= 2) {
            return str_replace("''", "'", substr($valor, 1, -1));
        }

        // Wikilink sin comillas: [[X]] (en YAML sería una lista anidada; Obsidian lo trata como texto).
        if (strncmp($valor, '[[', 2) === 0) {
            return $valor;
        }

        // Lista en línea: [a, "b c"].
        if ($permitirLista && $primero === '[' && $ultimo === ']') {
            return $this->parseListaEnLinea(substr($valor, 1, -1));
        }

        $minus = strtolower($valor);
        if ($minus === 'true') {
            return true;
        }
        if ($minus === 'false') {
            return false;
        }
        if ($minus === 'null' || $valor === '~') {
            return null;
        }

        // Números (sin ceros a la izquierda, para no perder códigos como "0083").
        if (preg_match('/^-?(0|[1-9]\d{0,17})$/', $valor)) {
            return (int) $valor;
        }
        if (preg_match('/^-?(0|[1-9]\d*)\.\d+$/', $valor)) {
            return (float) $valor;
        }

        return $valor;
    }

    /** @return array<int, mixed> */
    private function parseListaEnLinea(string $interior): array
    {
        if (trim($interior) === '') {
            return [];
        }

        $items = [];
        $actual = '';
        $comilla = null;
        $largo = strlen($interior);

        for ($i = 0; $i < $largo; $i++) {
            $c = $interior[$i];

            if ($comilla !== null) {
                $actual .= $c;
                if ($c === '\\' && $comilla === '"' && $i + 1 < $largo) {
                    $actual .= $interior[++$i];
                    continue;
                }
                if ($c === $comilla) {
                    $comilla = null;
                }
                continue;
            }

            if ($c === '"' || $c === "'") {
                $comilla = $c;
                $actual .= $c;
                continue;
            }

            if ($c === ',') {
                $items[] = $actual;
                $actual = '';
                continue;
            }

            $actual .= $c;
        }
        $items[] = $actual;

        $resultado = [];
        foreach ($items as $item) {
            $item = trim($item);
            if ($item === '') {
                continue;
            }
            $resultado[] = $this->parseValor($item, false);
        }

        return $resultado;
    }
}
