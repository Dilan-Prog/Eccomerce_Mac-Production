<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Nota de la Bóveda (importada de Obsidian o editada en el panel).
 * Ver docs/boveda/01-diseno.md §2.1 y §3.
 */
class BovedaNota extends Model
{
    use HasFactory;

    public const BOVEDA_CLIENTES = 'clientes';
    public const BOVEDA_TECNICA = 'tecnica';

    public const ESTADO_ACTIVA = 'activa';
    public const ESTADO_ARCHIVADA = 'archivada';

    protected $table = 'boveda_notas';

    protected $fillable = [
        'boveda', 'ruta', 'ruta_hash', 'titulo', 'carpeta', 'tipo', 'frontmatter', 'contenido',
        'aplica', 'pasar_a_humano', 'orden', 'marca', 'modelo', 'codigo', 'modelos_norm',
        'estado_comercial', 'indexar', 'sensible', 'estado', 'version', 'hash_contenido',
        'product_id', 'importado_at',
    ];

    protected $casts = [
        'frontmatter' => 'array',
        'aplica' => 'array',
        'pasar_a_humano' => 'boolean',
        'indexar' => 'boolean',
        'sensible' => 'boolean',
        'orden' => 'integer',
        'version' => 'integer',
        'importado_at' => 'datetime',
    ];

    /** @return string[] */
    public static function bovedas(): array
    {
        return [self::BOVEDA_CLIENTES, self::BOVEDA_TECNICA];
    }

    /** Hash con el que se identifica una ruta dentro de su bóveda (único con `boveda`). */
    public static function hashRuta(string $ruta): string
    {
        return hash('sha256', mb_strtolower($ruta));
    }

    /**
     * Lista normalizada de modelos para buscar con LIKE '%,x,%': ",udc100,udc1000,dc2800,".
     * Separa por coma, /, ;, paréntesis y espacios; minúsculas; quita guiones y puntos; solo tokens con algún dígito.
     */
    public static function normalizarModelos(?string ...$valores): ?string
    {
        $tokens = [];
        foreach ($valores as $valor) {
            if ($valor === null || trim($valor) === '') {
                continue;
            }
            foreach (preg_split('/[,\/;()\s]+/u', $valor) ?: [] as $parte) {
                $t = self::normalizarModelo($parte);
                if (mb_strlen($t) >= 2 && preg_match('/\d/', $t)) {
                    $tokens[$t] = true;
                }
            }
        }

        if ($tokens === []) {
            return null;
        }

        $lista = ',' . implode(',', array_keys($tokens)) . ',';

        return mb_substr($lista, 0, 600);
    }

    /** Un solo modelo normalizado: minúsculas, sin guiones, puntos ni espacios. "S-92-93" => "s9293". */
    public static function normalizarModelo(string $modelo): string
    {
        return mb_strtolower(preg_replace('/[\s\-\.]+/u', '', $modelo) ?? '');
    }

    public function paginas(): HasMany
    {
        return $this->hasMany(BovedaPagina::class, 'nota_id')->orderBy('numero');
    }

    public function enlacesSalientes(): HasMany
    {
        return $this->hasMany(BovedaEnlace::class, 'origen_id');
    }

    public function enlacesEntrantes(): HasMany
    {
        return $this->hasMany(BovedaEnlace::class, 'destino_id');
    }

    public function versiones(): HasMany
    {
        return $this->hasMany(BovedaVersion::class, 'nota_id')->orderByDesc('version');
    }

    public function propuestas(): HasMany
    {
        return $this->hasMany(BovedaPropuesta::class, 'nota_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id');
    }

    public function scopeActivas(Builder $query): Builder
    {
        return $query->where('estado', self::ESTADO_ACTIVA);
    }

    public function scopeDeBoveda(Builder $query, string $boveda): Builder
    {
        return $query->where('boveda', $boveda);
    }

    /** Lo que la API puede devolver: activas e indexables. */
    public function scopeIndexables(Builder $query): Builder
    {
        return $query->where('estado', self::ESTADO_ACTIVA)->where('indexar', true);
    }

    public function esIndexable(): bool
    {
        return $this->estado === self::ESTADO_ACTIVA && (bool) $this->indexar;
    }
}
