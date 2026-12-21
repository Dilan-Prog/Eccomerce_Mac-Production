<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Notas de la Bóveda (documentación importada de Obsidian): bóveda Clientes (cómo atender por
 * WhatsApp) y bóveda Técnica (fichas de equipos, categorías y texto de manuales).
 * Ver docs/boveda/01-diseno.md §2.1. El texto de los manuales va por página en boveda_paginas.
 * product_id va SIN llave foránea: products tiene desfase entre migraciones y esquema real.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('boveda_notas', function (Blueprint $table) {
            $table->id();
            $table->string('boveda', 20);
            $table->string('ruta', 600);
            $table->char('ruta_hash', 64);
            $table->string('titulo', 255)->index();
            $table->string('carpeta', 255)->nullable()->index();
            $table->string('tipo', 40)->nullable()->index();
            $table->json('frontmatter')->nullable();
            $table->longText('contenido');
            $table->json('aplica')->nullable();
            $table->boolean('pasar_a_humano')->default(false);
            $table->unsignedInteger('orden')->nullable();
            $table->string('marca', 100)->nullable()->index();
            $table->string('modelo', 150)->nullable()->index();
            $table->string('codigo', 150)->nullable()->index();
            $table->string('modelos_norm', 600)->nullable();
            $table->string('estado_comercial', 255)->nullable();
            $table->boolean('indexar')->default(true);
            $table->boolean('sensible')->default(false);
            $table->string('estado', 20)->default('activa')->index();
            $table->unsignedInteger('version')->default(1);
            $table->char('hash_contenido', 64);
            $table->unsignedBigInteger('product_id')->nullable()->index();
            $table->timestamp('importado_at')->nullable();
            $table->timestamps();

            $table->unique(['boveda', 'ruta_hash']);
            $table->index(['boveda', 'estado', 'tipo']);
        });

        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE boveda_notas ADD FULLTEXT boveda_notas_fulltext (titulo, contenido)');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('boveda_notas');
    }
};
