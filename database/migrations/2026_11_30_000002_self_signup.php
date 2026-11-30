<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * NUOVO — registrazione automatica alla prova gratuita dalla landing: la richiesta diventa «da confermare»
 * (password e link di conferma via email); confermata, crea da sola azienda, utente e prova.
 * Interruttore e testi legali in platform_settings (spenta finché il superadmin non la accende).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('signup_requests', function (Blueprint $t) {
            $t->string('kind', 10)->default('request')->after('id');        // request (approvazione) | self (automatica)
            $t->string('password_hash', 255)->nullable();
            $t->string('verify_token_hash', 64)->nullable()->unique();
            $t->dateTime('verify_expires_at', 3)->nullable();
            $t->string('phone_key', 20)->nullable()->index();             // solo cifre, per «una prova per telefono»
            $t->boolean('marketing')->default(false);
            $t->dateTime('privacy_accepted_at', 3)->nullable();
            $t->string('ip', 45)->nullable();
        });
        foreach (['signup_open' => '0', 'legal_footer' => '', 'legal_privacy' => '', 'legal_terms' => ''] as $k => $v) {
            DB::table('platform_settings')->insertOrIgnore(['key' => $k, 'value' => $v]);
        }
    }

    public function down(): void
    {
        Schema::table('signup_requests', function (Blueprint $t) {
            $t->dropUnique(['verify_token_hash']);
            $t->dropIndex(['phone_key']);
            $t->dropColumn(['kind', 'password_hash', 'verify_token_hash', 'verify_expires_at', 'phone_key', 'marketing', 'privacy_accepted_at', 'ip']);
        });
        DB::table('platform_settings')->whereIn('key', ['signup_open', 'legal_footer', 'legal_privacy', 'legal_terms'])->delete();
    }
};
