<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * NUOVO (D46) — importazione rapida delle fatture: le righe dubbie restano «in sospeso» finché il ristoratore
 * non le conferma (stato della fattura «partial»); le altre sono già registrate.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('supplier_invoices', function (Blueprint $t) {
            $t->json('held_lines')->nullable()->after('summary'); // [{n, reasons: [...]}]
        });
    }

    public function down(): void
    {
        Schema::table('supplier_invoices', function (Blueprint $t) {
            $t->dropColumn('held_lines');
        });
    }
};
