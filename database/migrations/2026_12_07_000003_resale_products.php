<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * NUOVO (R32) — prodotti di rivendita (gelati confezionati, bibite, cornetti surgelati…): si vendono così come arrivano.
 * Regola per categoria (ingredient_categories.resale) ed eccezione sul prodotto (ingredients.resale: null = come la categoria).
 * Non serve il peso del pezzo; non sono proposti come ingredienti nelle ricette modello.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ingredient_categories', function (Blueprint $t) {
            $t->boolean('resale')->default(false)->after('non_food');
        });
        Schema::table('ingredients', function (Blueprint $t) {
            $t->boolean('resale')->nullable()->after('non_food');
        });
    }

    public function down(): void
    {
        Schema::table('ingredients', fn (Blueprint $t) => $t->dropColumn('resale'));
        Schema::table('ingredient_categories', fn (Blueprint $t) => $t->dropColumn('resale'));
    }
};
