<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * NUOVO (D57) — Ordini ai fornitori.
 * - suppliers: anagrafica minima del fornitore (agente, email per gli ordini, telefono, note). Il nome è quello
 *   delle fatture/prodotti e non si modifica, così gli ordini restano allineati all'importazione.
 * - purchase_orders: un ordine per fornitore, con le righe fotografate al momento dell'invio
 *   (via email dalla piattaforma oppure PDF condiviso dal ristoratore).
 * Nuovo servizio di licenza «purchasing», dato alle licenze Fondatori e Prova gratuita.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('suppliers', function (Blueprint $t) {
            $t->char('id', 36)->primary();
            $t->char('company_id', 36);
            $t->string('name', 255);
            $t->string('agent_name', 120)->nullable();
            $t->string('email', 254)->nullable();
            $t->string('phone', 40)->nullable();
            $t->string('notes', 500)->nullable();
            $t->char('updated_by', 36)->nullable();
            $t->dateTime('updated_at', 3)->useCurrent();
            $t->unique(['company_id', 'name'], 'suppliers_name_uq');
            $t->foreign('company_id')->references('id')->on('companies');
        });

        Schema::create('purchase_orders', function (Blueprint $t) {
            $t->char('id', 36)->primary();
            $t->char('company_id', 36);
            $t->unsignedInteger('number');               // progressivo per azienda
            $t->string('supplier_name', 255)->nullable(); // null = prodotti senza fornitore
            $t->string('channel', 6);                    // email | pdf
            $t->string('status', 8);                     // sent | shared | failed
            $t->string('sent_to', 254)->nullable();
            $t->string('error', 500)->nullable();
            $t->date('delivery_date')->nullable();
            $t->string('notes', 1000)->nullable();
            $t->json('lines');
            $t->decimal('total', 14, 2)->nullable();     // indicativo, ai prezzi dell'ultimo acquisto
            $t->char('created_by', 36)->nullable();
            $t->dateTime('created_at', 3);
            $t->unique(['company_id', 'number'], 'purchase_orders_number_uq');
            $t->index(['company_id', 'created_at'], 'purchase_orders_list_idx');
            $t->index(['company_id', 'supplier_name', 'created_at'], 'purchase_orders_supplier_idx');
            $t->foreign('company_id')->references('id')->on('companies');
            $t->foreign('created_by')->references('id')->on('users');
        });

        foreach (['license_plans', 'company_licenses'] as $table) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            foreach (DB::table($table)->whereIn('kind', ['founders', 'trial'])->get(['id', 'modules']) as $r) {
                $m = json_decode((string) $r->modules, true) ?: [];
                if (! in_array('purchasing', $m, true)) {
                    $m[] = 'purchasing';
                    DB::table($table)->where('id', $r->id)->update(['modules' => json_encode(array_values($m))]);
                }
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('purchase_orders');
        Schema::dropIfExists('suppliers');
    }
};
