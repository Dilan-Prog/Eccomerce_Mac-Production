<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Throwable;

/**
 * Token de la API privada /api/boveda/* (n8n). Mismo patrón que MarketingApiToken
 * (Bearer "{key_id}.{secret}", secreto en bcrypt), aislado, con scope y expiración.
 * Ver docs/boveda/01-diseno.md §2.6 y §5.
 */
class BovedaApiToken extends Model
{
    /** Solo lectura (GET). */
    public const SCOPE_LECTURA = 'lectura';

    /** Lectura + POST /api/boveda/propuestas. */
    public const SCOPE_PROPUESTAS = 'propuestas';

    public const PREFIJO = 'bv_';

    protected $table = 'boveda_api_tokens';

    protected $fillable = ['name', 'key_id', 'secret_hash', 'secret_last_four', 'scope', 'status', 'expires_at', 'last_used_at'];

    protected $hidden = ['secret_hash'];

    protected $casts = [
        'status' => 'boolean',
        'expires_at' => 'datetime',
        'last_used_at' => 'datetime',
    ];

    /** @return array<string, string> scope => etiqueta */
    public static function scopeLabels(): array
    {
        return [
            self::SCOPE_LECTURA => 'Solo lectura',
            self::SCOPE_PROPUESTAS => 'Lectura y propuestas',
        ];
    }

    /**
     * Crea un token y devuelve el secreto en claro UNA sola vez.
     *
     * @return array{token: self, secreto: string} secreto = "{key_id}.{secret}"
     */
    public static function generar(string $nombre, string $scope = self::SCOPE_LECTURA, ?\DateTimeInterface $expira = null): array
    {
        if (!array_key_exists($scope, self::scopeLabels())) {
            throw new \InvalidArgumentException("Scope no válido: {$scope}");
        }

        do {
            $keyId = self::PREFIJO . Str::lower(Str::random(16));
        } while (static::query()->where('key_id', $keyId)->exists());

        $secret = Str::random(40);

        $token = static::query()->create([
            'name' => $nombre,
            'key_id' => $keyId,
            'secret_hash' => Hash::make($secret),
            'secret_last_four' => substr($secret, -4),
            'scope' => $scope,
            'status' => true,
            'expires_at' => $expira,
        ]);

        return ['token' => $token, 'secreto' => $keyId . '.' . $secret];
    }

    /** ¿Este token puede usar una ruta que exige $scopeRequerido? `propuestas` incluye lectura. */
    public function permite(?string $scopeRequerido): bool
    {
        if ($scopeRequerido === null || $scopeRequerido === self::SCOPE_LECTURA) {
            return in_array($this->scope, [self::SCOPE_LECTURA, self::SCOPE_PROPUESTAS], true);
        }

        return $this->scope === $scopeRequerido;
    }

    /** Token activo, no vencido y con secreto correcto. No revisa el scope (eso lo hace el middleware). */
    public static function findActiveByBearer(string $bearer): ?self
    {
        if (!str_contains($bearer, '.')) {
            return null;
        }

        [$keyId, $secret] = explode('.', $bearer, 2);
        if ($keyId === '' || $secret === '') {
            return null;
        }

        try {
            $record = static::query()->where('key_id', $keyId)->where('status', 1)->first();
        } catch (Throwable) {
            return null;
        }

        if (!$record || ($record->expires_at && $record->expires_at->isPast())) {
            return null;
        }

        try {
            if (!Hash::check($secret, (string) $record->secret_hash)) {
                return null;
            }
        } catch (Throwable) {
            return null;
        }

        return $record;
    }

    /** Marca el último uso sin dejar que un fallo de escritura rompa la petición ya autenticada. */
    public function touchLastUsed(): void
    {
        try {
            $this->last_used_at = now();
            $this->save();
        } catch (Throwable) {
            // No crítico: el token ya se validó.
        }
    }
}
