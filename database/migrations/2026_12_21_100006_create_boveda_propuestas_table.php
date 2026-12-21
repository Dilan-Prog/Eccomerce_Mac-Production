<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Propuestas (borradores) de la IA para crear o cambiar notas. Ver docs/boveda/01-diseno.md §2.5. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('boveda_propuestas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('nota_id')->nullable()->constrained('boveda_notas')->nullOnDelete();
            $table->string('boveda', 20);
            $table->string('titulo', 255);
            $table->string('ruta_sugerida', 600)->nullable();
            $table->longText('contenido');
            $table->json('frontmatter')->nullable();
            $table->text('motivo')->nullable();
            $table->json('contexto')->nullable();
            $table->string('estado', 20)->default('pendiente')->index();
            $table->unsignedInteger('version_base')->nullable();
            // Tokens de n8n en la tabla común (Integraciones → n8n). Ver 2026_12_21_100007_unificar_tokens_n8n.
            $table->foreignId('token_id')->nullable()->constrained('marketing_api_tokens')->nullOnDelete();
            $table->unsignedBigInteger('revisado_por')->nullable()->index();
            $table->timestamp('revisado_at')->nullable();
            $table->text('comentario_revision')->nullable();
            $table->timestamps();
        });

        if (DB::getDriverName() === 'mysql') {
            Schema::table('boveda_propuestas', function (Blueprint $table) {
                $table->foreign('revisado_por')->references('id')->on('users')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('boveda_propuestas');
    }
};
