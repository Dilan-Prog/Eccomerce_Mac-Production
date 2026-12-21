<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Texto de los manuales por página ("## Pág. N" en Obsidian). Ver docs/boveda/01-diseno.md §2.2. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('boveda_paginas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('nota_id')->constrained('boveda_notas')->cascadeOnDelete();
            $table->unsignedInteger('numero');
            $table->longText('texto');
            $table->timestamps();

            $table->unique(['nota_id', 'numero']);
        });

        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE boveda_paginas ADD FULLTEXT boveda_paginas_fulltext (texto)');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('boveda_paginas');
    }
};
