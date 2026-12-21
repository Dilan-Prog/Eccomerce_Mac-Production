<?php

namespace App\Services\Boveda;

/**
 * Resultado de leer una nota .md de Obsidian (DTO, sin lógica de BD).
 * Ver docs/boveda/01-diseno.md §4.2.
 */
class NotaParseada
{
    /** Ruta relativa sin `.md`, con `/` y en NFC. Ej. `20 Situaciones/Cotización completa`. */
    public string $ruta = '';

    /** Nombre del archivo sin `.md`. */
    public string $titulo = '';

    /** Primer segmento de la ruta; null si la nota está en la raíz. */
    public ?string $carpeta = null;

    /** `frontmatter.tipo` (estilo, regla, equipo, texto-manual…). */
    public ?string $tipo = null;

    /** @var array<string, mixed> */
    public array $frontmatter = [];

    /** Cuerpo sin frontmatter. En `texto-manual`, solo lo anterior a la primera `## Pág.`. */
    public string $contenido = '';

    /** @var array<int, string> numero => texto */
    public array $paginas = [];

    /**
     * @var array<int, array{destino: string, alias: ?string, ancla: ?string, tipo: string, campo: ?string}>
     */
    public array $enlaces = [];

    /** sha256 del texto normalizado (sin BOM, CRLF → LF). */
    public string $hash = '';

    /** true si el archivo no tiene texto (0 bytes o solo espacios). */
    public bool $vacia = false;

    // Técnica
    public ?string $marca = null;
    public ?string $modelo = null;
    public ?string $codigo = null;
    public ?string $estadoComercial = null;
    public ?string $modelosNorm = null;

    // Clientes
    /** @var string[]|null */
    public ?array $aplica = null;
    public bool $pasarAHumano = false;
}
