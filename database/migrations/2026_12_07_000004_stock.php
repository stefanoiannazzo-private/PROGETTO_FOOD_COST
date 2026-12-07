<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * NUOVO (D49) — Magazzino.
 * - Si parte dal primo inventario (stock_settings.started_at); prima di quella data non si registra nulla.
 * - Movimenti (stock_movements) in unità base del prodotto (kg, l o pz), con segno:
 *   carico da fattura, scarico da vendita (comanda inviata in cucina; storno se annullata), vendite a mano o da CSV,
 *   carico a mano, spreco, rettifica da inventario.
 * - Valore = ultimo prezzo d'acquisto.
 * Nuovo servizio di licenza «stock», dato alle licenze Fondatori e Prova gratuita.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_settings', function (Blueprint $t) {
            $t->char('company_id', 36)->primary();
            $t->dateTime('started_at', 3)->nullable();
            $t->char('started_by', 36)->nullable();
            $t->dateTime('updated_at', 3)->useCurrent();
            $t->foreign('company_id')->references('id')->on('companies');
        });

        Schema::create('stock_movements', function (Blueprint $t) {
            $t->char('id', 36)->primary();
            $t->char('company_id', 36);
            $t->char('ingredient_id', 36);
            $t->dateTime('moved_at', 3);
            $t->decimal('qty', 18, 6);            // con segno, nell'unità base del prodotto
            $t->string('base_unit', 4);           // kg | l | pz
            $t->string('kind', 16);               // invoice | sale | sale_cancel | manual_sale | manual_in | waste | inventory
            $t->decimal('unit_cost', 18, 6)->nullable(); // per unità base, al momento del movimento
            $t->string('ref_type', 20)->nullable(); // supplier_invoice | order_item | stock_sale | stock_count
            $t->char('ref_id', 36)->nullable();
            $t->string('ref_label', 200)->nullable();
            $t->string('note', 300)->nullable();
            $t->char('created_by', 36)->nullable();
            $t->dateTime('created_at', 3);
            $t->index(['company_id', 'ingredient_id', 'moved_at']);
            $t->index(['company_id', 'moved_at']);
            $t->index(['ref_type', 'ref_id']);
            $t->foreign('company_id')->references('id')->on('companies');
            $t->foreign('ingredient_id')->references('id')->on('ingredients');
        });

        Schema::create('stock_counts', function (Blueprint $t) {
            $t->char('id', 36)->primary();
            $t->char('company_id', 36);
            $t->string('status', 10);             // open | closed
            $t->boolean('is_initial')->default(false);
            $t->string('notes', 300)->nullable();
            $t->char('created_by', 36)->nullable();
            $t->dateTime('created_at', 3);
            $t->dateTime('closed_at', 3)->nullable();
            $t->index(['company_id', 'status']);
            $t->foreign('company_id')->references('id')->on('companies');
        });

        Schema::create('stock_count_lines', function (Blueprint $t) {
            $t->id();
            $t->char('count_id', 36);
            $t->char('ingredient_id', 36);
            $t->decimal('counted', 18, 6);
            $t->decimal('theoretical', 18, 6)->nullable(); // alla chiusura
            $t->dateTime('updated_at', 3);
            $t->unique(['count_id', 'ingredient_id']);
            $t->foreign('count_id')->references('id')->on('stock_counts')->cascadeOnDelete();
            $t->foreign('ingredient_id')->references('id')->on('ingredients');
        });

        // righe di comanda già elaborate (scarico / storno), anche quando non scaricano nulla
        Schema::create('stock_order_marks', function (Blueprint $t) {
            $t->char('order_item_id', 36);
            $t->string('kind', 12);               // sale | cancel
            $t->char('company_id', 36);
            $t->dateTime('created_at', 3);
            $t->primary(['order_item_id', 'kind']);
        });

        // vendite registrate senza comande (a mano o da CSV della cassa)
        Schema::create('stock_sales', function (Blueprint $t) {
            $t->char('id', 36)->primary();
            $t->char('company_id', 36);
            $t->date('sold_on');
            $t->char('recipe_id', 36)->nullable();
            $t->char('ingredient_id', 36)->nullable();
            $t->decimal('portion_qty', 14, 6)->nullable(); // prodotti venduti così come sono
            $t->string('portion_unit', 8)->nullable();
            $t->string('name', 200);
            $t->decimal('qty', 12, 3);
            $t->string('source', 10);             // manual | csv
            $t->char('batch_id', 36)->nullable();
            $t->char('created_by', 36)->nullable();
            $t->dateTime('created_at', 3);
            $t->index(['company_id', 'sold_on']);
            $t->foreign('company_id')->references('id')->on('companies');
        });

        Schema::table('ingredients', function (Blueprint $t) {
            $t->decimal('min_stock', 18, 6)->nullable()->after('resale'); // scorta minima, unità base
        });

        foreach (['license_plans', 'company_licenses'] as $table) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            foreach (DB::table($table)->whereIn('kind', ['founders', 'trial'])->get(['id', 'modules']) as $r) {
                $m = json_decode((string) $r->modules, true) ?: [];
                if (! in_array('stock', $m, true)) {
                    $m[] = 'stock';
                    DB::table($table)->where('id', $r->id)->update(['modules' => json_encode(array_values($m))]);
                }
            }
        }
    }

    public function down(): void
    {
        Schema::table('ingredients', fn (Blueprint $t) => $t->dropColumn('min_stock'));
        Schema::dropIfExists('stock_sales');
        Schema::dropIfExists('stock_order_marks');
        Schema::dropIfExists('stock_count_lines');
        Schema::dropIfExists('stock_counts');
        Schema::dropIfExists('stock_movements');
        Schema::dropIfExists('stock_settings');
    }
};
