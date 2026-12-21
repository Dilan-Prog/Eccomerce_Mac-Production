<?php

namespace App\Console\Commands;

use App\Models\BovedaNota;
use App\Services\Boveda\ExportadorObsidian;
use Illuminate\Console\Command;
use Throwable;

/**
 * Exporta una bóveda de la BD a archivos .md para abrirla en Obsidian. Ver docs/boveda/01-diseno.md §9.3.
 *
 *   php artisan boveda:exportar tecnica "C:\exports\Boveda Tecnica"
 *   php artisan boveda:exportar clientes --zip                 (deja el .zip en config('boveda.exportar_dir'))
 *   php artisan boveda:exportar clientes "C:\exports" --zip    (mueve el .zip a esa carpeta)
 *
 * Solo lee la BD: no cambia ninguna nota.
 */
class BovedaExportar extends Command
{
    protected $signature = 'boveda:exportar
        {boveda : clientes|tecnica}
        {destino? : Carpeta donde se escriben los .md (con --zip: carpeta donde se deja el .zip)}
        {--zip : Arma un .zip en lugar de escribir la carpeta}';

    protected $description = 'Exporta una bóveda (notas activas) a archivos .md compatibles con Obsidian, o a un .zip';

    public function handle(ExportadorObsidian $exportador): int
    {
        $boveda = (string) $this->argument('boveda');
        if (!in_array($boveda, BovedaNota::bovedas(), true)) {
            $this->error("Bóveda inválida: \"{$boveda}\". Usa: " . implode(' | ', BovedaNota::bovedas()));
            return self::FAILURE;
        }

        $destino = trim((string) $this->argument('destino'));
        $inicio = microtime(true);

        try {
            if ($this->option('zip')) {
                $zip = $exportador->zip($boveda);
                if ($destino !== '') {
                    if (!is_dir($destino) && !@mkdir($destino, 0775, true) && !is_dir($destino)) {
                        $this->error("No se pudo crear la carpeta: {$destino}");
                        return self::FAILURE;
                    }
                    $final = rtrim(str_replace('\\', '/', $destino), '/') . '/' . basename($zip);
                    if (!@rename($zip, $final)) {
                        if (!@copy($zip, $final)) {
                            $this->error("No se pudo mover el zip a: {$final}");
                            return self::FAILURE;
                        }
                        @unlink($zip);
                    }
                    $zip = $final;
                }
                $resultado = $exportador->ultimoResultado;
            } else {
                if ($destino === '') {
                    $this->error('Indica la carpeta de destino o usa --zip.');
                    return self::FAILURE;
                }
                $resultado = $exportador->exportar($boveda, $destino);
            }
        } catch (Throwable $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        }

        $this->table(['Contador', 'Valor'], [
            ['notas', $resultado['notas']],
            ['paginas', $resultado['paginas']],
            ['carpetas', $resultado['carpetas']],
            ['sensibles', $resultado['sensibles']],
            ['omitidas', $resultado['omitidas']],
            ['MB', round($resultado['bytes'] / 1048576, 1)],
        ]);

        if (isset($zip)) {
            $this->line(sprintf('Zip: %s (%.1f MB)', $zip, filesize($zip) / 1048576));
        } else {
            $this->line('Carpeta: ' . $resultado['destino']);
        }
        $this->line(sprintf(
            'Tiempo: %.2f s · Memoria pico: %.1f MB',
            microtime(true) - $inicio,
            memory_get_peak_usage(true) / 1048576
        ));

        if ($resultado['errores'] !== []) {
            $total = count($resultado['errores']);
            $this->error("Errores ({$total}" . ($total > 20 ? ', se muestran los primeros 20' : '') . '):');
            foreach (array_slice($resultado['errores'], 0, 20) as $error) {
                $this->line('  - ' . $error);
            }
            return self::FAILURE;
        }

        $this->info('Listo.');

        return self::SUCCESS;
    }
}
