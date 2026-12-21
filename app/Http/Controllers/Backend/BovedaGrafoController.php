<?php

namespace App\Http\Controllers\Backend;

use App\Http\Controllers\Controller;
use App\Models\BovedaNota;
use App\Services\Boveda\GrafoBoveda;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Grafo de notas de la Bóveda (Cytoscape). Ver docs/boveda/01-diseno.md §9.2–§9.4.
 * Solo lectura: permiso `view` del módulo granular "boveda".
 */
class BovedaGrafoController extends Controller
{
    public function __construct()
    {
        $this->middleware('can-access-module:boveda,view')->only(['index', 'datos']);
    }

    public function index(Request $request)
    {
        $activas = fn () => DB::table('boveda_notas')->where('estado', BovedaNota::ESTADO_ACTIVA);

        // Carpetas por bóveda (solo las que tienen notas activas).
        $carpetas = [];
        foreach (BovedaNota::bovedas() as $boveda) {
            $carpetas[$boveda] = [];
        }
        foreach ($activas()->select(['boveda', 'carpeta'])->whereNotNull('carpeta')->distinct()->orderBy('carpeta')->get() as $fila) {
            $carpetas[$fila->boveda][] = $fila->carpeta;
        }

        $tipos = $activas()->whereNotNull('tipo')->distinct()->orderBy('tipo')->pluck('tipo')->all();
        $haySinTipo = $activas()->whereNull('tipo')->exists();

        $grafo = [
            'datosUrl' => route('admin.boveda.grafo.datos'),
            'buscarUrl' => route('admin.boveda.notas.buscar'),
            // Plantilla: el JS cambia el marcador por el id real.
            'notaUrl' => route('admin.boveda.notas.show', ['id' => 987654321]),
            'notaMarcador' => '987654321',
            'opciones' => [
                'bovedas' => BovedaNota::bovedas(),
                'carpetas' => $carpetas,
                'tipos' => $tipos,
                'sinTipo' => $haySinTipo ? GrafoBoveda::SIN_TIPO : null,
                'tipoManual' => GrafoBoveda::TIPO_MANUAL,
                'maxNodosDefecto' => GrafoBoveda::MAX_NODOS_DEFECTO,
                'maxNodosLimite' => GrafoBoveda::MAX_NODOS_LIMITE,
            ],
            // Filtros iniciales desde la URL (?boveda=tecnica&centro=12...).
            'filtros' => array_filter([
                'boveda' => $request->query('boveda'),
                'carpeta' => $request->query('carpeta'),
                'tipo' => $request->query('tipo'),
                'centro' => $request->query('centro'),
                'profundidad' => $request->query('profundidad'),
                'incluir_manuales' => $request->query('incluir_manuales'),
            ], fn ($v) => is_string($v) && $v !== ''),
        ];

        return view('admin-ui.boveda.grafo.index', compact('grafo'));
    }

    /** JSON del grafo: {status:'success', data:{nodos, aristas, total_nodos, total_aristas, recortado, centro}}. */
    public function datos(Request $request, GrafoBoveda $grafo): JsonResponse
    {
        $validados = $request->validate([
            'boveda' => ['nullable', 'string', Rule::in(BovedaNota::bovedas())],
            'carpeta' => ['nullable', 'string', 'max:255'],
            'tipo' => ['nullable'],
            'tipo.*' => ['string', 'max:40'],
            'centro' => ['nullable', 'integer', 'min:1'],
            'profundidad' => ['nullable', 'integer', 'between:1,2'],
            'incluir_manuales' => ['nullable', 'boolean'],
            'max_nodos' => ['nullable', 'integer', 'between:1,' . GrafoBoveda::MAX_NODOS_LIMITE],
        ]);

        $tipo = $validados['tipo'] ?? null;
        if ($tipo !== null && !is_string($tipo) && !is_array($tipo)) {
            return response()->json(['status' => 'error', 'message' => 'El filtro de tipo no es válido.'], 422);
        }
        if (is_string($tipo) && mb_strlen($tipo) > 400) {
            return response()->json(['status' => 'error', 'message' => 'El filtro de tipo no es válido.'], 422);
        }

        $data = $grafo->datos($validados);

        if (!empty($validados['centro']) && $data['centro'] === null) {
            return response()->json([
                'status' => 'error',
                'message' => 'La nota central no existe o está archivada.',
            ], 404);
        }

        return response()->json(['status' => 'success', 'data' => $data]);
    }
}
