<?php

namespace App\Http\Controllers\Backend;

use App\Http\Controllers\Controller;
use App\Models\BovedaPropuesta;
use App\Services\Boveda\AprobadorPropuestas;
use App\Services\Boveda\EditorNotas;
use App\Services\Boveda\Excepciones\BovedaException;
use App\Support\AdminTable\AdminTableRequest;
use App\Support\AdminTable\Queries\BovedaPropuestaTableQuery;
use Illuminate\Http\Request;

/**
 * Propuestas (borradores) de la IA: tabla, revisión con diferencias y aprobar / rechazar.
 * Ver docs/boveda/01-diseno.md §9.3. Aprobar o rechazar exige el permiso `edit` del módulo.
 */
class BovedaPropuestaController extends Controller
{
    public function __construct(private AprobadorPropuestas $aprobador, private EditorNotas $editor)
    {
        $this->middleware('can-access-module:boveda,view')->only(['index', 'tableData', 'show']);
        $this->middleware('can-access-module:boveda,edit')->only(['aprobar', 'rechazar']);
    }

    public function index()
    {
        return view('admin-ui.boveda.propuestas.index');
    }

    public function tableData(Request $request, BovedaPropuestaTableQuery $table)
    {
        return response()->json($table->paginate(AdminTableRequest::fromRequest($request)));
    }

    public function show(string $id)
    {
        $propuesta = BovedaPropuesta::query()->with(['nota', 'token:id,name', 'revisor:id,name'])->findOrFail($id);
        $nota = $propuesta->nota;

        ['contenido' => $contenido, 'frontmatter' => $frontmatter] = $this->aprobador->separar($propuesta);
        // Sin frontmatter propuesto se conserva el de la nota (así lo aplica el aprobador).
        $frontmatterPropuesto = $frontmatter ?? ($nota?->frontmatter ?? []);

        $conflicto = $this->aprobador->cambioDesdeBase($propuesta);
        $soloLectura = $nota !== null && !$this->editor->esEditable($nota);
        $user = request()->user();

        $config = [
            'id' => $propuesta->id,
            'estado' => $propuesta->estado,
            'boveda' => $propuesta->boveda,
            'pendiente' => $propuesta->estado === BovedaPropuesta::ESTADO_PENDIENTE,
            'puedeRevisar' => $user ? $user->canPerform('boveda', 'edit') : false,
            'notaNueva' => $nota === null,
            'notaSoloLectura' => $soloLectura,
            'conflicto' => $conflicto,
            'ruta' => $nota?->ruta ?? $this->aprobador->rutaSugerida($propuesta),
            'actual' => $nota ? [
                'id' => $nota->id,
                'version' => (int) $nota->version,
                'contenido' => (string) $nota->contenido,
                'frontmatter_yaml' => $this->editor->yamlDesdeFrontmatter($nota->frontmatter),
            ] : null,
            'propuesta' => [
                'contenido' => $contenido,
                'frontmatter_yaml' => $this->editor->yamlDesdeFrontmatter($frontmatterPropuesto),
            ],
            'urls' => [
                'aprobar' => route('admin.boveda.propuestas.aprobar', $propuesta->id),
                'rechazar' => route('admin.boveda.propuestas.rechazar', $propuesta->id),
                'index' => route('admin.boveda.propuestas.index'),
                'buscar' => route('admin.boveda.notas.buscar'),
                'vistaPrevia' => route('admin.boveda.notas.vista-previa'),
                'notaBase' => url('admin/boveda/notas'),
            ],
        ];

        return view('admin-ui.boveda.propuestas.show', compact('propuesta', 'nota', 'config', 'conflicto', 'soloLectura'));
    }

    public function aprobar(Request $request, string $id)
    {
        $propuesta = BovedaPropuesta::query()->findOrFail($id);
        $datos = $request->validate([
            'contenido' => ['nullable', 'string', 'max:2000000'],
            'frontmatter_yaml' => ['nullable', 'string', 'max:50000'],
            'ruta' => ['nullable', 'string', 'max:600'],
            'comentario' => ['nullable', 'string', 'max:5000'],
        ]);

        $opciones = ['comentario' => $datos['comentario'] ?? null, 'ruta' => $datos['ruta'] ?? null];
        if ($request->has('frontmatter_yaml')) {
            $opciones['frontmatter_yaml'] = (string) ($datos['frontmatter_yaml'] ?? '');
        }
        $contenido = $request->has('contenido') ? (string) ($datos['contenido'] ?? '') : null;

        try {
            $nota = $this->aprobador->aprobar($propuesta, $request->user(), $contenido, $opciones);
        } catch (BovedaException $e) {
            return $this->error($request, $e);
        }

        return $this->ok($request, "Propuesta aprobada: la nota \"{$nota->titulo}\" va en la versión {$nota->version}.", [
            'nota_id' => $nota->id,
            'version' => (int) $nota->version,
            'redirect' => route('admin.boveda.notas.show', $nota->id),
        ]);
    }

    public function rechazar(Request $request, string $id)
    {
        $propuesta = BovedaPropuesta::query()->findOrFail($id);
        $datos = $request->validate(['comentario' => ['nullable', 'string', 'max:5000']]);

        try {
            $this->aprobador->rechazar($propuesta, $request->user(), $datos['comentario'] ?? null);
        } catch (BovedaException $e) {
            return $this->error($request, $e);
        }

        return $this->ok($request, 'Propuesta rechazada.', ['redirect' => route('admin.boveda.propuestas.index')]);
    }

    private function ok(Request $request, string $mensaje, array $extra = [])
    {
        if ($request->wantsJson()) {
            return response()->json(['status' => 'success', 'message' => $mensaje] + $extra);
        }

        return redirect($extra['redirect'] ?? route('admin.boveda.propuestas.index'))->with('success', $mensaje);
    }

    private function error(Request $request, BovedaException $e)
    {
        if (!$request->wantsJson()) {
            return redirect()->back()->withInput()->withErrors([$e->campo() ?? 'general' => $e->getMessage()]);
        }

        $payload = ['status' => 'error', 'message' => $e->getMessage()];
        if ($e->campo() !== null) {
            $payload['errors'] = [$e->campo() => [$e->getMessage()]];
        }

        return response()->json($payload, $e->status());
    }
}
