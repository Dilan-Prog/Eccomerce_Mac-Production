<?php

namespace App\Http\Controllers\Backend;

use App\Http\Controllers\Controller;
use App\Http\Middleware\AttributionApiTokenMiddleware;
use App\Models\MarketingApiToken;
use App\Support\AdminTable\AdminTableRequest;
use App\Support\AdminTable\Queries\MarketingApiTokenTableQuery;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Pantalla Integraciones → n8n: CRUD de TODOS los tokens que usa n8n, en una sola tabla. El uso
 * (`scope`) decide qué rutas abre y un token de un uso no autentica las rutas de otro:
 *  - marketing          → /api/marketing/* (MarketingApiTokenMiddleware)
 *  - attribution        → GET /api/attribution/lookup (AttributionApiTokenMiddleware)
 *  - boveda_lectura     → GET /api/boveda/* (BovedaApiTokenMiddleware)
 *  - boveda_propuestas  → lo anterior + POST /api/boveda/propuestas
 * Vencimiento opcional (expires_at). Calco de
 * AspelApiTokenController pero para un universo de tokens aislado
 * (marketing_api_tokens, prefijo "mk_") — n8n consume estas rutas para leer
 * clientes/plantillas de correo, nunca las de Aspel. Sin export/bulk
 * actions a propósito — no tiene sentido exportar secretos a un Excel/CSV.
 */
class MarketingApiTokenController extends Controller
{
    public function __construct()
    {
        $this->middleware('can-access-module:marketing-integracion,view')->only(['index', 'tableData']);
        $this->middleware('can-access-module:marketing-integracion,create')->only(['createFragment', 'store']);
        $this->middleware('can-access-module:marketing-integracion,edit')->only(['editFragment', 'update', 'regenerate']);
        $this->middleware('can-access-module:marketing-integracion,delete')->only(['destroy']);
    }

    public function index()
    {
        // Datos informativos del endpoint de atribucion (Google Ads) para pegarlo en n8n. NUNCA incluye el token.
        $attributionToken = (string) config('attribution.api_token');
        $attribution = [
            'lookup_url' => url('/api/attribution/lookup'),
            'token_configured' => $attributionToken !== '',
            'token_length_ok' => strlen($attributionToken) >= AttributionApiTokenMiddleware::MIN_TOKEN_LENGTH,
            'min_length' => AttributionApiTokenMiddleware::MIN_TOKEN_LENGTH,
            // Solo un conteo de tokens activos con uso "Atribución Google Ads" creados en esta tabla.
            'db_tokens_active' => MarketingApiToken::activeAttributionCount(),
        ];

        // Rutas de la Bóveda para pegarlas en n8n (solo URLs, nunca tokens).
        $boveda = [
            ['GET', url('/api/boveda/clientes/notas'), 'Notas del agente de clientes (?tipo=&aplica=)', false],
            ['GET', url('/api/boveda/tecnica/buscar'), 'Buscar en la bóveda técnica (?q=&marca=&modelo=&tipo=&limite=)', false],
            ['GET', url('/api/boveda/notas') . '/{id}', 'Una nota con sus enlaces', false],
            ['GET', url('/api/boveda/notas') . '/{id}/paginas/{numero}', 'Una página de un manual', false],
            ['POST', url('/api/boveda/propuestas'), 'Proponer una nota nueva o un cambio (queda pendiente de revisión)', true],
        ];

        return view('admin-ui.marketing-tokens.index', compact('attribution', 'boveda'));
    }

    /** JSON data source for the custom admin table. */
    public function tableData(Request $request, MarketingApiTokenTableQuery $table)
    {
        return response()->json($table->paginate(AdminTableRequest::fromRequest($request)));
    }

    /** Bare form fragment for the admin-ui Crear modal (AU.FormModal) — no page layout. */
    public function createFragment()
    {
        return view('admin-ui.marketing-tokens._form');
    }

    /** Bare form fragment for the admin-ui Editar modal, pre-filled. */
    public function editFragment(string $id)
    {
        $marketingApiToken = MarketingApiToken::findOrFail($id);

        return view('admin-ui.marketing-tokens._form', compact('marketingApiToken'));
    }

    /**
     * Crea un token nuevo — key_id (identidad pública, siempre visible) +
     * secret (nunca se guarda en claro, solo su hash y sus últimos 4
     * caracteres). El valor completo "{key_id}.{secret}" viaja en
     * reveal_secret — es la ÚNICA vez que el backend lo entrega; el
     * frontend lo debe mostrar una sola vez (ver admin.js) y luego no hay
     * forma de recuperarlo, solo regenerarlo.
     */
    public function store(Request $request)
    {
        $request->validate([
            'name' => ['required', 'max:200'],
            // Sin `scope` (clientes viejos) = marketing, como antes.
            'scope' => ['nullable', Rule::in(array_keys(MarketingApiToken::useLabels()))],
            'expires_at' => ['nullable', 'date_format:Y-m-d', 'after:today'],
        ], [
            'expires_at.after' => 'La fecha de vencimiento debe ser posterior a hoy.',
        ]);

        $scope = $request->input('scope') ?: MarketingApiToken::SCOPE_MARKETING;
        $expiresAt = $this->expiresAt($request);
        if ($expiresAt instanceof \Illuminate\Http\JsonResponse) {
            return $expiresAt;
        }

        // Antes de migrar no existe la columna: un token de atribución no se podría distinguir del de
        // marketing y autenticaría las rutas equivocadas, así que se rechaza (el de marketing sigue igual).
        $hasScopeColumn = Schema::hasColumn('marketing_api_tokens', 'scope');
        if ($scope !== MarketingApiToken::SCOPE_MARKETING && !$hasScopeColumn) {
            return response()->json([
                'status' => 'error',
                'message' => 'Falta correr la migración que agrega el uso del token (php artisan migrate).',
            ], 422);
        }

        $secreto = MarketingApiToken::generar((string) $request->name, $scope, $expiresAt, $hasScopeColumn)['secreto'];

        return response()->json([
            'status' => 'success',
            'message' => 'Token creado con éxito.',
            'reveal_secret' => $secreto,
        ]);
    }

    /**
     * Vencimiento del formulario: fin del día elegido, o null si viene vacío. Si se pidió una fecha y la
     * columna aún no existe (deploy antes de migrar) responde 422 en vez de ignorarla en silencio.
     */
    private function expiresAt(Request $request): \Carbon\Carbon|\Illuminate\Http\JsonResponse|null
    {
        $valor = trim((string) $request->input('expires_at'));
        if ($valor === '') {
            return null;
        }

        if (!Schema::hasColumn('marketing_api_tokens', 'expires_at')) {
            return response()->json([
                'status' => 'error',
                'message' => 'Falta correr la migración que agrega el vencimiento del token (php artisan migrate).',
            ], 422);
        }

        return \Carbon\Carbon::createFromFormat('!Y-m-d', $valor)->endOfDay();
    }

    /**
     * Permite renombrar, activar/revocar y cambiar el uso — el valor del token nunca se edita aquí, ver
     * regenerate(). Cambiar el uso deja de autenticar de inmediato las rutas del uso anterior.
     */
    public function update(Request $request, string $id)
    {
        $request->validate([
            'name' => ['required', 'max:200'],
            'status' => ['required'],
            // Opcional: si no viene, el uso no cambia.
            'scope' => ['nullable', Rule::in(array_keys(MarketingApiToken::useLabels()))],
            // Opcional: vacío = sin vencimiento. Solo se toca si el formulario manda el campo.
            'expires_at' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $token = MarketingApiToken::findOrFail($id);
        $scope = $request->input('scope');

        $nuevaFecha = trim((string) $request->input('expires_at'));
        $fechaActual = $token->expires_at?->format('Y-m-d') ?? '';
        // Si la fecha no cambió (aunque ya haya pasado) se deja como está: así se puede renombrar o
        // revocar un token vencido. Una fecha NUEVA sí tiene que ser posterior a hoy.
        if ($request->has('expires_at') && $nuevaFecha !== $fechaActual) {
            if ($nuevaFecha !== '' && \Carbon\Carbon::createFromFormat('!Y-m-d', $nuevaFecha)->lte(today())) {
                return response()->json([
                    'message' => 'La fecha de vencimiento debe ser posterior a hoy.',
                    'errors' => ['expires_at' => ['La fecha de vencimiento debe ser posterior a hoy.']],
                ], 422);
            }
            $expiresAt = $this->expiresAt($request);
            if ($expiresAt instanceof \Illuminate\Http\JsonResponse) {
                return $expiresAt;
            }
            if ($expiresAt !== null || Schema::hasColumn('marketing_api_tokens', 'expires_at')) {
                $token->expires_at = $expiresAt;
            }
        }

        if ($scope && $scope !== ($token->scope ?: MarketingApiToken::SCOPE_MARKETING)) {
            if (!Schema::hasColumn('marketing_api_tokens', 'scope')) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Falta correr la migración que agrega el uso del token (php artisan migrate).',
                ], 422);
            }
            $token->scope = $scope;
        }

        $token->name = $request->name;
        $token->status = $request->status;
        $token->save();

        return response()->json([
            'status' => 'success',
            'message' => 'Token actualizado con éxito.',
        ]);
    }

    /**
     * Sobreescribe el secreto del token — invalida de inmediato el valor
     * anterior. El key_id NO cambia (es la identidad estable del token a
     * través de rotaciones); solo el secreto rota.
     */
    public function regenerate(string $id)
    {
        $token = MarketingApiToken::findOrFail($id);
        $secret = Str::random(40);
        $token->secret_hash = Hash::make($secret);
        $token->secret_last_four = substr($secret, -4);
        $token->save();

        return response()->json([
            'status' => 'success',
            'message' => 'Token regenerado con éxito.',
            'reveal_secret' => "{$token->key_id}.{$secret}",
        ]);
    }

    public function destroy(string $id)
    {
        $token = MarketingApiToken::findOrFail($id);
        $token->delete();

        return response()->json(['status' => 'success', 'message' => 'Token eliminado con éxito.']);
    }
}
