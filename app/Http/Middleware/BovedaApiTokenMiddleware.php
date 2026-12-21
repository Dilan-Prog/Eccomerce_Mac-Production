<?php

namespace App\Http\Middleware;

use App\Models\BovedaApiToken;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route middleware `boveda.token` (ver $middlewareAliases en app/Http/Kernel.php). Protege
 * /api/boveda/*: n8n manda `Authorization: Bearer {key_id}.{secret}` con un token de
 * boveda_api_tokens (sistema aislado de aspel/marketing). `boveda.token:propuestas` exige ese
 * scope (POST /api/boveda/propuestas); sin parámetro basta lectura. Un token vencido
 * (expires_at) o revocado (status = 0) no autentica. Ver docs/boveda/01-diseno.md §5.
 */
class BovedaApiTokenMiddleware
{
    public function handle(Request $request, Closure $next, ?string $scope = null): Response
    {
        $token = BovedaApiToken::findActiveByBearer((string) $request->bearerToken());

        if (!$token) {
            return response()->json(['status' => 'error', 'message' => 'Token inválido o revocado.'], 401);
        }

        if (!$token->permite($scope)) {
            return response()->json(['status' => 'error', 'message' => 'El token no tiene permiso para esta acción.'], 403);
        }

        $token->touchLastUsed();
        $request->attributes->set('boveda_token', $token);

        return $next($request);
    }
}
