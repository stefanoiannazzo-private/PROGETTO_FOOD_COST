<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * NUOVO (D43) — Agenda: clienti, prenotazioni (con lo storico di allergie, bambini, cani, disabilità),
 * impostazioni dei servizi (pranzo/cena) e registro delle cancellazioni chieste dai clienti.
 * Nuovo servizio di licenza «agenda», dato alle licenze Fondatori e Prova gratuita.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customers', function (Blueprint $t) {
            $t->char('id', 36)->primary();
            $t->char('company_id', 36);
            $t->string('first_name', 80);
            $t->string('last_name', 80)->nullable();
            $t->string('phone', 40)->nullable();
            $t->string('email', 160)->nullable();
            $t->json('allergies')->nullable();      // ultime dichiarate (per proporle alla prenotazione dopo)
            $t->string('allergy_notes', 300)->nullable();
            $t->string('notes', 1000)->nullable();
            $t->string('privacy', 20)->default('verbal'); // consenso raccolto a voce dal ristoratore
            $t->dateTime('privacy_at', 3)->nullable();
            $t->char('data_token_hash', 64)->nullable(); // link «cancella i miei dati» nell'email
            $t->dateTime('last_email_at', 3)->nullable();
            $t->char('created_by', 36)->nullable();
            $t->dateTime('created_at', 3)->useCurrent();
            $t->dateTime('updated_at', 3)->useCurrent();
            $t->dateTime('archived_at', 3)->nullable();
            $t->index(['company_id', 'last_name', 'first_name']);
            $t->index(['company_id', 'phone']);
            $t->unique('data_token_hash');
            $t->foreign('company_id')->references('id')->on('companies');
        });

        Schema::create('reservations', function (Blueprint $t) {
            $t->char('id', 36)->primary();
            $t->char('company_id', 36);
            $t->char('customer_id', 36)->nullable(); // null = cliente che ha cancellato i suoi dati
            $t->date('date');
            $t->string('time', 5);                   // «20:30»
            $t->string('service', 10);               // lunch | dinner
            $t->unsignedSmallInteger('people');
            $t->unsignedSmallInteger('children')->default(0);
            $t->boolean('dog')->default(false);
            $t->boolean('disability')->default(false);
            $t->json('allergies')->nullable();
            $t->string('allergy_notes', 300)->nullable();
            $t->boolean('deposit')->default(false);
            $t->decimal('deposit_amount', 10, 2)->nullable();
            $t->string('notes', 1000)->nullable();
            $t->string('status', 12)->default('confirmed'); // confirmed | arrived | no_show | cancelled
            $t->boolean('over_capacity')->default(false);   // salvata oltre i posti disponibili, con conferma
            $t->dateTime('email_sent_at', 3)->nullable();
            $t->char('created_by', 36)->nullable();
            $t->dateTime('created_at', 3)->useCurrent();
            $t->dateTime('updated_at', 3)->useCurrent();
            $t->index(['company_id', 'date', 'service']);
            $t->index(['customer_id', 'date']);
            $t->foreign('company_id')->references('id')->on('companies');
            $t->foreign('customer_id')->references('id')->on('customers')->nullOnDelete();
        });

        Schema::create('agenda_settings', function (Blueprint $t) {
            $t->char('company_id', 36)->primary();
            $t->string('lunch_from', 5)->default('12:00');
            $t->string('lunch_to', 5)->default('15:00');
            $t->string('dinner_from', 5)->default('19:00');
            $t->string('dinner_to', 5)->default('23:30');
            $t->unsignedSmallInteger('lunch_seats')->nullable();  // null = posti dei tavoli attivi
            $t->unsignedSmallInteger('dinner_seats')->nullable();
            $t->json('closed_services')->nullable();               // es. ["1-lunch","1-dinner"] = lunedì chiuso
            $t->dateTime('updated_at', 3)->useCurrent();
            $t->foreign('company_id')->references('id')->on('companies');
        });

        // cancellazioni chieste dai clienti: nessun dato personale, solo quando e perché
        Schema::create('customer_erasures', function (Blueprint $t) {
            $t->char('id', 36)->primary();
            $t->char('company_id', 36);
            $t->string('reason', 40);
            $t->string('note', 300)->nullable();
            $t->unsignedInteger('reservations')->default(0);
            $t->dateTime('created_at', 3)->useCurrent();
            $t->index(['company_id', 'created_at']);
            $t->foreign('company_id')->references('id')->on('companies');
        });

        // nuovo servizio alle licenze «tutto incluso» (Fondatori e Prova gratuita), come per l'Assistente AI
        foreach (['license_plans', 'company_licenses'] as $table) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            foreach (DB::table($table)->whereIn('kind', ['founders', 'trial'])->get(['id', 'modules']) as $r) {
                $m = json_decode((string) $r->modules, true) ?: [];
                if (! in_array('agenda', $m, true)) {
                    $m[] = 'agenda';
                    DB::table($table)->where('id', $r->id)->update(['modules' => json_encode(array_values($m))]);
                }
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_erasures');
        Schema::dropIfExists('agenda_settings');
        Schema::dropIfExists('reservations');
        Schema::dropIfExists('customers');
    }
};
