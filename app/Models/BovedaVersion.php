<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Versión guardada de una nota. Ver docs/boveda/01-diseno.md §2.4. */
class BovedaVersion extends Model
{
    public const ORIGEN_IMPORTACION = 'importacion';
    public const ORIGEN_PANEL = 'panel';
    public const ORIGEN_PROPUESTA = 'propuesta';

    public const UPDATED_AT = null;

    protected $table = 'boveda_versiones';

    protected $fillable = ['nota_id', 'version', 'contenido', 'frontmatter', 'hash_contenido', 'origen', 'user_id'];

    protected $casts = [
        'frontmatter' => 'array',
        'version' => 'integer',
    ];

    public function nota(): BelongsTo
    {
        return $this->belongsTo(BovedaNota::class, 'nota_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
