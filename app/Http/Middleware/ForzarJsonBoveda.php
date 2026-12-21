<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route middleware `boveda.json`: fuerza `Accept: application/json` en /api/boveda/* para que la
 * validación (422), los 404 y los errores salgan en JSON aunque n8n no mande la cabecera.
 * Como `throttle` y `SubstituteBindings` corren antes, Handler::register() además usa
 * shouldRenderJsonWhen() para /api/boveda/*. Ver docs/boveda/01-diseno.md §5.
 */
class ForzarJsonBoveda
{
    public function handle(Request $request, Closure $next): Response
    {
        $request->headers->set('Accept', 'application/json');

        return $next($request);
    }
}
