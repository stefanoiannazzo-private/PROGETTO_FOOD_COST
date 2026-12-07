<?php

declare(strict_types=1);

use App\Services\RecipeTemplates;
use Illuminate\Database\Migrations\Migration;

/** NUOVO (D50) — contenuto iniziale del catalogo (solo aggiunte per slug: i modelli già presenti non si toccano). */
return new class extends Migration
{
    public function up(): void
    {
        RecipeTemplates::seed();
    }

    public function down(): void {}
};
