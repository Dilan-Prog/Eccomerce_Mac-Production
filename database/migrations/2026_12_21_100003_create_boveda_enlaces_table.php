<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Enlaces [[wikilink]] entre notas (aristas del grafo). destino_id null = roto o externo
 * (PDF de "90 Biblioteca"). Ver docs/boveda/01-diseno.md §2.3.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('boveda_enlaces', function (Blueprint $table) {
            $table->id();
            $table->foreignId('origen_id')->constrained('boveda_notas')->cascadeOnDelete();
            $table->foreignId('destino_id')->nullable()->constrained('boveda_notas')->nullOnDelete();
            $table->string('destino_texto', 600);
            $table->string('alias', 255)->nullable();
            $table->string('ancla', 255)->nullable();
            $table->string('tipo', 20);
            $table->string('campo', 60)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('boveda_enlaces');
    }
};
