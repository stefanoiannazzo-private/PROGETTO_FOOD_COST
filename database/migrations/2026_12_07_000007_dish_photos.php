<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * NUOVO (D51) — Foto del piatto pronto: una per ricetta modello (caricata o generata con l'AI dal superadmin)
 * e una facoltativa per le ricette dei locali. I file stanno in storage/app/photos (JPEG 4:3, max 1200×900).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('recipe_templates', function (Blueprint $t) {
            $t->string('photo_path', 200)->nullable();
            $t->string('photo_source', 10)->nullable(); // upload | ai | locale
            $t->timestamp('photo_at')->nullable();
            $t->string('photo_candidate_path', 200)->nullable(); // foto generata in attesa di «Usa questa»
        });
        Schema::table('recipes', function (Blueprint $t) {
            $t->string('photo_path', 200)->nullable();
            $t->timestamp('photo_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('recipes', fn (Blueprint $t) => $t->dropColumn(['photo_path', 'photo_at']));
        Schema::table('recipe_templates', fn (Blueprint $t) => $t->dropColumn(['photo_path', 'photo_source', 'photo_at', 'photo_candidate_path']));
    }
};
