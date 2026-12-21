<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Unifica los tokens de n8n en una sola tabla: marketing_api_tokens (pantalla Integraciones → n8n).
 *
 *  1. Agrega `expires_at` (nullable) a marketing_api_tokens: cualquier token puede tener vencimiento.
 *  2. Copia los tokens de boveda_api_tokens (si existe) a marketing_api_tokens con uso
 *     `boveda_lectura` / `boveda_propuestas`. Se conservan key_id y secret_hash, así que un token que
 *     ya esté pegado en n8n sigue funcionando sin cambiarlo.
 *  3. Reapunta boveda_propuestas.token_id a los nuevos ids (y su FK a marketing_api_tokens en MySQL).
 *  4. Borra boveda_api_tokens.
 *
 * Funciona en cualquier estado: base nueva (la tabla vieja se crea vacía en 100005 y aquí se borra) o
 * una staging que ya había corrido 100005/100006 con tokens creados.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('marketing_api_tokens', 'expires_at')) {
            Schema::table('marketing_api_tokens', function (Blueprint $table) {
                $table->timestamp('expires_at')->nullable()->after('status');
            });
        }

        if (!Schema::hasTable('boveda_api_tokens')) {
            return;
        }

        $mysql = DB::getDriverName() === 'mysql';
        $conPropuestas = Schema::hasTable('boveda_propuestas');

        if ($mysql && $conPropuestas) {
            Schema::table('boveda_propuestas', function (Blueprint $table) {
                $table->dropForeign(['token_id']);
            });
        }

        DB::transaction(function () use ($conPropuestas) {
            $mapa = [];
            foreach (DB::table('boveda_api_tokens')->orderBy('id')->get() as $viejo) {
                $mapa[$viejo->id] = DB::table('marketing_api_tokens')->insertGetId([
                    'name' => $viejo->name,
                    'key_id' => $viejo->key_id,
                    'secret_hash' => $viejo->secret_hash,
                    'secret_last_four' => $viejo->secret_last_four,
                    'scope' => $viejo->scope === 'propuestas' ? 'boveda_propuestas' : 'boveda_lectura',
                    'status' => $viejo->status,
                    'expires_at' => $viejo->expires_at,
                    'last_used_at' => $viejo->last_used_at,
                    'created_at' => $viejo->created_at,
                    'updated_at' => $viejo->updated_at,
                ]);
            }

            if ($conPropuestas && $mapa !== []) {
                // Un solo UPDATE con CASE: cada fila se reapunta una vez, aunque un id nuevo coincida
                // con uno viejo (token_id es unsigned, no se puede usar el truco del negativo).
                $case = 'CASE token_id';
                foreach ($mapa as $viejo => $nuevo) {
                    $case .= ' WHEN ' . (int) $viejo . ' THEN ' . (int) $nuevo;
                }
                $case .= ' END';
                DB::table('boveda_propuestas')
                    ->whereIn('token_id', array_keys($mapa))
                    ->update(['token_id' => DB::raw($case)]);
            }
        });

        if ($mysql && $conPropuestas) {
            Schema::table('boveda_propuestas', function (Blueprint $table) {
                $table->foreign('token_id')->references('id')->on('marketing_api_tokens')->nullOnDelete();
            });
        }

        Schema::dropIfExists('boveda_api_tokens');
    }

    /** Solo quita la columna nueva: los tokens de la Bóveda se quedan en la tabla común. */
    public function down(): void
    {
        if (Schema::hasColumn('marketing_api_tokens', 'expires_at')) {
            Schema::table('marketing_api_tokens', function (Blueprint $table) {
                $table->dropColumn('expires_at');
            });
        }
    }
};
