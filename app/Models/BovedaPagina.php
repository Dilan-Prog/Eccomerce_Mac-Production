<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Página de texto de un manual ("## Pág. N"). Ver docs/boveda/01-diseno.md §2.2. */
class BovedaPagina extends Model
{
    use HasFactory;

    protected $table = 'boveda_paginas';

    protected $fillable = ['nota_id', 'numero', 'texto'];

    protected $casts = ['numero' => 'integer'];

    public function nota(): BelongsTo
    {
        return $this->belongsTo(BovedaNota::class, 'nota_id');
    }
}
