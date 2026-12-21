<?php

namespace App\Http\Controllers\Backend;

use App\Http\Controllers\Controller;
use App\Models\BovedaEnlace;
use App\Models\BovedaNota;
use App\Models\BovedaPropuesta;
use App\Models\BovedaVersion;
use App\Services\Boveda\EditorNotas;
use App\Services\Boveda\Excepciones\BovedaException;
use App\Services\Boveda\Excepciones\ConflictoVersionException;
use App\Services\Boveda\NotaParser;
use App\Services\Boveda\VistaPreviaNota;
use App\Support\AdminTable\AdminTableRequest;
use App\Support\AdminTable\Queries\BovedaNotaTableQuery;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Notas de la Bóveda en el panel: tabla, editor (crear / editar / archivar / restaurar),
 * vista previa, autocompletado de [[…]], páginas de manuales y versiones.
 * Ver docs/boveda/01-diseno.md §9.
 *
 * Todas las escrituras pasan por EditorNotas (misma lógica que el importador).
 * Las respuestas de las acciones son JSON `{status, message, …}` (el editor usa AU.request);
 * si la petición no pide JSON se redirige con el mensaje en sesión.
 */
class BovedaNotaController extends Controller
{
    /** Límite del cuerpo de una nota editada en el panel (los manuales no se editan). */
    private const MAX_CONTENIDO = 2000000;

    public function __construct(private EditorNotas $editor)
    {
        $this->middleware('can-access-module:boveda,view')->only([
            'index', 'tableData', 'buscar', 'vistaPrevia', 'show', 'paginas', 'versiones', 'versionMostrar',
        ]);
        $this->middleware('can-access-module:boveda,create')->only(['create', 'store']);
        $this->middleware('can-access-module:boveda,edit')->only(['update', 'archivar', 'restaurar', 'versionRestaurar']);
    }

    // ---------------------------------------------------------------------------------------
    // Tabla
    // ---------------------------------------------------------------------------------------

    public function index()
    {
        $carpetas = BovedaNota::query()
            ->select(['boveda', 'carpeta'])
            ->distinct()
            ->orderBy('carpeta')
            ->get()
            ->groupBy('boveda')
            ->map(fn ($filas) => $filas->pluck('carpeta')->map(fn ($c) => $c ?? '(raiz)')->values())
            ->all();

        $tipos = BovedaNota::query()->whereNotNull('tipo')->distinct()->orderBy('tipo')->pluck('tipo')->all();

        $pendientes = BovedaPropuesta::query()
            ->where('estado', BovedaPropuesta::ESTADO_PENDIENTE)
            ->count();

        return view('admin-ui.boveda.notas.index', compact('carpetas', 'tipos', 'pendientes'));
    }

    public function tableData(Request $request, BovedaNotaTableQuery $table)
    {
        return response()->json($table->paginate(AdminTableRequest::fromRequest($request)));
    }

    /** Autocompletado de `[[…]]` y resolución de wikilinks en la vista previa: hasta 15 notas activas. */
    public function buscar(Request $request)
    {
        $q = trim((string) $request->input('q', ''));
        $boveda = (string) $request->input('boveda', '');

        $query = BovedaNota::query()
            ->activas()
            ->select(['id', 'titulo', 'ruta', 'tipo', 'boveda']);

        if (in_array($boveda, BovedaNota::bovedas(), true)) {
            $query->where('boveda', $boveda);
        }

        if ($q !== '') {
            $q = mb_substr($q, 0, 200);
            $like = '%' . $this->escaparLike($q) . '%';
            $inicio = $this->escaparLike($q) . '%';
            $query->where(function ($w) use ($like) {
                $w->whereRaw("titulo LIKE ? ESCAPE '!'", [$like])->orWhereRaw("ruta LIKE ? ESCAPE '!'", [$like]);
            })->orderByRaw("CASE WHEN titulo LIKE ? ESCAPE '!' THEN 0 ELSE 1 END", [$inicio]);
        }

        $notas = $query->orderByRaw('LENGTH(titulo)')->orderBy('titulo')->limit(15)->get()
            ->map(fn (BovedaNota $n) => [
                'id' => $n->id,
                'titulo' => $n->titulo,
                'ruta' => $n->ruta,
                'tipo' => $n->tipo,
                'url' => route('admin.boveda.notas.show', $n->id),
            ])->values();

        return response()->json(['status' => 'success', 'data' => $notas]);
    }

    /** POST markdown → HTML seguro (Str::markdown con html_input=escape) con [[wikilinks]] resueltos. */
    public function vistaPrevia(Request $request, VistaPreviaNota $vista)
    {
        $datos = $request->validate([
            'contenido' => ['nullable', 'string', 'max:' . self::MAX_CONTENIDO],
            'boveda' => ['required', Rule::in(BovedaNota::bovedas())],
            'nota_id' => ['nullable', 'integer'],
            'ruta' => ['nullable', 'string', 'max:600'],
        ]);

        $carpeta = null;
        if (!empty($datos['ruta'])) {
            $ruta = NotaParser::normalizarRuta($datos['ruta']);
            $carpeta = str_contains($ruta, '/') ? substr($ruta, 0, (int) strpos($ruta, '/')) : null;
        } elseif (!empty($datos['nota_id'])) {
            $carpeta = BovedaNota::query()->whereKey($datos['nota_id'])->value('carpeta');
        }

        $html = $vista->html(
            (string) ($datos['contenido'] ?? ''),
            $datos['boveda'],
            $carpeta,
            fn (int $id) => route('admin.boveda.notas.show', $id)
        );

        return response()->json(['status' => 'success', 'html' => $html]);
    }

    // ---------------------------------------------------------------------------------------
    // Editor
    // ---------------------------------------------------------------------------------------

    public function create(Request $request)
    {
        $boveda = in_array($request->input('boveda'), BovedaNota::bovedas(), true)
            ? $request->input('boveda')
            : BovedaNota::BOVEDA_CLIENTES;

        $carpeta = trim((string) $request->input('carpeta', ''));
        $nota = null;
        $config = $this->configEditor(null, $boveda, $carpeta !== '' && $carpeta !== '(raiz)' ? $carpeta . '/' : '');

        return view('admin-ui.boveda.notas.editor', compact('nota', 'config', 'boveda'));
    }

    public function store(Request $request)
    {
        $datos = $request->validate([
            'boveda' => ['required', Rule::in(BovedaNota::bovedas())],
            'ruta' => ['required', 'string', 'max:600'],
            'contenido' => ['nullable', 'string', 'max:' . self::MAX_CONTENIDO],
            'frontmatter_yaml' => ['nullable', 'string', 'max:50000'],
        ]);

        try {
            $nota = $this->editor->crear($datos['boveda'], [
                'ruta' => $datos['ruta'],
                'contenido' => $datos['contenido'] ?? '',
                'frontmatter_yaml' => $datos['frontmatter_yaml'] ?? '',
            ], $request->user());
        } catch (BovedaException $e) {
            return $this->error($request, $e);
        }

        return $this->ok($request, 'Nota creada (versión 1).', [
            'nota' => $this->datosNota($nota),
            'redirect' => route('admin.boveda.notas.show', $nota->id),
        ], 201);
    }

    public function show(string $id)
    {
        $nota = BovedaNota::query()->findOrFail($id);
        $boveda = $nota->boveda;
        $config = $this->configEditor($nota, $boveda, $nota->ruta);

        return view('admin-ui.boveda.notas.editor', compact('nota', 'config', 'boveda'));
    }

    public function update(Request $request, string $id)
    {
        $nota = BovedaNota::query()->findOrFail($id);

        $datos = $request->validate([
            'version_base' => ['required', 'integer', 'min:1'],
            'ruta' => ['nullable', 'string', 'max:600'],
            'contenido' => ['nullable', 'string', 'max:' . self::MAX_CONTENIDO],
            'frontmatter_yaml' => ['nullable', 'string', 'max:50000'],
        ]);

        $versionAntes = (int) $nota->version;
        $rutaAntes = $nota->ruta;

        try {
            $nota = $this->editor->guardar($nota, [
                'version_base' => (int) $datos['version_base'],
                'ruta' => $datos['ruta'] ?? null,
                'contenido' => $datos['contenido'] ?? '',
                'frontmatter_yaml' => $datos['frontmatter_yaml'] ?? '',
            ], $request->user());
        } catch (BovedaException $e) {
            return $this->error($request, $e);
        }

        if ((int) $nota->version !== $versionAntes) {
            $mensaje = "Guardado (versión {$nota->version}).";
        } elseif ($nota->ruta !== $rutaAntes) {
            $mensaje = 'Nota renombrada.';
        } else {
            $mensaje = 'Sin cambios: el contenido es igual a la versión actual.';
        }

        return $this->ok($request, $mensaje, [
            'nota' => $this->datosNota($nota),
            'enlaces' => $this->datosEnlaces($nota),
        ]);
    }

    public function archivar(Request $request, string $id)
    {
        $nota = $this->editor->archivar(BovedaNota::query()->findOrFail($id), $request->user());

        return $this->ok($request, 'Nota archivada: la API ya no la devuelve.', ['nota' => $this->datosNota($nota)]);
    }

    public function restaurar(Request $request, string $id)
    {
        $nota = $this->editor->restaurar(BovedaNota::query()->findOrFail($id), $request->user());

        return $this->ok($request, 'Nota restaurada.', ['nota' => $this->datosNota($nota)]);
    }

    /** Páginas de un texto de manual: ?desde=1&cantidad=5 (máximo 20). */
    public function paginas(Request $request, string $id)
    {
        $nota = BovedaNota::query()->findOrFail($id, ['id', 'tipo']);
        $desde = max(1, (int) $request->input('desde', 1));
        $cantidad = max(1, min(20, (int) $request->input('cantidad', 5)));

        $consulta = $nota->paginas();
        $total = (clone $consulta)->count();
        $paginas = $consulta->where('numero', '>=', $desde)->limit($cantidad)->get(['numero', 'texto'])
            ->map(fn ($p) => ['numero' => (int) $p->numero, 'texto' => (string) $p->texto])
            ->values();

        $max = $total > 0 ? (int) $nota->paginas()->max('numero') : 0;

        return response()->json([
            'status' => 'success',
            'data' => [
                'total' => $total,
                'ultima' => $max,
                'desde' => $desde,
                'cantidad' => $cantidad,
                'paginas' => $paginas,
            ],
        ]);
    }

    // ---------------------------------------------------------------------------------------
    // Versiones
    // ---------------------------------------------------------------------------------------

    public function versiones(string $id)
    {
        $nota = BovedaNota::query()->findOrFail($id, ['id', 'version']);

        $versiones = BovedaVersion::query()
            ->where('nota_id', $nota->id)
            ->with('user:id,name')
            ->orderByDesc('version')
            ->get(['id', 'nota_id', 'version', 'origen', 'user_id', 'hash_contenido', 'created_at'])
            ->map(fn (BovedaVersion $v) => [
                'version' => $v->version,
                'origen' => $v->origen,
                'origen_label' => $this->origenLabel($v->origen),
                'user' => $v->user?->name,
                'created_at' => $v->created_at?->copy()->timezone('America/Mexico_City')->format('d/m/Y H:i'),
                'hash' => $v->hash_contenido,
                'actual' => (int) $v->version === (int) $nota->version,
            ])->values();

        return response()->json(['status' => 'success', 'data' => $versiones, 'version_actual' => (int) $nota->version]);
    }

    public function versionMostrar(string $id, string $version)
    {
        $v = $this->buscarVersion($id, $version);

        return response()->json([
            'status' => 'success',
            'data' => [
                'version' => $v->version,
                'origen' => $v->origen,
                'origen_label' => $this->origenLabel($v->origen),
                'user' => $v->user?->name,
                'created_at' => $v->created_at?->copy()->timezone('America/Mexico_City')->format('d/m/Y H:i'),
                'hash' => $v->hash_contenido,
                'contenido' => (string) $v->contenido,
                'frontmatter' => $v->frontmatter,
                'frontmatter_yaml' => $this->editor->yamlDesdeFrontmatter($v->frontmatter),
                'markdown' => $this->editor->markdown($v->frontmatter, $v->contenido),
            ],
        ]);
    }

    /** Vuelve al contenido de una versión anterior creando una versión NUEVA (origen panel). */
    public function versionRestaurar(Request $request, string $id, string $version)
    {
        $nota = BovedaNota::query()->findOrFail($id);
        $v = $this->buscarVersion($id, $version);
        $request->validate(['version_base' => ['nullable', 'integer', 'min:1']]);

        $versionAntes = (int) $nota->version;
        try {
            $nota = $this->editor->guardar($nota, [
                'contenido' => (string) $v->contenido,
                'frontmatter' => $v->frontmatter ?? [],
                'version_base' => $request->input('version_base'),
            ], $request->user(), BovedaVersion::ORIGEN_PANEL);
        } catch (BovedaException $e) {
            return $this->error($request, $e);
        }

        $mensaje = (int) $nota->version !== $versionAntes
            ? "Se restauró la versión {$v->version} como versión {$nota->version}."
            : "La versión {$v->version} es igual a la actual: no hubo cambios.";

        return $this->ok($request, $mensaje, ['nota' => $this->datosNota($nota)]);
    }

    // ---------------------------------------------------------------------------------------
    // Ayudas
    // ---------------------------------------------------------------------------------------

    private function buscarVersion(string $id, string $version): BovedaVersion
    {
        return BovedaVersion::query()
            ->where('nota_id', (int) $id)
            ->where('version', (int) $version)
            ->with('user:id,name')
            ->firstOrFail();
    }

    private function origenLabel(?string $origen): string
    {
        return match ($origen) {
            BovedaVersion::ORIGEN_IMPORTACION => 'Importación',
            BovedaVersion::ORIGEN_PANEL => 'Panel',
            BovedaVersion::ORIGEN_PROPUESTA => 'Propuesta IA',
            default => (string) $origen,
        };
    }

    private function datosNota(BovedaNota $nota): array
    {
        return [
            'id' => $nota->id,
            'boveda' => $nota->boveda,
            'ruta' => $nota->ruta,
            'titulo' => $nota->titulo,
            'carpeta' => $nota->carpeta,
            'tipo' => $nota->tipo,
            'version' => (int) $nota->version,
            'estado' => $nota->estado,
            'indexar' => (bool) $nota->indexar,
            'sensible' => (bool) $nota->sensible,
            'orden' => $nota->orden,
            'hash' => $nota->hash_contenido,
            'editable' => $this->editor->esEditable($nota),
            'url' => route('admin.boveda.notas.show', $nota->id),
        ];
    }

    /** Enlaces salientes (con su destino) y entrantes (solo de notas activas). */
    private function datosEnlaces(BovedaNota $nota): array
    {
        $salientes = BovedaEnlace::query()
            ->where('origen_id', $nota->id)
            ->with('destino:id,titulo,ruta,estado')
            ->orderBy('id')
            ->get()
            ->map(fn (BovedaEnlace $e) => [
                'destino_id' => $e->destino_id,
                'destino_texto' => $e->destino_texto,
                'titulo' => $e->destino?->titulo,
                'alias' => $e->alias,
                'ancla' => $e->ancla,
                'tipo' => $e->tipo,
                'campo' => $e->campo,
                'url' => $e->destino_id ? route('admin.boveda.notas.show', $e->destino_id) : null,
            ])->values()->all();

        $entrantes = BovedaEnlace::query()
            ->where('destino_id', $nota->id)
            ->whereHas('origen', fn ($q) => $q->where('estado', BovedaNota::ESTADO_ACTIVA))
            ->with('origen:id,titulo,ruta')
            ->get()
            ->unique('origen_id')
            ->map(fn (BovedaEnlace $e) => [
                'origen_id' => $e->origen_id,
                'titulo' => $e->origen?->titulo,
                'ruta' => $e->origen?->ruta,
                'url' => route('admin.boveda.notas.show', $e->origen_id),
            ])->values()->all();

        return ['salientes' => $salientes, 'entrantes' => $entrantes];
    }

    /** Datos para window.AU_BOVEDA_EDITOR (lo lee public/admin-ui/js/boveda/editor.js). */
    private function configEditor(?BovedaNota $nota, string $boveda, string $ruta): array
    {
        $user = request()->user();
        $tipos = BovedaNota::query()->where('boveda', $boveda)->whereNotNull('tipo')
            ->where('tipo', '!=', NotaParser::TIPO_TEXTO_MANUAL)
            ->distinct()->orderBy('tipo')->pluck('tipo')->all();
        $aplica = $boveda === BovedaNota::BOVEDA_CLIENTES
            ? BovedaNota::query()->where('boveda', $boveda)->whereNotNull('aplica')->pluck('aplica')->flatten()->filter()->unique()->sort()->values()->all()
            : [];

        $config = [
            'modo' => $nota ? 'editar' : 'crear',
            'boveda' => $boveda,
            'tipos' => $tipos,
            'aplica' => $aplica,
            'puedeEditar' => $user ? $user->canPerform('boveda', 'edit') : false,
            'puedeCrear' => $user ? $user->canPerform('boveda', 'create') : false,
            'urls' => [
                'store' => route('admin.boveda.notas.store'),
                'buscar' => route('admin.boveda.notas.buscar'),
                'vistaPrevia' => route('admin.boveda.notas.vista-previa'),
                'index' => route('admin.boveda.index'),
                'crear' => route('admin.boveda.notas.create'),
                'notaBase' => url('admin/boveda/notas'),
            ],
            'nota' => null,
            'ruta' => $ruta,
            'contenido' => '',
            'frontmatter_yaml' => '',
            'enlaces' => ['salientes' => [], 'entrantes' => []],
        ];

        if ($nota) {
            $config['nota'] = $this->datosNota($nota) + [
                'paginas' => $nota->tipo === NotaParser::TIPO_TEXTO_MANUAL ? $nota->paginas()->count() : 0,
                'importado_at' => $nota->importado_at?->copy()->timezone('America/Mexico_City')->format('d/m/Y H:i'),
            ];
            $config['contenido'] = (string) $nota->contenido;
            $config['frontmatter_yaml'] = $this->editor->yamlDesdeFrontmatter($nota->frontmatter);
            $config['enlaces'] = $this->datosEnlaces($nota);
            $config['urls'] += [
                'update' => route('admin.boveda.notas.update', $nota->id),
                'archivar' => route('admin.boveda.notas.archivar', $nota->id),
                'restaurar' => route('admin.boveda.notas.restaurar', $nota->id),
                'paginas' => route('admin.boveda.notas.paginas', $nota->id),
                'versiones' => route('admin.boveda.notas.versiones', $nota->id),
            ];
        }

        return $config;
    }

    private function escaparLike(string $texto): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $texto);
    }

    private function ok(Request $request, string $mensaje, array $extra = [], int $status = 200)
    {
        if ($request->wantsJson()) {
            return response()->json(['status' => 'success', 'message' => $mensaje] + $extra, $status);
        }

        $destino = $extra['redirect'] ?? null;

        return ($destino ? redirect($destino) : redirect()->back())->with('success', $mensaje);
    }

    /** BovedaException → JSON {status:error, message, errors} con su código (409 en conflictos, 422 el resto). */
    private function error(Request $request, BovedaException $e)
    {
        if (!$request->wantsJson()) {
            return redirect()->back()->withInput()->withErrors([$e->campo() ?? 'general' => $e->getMessage()]);
        }

        $payload = ['status' => 'error', 'message' => $e->getMessage()];
        if ($e->campo() !== null) {
            $payload['errors'] = [$e->campo() => [$e->getMessage()]];
        }
        if ($e instanceof ConflictoVersionException) {
            $payload['version_actual'] = $e->versionActual;
        }

        return response()->json($payload, $e->status());
    }
}
