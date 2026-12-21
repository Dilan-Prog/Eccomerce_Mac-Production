<?php

namespace App\Http\Controllers\Backend;

use App\Http\Controllers\Controller;
use App\Models\BovedaEnlace;
use App\Models\BovedaNota;
use App\Models\BovedaPropuesta;
use App\Services\Boveda\ExportadorObsidian;
use App\Services\Boveda\ImportadorObsidian;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

/**
 * Bóveda → Sincronizar: resumen por bóveda, importar desde la carpeta del servidor
 * (config('boveda.rutas.*')) y exportar a Obsidian (.zip). Ver docs/boveda/01-diseno.md §9.
 */
class BovedaSincronizacionController extends Controller
{
    private const MAX_LISTA = 20;
    private const SEGUNDOS_CANDADO = 3600;

    public function __construct()
    {
        $this->middleware('can-access-module:boveda,view')->only(['index']);
        $this->middleware('can-access-module:boveda,edit')->only(['importar']);
        $this->middleware('can-access-module:boveda,export')->only(['exportar']);
    }

    public function index(Request $request)
    {
        $usuario = $request->user();
        $bovedas = [];
        foreach (BovedaNota::bovedas() as $boveda) {
            $bovedas[$boveda] = $this->resumen($boveda);
        }

        return view('admin-ui.boveda.sincronizar.index', [
            'bovedas' => $bovedas,
            'puedeImportar' => $usuario === null || $usuario->canPerform('boveda', 'edit'),
            'puedeExportar' => $usuario === null || $usuario->canPerform('boveda', 'export'),
        ]);
    }

    /** Importa (o simula) desde la carpeta configurada en el servidor. Responde JSON con los contadores. */
    public function importar(Request $request): JsonResponse
    {
        $datos = $request->validate([
            'boveda' => ['required', Rule::in(BovedaNota::bovedas())],
            'dry_run' => ['nullable', 'boolean'],
            'sobrescribir_panel' => ['nullable', 'boolean'],
        ], [
            'boveda.required' => 'Elige la bóveda.',
            'boveda.in' => 'Bóveda inválida.',
        ]);

        $boveda = $datos['boveda'];
        $ruta = self::rutaConfigurada($boveda);
        if ($ruta === null) {
            return response()->json([
                'status' => 'error',
                'message' => 'No hay una carpeta configurada en el servidor para esta bóveda. Corre el comando: ' . self::comandoImportar($boveda),
            ], 422);
        }

        $dryRun = (bool) ($datos['dry_run'] ?? false);
        $candado = $dryRun ? null : $this->candado($boveda);
        if ($candado === false) {
            return response()->json([
                'status' => 'error',
                'message' => 'Ya hay una importación de esta bóveda en curso. Espera a que termine.',
            ], 409);
        }

        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }
        @ignore_user_abort(true);

        try {
            $resultado = app(ImportadorObsidian::class)->importar($boveda, $ruta, [
                'dry_run' => $dryRun,
                'sobrescribir_panel' => (bool) ($datos['sobrescribir_panel'] ?? false),
                'conflictos_en_dry_run' => true,
            ]);
        } catch (Throwable $e) {
            report($e);

            return response()->json(['status' => 'error', 'message' => 'La importación falló: ' . $e->getMessage()], 500);
        } finally {
            if ($candado) {
                $candado->release();
            }
        }

        $data = [
            'boveda' => $boveda,
            'dry_run' => $resultado->dryRun,
            'contadores' => $resultado->contadores(),
            'errores' => array_slice($resultado->errores, 0, self::MAX_LISTA),
            'conflictos' => array_slice($resultado->listaConflictos, 0, self::MAX_LISTA),
            'avisos' => $resultado->avisos,
            'segundos' => $resultado->segundos,
            'resumen' => $this->resumen($boveda),
        ];

        if ($resultado->fallo !== null) {
            return response()->json(['status' => 'error', 'message' => $resultado->fallo, 'data' => $data], 422);
        }

        $mensaje = $resultado->dryRun ? 'Simulación terminada (no se guardó nada).' : 'Importación terminada.';
        if ($resultado->errores !== []) {
            $mensaje .= ' Hubo ' . count($resultado->errores) . ' error(es).';
        }
        if ($resultado->conflictos > 0) {
            $mensaje .= " {$resultado->conflictos} conflicto(s): se conservó la versión de la web.";
        }

        return response()->json([
            'status' => $resultado->errores === [] ? 'success' : 'warning',
            'message' => $mensaje,
            'data' => $data,
        ]);
    }

    /** Descarga boveda-{b}-{Ymd-His}.zip con las notas activas; el archivo se borra al enviarlo. */
    public function exportar(Request $request)
    {
        $boveda = (string) $request->query('boveda', '');
        if (!in_array($boveda, BovedaNota::bovedas(), true)) {
            abort(404, 'Bóveda inválida.');
        }

        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }

        try {
            $zip = app(ExportadorObsidian::class)->zip($boveda);
        } catch (Throwable $e) {
            report($e);
            if ($request->wantsJson()) {
                return response()->json(['status' => 'error', 'message' => 'No se pudo exportar: ' . $e->getMessage()], 500);
            }

            return redirect()->route('admin.boveda.sincronizar.index')->withErrors(['exportar' => 'No se pudo exportar: ' . $e->getMessage()]);
        }

        /** @var BinaryFileResponse $respuesta */
        $respuesta = response()->download($zip, 'boveda-' . $boveda . '-' . now()->format('Ymd-His') . '.zip', [
            'Content-Type' => 'application/zip',
        ]);

        return $respuesta->deleteFileAfterSend(true);
    }

    // ---------------------------------------------------------------------------------------

    /** @return array<string, mixed> */
    private function resumen(string $boveda): array
    {
        $porEstado = DB::table('boveda_notas')
            ->where('boveda', $boveda)
            ->select('estado', DB::raw('COUNT(*) as total'))
            ->groupBy('estado')
            ->pluck('total', 'estado');

        $ruta = self::rutaConfigurada($boveda);

        return [
            'activas' => (int) ($porEstado[BovedaNota::ESTADO_ACTIVA] ?? 0),
            'archivadas' => (int) ($porEstado[BovedaNota::ESTADO_ARCHIVADA] ?? 0),
            'sensibles' => DB::table('boveda_notas')
                ->where('boveda', $boveda)->where('estado', BovedaNota::ESTADO_ACTIVA)->where('sensible', true)->count(),
            'paginas' => DB::table('boveda_paginas as p')
                ->join('boveda_notas as n', 'n.id', '=', 'p.nota_id')
                ->where('n.boveda', $boveda)->where('n.estado', BovedaNota::ESTADO_ACTIVA)->count(),
            'enlaces_rotos' => DB::table('boveda_enlaces as e')
                ->join('boveda_notas as o', 'o.id', '=', 'e.origen_id')
                ->where('o.boveda', $boveda)->where('o.estado', BovedaNota::ESTADO_ACTIVA)
                ->whereIn('e.tipo', [BovedaEnlace::TIPO_NOTA, BovedaEnlace::TIPO_FRONTMATTER])
                ->whereNull('e.destino_id')->count(),
            'propuestas_pendientes' => DB::table('boveda_propuestas')
                ->where('boveda', $boveda)->where('estado', BovedaPropuesta::ESTADO_PENDIENTE)->count(),
            'ultima_importacion' => DB::table('boveda_notas')->where('boveda', $boveda)->max('importado_at'),
            'ruta' => $ruta,
            'ruta_configurada' => trim((string) config("boveda.rutas.{$boveda}")) !== '',
            'importable' => $ruta !== null,
            'comando' => self::comandoImportar($boveda),
            'comando_exportar' => "php artisan boveda:exportar {$boveda} --zip",
        ];
    }

    /** Carpeta del servidor configurada para la bóveda, solo si existe. */
    public static function rutaConfigurada(string $boveda): ?string
    {
        $ruta = trim((string) config("boveda.rutas.{$boveda}"));

        return $ruta !== '' && is_dir($ruta) ? $ruta : null;
    }

    public static function comandoImportar(string $boveda): string
    {
        return "php artisan boveda:importar {$boveda} \"<carpeta de la bóveda>\" --dry-run";
    }

    /** @return \Illuminate\Contracts\Cache\Lock|false|null null si el cache no soporta candados */
    private function candado(string $boveda)
    {
        try {
            $candado = Cache::lock('boveda-importar-' . $boveda, self::SEGUNDOS_CANDADO);
        } catch (Throwable $e) {
            return null;
        }

        return $candado->get() ? $candado : false;
    }
}
