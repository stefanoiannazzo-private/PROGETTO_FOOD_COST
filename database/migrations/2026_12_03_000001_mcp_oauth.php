<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * NUOVO (D41) — Assistente AI: collegamento di Claude, ChatGPT e altre app MCP con OAuth 2.1.
 * Client registrati dinamicamente, richieste di autorizzazione in attesa del consenso, codici monouso e token
 * (solo impronte, mai i valori). Servizio di licenza «assistant» dato a Fondatori e Prova gratuita.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('oauth_clients', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('client_id', 80)->unique();
            $t->string('secret_hash', 128)->nullable();
            $t->string('name', 200);
            $t->string('client_uri', 500)->nullable();
            $t->string('logo_uri', 500)->nullable();
            $t->json('redirect_uris');
            $t->string('auth_method', 40)->default('none');
            $t->string('ip', 64)->nullable();
            $t->dateTime('created_at', 3);
            $t->dateTime('last_used_at', 3)->nullable();
        });
        Schema::create('oauth_auth_requests', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('client_id', 80);
            $t->string('redirect_uri', 500);
            $t->string('state', 500)->nullable();
            $t->string('code_challenge', 128);
            $t->string('scope', 300)->nullable();
            $t->string('resource', 500)->nullable();
            $t->dateTime('expires_at', 3);
            $t->dateTime('created_at', 3);
            $t->index('expires_at');
        });
        Schema::create('oauth_codes', function (Blueprint $t) {
            $t->string('code_hash', 128)->primary();
            $t->string('client_id', 80);
            $t->uuid('user_id');
            $t->uuid('company_id');
            $t->string('redirect_uri', 500);
            $t->string('code_challenge', 128);
            $t->string('scope', 300)->nullable();
            $t->string('resource', 500)->nullable();
            $t->dateTime('expires_at', 3);
            $t->dateTime('used_at', 3)->nullable();
            $t->dateTime('created_at', 3);
        });
        Schema::create('oauth_tokens', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('grant_id'); // stessa autorizzazione attraverso i rinnovi
            $t->string('access_hash', 128)->unique();
            $t->string('refresh_hash', 128)->nullable()->unique();
            $t->string('client_id', 80);
            $t->uuid('user_id');
            $t->uuid('company_id');
            $t->string('scope', 300)->nullable();
            $t->string('resource', 500)->nullable();
            $t->dateTime('access_expires_at', 3);
            $t->dateTime('refresh_expires_at', 3)->nullable();
            $t->dateTime('revoked_at', 3)->nullable();
            $t->dateTime('last_used_at', 3)->nullable();
            $t->dateTime('created_at', 3);
            $t->index(['user_id', 'company_id']);
            $t->index('grant_id');
        });

        // il nuovo servizio arriva a chi ha «tutti i servizi»: Fondatori e Prova gratuita (modelli e licenze in corso)
        $plans = DB::table('license_plans')->whereIn('kind', ['founders', 'trial'])->get(['id', 'modules']);
        foreach ($plans as $p) {
            $m = json_decode($p->modules, true) ?: [];
            if (! in_array('assistant', $m, true)) {
                $m[] = 'assistant';
                DB::table('license_plans')->where('id', $p->id)->update(['modules' => json_encode(array_values($m))]);
            }
        }
        $lic = DB::table('company_licenses')->whereIn('kind', ['founders', 'trial'])->whereNull('cancelled_at')->get(['id', 'modules']);
        foreach ($lic as $l) {
            $m = json_decode($l->modules, true) ?: [];
            if (! in_array('assistant', $m, true)) {
                $m[] = 'assistant';
                DB::table('company_licenses')->where('id', $l->id)->update(['modules' => json_encode(array_values($m))]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('oauth_tokens');
        Schema::dropIfExists('oauth_codes');
        Schema::dropIfExists('oauth_auth_requests');
        Schema::dropIfExists('oauth_clients');
    }
};
