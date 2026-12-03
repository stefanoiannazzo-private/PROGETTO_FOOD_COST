<?php

use App\Auth\AuthContext;
use App\Auth\Permissions;
use App\Http\Controllers\Api\PlatformController;
use App\Support\Clock;
use App\Support\DemoData;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * NUOVO (D42) — pubblicazione dell'Assistente AI nelle directory di Claude e ChatGPT (scelte del 3 dicembre).
 * 1. Email dell'assistenza e bozze di informativa privacy e condizioni d'uso: scritte SOLO se i campi sono vuoti
 *    (il superadmin le modifica poi da Console → Licenze → Landing e registrazione).
 * 2. Azienda «Trattoria Esempio» per i revisori: licenza Fondatori, dati di esempio, invito per revisori@ricettaquadra.it
 *    non inviato (il superadmin genera il link con «Nuovo link» e sceglie la password). Nessun dato di clienti toccato.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (app()->runningUnitTests()) {
            return; // i test partono da impostazioni vuote
        }
        $set = function (string $key, string $value) {
            $cur = DB::table('platform_settings')->where('key', $key)->value('value');
            if ($cur === null || trim((string) $cur) === '') {
                DB::table('platform_settings')->updateOrInsert(['key' => $key], ['value' => $value, 'updated_at' => Clock::now()]);
            }
        };
        $set('support_email', 'assistenza@ricettaquadra.it');
        $set('legal_privacy', (string) file_get_contents(database_path('data/privacy_2026-12-03.txt')));
        $set('legal_terms', (string) file_get_contents(database_path('data/condizioni_2026-12-03.txt')));

        if (DB::table('companies')->where('name', 'Trattoria Esempio')->exists()) {
            return;
        }
        $root = DB::table('users')->where('is_platform_admin', 1)->where('is_active', 1)->orderBy('created_at')->first(['id', 'email', 'name']);
        $plan = DB::table('license_plans')->where('kind', 'founders')->orderBy('sort')->value('id');
        if (! $root || ! $plan) {
            return;
        }
        try {
            $actor = ['id' => $root->id, 'email' => $root->email, 'name' => $root->name, 'isPlatformAdmin' => true];
            $auth = new AuthContext('migration', $actor, null, null, Permissions::effective('admin', []));
            $res = PlatformController::makeCompany($auth, 'Trattoria Esempio', 'Revisori Assistente AI', 'revisori@ricettaquadra.it', false, null, 'platform', null, $plan,
                ['city' => 'Torino']);
            DB::transaction(fn () => DemoData::fill($res['id'], $actor));
        } catch (\Throwable $e) {
            Log::error('azienda per i revisori non creata', ['err' => $e->getMessage()]);
        }
    }

    public function down(): void
    {
    }
};
