<?php

namespace App\Console\Commands;

use App\Models\MarketingApiToken;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Throwable;

/**
 * Crea o revoca tokens de la API /api/boveda/* desde la terminal. Son los mismos tokens de la pantalla
 * Integraciones → n8n (tabla marketing_api_tokens, uso boveda_lectura / boveda_propuestas).
 * Ver docs/boveda/01-diseno.md §5.1 y §11.
 *
 *   php artisan boveda:token "n8n Kommo" --scope=lectura --expira=2027-06-30
 *   php artisan boveda:token "n8n propuestas" --scope=propuestas --expira="+90 days"
 *   php artisan boveda:token --revocar=bv_xxxxxxxxxxxxxxxx
 *
 * El token completo ({key_id}.{secreto}) se muestra UNA sola vez: solo se guarda el hash.
 */
class BovedaToken extends Command
{
    protected $signature = 'boveda:token
        {nombre? : Nombre para identificar el token (ej. "n8n Kommo")}
        {--scope=lectura : lectura | propuestas (propuestas incluye lectura)}
        {--expira= : Fecha de vencimiento (Y-m-d) o relativa ("+30 days"). Sin valor: no vence}
        {--revocar= : key_id del token a desactivar (bv_…)}';

    protected $description = 'Crea (o revoca) un token para la API privada de la Bóveda (/api/boveda/*)';

    public function handle(): int
    {
        $revocar = trim((string) $this->option('revocar'));
        if ($revocar !== '') {
            return $this->revocar($revocar);
        }

        $nombre = trim((string) $this->argument('nombre'));
        if ($nombre === '') {
            $this->error('Indica el nombre del token. Ej.: php artisan boveda:token "n8n Kommo" --scope=lectura');

            return self::FAILURE;
        }
        if (mb_strlen($nombre) > 255) {
            $this->error('El nombre no puede pasar de 255 caracteres.');

            return self::FAILURE;
        }

        $scope = trim((string) $this->option('scope'));
        $usos = ['lectura' => MarketingApiToken::SCOPE_BOVEDA_LECTURA, 'propuestas' => MarketingApiToken::SCOPE_BOVEDA_PROPUESTAS];
        if (!array_key_exists($scope, $usos)) {
            $this->error("Scope no válido: '{$scope}'. Usa: " . implode(' | ', array_keys($usos)));

            return self::FAILURE;
        }

        $expira = null;
        $textoExpira = trim((string) $this->option('expira'));
        if ($textoExpira !== '') {
            $expira = $this->fechaExpiracion($textoExpira);
            if (!$expira) {
                $this->error("Fecha de vencimiento no válida o en el pasado: '{$textoExpira}'. Usa Y-m-d (2027-06-30) o \"+30 days\".");

                return self::FAILURE;
            }
        }

        ['token' => $token, 'secreto' => $secreto] = MarketingApiToken::generar($nombre, $usos[$scope], $expira);

        $this->newLine();
        $this->warn('Guarda este token ahora (por ejemplo en la credencial de n8n). NO se vuelve a mostrar:');
        $this->newLine();
        $this->line('  ' . $secreto);
        $this->newLine();
        $this->table(['Nombre', 'key_id', 'Scope', 'Vence'], [[
            $token->name,
            $token->key_id,
            $scope,
            $token->expires_at ? $token->expires_at->format('Y-m-d H:i') : 'nunca',
        ]]);
        $this->line('Úsalo como cabecera: Authorization: Bearer {token}');
        $this->line('Para revocarlo: php artisan boveda:token --revocar=' . $token->key_id);

        return self::SUCCESS;
    }

    private function revocar(string $keyId): int
    {
        $token = MarketingApiToken::query()->where('key_id', $keyId)->first();
        // Solo tokens de la Bóveda: los de marketing/atribución se revocan desde el panel.
        if (!$token || !$token->isBoveda()) {
            $this->error("No existe un token de la Bóveda con key_id '{$keyId}'.");

            return self::FAILURE;
        }

        if (!$token->status) {
            $this->info("El token {$keyId} ({$token->name}) ya estaba revocado.");

            return self::SUCCESS;
        }

        $token->status = false;
        $token->save();
        $this->info("Token {$keyId} ({$token->name}) revocado.");

        return self::SUCCESS;
    }

    /** "2027-06-30" → fin de ese día; "+30 days" o cualquier fecha que entienda Carbon. Null si no es válida o ya pasó. */
    private function fechaExpiracion(string $valor): ?Carbon
    {
        try {
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $valor)) {
                $fecha = Carbon::createFromFormat('!Y-m-d', $valor);
                if (!$fecha || $fecha->format('Y-m-d') !== $valor) {
                    return null; // 2027-02-31 y similares
                }
                $fecha = $fecha->endOfDay();
            } else {
                $fecha = Carbon::parse($valor);
            }
        } catch (Throwable) {
            return null;
        }

        return $fecha->isFuture() ? $fecha : null;
    }
}
