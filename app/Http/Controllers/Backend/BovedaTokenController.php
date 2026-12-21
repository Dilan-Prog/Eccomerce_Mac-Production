<?php

namespace App\Http\Controllers\Backend;

use App\Http\Controllers\Controller;
use App\Models\BovedaApiToken;
use App\Support\AdminTable\AdminTableRequest;
use App\Support\AdminTable\Queries\BovedaTokenTableQuery;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Tokens de la API privada /api/boveda/* (n8n). Reemplaza en el panel a `php artisan boveda:token`.
 * Ver docs/boveda/01-diseno.md §5 y §9.
 *
 * El secreto se entrega UNA sola vez (al crear): solo se guarda su hash y sus últimos 4 caracteres.
 * No se puede editar ni regenerar: para rotar se crea otro y se revoca el anterior.
 */
class BovedaTokenController extends Controller
{
    public function __construct()
    {
        $this->middleware('can-access-module:boveda,view')->only(['index', 'tableData']);
        $this->middleware('can-access-module:boveda,create')->only(['store']);
        $this->middleware('can-access-module:boveda,edit')->only(['revocar']);
        $this->middleware('can-access-module:boveda,delete')->only(['destroy']);
    }

    public function index(Request $request)
    {
        $usuario = $request->user();

        return view('admin-ui.boveda.tokens.index', [
            'scopes' => BovedaApiToken::scopeLabels(),
            'puedeCrear' => $usuario === null || $usuario->canPerform('boveda', 'create'),
            'endpoints' => [
                ['GET', url('/api/boveda/clientes/notas'), 'Notas del agente de clientes (?tipo=&aplica=)', 'lectura'],
                ['GET', url('/api/boveda/tecnica/buscar'), 'Buscar en la bóveda técnica (?q=&marca=&modelo=&tipo=&limite=)', 'lectura'],
                ['GET', url('/api/boveda/notas') . '/{id}', 'Una nota con sus enlaces', 'lectura'],
                ['GET', url('/api/boveda/notas') . '/{id}/paginas/{numero}', 'Una página de un manual', 'lectura'],
                ['POST', url('/api/boveda/propuestas'), 'Proponer una nota nueva o un cambio (queda pendiente de revisión)', 'propuestas'],
            ],
        ]);
    }

    /** JSON para la tabla del panel. */
    public function tableData(Request $request, BovedaTokenTableQuery $table): JsonResponse
    {
        return response()->json($table->paginate(AdminTableRequest::fromRequest($request)));
    }

    /**
     * Crea un token y devuelve "{key_id}.{secreto}" en data.token. Es la ÚNICA vez que se entrega.
     */
    public function store(Request $request): JsonResponse
    {
        $datos = $request->validate([
            'name' => ['required', 'string', 'max:200'],
            'scope' => ['required', Rule::in(array_keys(BovedaApiToken::scopeLabels()))],
            'expires_at' => ['nullable', 'date_format:Y-m-d', 'after:today'],
        ], [
            'name.required' => 'Escribe un nombre para identificar el token.',
            'scope.in' => 'El permiso elegido no es válido.',
            'expires_at.after' => 'La fecha de vencimiento debe ser posterior a hoy.',
            'expires_at.date_format' => 'La fecha de vencimiento no es válida.',
        ]);

        $expira = !empty($datos['expires_at'])
            ? Carbon::createFromFormat('Y-m-d', $datos['expires_at'])->endOfDay()
            : null;

        $creado = BovedaApiToken::generar(trim($datos['name']), $datos['scope'], $expira);

        return response()->json([
            'status' => 'success',
            'message' => 'Token creado. Cópialo ahora: no se volverá a mostrar.',
            'data' => [
                'token' => $creado['secreto'],
                'key_id' => $creado['token']->key_id,
            ],
        ]);
    }

    /** Desactiva el token: deja de autenticar de inmediato. No se puede reactivar. */
    public function revocar(string $id): JsonResponse
    {
        $token = BovedaApiToken::findOrFail($id);
        $token->status = false;
        $token->save();

        return response()->json(['status' => 'success', 'message' => 'Token revocado.']);
    }

    public function destroy(string $id): JsonResponse
    {
        BovedaApiToken::findOrFail($id)->delete();

        return response()->json(['status' => 'success', 'message' => 'Token eliminado.']);
    }
}
