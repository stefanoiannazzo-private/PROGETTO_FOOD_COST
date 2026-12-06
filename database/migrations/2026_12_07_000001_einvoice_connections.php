<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * NUOVO (D47) — ricezione automatica delle fatture passive dai provider di fatturazione elettronica
 * (Namirial, Aruba, Fatture in Cloud). Un collegamento per provider e per locale; credenziali e token cifrati
 * con la chiave dell'applicazione. Le fatture scaricate diventano bozze in Importazioni (colonna `source`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('einvoice_connections', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('company_id');
            $t->string('provider', 20);                 // namirial | aruba | fic
            $t->string('status', 20)->default('active'); // pending (OAuth in corso) | active | error | paused
            $t->text('credentials')->nullable();         // JSON cifrato (Crypt)
            $t->text('state')->nullable();               // JSON cifrato: token, scadenze, azienda Fatture in Cloud…
            $t->string('label', 160)->nullable();        // nome dell'account mostrato (es. azienda su Fatture in Cloud)
            $t->date('sync_from');                       // prima data da leggere
            $t->dateTime('last_sync_at', 3)->nullable();
            $t->dateTime('last_ok_at', 3)->nullable();
            $t->string('last_error', 500)->nullable();
            $t->unsignedInteger('last_count')->default(0);
            $t->unsignedInteger('total_count')->default(0);
            $t->uuid('created_by')->nullable();
            $t->dateTime('created_at', 3);
            $t->dateTime('updated_at', 3)->nullable();
            $t->unique(['company_id', 'provider']);
        });

        Schema::create('einvoice_seen', function (Blueprint $t) {
            $t->id();
            $t->uuid('connection_id');
            $t->string('external_id', 191);
            $t->uuid('invoice_id')->nullable();
            $t->string('note', 255)->nullable();
            $t->dateTime('created_at', 3);
            $t->unique(['connection_id', 'external_id']);
        });

        Schema::table('supplier_invoices', function (Blueprint $t) {
            $t->string('source', 20)->nullable()->after('original_name'); // null = caricata a mano
        });
    }

    public function down(): void
    {
        Schema::table('supplier_invoices', fn (Blueprint $t) => $t->dropColumn('source'));
        Schema::dropIfExists('einvoice_seen');
        Schema::dropIfExists('einvoice_connections');
    }
};
