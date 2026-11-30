<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Anagrafica del locale sull'azienda (telefono, indirizzo, città, CAP, provincia).
 * Recupera telefono e città dalle richieste di attivazione o registrazioni già approvate.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $t) {
            $t->string('phone', 40)->nullable();
            $t->string('address', 160)->nullable();
            $t->string('city', 80)->nullable();
            $t->string('postal_code', 10)->nullable();
            $t->string('province', 4)->nullable();
            $t->dateTime('profile_updated_at', 3)->nullable();
        });
        \App\Support\CompanyProfile::backfillFromRequests();
    }

    public function down(): void
    {
        Schema::table('companies', fn (Blueprint $t) => $t->dropColumn(['phone', 'address', 'city', 'postal_code', 'province', 'profile_updated_at']));
    }
};
