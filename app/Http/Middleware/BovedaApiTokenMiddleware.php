<?php

namespace App\Http\Middleware;

use App\Models\MarketingApiToken;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route middleware `boveda.token` (ver $middlewareAliases en app/Http/Kernel.php). Protege
 * /api/boveda/*: n8n manda `Authorization: Bearer {key_id}.{secret}` con un token de la tabla común
 * marketing_api_tokens (Integraciones → n8n) con uso `boveda_lectura` o `boveda_propuestas`.
 * `boveda.token:propuestas` exige `boveda_propuestas` (POST /api/boveda/propuestas); sin parámetro
 * basta lectura. Un token de otro uso (marketing, atribución), vencido o revocado responde 401.
 * Ver docs/boveda/01-diseno.md §5 y §11.
 */
class BovedaApiTokenMiddleware
{
    public function handle(Request $request, Closure $next, ?string $scope = null): Response
    {
        $token = MarketingApiToken::findActiveByBearer((string) $request->bearerToken(), MarketingApiToken::SCOPES_BOVEDA);

        if (!$token) {
            return response()->json(['status' => 'error', 'message' => 'Token inválido o revocado.'], 401);
        }

        if ($scope === 'propuestas' && $token->scope !== MarketingApiToken::SCOPE_BOVEDA_PROPUESTAS) {
            return response()->json(['status' => 'error', 'message' => 'El token no tiene permiso para esta acción.'], 403);
        }

        $token->touchLastUsed();
        $request->attributes->set('boveda_token', $token);

        return $next($request);
    }
}
