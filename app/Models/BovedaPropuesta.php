<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Propuesta (borrador) de la IA para crear o cambiar una nota. Ver docs/boveda/01-diseno.md §2.5. */
class BovedaPropuesta extends Model
{
    use HasFactory;

    public const ESTADO_PENDIENTE = 'pendiente';
    public const ESTADO_APROBADA = 'aprobada';
    public const ESTADO_RECHAZADA = 'rechazada';

    protected $table = 'boveda_propuestas';

    protected $fillable = [
        'nota_id', 'boveda', 'titulo', 'ruta_sugerida', 'contenido', 'frontmatter', 'motivo', 'contexto',
        'estado', 'version_base', 'token_id', 'revisado_por', 'revisado_at', 'comentario_revision',
    ];

    protected $casts = [
        'frontmatter' => 'array',
        'contexto' => 'array',
        'version_base' => 'integer',
        'revisado_at' => 'datetime',
    ];

    public function nota(): BelongsTo
    {
        return $this->belongsTo(BovedaNota::class, 'nota_id');
    }

    public function token(): BelongsTo
    {
        return $this->belongsTo(MarketingApiToken::class, 'token_id');
    }

    public function revisor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'revisado_por');
    }
}
