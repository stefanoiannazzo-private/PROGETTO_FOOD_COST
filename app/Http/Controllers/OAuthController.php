<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Auth\Crypto;
use App\Services\Audit;
use App\Services\OAuth;
use App\Support\AppError;
use App\Support\Clock;
use App\Support\RateLimit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * NUOVO (D41) — server di autorizzazione OAuth 2.1 per l'Assistente AI (Claude, ChatGPT e altre app MCP).
 * Metadati (RFC 8414, RFC 9728), registrazione dinamica (RFC 7591), autorizzazione con PKCE, token, revoca (RFC 7009).
 * Il consenso si dà nella pagina /autorizza dell'app, con la normale sessione di Ricetta Quadra.
 */
final class OAuthController
{
    public static function cors(): array
    {
        return [
            'Access-Control-Allow-Origin' => '*',
            'Access-Control-Allow-Methods' => 'GET, POST, OPTIONS',
            'Access-Control-Allow-Headers' => 'Authorization, Content-Type, Accept, Mcp-Protocol-Version, Mcp-Session-Id, Last-Event-ID',
            'Access-Control-Expose-Headers' => 'WWW-Authenticate, Mcp-Session-Id',
            'Access-Control-Max-Age' => '86400',
        ];
    }

    private function json(array $data, int $status = 200, array $headers = []): JsonResponse
    {
        return response()->json($data, $status, [...self::cors(), 'Cache-Control' => 'no-store', 'Pragma' => 'no-cache', ...$headers], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    private function error(string $code, string $description, int $status = 400): JsonResponse
    {
        return $this->json(['error' => $code, 'error_description' => $description], $status);
    }

    public function preflight(): Response
    {
        return response('', 204, self::cors());
    }

    /** RFC 9728 — metadati della risorsa protetta (il server MCP). */
    public function protectedResource(): JsonResponse
    {
        return $this->json([
            'resource' => OAuth::resource(),
            'authorization_servers' => [OAuth::issuer()],
            'scopes_supported' => [OAuth::SCOPE],
            'bearer_methods_supported' => ['header'],
            'resource_name' => 'Ricetta Quadra',
            'resource_documentation' => OAuth::issuer().'/assistente',
        ]);
    }

    /** RFC 8414 — metadati del server di autorizzazione (anche come openid-configuration per i client che cercano lì). */
    public function authorizationServer(): JsonResponse
    {
        $base = OAuth::issuer();

        return $this->json([
            'issuer' => $base,
            'authorization_endpoint' => $base.'/oauth/authorize',
            'token_endpoint' => $base.'/oauth/token',
            'registration_endpoint' => $base.'/oauth/register',
            'revocation_endpoint' => $base.'/oauth/revoke',
            'response_types_supported' => ['code'],
            'response_modes_supported' => ['query'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'code_challenge_methods_supported' => ['S256'],
            'token_endpoint_auth_methods_supported' => ['none', 'client_secret_post', 'client_secret_basic'],
            'revocation_endpoint_auth_methods_supported' => ['none', 'client_secret_post', 'client_secret_basic'],
            'scopes_supported' => [OAuth::SCOPE],
            'service_documentation' => $base.'/assistente',
            'client_id_metadata_document_supported' => false,
        ]);
    }

    /** RFC 7591 — registrazione dinamica dei client (Claude, ChatGPT… si registrano da soli). */
    public function register(Request $req): JsonResponse
    {
        try {
            RateLimit::hit('oauth-register', (string) $req->ip(), 30, 3600);
        } catch (AppError) {
            return $this->error('slow_down', 'Troppe registrazioni da questo indirizzo: riprova più tardi.', 429);
        }
        $b = json_decode((string) $req->getContent(), true);
        if (! is_array($b)) {
            return $this->error('invalid_client_metadata', 'Il corpo della richiesta deve essere JSON.');
        }
        $uris = $b['redirect_uris'] ?? null;
        if (! is_array($uris) || ! $uris || count($uris) > 10) {
            return $this->error('invalid_redirect_uri', 'Servono da 1 a 10 redirect_uris.');
        }
        foreach ($uris as $u) {
            if (! is_string($u) || ! OAuth::validRedirectUri($u)) {
                return $this->error('invalid_redirect_uri', 'redirect_uri non ammesso: '.(is_string($u) ? mb_substr($u, 0, 200) : '?'));
            }
        }
        $grants = $b['grant_types'] ?? ['authorization_code'];
        if (! is_array($grants) || array_diff($grants, ['authorization_code', 'refresh_token'])) {
            return $this->error('invalid_client_metadata', 'Sono ammessi solo authorization_code e refresh_token.');
        }
        $method = $b['token_endpoint_auth_method'] ?? 'none';
        if (! in_array($method, ['none', 'client_secret_post', 'client_secret_basic'], true)) {
            $method = 'client_secret_post';
        }
        $str = fn ($v, int $max) => is_string($v) && trim($v) !== '' ? mb_substr(trim($v), 0, $max) : null;
        $name = $str($b['client_name'] ?? null, 200) ?? 'App collegata';
        $clientUri = $str($b['client_uri'] ?? null, 500);
        if ($clientUri && ! preg_match('#^https://#i', $clientUri)) {
            $clientUri = null;
        }
        $logo = $str($b['logo_uri'] ?? null, 500);
        if ($logo && ! preg_match('#^https://#i', $logo)) {
            $logo = null;
        }
        $clientId = 'rqc_'.Str::lower(Str::random(28));
        $secret = $method === 'none' ? null : 'rqs_'.Crypto::newToken();
        $now = time();
        DB::table('oauth_clients')->insert([
            'id' => (string) Str::uuid(), 'client_id' => $clientId, 'secret_hash' => $secret ? Crypto::hashToken($secret) : null,
            'name' => $name, 'client_uri' => $clientUri, 'logo_uri' => $logo, 'redirect_uris' => json_encode(array_values($uris), JSON_UNESCAPED_SLASHES),
            'auth_method' => $method, 'ip' => (string) $req->ip(), 'created_at' => Clock::now(),
        ]);
        $out = [
            'client_id' => $clientId, 'client_id_issued_at' => $now, 'client_name' => $name, 'redirect_uris' => array_values($uris),
            'grant_types' => ['authorization_code', 'refresh_token'], 'response_types' => ['code'], 'token_endpoint_auth_method' => $method,
            'scope' => OAuth::SCOPE,
        ];
        if ($secret) {
            $out['client_secret'] = $secret;
            $out['client_secret_expires_at'] = 0;
        }

        return $this->json($out, 201);
    }

    /** Pagina d'errore quando non si può tornare all'app che ha chiesto l'accesso (client o redirect non validi). */
    private function page(string $title, string $message, int $status = 400): Response
    {
        $e = fn (string $v) => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
        $html = '<!doctype html><html lang="it"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>'.$e($title).' · Ricetta Quadra</title></head>'
            .'<body style="font-family:system-ui,Arial,sans-serif;background:#f5f3ef;margin:0;padding:40px 16px;color:#222"><div style="max-width:480px;margin:0 auto;background:#fff;border:1px solid #e6e1d8;border-radius:12px;padding:24px">'
            .'<div style="font-weight:700;color:#0f5c3a;font-size:20px;margin-bottom:12px">Ricetta <span style="color:#ef7d1a">Quadra</span></div>'
            .'<h1 style="font-size:20px;margin:0 0 8px">'.$e($title).'</h1><p style="line-height:1.5;margin:0">'.$e($message).'</p></div></body></html>';

        return response($html, $status, ['Content-Type' => 'text/html; charset=utf-8', 'Cache-Control' => 'no-store']);
    }

    private function redirectWith(string $uri, array $params): Response
    {
        $sep = str_contains($uri, '?') ? '&' : '?';

        return response('', 302, ['Location' => $uri.$sep.http_build_query(array_filter($params, fn ($v) => $v !== null)), 'Cache-Control' => 'no-store']);
    }

    /**
     * GET /oauth/authorize — controlla la richiesta, la salva per 30 minuti e porta alla pagina di consenso
     * (/autorizza), dove la persona accede (se serve), sceglie l'azienda e dà o nega il permesso.
     */
    public function authorize(Request $req): Response
    {
        $q = fn (string $k) => is_string($req->query($k)) ? (string) $req->query($k) : null;
        $clientId = $q('client_id');
        $redirect = $q('redirect_uri');
        $client = $clientId ? OAuth::client($clientId) : null;
        if (! $client) {
            return $this->page('App non riconosciuta', 'L’app che chiede l’accesso non è registrata. Riprova a collegarla dall’inizio.');
        }
        $list = json_decode($client->redirect_uris, true) ?: [];
        if ($redirect === null && count($list) === 1) {
            $redirect = $list[0];
        }
        if (! $redirect || ! OAuth::redirectAllowed($client, $redirect)) {
            return $this->page('Indirizzo di ritorno non valido', 'L’indirizzo a cui tornare non corrisponde a quello registrato dall’app.');
        }
        $state = $q('state');
        if ($q('response_type') !== 'code') {
            return $this->redirectWith($redirect, ['error' => 'unsupported_response_type', 'state' => $state]);
        }
        $challenge = $q('code_challenge');
        if (! $challenge || $q('code_challenge_method') !== 'S256' || ! preg_match('/^[A-Za-z0-9\-_]{43,128}$/', $challenge)) {
            return $this->redirectWith($redirect, ['error' => 'invalid_request', 'error_description' => 'PKCE S256 obbligatorio', 'state' => $state]);
        }
        $resource = $q('resource');
        if (! OAuth::resourceMatches($resource)) {
            return $this->redirectWith($redirect, ['error' => 'invalid_target', 'error_description' => 'Risorsa sconosciuta', 'state' => $state]);
        }
        $id = (string) Str::uuid();
        DB::table('oauth_auth_requests')->insert([
            'id' => $id, 'client_id' => $client->client_id, 'redirect_uri' => $redirect, 'state' => $state !== null ? mb_substr($state, 0, 500) : null,
            'code_challenge' => $challenge, 'scope' => $q('scope') ? mb_substr((string) $q('scope'), 0, 300) : null,
            'resource' => $resource, 'expires_at' => Clock::plusSeconds(OAuth::REQUEST_TTL), 'created_at' => Clock::now(),
        ]);

        return response('', 302, ['Location' => OAuth::issuer().'/autorizza?r='.$id, 'Cache-Control' => 'no-store']);
    }

    /** Client che si autentica al token endpoint (pubblico: solo client_id; riservato: anche il segreto). */
    private function authenticateClient(Request $req, array $b): ?object
    {
        $id = $b['client_id'] ?? null;
        $secret = $b['client_secret'] ?? null;
        $basic = $req->header('Authorization');
        if (is_string($basic) && str_starts_with($basic, 'Basic ')) {
            $dec = base64_decode(substr($basic, 6), true);
            if ($dec !== false && str_contains($dec, ':')) {
                [$bid, $bsec] = explode(':', $dec, 2);
                $id = urldecode($bid);
                $secret = urldecode($bsec);
            }
        }
        if (! is_string($id) || $id === '') {
            return null;
        }
        $client = OAuth::client($id);
        if (! $client) {
            return null;
        }
        if ($client->secret_hash !== null && (! is_string($secret) || ! hash_equals($client->secret_hash, Crypto::hashToken($secret)))) {
            return null;
        }

        return $client;
    }

    private function body(Request $req): array
    {
        $ct = (string) $req->header('Content-Type');
        if (str_contains($ct, 'application/json')) {
            $j = json_decode((string) $req->getContent(), true);

            return is_array($j) ? $j : [];
        }
        parse_str((string) $req->getContent(), $form);

        return $form + $req->request->all();
    }

    /** POST /oauth/token — codice → token, oppure rinnovo con rotazione del refresh token. */
    public function token(Request $req): JsonResponse
    {
        try {
            RateLimit::hit('oauth-token', (string) $req->ip(), 120, 600);
        } catch (AppError) {
            return $this->error('slow_down', 'Troppe richieste: riprova tra qualche minuto.', 429);
        }
        $b = $this->body($req);
        $client = $this->authenticateClient($req, $b);
        if (! $client) {
            return $this->error('invalid_client', 'Client sconosciuto o credenziali errate.', 401);
        }
        $grant = $b['grant_type'] ?? null;
        if ($grant === 'authorization_code') {
            $code = (string) ($b['code'] ?? '');
            $row = $code !== '' ? DB::table('oauth_codes')->where('code_hash', Crypto::hashToken($code))->first() : null;
            if (! $row || $row->client_id !== $client->client_id || Clock::isPast($row->expires_at)) {
                return $this->error('invalid_grant', 'Codice non valido o scaduto.');
            }
            if ($row->used_at !== null) {
                // riuso del codice: si revoca quanto emesso con quel codice (RFC 6749 §4.1.2)
                DB::table('oauth_tokens')->where('client_id', $row->client_id)->where('user_id', $row->user_id)->where('created_at', '>=', $row->used_at)->update(['revoked_at' => Clock::now()]);

                return $this->error('invalid_grant', 'Codice già usato.');
            }
            if (isset($b['redirect_uri']) && $b['redirect_uri'] !== $row->redirect_uri) {
                return $this->error('invalid_grant', 'redirect_uri diverso da quello dell’autorizzazione.');
            }
            if (! OAuth::pkceOk((string) ($b['code_verifier'] ?? ''), $row->code_challenge)) {
                return $this->error('invalid_grant', 'Verifica PKCE non riuscita.');
            }
            if (isset($b['resource']) && ! OAuth::resourceMatches((string) $b['resource'])) {
                return $this->error('invalid_target', 'Risorsa sconosciuta.');
            }
            $upd = DB::table('oauth_codes')->where('code_hash', $row->code_hash)->whereNull('used_at')->update(['used_at' => Clock::now()]);
            if (! $upd) {
                return $this->error('invalid_grant', 'Codice già usato.');
            }

            return $this->json(OAuth::issueTokens($client->client_id, $row->user_id, $row->company_id, $row->resource));
        }
        if ($grant === 'refresh_token') {
            $rt = (string) ($b['refresh_token'] ?? '');
            $row = $rt !== '' ? DB::table('oauth_tokens')->where('refresh_hash', Crypto::hashToken($rt))->first() : null;
            if (! $row || $row->client_id !== $client->client_id) {
                return $this->error('invalid_grant', 'Refresh token non valido.');
            }
            if ($row->revoked_at !== null) {
                // refresh token già ruotato e riusato: possibile furto, si chiude tutta l'autorizzazione
                OAuth::revokeGrant($row->grant_id);

                return $this->error('invalid_grant', 'Refresh token non più valido: collega di nuovo l’app.');
            }
            if ($row->refresh_expires_at === null || Clock::isPast($row->refresh_expires_at)) {
                return $this->error('invalid_grant', 'Refresh token scaduto: collega di nuovo l’app.');
            }
            $member = DB::table('memberships as m')->join('users as u', 'u.id', '=', 'm.user_id')
                ->where('m.user_id', $row->user_id)->where('m.company_id', $row->company_id)->where('m.is_active', 1)->where('u.is_active', 1)->exists();
            if (! $member) {
                OAuth::revokeGrant($row->grant_id);

                return $this->error('invalid_grant', 'L’utente non fa più parte di questa azienda.');
            }
            DB::table('oauth_tokens')->where('id', $row->id)->update(['revoked_at' => Clock::now()]);

            return $this->json(OAuth::issueTokens($client->client_id, $row->user_id, $row->company_id, $row->resource, $row->grant_id));
        }

        return $this->error('unsupported_grant_type', 'Tipo di concessione non supportato.');
    }

    /** RFC 7009 — revoca (risponde sempre 200, anche per token sconosciuti). */
    public function revoke(Request $req): JsonResponse
    {
        $b = $this->body($req);
        $client = $this->authenticateClient($req, $b);
        if (! $client) {
            return $this->error('invalid_client', 'Client sconosciuto o credenziali errate.', 401);
        }
        $t = (string) ($b['token'] ?? '');
        if ($t !== '') {
            $h = Crypto::hashToken($t);
            $row = DB::table('oauth_tokens')->where('client_id', $client->client_id)->where(fn ($w) => $w->where('access_hash', $h)->orWhere('refresh_hash', $h))->first();
            if ($row) {
                OAuth::revokeGrant($row->grant_id);
                Audit::log($row->company_id, $row->user_id, 'oauth', $row->grant_id, 'revoked_by_client', ['client' => $client->name]);
            }
        }

        return $this->json([]);
    }
}
