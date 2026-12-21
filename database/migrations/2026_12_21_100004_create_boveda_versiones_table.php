<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Historial de versiones de cada nota. Ver docs/boveda/01-diseno.md §2.4. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('boveda_versiones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('nota_id')->constrained('boveda_notas')->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->longText('contenido');
            $table->json('frontmatter')->nullable();
            $table->char('hash_contenido', 64);
            $table->string('origen', 20);
            $table->unsignedBigInteger('user_id')->nullable()->index();
            $table->timestamp('created_at')->nullable();

            $table->unique(['nota_id', 'version']);
        });

        // La FK a users solo en MySQL: en las pruebas (SQLite) la tabla users puede no existir.
        if (DB::getDriverName() === 'mysql') {
            Schema::table('boveda_versiones', function (Blueprint $table) {
                $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('boveda_versiones');
    }
};
