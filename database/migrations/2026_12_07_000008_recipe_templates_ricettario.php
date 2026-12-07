<?php

declare(strict_types=1);

use App\Services\RecipeTemplates;
use Illuminate\Database\Migrations\Migration;

/** NUOVO (D52) — 100 ricette modello scritte dal titolare (database/data/ricettario_rq_100.json); solo aggiunte per slug. */
return new class extends Migration
{
    public function up(): void
    {
        RecipeTemplates::seedJson();
    }

    public function down(): void {}
};
