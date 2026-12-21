<?php

namespace App\Services\Boveda;

/**
 * Contadores y errores de una corrida de ImportadorObsidian.
 * Ver docs/boveda/01-diseno.md §4.3.
 */
class ResultadoImportacion
{
    public string $boveda = '';
    public bool $dryRun = false;

    /** Archivos .md encontrados (después de exclusiones) y procesados en esta corrida. */
    public int $encontradas = 0;
    public int $procesadas = 0;

    public int $nuevas = 0;
    public int $actualizadas = 0;
    public int $sinCambios = 0;
    /** Archivadas que volvieron a aparecer con el mismo hash (sin subir versión). */
    public int $reactivadas = 0;
    /** Reescritas por --forzar (páginas y enlaces) sin subir versión. */
    public int $reescritas = 0;
    public int $archivadas = 0;
    /** .md dentro de carpetas excluidas + archivos que no son .md (ej. .base). */
    public int $excluidas = 0;
    public int $sensibles = 0;
    /** Notas procesadas con indexar = false (sensibles + vacías). */
    public int $noIndexables = 0;
    public int $vacias = 0;
    public int $paginas = 0;
    public int $enlaces = 0;
    /** Enlaces nota|frontmatter sin destino activo (en dry-run: estimado contra los archivos encontrados). */
    public int $enlacesRotos = 0;

    /** Notas que cambiaron en Obsidian pero cuya versión actual vino de la web (no se tocaron, §9.3). */
    public int $conflictos = 0;
    /** Hash distinto pero mismo contenido (ej. .md exportado desde la web); se cuentan también en sin_cambios. */
    public int $equivalentes = 0;

    /** @var string[] "ruta: motivo" de cada conflicto */
    public array $listaConflictos = [];

    /** true si la salvaguarda del 20 % impidió archivar. */
    public bool $archivadoBloqueado = false;

    /** @var string[] "ruta: mensaje" */
    public array $errores = [];

    /** @var string[] avisos informativos (no cambian el código de salida) */
    public array $avisos = [];

    /** Falla general (carpeta inexistente, sin .md, bóveda inválida). No se tocó la BD. */
    public ?string $fallo = null;

    public float $segundos = 0.0;

    public function agregarError(string $ruta, string $mensaje): void
    {
        $this->errores[] = $ruta === '' ? $mensaje : "{$ruta}: {$mensaje}";
    }

    public function agregarConflicto(string $ruta, string $motivo): void
    {
        $this->conflictos++;
        $this->listaConflictos[] = "{$ruta}: {$motivo}";
    }

    public function tieneErrores(): bool
    {
        return $this->fallo !== null || $this->errores !== [];
    }

    public function exitoso(): bool
    {
        return !$this->tieneErrores();
    }

    /** @return array<string, int> contadores en el orden en que se muestran. */
    public function contadores(): array
    {
        return [
            'encontradas' => $this->encontradas,
            'procesadas' => $this->procesadas,
            'nuevas' => $this->nuevas,
            'actualizadas' => $this->actualizadas,
            'sin_cambios' => $this->sinCambios,
            'reactivadas' => $this->reactivadas,
            'reescritas' => $this->reescritas,
            'archivadas' => $this->archivadas,
            'excluidas' => $this->excluidas,
            'sensibles' => $this->sensibles,
            'no_indexables' => $this->noIndexables,
            'vacias' => $this->vacias,
            'paginas' => $this->paginas,
            'enlaces' => $this->enlaces,
            'enlaces_rotos' => $this->enlacesRotos,
            'conflictos' => $this->conflictos,
            'equivalentes' => $this->equivalentes,
            'errores' => count($this->errores),
        ];
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return $this->contadores() + [
            'boveda' => $this->boveda,
            'dry_run' => $this->dryRun,
            'archivado_bloqueado' => $this->archivadoBloqueado,
            'lista_errores' => $this->errores,
            'lista_conflictos' => $this->listaConflictos,
            'avisos' => $this->avisos,
            'fallo' => $this->fallo,
            'segundos' => $this->segundos,
        ];
    }
}
