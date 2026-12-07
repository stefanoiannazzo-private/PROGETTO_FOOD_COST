<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * NUOVO (D50) — Catalogo di ricette modello.
 * - recipe_templates: i modelli (pubblicati dal superadmin o proposti dai clienti, in attesa di approvazione).
 *   Il contenuto (voci generiche, fasi, istruzioni) sta in `body` JSON: nessun prodotto, prezzo o fornitore di un locale.
 * - recipe_template_slots: le voci del modello non ancora sostituite in una ricetta in bozza creata dal modello.
 *   Finché ce n'è una, la ricetta non si può attivare.
 * - recipe_template_maps: abbinamenti ricordati per locale (voce generica → prodotto del locale).
 * Il contenuto iniziale si carica con la migrazione successiva (solo aggiunte, per slug).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('recipe_templates', function (Blueprint $t) {
            $t->char('id', 36)->primary();
            $t->string('slug', 120)->nullable()->unique();
            $t->string('title', 160);
            $t->string('course', 60);
            $t->string('segment', 30)->default('ristorante');
            $t->text('description')->nullable();
            $t->decimal('portions', 10, 2)->default(4);
            $t->string('video_url', 500)->nullable();
            $t->json('body');
            $t->string('status', 20)->default('published');
            $t->char('source_company_id', 36)->nullable();
            $t->char('source_recipe_id', 36)->nullable();
            $t->char('proposed_by', 36)->nullable();
            $t->text('proposal_note')->nullable();
            $t->text('review_note')->nullable();
            $t->timestamp('published_at')->nullable();
            $t->timestamp('created_at')->useCurrent();
            $t->timestamp('updated_at')->useCurrent();
            $t->index(['status', 'course', 'title'], 'recipe_templates_list_idx');
            $t->index('source_company_id');
        });

        Schema::create('recipe_template_slots', function (Blueprint $t) {
            $t->char('id', 36)->primary();
            $t->char('company_id', 36);
            $t->char('recipe_id', 36);
            $t->char('template_id', 36)->nullable();
            $t->string('item_key', 120);
            $t->string('name', 160);
            $t->string('category', 80)->nullable();
            $t->decimal('quantity', 14, 4)->nullable();
            $t->string('unit', 2);
            $t->boolean('optional')->default(false);
            $t->json('keywords')->nullable();
            $t->integer('position')->default(0);
            $t->timestamp('created_at')->useCurrent();
            $t->index(['company_id', 'recipe_id'], 'rts_recipe_idx');
            $t->foreign('company_id')->references('id')->on('companies');
            $t->foreign('recipe_id')->references('id')->on('recipes');
        });

        Schema::create('recipe_template_maps', function (Blueprint $t) {
            $t->char('company_id', 36);
            $t->string('item_key', 120);
            $t->char('ingredient_id', 36);
            $t->timestamp('updated_at')->useCurrent();
            $t->primary(['company_id', 'item_key']);
            $t->foreign('company_id')->references('id')->on('companies');
            $t->foreign('ingredient_id')->references('id')->on('ingredients');
        });

        Schema::table('recipes', function (Blueprint $t) {
            $t->char('template_id', 36)->nullable()->after('duplicated_from_id');
        });
    }

    public function down(): void
    {
        Schema::table('recipes', fn (Blueprint $t) => $t->dropColumn('template_id'));
        Schema::dropIfExists('recipe_template_maps');
        Schema::dropIfExists('recipe_template_slots');
        Schema::dropIfExists('recipe_templates');
    }
};
