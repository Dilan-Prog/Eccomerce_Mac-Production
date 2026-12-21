<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Enlace [[wikilink]] entre notas (arista del grafo). Ver docs/boveda/01-diseno.md §2.3. */
class BovedaEnlace extends Model
{
    public const TIPO_NOTA = 'nota';
    public const TIPO_EXTERNO = 'externo';
    public const TIPO_FRONTMATTER = 'frontmatter';

    protected $table = 'boveda_enlaces';

    protected $fillable = ['origen_id', 'destino_id', 'destino_texto', 'alias', 'ancla', 'tipo', 'campo'];

    public function origen(): BelongsTo
    {
        return $this->belongsTo(BovedaNota::class, 'origen_id');
    }

    public function destino(): BelongsTo
    {
        return $this->belongsTo(BovedaNota::class, 'destino_id');
    }
}
