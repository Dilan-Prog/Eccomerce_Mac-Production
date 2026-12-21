<?php

namespace Tests\Support;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Prepara SOLO las tablas boveda_* en la SQLite en memoria de las pruebas.
 *
 * No usa RefreshDatabase: el resto de migraciones del proyecto son de MySQL y no corren en SQLite.
 * Cada migración se ejecuta a mano con `(require $path)->up()`, igual que CreatesTrackConversionsTable.
 */
trait CreatesBovedaTables
{
    protected function prepareBovedaTables(): void
    {
        $this->assertFileDoesNotExist(
            base_path('bootstrap/cache/config.php'),
            'Existe bootstrap/cache/config.php: ejecuta `php artisan config:clear` antes de correr las pruebas.'
        );
        $this->assertSame('sqlite', DB::getDefaultConnection(), 'Las pruebas deben usar SQLite en memoria.');
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));

        if (!Schema::hasTable('users')) {
            Schema::create('users', function (Blueprint $table) {
                $table->id();
                $table->string('name')->nullable();
                $table->string('email')->nullable();
                $table->string('password')->nullable();
                $table->string('role')->nullable();
                $table->timestamps();
            });
        }

        foreach ([
            '2026_12_21_100001_create_boveda_notas_table.php',
            '2026_12_21_100002_create_boveda_paginas_table.php',
            '2026_12_21_100003_create_boveda_enlaces_table.php',
            '2026_12_21_100004_create_boveda_versiones_table.php',
            '2026_12_21_100005_create_boveda_api_tokens_table.php',
            '2026_12_21_100006_create_boveda_propuestas_table.php',
        ] as $file) {
            (require database_path('migrations/' . $file))->up();
        }
    }
}
