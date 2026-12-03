<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * NUOVO (D45) — Menu degustazione: un livello sopra le ricette.
 * Un menu raccoglie ricette (porzioni a persona), prodotti venduti così come sono (bevande) e costi extra
 * (a persona o a evento), divisi per portata. Tre usi: ristorante (festività, tavolate), catering (preventivo),
 * gastronomia/macelleria (spesa a persona). La prenotazione dell'Agenda può proporre un menu e allegarlo in PDF.
 * Nuovo servizio di licenza «menus», dato alle licenze Fondatori e Prova gratuita.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tasting_menus', function (Blueprint $t) {
            $t->char('id', 36)->primary();
            $t->char('company_id', 36);
            $t->string('name', 160);
            $t->string('kind', 12)->default('restaurant');   // restaurant | catering | shop
            $t->string('description', 2000)->nullable();      // sotto il titolo, anche nel PDF
            $t->decimal('price_per_person', 10, 2)->nullable(); // IVA inclusa
            $t->decimal('vat_percent', 5, 2)->default(10);
            $t->unsignedSmallInteger('min_guests')->nullable();
            $t->unsignedSmallInteger('default_guests')->nullable(); // persone per il calcolo dei costi a evento
            $t->date('valid_from')->nullable();
            $t->date('valid_to')->nullable();
            $t->string('pdf_notes', 1000)->nullable();          // in fondo al PDF (es. «Bevande incluse…»)
            $t->string('status', 10)->default('active');         // active | archived
            $t->char('created_by', 36)->nullable();
            $t->dateTime('created_at', 3)->useCurrent();
            $t->dateTime('updated_at', 3)->useCurrent();
            $t->index(['company_id', 'status', 'name']);
            $t->foreign('company_id')->references('id')->on('companies');
        });

        Schema::create('tasting_menu_items', function (Blueprint $t) {
            $t->char('id', 36)->primary();
            $t->char('company_id', 36);
            $t->char('menu_id', 36);
            $t->unsignedSmallInteger('position');
            $t->string('course', 60);                       // «Antipasti», «Primi», «Bevande»…
            $t->string('kind', 12);                         // recipe | ingredient | extra
            $t->char('recipe_id', 36)->nullable();
            $t->char('ingredient_id', 36)->nullable();
            $t->string('label', 160)->nullable();           // nome nel menu (vuoto = nome della ricetta/prodotto); per gli extra è il nome
            $t->string('note', 300)->nullable();            // descrizione nel PDF
            $t->decimal('quantity', 12, 4)->nullable();     // porzioni a persona (ricetta) o quantità a persona (prodotto)
            $t->string('unit', 10)->nullable();             // unità del prodotto
            $t->decimal('amount', 12, 2)->nullable();       // costo extra
            $t->string('per', 8)->nullable();               // person | event (extra)
            $t->boolean('show_in_pdf')->default(true);
            $t->index(['menu_id', 'position']);
            $t->index(['company_id', 'recipe_id']);
            $t->index(['company_id', 'ingredient_id']);
            $t->foreign('menu_id')->references('id')->on('tasting_menus')->cascadeOnDelete();
            $t->foreign('recipe_id')->references('id')->on('recipes');
            $t->foreign('ingredient_id')->references('id')->on('ingredients');
        });

        // logo del locale per l'intestazione dei PDF (JPEG normalizzato, in base64)
        Schema::create('company_branding', function (Blueprint $t) {
            $t->char('company_id', 36)->primary();
            $t->mediumText('logo')->nullable();
            $t->unsignedSmallInteger('logo_width')->nullable();
            $t->unsignedSmallInteger('logo_height')->nullable();
            $t->dateTime('updated_at', 3)->useCurrent();
            $t->foreign('company_id')->references('id')->on('companies');
        });

        Schema::table('reservations', function (Blueprint $t) {
            $t->char('menu_id', 36)->nullable()->after('notes');
            $t->string('menu_name', 160)->nullable()->after('menu_id');            // com'era al momento della prenotazione
            $t->decimal('menu_price', 10, 2)->nullable()->after('menu_name');
            $t->foreign('menu_id')->references('id')->on('tasting_menus')->nullOnDelete();
        });

        foreach (['license_plans', 'company_licenses'] as $table) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            foreach (DB::table($table)->whereIn('kind', ['founders', 'trial'])->get(['id', 'modules']) as $r) {
                $m = json_decode((string) $r->modules, true) ?: [];
                if (! in_array('menus', $m, true)) {
                    $m[] = 'menus';
                    DB::table($table)->where('id', $r->id)->update(['modules' => json_encode(array_values($m))]);
                }
            }
        }
    }

    public function down(): void
    {
        Schema::table('reservations', function (Blueprint $t) {
            $t->dropForeign(['menu_id']);
            $t->dropColumn(['menu_id', 'menu_name', 'menu_price']);
        });
        Schema::dropIfExists('company_branding');
        Schema::dropIfExists('tasting_menu_items');
        Schema::dropIfExists('tasting_menus');
    }
};
