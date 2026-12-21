<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Throwable;

/**
 * Token de n8n (pantalla Integraciones → n8n). Una sola tabla para todos los usos: el `scope` decide
 * qué rutas abre y un token de un uso nunca abre las de otro. Bearer "{key_id}.{secret}", secreto en
 * bcrypt. `expires_at` opcional: un token vencido no autentica.
 */
class MarketingApiToken extends Model
{
    use HasFactory;

    /** Uso: rutas /api/marketing/* (email marketing). Es el default: los tokens previos siguen aqui. */
    public const SCOPE_MARKETING = 'marketing';

    /** Uso: GET /api/attribution/lookup (n8n / Google Ads). */
    public const SCOPE_ATTRIBUTION = 'attribution';

    /** Uso: GET /api/boveda/* (agente de WhatsApp y búsqueda técnica). */
    public const SCOPE_BOVEDA_LECTURA = 'boveda_lectura';

    /** Uso: lo mismo que boveda_lectura + POST /api/boveda/propuestas. */
    public const SCOPE_BOVEDA_PROPUESTAS = 'boveda_propuestas';

    /** Usos que abren las rutas GET de la Bóveda. */
    public const SCOPES_BOVEDA = [self::SCOPE_BOVEDA_LECTURA, self::SCOPE_BOVEDA_PROPUESTAS];

    protected $hidden = ['secret_hash'];

    protected $casts = [
        'last_used_at' => 'datetime',
        'expires_at' => 'datetime',
        'status' => 'boolean',
    ];

    /** Usos validos => etiqueta para el panel. */
    public static function useLabels(): array
    {
        return [
            self::SCOPE_MARKETING => 'Email Marketing',
            self::SCOPE_ATTRIBUTION => 'Atribución Google Ads',
            self::SCOPE_BOVEDA_LECTURA => 'Bóveda (lectura)',
            self::SCOPE_BOVEDA_PROPUESTAS => 'Bóveda (lectura y propuestas)',
        ];
    }

    /** Prefijo del key_id según el uso: bv_ para la Bóveda, mk_ para lo demás (como siempre). */
    public static function prefixFor(string $scope): string
    {
        return in_array($scope, self::SCOPES_BOVEDA, true) ? 'bv_' : 'mk_';
    }

    /**
     * Crea un token activo y devuelve el valor completo UNA sola vez (solo se guarda el hash).
     * $withScope = false cuando la columna `scope` aún no existe (deploy antes de migrar).
     *
     * @return array{token: self, secreto: string} secreto = "{key_id}.{secret}"
     */
    public static function generar(string $name, string $scope = self::SCOPE_MARKETING, ?\DateTimeInterface $expiresAt = null, bool $withScope = true): array
    {
        if (!array_key_exists($scope, self::useLabels())) {
            throw new \InvalidArgumentException("Uso no válido: {$scope}");
        }

        do {
            // Bóveda en minúsculas (como los bv_ que ya existían); mk_ conserva su formato de siempre.
            $random = Str::random(16);
            $keyId = self::prefixFor($scope) . (in_array($scope, self::SCOPES_BOVEDA, true) ? Str::lower($random) : $random);
        } while (static::query()->where('key_id', $keyId)->exists());

        $secret = Str::random(40);

        $token = new self();
        $token->name = $name;
        if ($withScope) {
            $token->scope = $scope;
        }
        if ($expiresAt !== null) {
            $token->expires_at = $expiresAt;
        }
        $token->key_id = $keyId;
        $token->secret_hash = Hash::make($secret);
        $token->secret_last_four = substr($secret, -4);
        $token->status = 1;
        $token->save();

        return ['token' => $token, 'secreto' => "{$keyId}.{$secret}"];
    }

    /** ¿El token ya venció? Sin fecha (o sin la columna, antes de migrar) nunca vence. */
    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    /** ¿Es un token de la Bóveda? */
    public function isBoveda(): bool
    {
        return in_array($this->scope, self::SCOPES_BOVEDA, true);
    }

    /** Etiqueta del uso de este token; una fila sin scope (antes de migrar) cuenta como marketing. */
    public function useLabel(): string
    {
        return self::useLabels()[$this->scope ?: self::SCOPE_MARKETING] ?? (string) $this->scope;
    }

    /** Filtra por uso: MarketingApiToken::forUse('attribution')->where('status', 1)... */
    public function scopeForUse(Builder $query, string $use): Builder
    {
        return $query->where('scope', $use);
    }

    /**
     * Cuantos tokens ACTIVOS de uso "attribution" hay. Solo un conteo: jamas valores.
     * Tolera que la tabla o la columna `scope` aun no existan (deploy antes de migrate): devuelve 0.
     */
    public static function activeAttributionCount(): int
    {
        try {
            return (int) static::query()->forUse(self::SCOPE_ATTRIBUTION)->where('status', 1)->count();
        } catch (Throwable) {
            return 0;
        }
    }

    /**
     * Busca el token activo de un uso a partir del bearer "{key_id}.{secret}" y valida el secreto
     * contra su hash. $use es un uso o la lista de usos aceptados. Devuelve el registro o null (formato
     * invalido, key_id inexistente, revocado, vencido, de otro uso o secreto incorrecto). NO actualiza
     * last_used_at: lo hace quien autentica.
     *
     * El uso se compara en PHP (no en el WHERE) a proposito: asi, si la columna `scope` aun no existe
     * (codigo desplegado antes de `php artisan migrate`), el atributo viene vacio y el token cuenta
     * como "marketing" (el flujo de email marketing no se rompe) y nunca como "attribution". Funciona
     * igual en cualquier motor de BD. key_id es unico, asi que es a lo mas una fila.
     */
    public static function findActiveByBearer(string $bearer, string|array $use): ?self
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

        if (!$record || !in_array($record->scope ?: self::SCOPE_MARKETING, (array) $use, true) || $record->isExpired()) {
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

    /** Marca el ultimo uso sin dejar que un fallo de escritura rompa la peticion ya autenticada. */
    public function touchLastUsed(): void
    {
        try {
            $this->last_used_at = now();
            $this->save();
        } catch (Throwable) {
            // No critico: el token ya se valido.
        }
    }
}
