<?php

namespace App\Console\Commands;

use App\Models\BovedaNota;
use App\Services\Boveda\ImportadorObsidian;
use Illuminate\Console\Command;

class BovedaImportar extends Command
{
    /**
     * php artisan boveda:importar tecnica "C:\ruta\Boveda Tecnica" --dry-run
     * php artisan boveda:importar clientes "C:\ruta\Boveda Clientes"
     * php artisan boveda:importar tecnica /ruta --limit=50        (no archiva faltantes)
     * php artisan boveda:importar tecnica /ruta --forzar          (reescribe páginas y enlaces sin subir versión)
     * php artisan boveda:importar tecnica /ruta --forzar-archivado (ignora la salvaguarda del 20 %)
     * php artisan boveda:importar tecnica /ruta --sin-archivar
     * php artisan boveda:importar clientes /ruta --sobrescribir-panel (pisa también lo editado en la web)
     *
     * Ver docs/boveda/01-diseno.md §4.5.
     */
    protected $signature = 'boveda:importar
        {boveda : clientes|tecnica}
        {ruta : carpeta raíz de la bóveda}
        {--dry-run : Solo lee y cuenta; no escribe en la base de datos}
        {--limit= : Procesa solo los primeros N archivos (no archiva faltantes)}
        {--forzar : Reescribe páginas y enlaces aunque el hash no cambie (sin subir versión)}
        {--forzar-archivado : Archiva faltantes aunque pase la salvaguarda del 20 %}
        {--sin-archivar : No archiva las notas que ya no existen}
        {--sobrescribir-panel : Sobrescribe (y archiva) también las notas cuya última versión vino del panel o de una propuesta}';

    protected $description = 'Importa una bóveda de Obsidian (.md) a las tablas boveda_* (notas, páginas, enlaces y versiones)';

    public function handle(ImportadorObsidian $importador): int
    {
        $boveda = (string) $this->argument('boveda');
        if (!in_array($boveda, BovedaNota::bovedas(), true)) {
            $this->error("Bóveda inválida: \"{$boveda}\". Usa: " . implode(' | ', BovedaNota::bovedas()));
            return self::FAILURE;
        }

        $limite = $this->option('limit');
        if ($limite !== null && $limite !== '' && (!ctype_digit((string) $limite) || (int) $limite < 1)) {
            $this->error('--limit debe ser un entero mayor que 0.');
            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');
        $ruta = (string) $this->argument('ruta');

        $this->info(($dryRun ? '[DRY-RUN] ' : '') . "Importando bóveda \"{$boveda}\" desde: {$ruta}");

        $resultado = $importador->importar($boveda, $ruta, [
            'dry_run' => $dryRun,
            'limite' => $limite !== null && $limite !== '' ? (int) $limite : null,
            'forzar' => (bool) $this->option('forzar'),
            'archivar_faltantes' => !$this->option('sin-archivar'),
            'forzar_archivado' => (bool) $this->option('forzar-archivado'),
            'sobrescribir_panel' => (bool) $this->option('sobrescribir-panel'),
            'conflictos_en_dry_run' => true,
        ]);

        if ($resultado->fallo !== null) {
            $this->error($resultado->fallo);
            return self::FAILURE;
        }

        $filas = [];
        foreach ($resultado->contadores() as $nombre => $valor) {
            $filas[] = [$nombre, $valor];
        }
        $this->table(['Contador', 'Valor'], $filas);

        $this->line(sprintf(
            'Tiempo: %.2f s · Memoria pico: %.1f MB',
            $resultado->segundos,
            memory_get_peak_usage(true) / 1048576
        ));

        if ($resultado->listaConflictos !== []) {
            $total = count($resultado->listaConflictos);
            $this->warn("Conflictos (se conservó la versión de la web; usa --sobrescribir-panel para pisarla)" . ($total > 20 ? ", primeros 20 de {$total}" : '') . ':');
            foreach (array_slice($resultado->listaConflictos, 0, 20) as $conflicto) {
                $this->line('  - ' . $conflicto);
            }
        }

        foreach ($resultado->avisos as $aviso) {
            $this->warn($aviso);
        }

        if ($resultado->errores !== []) {
            $total = count($resultado->errores);
            $this->error("Errores ({$total}" . ($total > 20 ? ', se muestran los primeros 20' : '') . '):');
            foreach (array_slice($resultado->errores, 0, 20) as $error) {
                $this->line('  - ' . $error);
            }
            return self::FAILURE;
        }

        $this->info('Listo.');

        return self::SUCCESS;
    }
}
