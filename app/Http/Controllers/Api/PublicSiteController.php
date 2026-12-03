<?php

namespace App\Http\Controllers\Api;

use App\Auth\Crypto;
use App\Http\Controllers\Controller;
use App\Services\Audit;
use App\Services\Licensing;
use App\Services\Mailer;
use App\Services\Promoters;
use App\Services\Sessions;
use App\Support\AppError;
use App\Support\Clock;
use App\Support\Modules;
use App\Support\RateLimit;
use App\Support\Validation\S;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * NUOVO — sito pubblico: dati della landing (piani visibili, servizi, prova, piè di pagina), testi legali,
 * registrazione automatica alla prova gratuita con conferma dell'email. Superadmin: impostazioni della landing.
 */
class PublicSiteController extends Controller
{
    public static function setting(string $key, string $default = ''): string
    {
        return (string) (DB::table('platform_settings')->where('key', $key)->value('value') ?? $default);
    }

    private static function signupOpen(): bool
    {
        return self::setting('signup_open') === '1' && trim(self::setting('legal_privacy')) !== '' && trim(self::setting('legal_terms')) !== '';
    }

    public function site(): array
    {
        $plans = DB::table('license_plans')->where('is_active', 1)->where('is_public', 1)->orderBy('sort')->orderBy('price')->get();
        $trial = DB::table('license_plans')->where('kind', 'trial')->where('is_active', 1)->orderBy('sort')->first();

        return [
            'plans' => $plans->map(fn ($p) => ['id' => $p->id, 'name' => $p->name, 'description' => $p->description, 'kind' => $p->kind, 'durationMonths' => $p->duration_months,
                'durationDays' => $p->duration_days, 'price' => $p->price, 'vatPercent' => $p->vat_percent, 'modules' => json_decode($p->modules, true)])->all(),
            'modules' => Modules::catalog(),
            'trialDays' => $trial ? (int) ($trial->duration_days ?? 30) : null,
            'signupOpen' => self::signupOpen(),
            'footer' => self::setting('legal_footer'),
            'hasPrivacy' => trim(self::setting('legal_privacy')) !== '',
            'hasTerms' => trim(self::setting('legal_terms')) !== '',
            // NUOVO (D42): contatti pubblici dell'assistenza (pagina /supporto, directory delle app AI)
            'supportEmail' => self::setting('support_email') ?: null,
            'supportPhone' => (string) config('foodcost.support_phone'),
        ];
    }

    public function legal(string $page): array
    {
        $key = ['privacy' => 'legal_privacy', 'condizioni' => 'legal_terms'][$page] ?? null;
        if (! $key) {
            throw AppError::notFound('Pagina');
        }

        return ['title' => $page === 'privacy' ? 'Informativa privacy' : 'Condizioni d’uso', 'text' => self::setting($key), 'footer' => self::setting('legal_footer')];
    }

    /** NUOVO (D42) — verifica del dominio per la directory delle app di ChatGPT: solo il token, in testo semplice. */
    public static function openaiChallenge(): \Symfony\Component\HttpFoundation\Response
    {
        $t = trim(self::setting('openai_apps_challenge'));

        return $t === '' ? response('', 404) : response($t, 200, ['Content-Type' => 'text/plain; charset=utf-8', 'Cache-Control' => 'no-store']);
    }

    /* ----------------------------- superadmin ----------------------------- */

    public function settings(Request $req): array
    {
        $this->requirePlatformAdmin($req);

        return ['signupOpen' => self::setting('signup_open') === '1', 'effectiveOpen' => self::signupOpen(), 'footer' => self::setting('legal_footer'),
            'privacy' => self::setting('legal_privacy'), 'terms' => self::setting('legal_terms'),
            'supportEmail' => self::setting('support_email'), 'openaiChallenge' => self::setting('openai_apps_challenge')];
    }

    public function saveSettings(Request $req): array
    {
        $auth = $this->requirePlatformAdmin($req);
        $b = $this->parseBody($req, S::object([
            'signupOpen' => S::bool()->optional(), 'footer' => S::string()->max(500)->optional(),
            'privacy' => S::string()->max(60000)->optional(), 'terms' => S::string()->max(60000)->optional(),
            // NUOVO (D42): email pubblica dell'assistenza e token di verifica del dominio per la directory di ChatGPT
            'supportEmail' => S::string()->trim()->max(160)->refine(fn ($v) => $v === '' || filter_var($v, FILTER_VALIDATE_EMAIL) !== false, 'Email non valida.')->optional(),
            'openaiChallenge' => S::string()->trim()->max(500)->refine(fn ($v) => $v === '' || preg_match('/^[\x21-\x7E]+$/', $v) === 1, 'Il token non deve contenere spazi.')->optional(),
        ]));
        $map = ['signupOpen' => 'signup_open', 'footer' => 'legal_footer', 'privacy' => 'legal_privacy', 'terms' => 'legal_terms', 'supportEmail' => 'support_email', 'openaiChallenge' => 'openai_apps_challenge'];
        foreach ($map as $k => $col) {
            if (array_key_exists($k, $b)) {
                $v = $k === 'signupOpen' ? ($b[$k] ? '1' : '0') : trim((string) $b[$k]);
                DB::table('platform_settings')->updateOrInsert(['key' => $col], ['value' => $v, 'updated_at' => Clock::now()]);
            }
        }
        if (($b['signupOpen'] ?? false) && ! self::signupOpen()) {
            throw new AppError(422, 'validation_failed', 'Per aprire la registrazione servono i testi di informativa privacy e condizioni d’uso.');
        }
        Audit::log(null, $auth->userId(), 'platform', null, 'site_settings', array_keys($b));

        return ['ok' => true, 'effectiveOpen' => self::signupOpen()];
    }

    /* ---------------------------- registrazione ---------------------------- */

    public function signup(Request $req): array
    {
        RateLimit::hit('self-signup', (string) $req->ip(), 5, 15 * 60);
        if (! self::signupOpen()) {
            throw new AppError(409, 'signup_closed', 'La registrazione automatica non è ancora aperta: invia una richiesta di attivazione.');
        }
        $min = Crypto::PASSWORD_MIN_LENGTH;
        $b = $this->parseBody($req, S::object([
            'businessName' => S::string()->trim()->min(2, 'Indica il nome del locale.')->max(160),
            'contactName' => S::string()->trim()->min(2, 'Indica nome e cognome.')->max(120),
            'city' => S::string()->trim()->max(80)->nullable()->optional(),
            'email' => S::string()->trim()->toLowerCase()->refine(fn ($v) => filter_var($v, FILTER_VALIDATE_EMAIL) !== false, 'Email non valida.'),
            'phone' => S::string()->trim()->min(6, 'Indica un numero di telefono.')->max(40),
            'password' => S::string()->min($min, "La password deve avere almeno {$min} caratteri.")->max(200),
            'promoCode' => S::string()->trim()->max(40)->nullable()->optional(),
            'privacy' => S::bool()->refine(fn ($v) => $v === true, 'Devi accettare condizioni d’uso e informativa privacy.'),
            'marketing' => S::bool()->default(false),
            'website' => S::string()->max(200)->nullable()->optional(), // trappola per i bot
        ]));
        if (($b['website'] ?? '') !== '') {
            return ['ok' => true, 'email' => $b['email']]; // bot: risposta finta
        }
        if (DB::table('users')->where('email', $b['email'])->exists()) {
            throw new AppError(409, 'email_taken', 'Esiste già un account con questa email: accedi oppure recupera la password.', ['fields' => ['email' => 'Esiste già un account con questa email.']]);
        }
        $phoneKey = substr(preg_replace('/\D/', '', $b['phone']) ?: '', -10);
        if ($phoneKey !== '' && DB::table('signup_requests')->where('phone_key', $phoneKey)->where('kind', 'self')->where('status', 'approved')->exists()) {
            throw new AppError(409, 'trial_used', 'Con questo numero di telefono è già stata attivata una prova. Contattaci per continuare.', ['fields' => ['phone' => 'Prova già usata con questo numero.']]);
        }
        $promoter = ($b['promoCode'] ?? '') !== '' ? Promoters::require($b['promoCode']) : null;
        $token = Crypto::newToken();
        // una sola richiesta in attesa di conferma per email: la nuova sostituisce la vecchia
        DB::table('signup_requests')->where('email', $b['email'])->where('kind', 'self')->where('status', 'unverified')->delete();
        DB::table('signup_requests')->insert([
            'id' => (string) Str::uuid(), 'kind' => 'self', 'business_name' => $b['businessName'], 'contact_name' => $b['contactName'], 'email' => $b['email'],
            'phone' => $b['phone'], 'phone_key' => $phoneKey ?: null, 'city' => $b['city'] ?? null, 'promoter_id' => $promoter?->id, 'promo_code' => $promoter?->code,
            'status' => 'unverified', 'password_hash' => Crypto::hashPassword($b['password']), 'verify_token_hash' => Crypto::hashToken($token),
            'verify_expires_at' => now('UTC')->addHours(48)->format('Y-m-d H:i:s.v'), 'marketing' => $b['marketing'], 'privacy_accepted_at' => Clock::now(),
            'ip' => $req->ip(), 'created_at' => Clock::now(),
        ]);
        $link = rtrim((string) config('foodcost.app_url'), '/').'/registrati/conferma?t='.$token;
        try {
            Mailer::send($b['email'], 'Conferma la tua email — Ricetta Quadra',
                "Ciao {$b['contactName']},\n\nper attivare la prova gratuita di Ricetta Quadra per «{$b['businessName']}» conferma la tua email aprendo questo link (vale 48 ore):\n\n{$link}\n\nSe non sei stato tu, ignora questa email.\n\nRicetta Quadra\n");
        } catch (\Throwable $e) {
            report($e);
            throw new AppError(503, 'mail_failed', 'Non riusciamo a inviare l’email di conferma in questo momento. Riprova tra qualche minuto.');
        }

        return ['ok' => true, 'email' => $b['email']];
    }

    public function confirm(Request $req): JsonResponse
    {
        RateLimit::hit('self-signup-confirm', (string) $req->ip(), 20, 15 * 60);
        $b = $this->parseBody($req, S::object(['token' => S::string()->min(10)->max(200)]));
        $r = DB::table('signup_requests')->where('verify_token_hash', Crypto::hashToken($b['token']))->where('kind', 'self')->first();
        if (! $r || $r->status !== 'unverified' || Clock::isPast($r->verify_expires_at)) {
            throw AppError::badRequest('invalid_token', 'Il link di conferma non è valido o è scaduto: registrati di nuovo.');
        }
        if (DB::table('users')->where('email', $r->email)->exists()) {
            throw new AppError(409, 'email_taken', 'Esiste già un account con questa email: accedi.');
        }
        [$userId, $companyId] = DB::transaction(function () use ($r) {
            $userId = (string) Str::uuid();
            $companyId = (string) Str::uuid();
            DB::table('users')->insert(['id' => $userId, 'email' => $r->email, 'name' => $r->contact_name, 'password_hash' => $r->password_hash, 'created_at' => Clock::now()]);
            DB::table('companies')->insert(['id' => $companyId, 'name' => $r->business_name, 'created_at' => Clock::now(), ...array_filter(['phone' => $r->phone ? trim((string) $r->phone) : null, 'city' => $r->city ? trim((string) $r->city) : null])]);
            DB::table('memberships')->insert(['id' => (string) Str::uuid(), 'company_id' => $companyId, 'user_id' => $userId, 'role' => 'admin', 'extra_permissions' => '[]', 'is_active' => 1, 'created_at' => Clock::now()]);
            $trial = Licensing::trialPlanId();
            if ($trial) {
                Licensing::assign($companyId, $trial, null, ['userId' => $userId]);
            }
            if ($r->promoter_id && ($p = DB::table('promoters')->where('id', $r->promoter_id)->first())) {
                Promoters::attach($companyId, $p, 'signup');
            }
            DB::table('signup_requests')->where('id', $r->id)->update(['status' => 'approved', 'company_id' => $companyId, 'handled_at' => Clock::now(),
                'password_hash' => null, 'verify_token_hash' => null]);

            return [$userId, $companyId];
        });
        Audit::log($companyId, $userId, 'company', $companyId, 'self_signup', ['email' => $r->email, 'promo' => $r->promo_code]);
        foreach (DB::table('users')->where('is_platform_admin', true)->pluck('email') as $to) {
            try {
                Mailer::send($to, 'Nuova prova gratuita: '.$r->business_name,
                    "«{$r->business_name}» ha attivato la prova gratuita.\n\nReferente: {$r->contact_name}\nEmail: {$r->email}\nTelefono: {$r->phone}\n".($r->city ? "Città: {$r->city}\n" : '')
                    .($r->promo_code ? "Codice promo: {$r->promo_code}\n" : '')."\nConsole: ".config('foodcost.app_url')."/piattaforma\n");
            } catch (\Throwable) {
            }
        }
        $token = Sessions::create($userId, config('foodcost.session_days'), $companyId);

        return response()->json(AuthController::me($userId, Sessions::load($token)))->withCookie(AuthController::sessionCookie($token));
    }
}
