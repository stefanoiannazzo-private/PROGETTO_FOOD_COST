<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** NUOVO — prodotti preferiti del locale (D39): primi nella ricerca degli ingredienti in ricetta. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ingredients', function (Blueprint $t) {
            $t->boolean('favorite')->default(false);
            $t->index(['company_id', 'favorite'], 'ingredients_company_favorite_idx');
        });
    }

    public function down(): void
    {
        Schema::table('ingredients', function (Blueprint $t) {
            $t->dropIndex('ingredients_company_favorite_idx');
            $t->dropColumn('favorite');
        });
    }
};
