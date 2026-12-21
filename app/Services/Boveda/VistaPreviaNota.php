<?php

namespace App\Services\Boveda;

use Illuminate\Support\Str;

/**
 * Vista previa segura (servidor) de una nota: Markdown → HTML con `html_input = escape` y sin
 * enlaces inseguros. Los [[wikilinks]] se convierten en enlaces al editor de la nota destino
 * cuando se pueden resolver (misma regla que ResolvedorEnlaces). Ver docs/boveda/01-diseno.md §9.4.
 *
 * Los wikilinks se cambian por marcadores alfanuméricos ANTES de pasar por Markdown (así nadie
 * puede inyectar HTML con el alias) y al final se reemplazan por HTML escapado. Dentro de bloques
 * de código y de código en línea no se tocan.
 */
class VistaPreviaNota
{
    private const REGEX_WIKILINK = '/(!?)\[\[([^\[\]]+)\]\]/u';

    /** Prefijo aleatorio de los marcadores (para que un texto literal no choque con ellos). */
    private string $nonce = '';

    public function __construct(private ?ResolvedorEnlaces $resolvedor = null)
    {
        $this->resolvedor ??= new ResolvedorEnlaces();
    }

    /**
     * @param callable(int): string $urlNota  id de la nota destino → URL
     */
    public function html(string $markdown, string $boveda, ?string $carpetaOrigen, callable $urlNota): string
    {
        $markdown = FrontmatterParser::normalizarSaltos($markdown);
        $enlaces = [];
        $this->nonce = strtolower(Str::random(10));
        $conMarcadores = $this->marcar($markdown, $enlaces);

        $html = (string) Str::markdown($conMarcadores, [
            'html_input' => 'escape',
            'allow_unsafe_links' => false,
        ]);

        if ($enlaces === []) {
            return $html;
        }

        $resolver = $this->resolvedor->paraBoveda($boveda);
        $reemplazos = [];
        foreach ($enlaces as $marca => $enlace) {
            $reemplazos[$marca] = $this->enlaceHtml($enlace, $resolver, $carpetaOrigen, $urlNota);
        }

        return strtr($html, $reemplazos);
    }

    /** Cambia los wikilinks fuera de código por marcadores `bvwl{n}x`. */
    private function marcar(string $markdown, array &$enlaces): string
    {
        $salida = [];
        $fence = null; // ['char' => '`'|'~', 'len' => n]

        foreach (explode("\n", $markdown) as $linea) {
            if (preg_match('/^\s{0,3}(`{3,}|~{3,})/', $linea, $m)) {
                $marcaFence = $m[1];
                if ($fence === null) {
                    $fence = ['char' => $marcaFence[0], 'len' => strlen($marcaFence)];
                } elseif ($marcaFence[0] === $fence['char'] && strlen($marcaFence) >= $fence['len'] && trim(substr(ltrim($linea), strlen($marcaFence))) === '') {
                    $fence = null;
                }
                $salida[] = $linea;
                continue;
            }
            if ($fence !== null || !str_contains($linea, '[[')) {
                $salida[] = $linea;
                continue;
            }

            // Fuera de código en línea: los segmentos pares de split por `…`.
            $partes = preg_split('/(`+[^`]*`+)/u', $linea, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$linea];
            foreach ($partes as $i => $parte) {
                if ($i % 2 === 1) {
                    continue;
                }
                $partes[$i] = preg_replace_callback(self::REGEX_WIKILINK, function (array $m) use (&$enlaces) {
                    $enlace = $this->leerWikilink($m[2]);
                    if ($enlace === null) {
                        return $m[0];
                    }
                    $marca = 'bvwl' . $this->nonce . count($enlaces) . 'x';
                    $enlaces[$marca] = $enlace;

                    return $marca;
                }, $parte) ?? $parte;
            }
            $salida[] = implode('', $partes);
        }

        return implode("\n", $salida);
    }

    /** @return array{destino: string, ancla: ?string, alias: ?string}|null */
    private function leerWikilink(string $interior): ?array
    {
        $alias = null;
        if (($pos = strpos($interior, '|')) !== false) {
            $alias = trim(substr($interior, $pos + 1));
            $interior = substr($interior, 0, $pos);
        }
        $ancla = null;
        if (($pos = strpos($interior, '#')) !== false) {
            $ancla = trim(substr($interior, $pos + 1));
            $interior = substr($interior, 0, $pos);
        }
        $destino = trim($interior);
        if ($destino === '') {
            return null;
        }

        return ['destino' => $destino, 'ancla' => $ancla !== '' ? $ancla : null, 'alias' => $alias !== '' ? $alias : null];
    }

    private function enlaceHtml(array $enlace, callable $resolver, ?string $carpetaOrigen, callable $urlNota): string
    {
        $texto = $enlace['alias'] ?? ($enlace['destino'] . ($enlace['ancla'] ? ' › ' . $enlace['ancla'] : ''));

        if (str_starts_with($enlace['destino'], NotaParser::PREFIJO_EXTERNO)) {
            return '<span class="bv-wikilink is-externo" title="' . e($enlace['destino']) . '">' . e($texto) . '</span>';
        }

        $id = $resolver($enlace['destino'], $carpetaOrigen);
        if ($id === null) {
            return '<span class="bv-wikilink is-roto" title="' . e('No existe: ' . $enlace['destino']) . '">' . e($texto) . '</span>';
        }

        return '<a class="bv-wikilink" href="' . e($urlNota((int) $id)) . '">' . e($texto) . '</a>';
    }
}
