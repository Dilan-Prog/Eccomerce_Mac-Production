<?php

namespace App\Services\Boveda;

use App\Models\BovedaNota;
use App\Models\BovedaPagina;

/**
 * Arma el archivo .md completo de una nota (frontmatter + cuerpo [+ páginas de manual]),
 * compatible con Obsidian y con NotaParser. Lo usan:
 * - el panel, para calcular hash_contenido al guardar (así un reimport del archivo exportado
 *   queda "sin_cambios");
 * - el exportador a Obsidian.
 * Ver docs/boveda/01-diseno.md §9.
 */
class RenderizadorNota
{
    public function __construct(private ?FrontmatterWriter $writer = null)
    {
        $this->writer ??= new FrontmatterWriter();
    }

    /**
     * @param array<string,mixed>|null $frontmatter
     * @param iterable<BovedaPagina|object>|null $paginas filas con numero y texto (solo texto-manual)
     */
    public function renderizar(?array $frontmatter, string $contenido, ?iterable $paginas = null): string
    {
        $md = $this->writer->escribir($frontmatter ?? []);
        $cuerpo = rtrim(str_replace(["\r\n", "\r"], "\n", $contenido), "\n");

        if ($md !== '' && $cuerpo !== '') {
            $md .= "\n";
        }
        $md .= $cuerpo;

        if ($paginas !== null) {
            $documento = $this->documentoPdf($frontmatter ?? []);
            foreach ($paginas as $pagina) {
                $n = (int) $pagina->numero;
                $encabezado = "## Pág. {$n}";
                if ($documento !== null) {
                    $encabezado .= " · [[{$documento}#page={$n}|abrir aquí]]";
                }
                $md .= ($md === '' ? '' : "\n\n") . $encabezado . "\n\n~~~~text\n" . rtrim((string) $pagina->texto, "\n") . "\n~~~~";
            }
        }

        return $md === '' ? '' : $md . "\n";
    }

    public function renderizarNota(BovedaNota $nota): string
    {
        $paginas = $nota->tipo === NotaParser::TIPO_TEXTO_MANUAL
            ? $nota->paginas()->orderBy('numero')->cursor()
            : null;

        return $this->renderizar($nota->frontmatter, (string) $nota->contenido, $paginas);
    }

    /** Hash igual al del importador: sha256 del texto normalizado. */
    public function hash(string $md): string
    {
        return hash('sha256', FrontmatterParser::normalizarSaltos($md));
    }

    /** Ruta del PDF a partir de `documento: "[[90 Biblioteca/…pdf]]"` (si existe). */
    private function documentoPdf(array $frontmatter): ?string
    {
        $doc = $frontmatter['documento'] ?? null;
        if (is_array($doc)) {
            $doc = $doc[0] ?? null;
        }
        if (!is_string($doc) || $doc === '') {
            return null;
        }
        if (preg_match('/\[\[([^\]|#]+)/u', $doc, $m)) {
            return trim($m[1]);
        }

        return null;
    }
}
