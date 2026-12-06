<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * NUOVO (D48) — importazione automatica delle fatture: i prodotti vengono sempre salvati; quelli con un dubbio
 * (categoria, peso del pezzo, prezzo molto diverso, unità diversa) restano «Da completare» con il motivo.
 * [{code: category|weight|price|unit, text, at, invoice}] — si svuota quando il titolare salva la scheda.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ingredients', function (Blueprint $t) {
            $t->json('review_notes')->nullable()->after('notes');
        });
    }

    public function down(): void
    {
        Schema::table('ingredients', fn (Blueprint $t) => $t->dropColumn('review_notes'));
    }
};
