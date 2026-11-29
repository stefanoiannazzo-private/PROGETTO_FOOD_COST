<?php

use App\Support\Modules;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * NUOVO — licenze. Modelli (license_plans: durata, servizi, prezzo) e periodi di licenza delle aziende
 * (company_licenses: servizi copiati dal modello, date, prezzo concordato, stato dell'incasso a mano).
 * Le aziende già presenti ricevono la licenza «Fondatori» con tutti i servizi e senza scadenza.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('license_plans', function (Blueprint $t) {
            $t->char('id', 36)->primary();
            $t->string('name', 80);
            $t->string('description', 500)->nullable();
            $t->string('kind', 10)->default('paid'); // paid | trial | founders
            $t->unsignedSmallInteger('duration_months')->nullable();
            $t->unsignedSmallInteger('duration_days')->nullable();   // se valorizzato vale questo (es. prova 30 giorni)
            $t->decimal('price', 12, 2)->default(0);                 // IVA esclusa
            $t->decimal('vat_percent', 5, 2)->default(22);
            $t->json('modules');
            $t->boolean('is_public')->default(false);                 // compare nella landing
            $t->boolean('is_active')->default(true);
            $t->integer('sort')->default(0);
            $t->dateTime('created_at', 3)->useCurrent();
            $t->dateTime('updated_at', 3)->useCurrent();
        });
        Schema::create('company_licenses', function (Blueprint $t) {
            $t->char('id', 36)->primary();
            $t->char('company_id', 36);
            $t->char('plan_id', 36)->nullable();
            $t->string('plan_name', 80);
            $t->string('kind', 10)->default('paid');
            $t->json('modules');
            $t->date('starts_on');
            $t->date('ends_on')->nullable();                           // null = senza scadenza
            $t->decimal('price', 12, 2)->default(0);
            $t->decimal('vat_percent', 5, 2)->default(22);
            $t->string('payment_status', 12)->nullable();             // da_pagare | pagato | scaduto | rinnovato (null: gratuita)
            $t->date('paid_on')->nullable();
            $t->string('payment_method', 30)->nullable();
            $t->string('payment_note', 500)->nullable();
            $t->char('previous_id', 36)->nullable();
            $t->char('created_by', 36)->nullable();
            $t->dateTime('cancelled_at', 3)->nullable();
            $t->dateTime('created_at', 3)->useCurrent();
            $t->dateTime('updated_at', 3)->useCurrent();
            $t->index(['company_id', 'starts_on']);
            $t->index(['ends_on']);
            $t->foreign('company_id')->references('id')->on('companies');
        });
        Schema::table('companies', function (Blueprint $t) {
            $t->unsignedSmallInteger('license_grace_days')->nullable(); // tolleranza dell'azienda (null = quella generale)
        });
        if (! Schema::hasTable('platform_settings')) {
            Schema::create('platform_settings', function (Blueprint $t) {
                $t->string('key', 60)->primary();
                $t->text('value')->nullable();
                $t->dateTime('updated_at', 3)->useCurrent();
            });
        }
        DB::table('platform_settings')->insert(['key' => 'license_grace_days', 'value' => '7']);

        $all = json_encode(Modules::keys());
        $now = now('UTC')->format('Y-m-d H:i:s.v');
        $founders = (string) Str::uuid();
        DB::table('license_plans')->insert([
            ['id' => $founders, 'name' => 'Fondatori', 'description' => 'Clienti della prima ora: tutti i servizi, senza scadenza.', 'kind' => 'founders', 'duration_months' => null, 'duration_days' => null,
                'price' => 0, 'vat_percent' => 22, 'modules' => $all, 'is_public' => false, 'is_active' => true, 'sort' => 90, 'created_at' => $now, 'updated_at' => $now],
            ['id' => (string) Str::uuid(), 'name' => 'Prova gratuita', 'description' => '30 giorni per provare tutti i servizi, senza carta di credito.', 'kind' => 'trial', 'duration_months' => null, 'duration_days' => 30,
                'price' => 0, 'vat_percent' => 22, 'modules' => $all, 'is_public' => true, 'is_active' => true, 'sort' => 0, 'created_at' => $now, 'updated_at' => $now],
        ]);
        foreach (DB::table('companies')->whereNull('archived_at')->get(['id', 'created_at']) as $c) {
            DB::table('company_licenses')->insert(['id' => (string) Str::uuid(), 'company_id' => $c->id, 'plan_id' => $founders, 'plan_name' => 'Fondatori', 'kind' => 'founders',
                'modules' => $all, 'starts_on' => substr((string) $c->created_at, 0, 10), 'ends_on' => null, 'price' => 0, 'vat_percent' => 22, 'payment_status' => null,
                'created_at' => $now, 'updated_at' => $now]);
        }
    }

    public function down(): void
    {
        Schema::table('companies', fn (Blueprint $t) => $t->dropColumn('license_grace_days'));
        Schema::dropIfExists('company_licenses');
        Schema::dropIfExists('license_plans');
        DB::table('platform_settings')->where('key', 'license_grace_days')->delete();
    }
};
