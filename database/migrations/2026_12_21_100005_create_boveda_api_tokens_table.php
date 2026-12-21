<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tokens de la API privada /api/boveda/* (n8n). Mismo patrón que marketing_api_tokens
 * (Bearer "{key_id}.{secret}", secreto en bcrypt) pero aislado, con scope y expiración.
 * Ver docs/boveda/01-diseno.md §2.6.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('boveda_api_tokens', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('key_id', 20)->unique();
            $table->string('secret_hash');
            $table->string('secret_last_four', 4)->nullable();
            $table->string('scope', 20)->default('lectura');
            $table->boolean('status')->default(1);
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('boveda_api_tokens');
    }
};
