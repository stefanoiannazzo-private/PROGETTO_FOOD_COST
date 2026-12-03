<?php

declare(strict_types=1);

namespace App\Services;

use App\Auth\AuthContext;
use App\Auth\Crypto;
use App\Auth\Permissions;
use App\Support\Clock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * NUOVO (D41) — OAuth 2.1 per l'Assistente AI (server MCP): client registrati dinamicamente (RFC 7591),
 * codice di autorizzazione con PKCE S256 obbligatorio, token opachi (si salvano solo le impronte),
 * rinnovo con rotazione del refresh token, audience = indirizzo del server MCP (RFC 8707).
 */
final class OAuth
{
    public const SCOPE = 'ricettaquadra';
    public const ACCESS_TTL = 3600;              // 1 ora
    public const REFRESH_TTL = 90 * 86400;       // 90 giorni (si rinnova a ogni uso)
    public const CODE_TTL = 300;                 // 5 minuti
    public const REQUEST_TTL = 30 * 60;          // 30 minuti per accedere e dare il consenso

    /**
     * Indirizzo pubblico del server: quello di APP_URL, ma con il nome con cui il client ci ha chiamati se è lo stesso
     * dominio con o senza «www.» (il dominio nudo reindirizza al www: i metadati devono combaciare con l'indirizzo usato).
     */
    public static function issuer(): string
    {
        $base = rtrim((string) config('foodcost.app_url'), '/');
        $p = parse_url($base);
        $req = app()->bound('request') ? request() : null;
        if ($req && ! empty($p['host'])) {
            $host = strtolower((string) $req->getHost());
            $bare = (string) preg_replace('/^www\./', '', strtolower($p['host']));
            if ($host !== strtolower($p['host']) && in_array($host, [$bare, 'www.'.$bare], true)) {
                return ($p['scheme'] ?? 'https').'://'.$host.(isset($p['port']) ? ':'.$p['port'] : '');
            }
        }

        return $base;
    }

    /** Indirizzo canonico del server MCP (audience dei token). */
    public static function resource(): string
    {
        return self::issuer().'/mcp';
    }

    /** Il parametro «resource» indica proprio questo server? (tollera barra finale e maiuscole nel dominio) */
    public static function resourceMatches(?string $r): bool
    {
        if ($r === null || $r === '') {
            return true;
        }
        // con o senza «www.» (il dominio nudo reindirizza al www)
        $strip = fn (string $u) => (string) preg_replace('#^(https?://)www\.#', '$1', rtrim(strtolower($u), '/'));

        return in_array($strip($r), [$strip(self::resource()), $strip(self::issuer())], true);
    }

    /** redirect_uri ammessi: https, oppure http solo verso il proprio computer (client locali). */
    public static function validRedirectUri(string $uri): bool
    {
        if (strlen($uri) > 500 || str_contains($uri, '#')) {
            return false;
        }
        $p = parse_url($uri);
        if (! $p || empty($p['scheme']) || empty($p['host'])) {
            // schemi propri delle app desktop (es. cursor://), senza host
            return (bool) preg_match('#^[a-z][a-z0-9+.-]{2,}:/{0,2}[^\s]+$#i', $uri) && ! preg_match('#^(javascript|data|file|vbscript):#i', $uri);
        }
        $scheme = strtolower($p['scheme']);
        if ($scheme === 'https') {
            return true;
        }
        if ($scheme === 'http') {
            return in_array(strtolower($p['host']), ['localhost', '127.0.0.1', '[::1]', '::1'], true);
        }

        return ! in_array($scheme, ['javascript', 'data', 'file', 'vbscript'], true);
    }

    public static function client(string $clientId): ?object
    {
        return DB::table('oauth_clients')->where('client_id', $clientId)->first();
    }

    /** redirect_uri registrato? Per i client locali (loopback) la porta può cambiare (RFC 8252 §7.3). */
    public static function redirectAllowed(object $client, string $uri): bool
    {
        $list = json_decode($client->redirect_uris, true) ?: [];
        if (in_array($uri, $list, true)) {
            return true;
        }
        $p = parse_url($uri);
        if ($p && ($p['scheme'] ?? '') === 'http' && in_array($p['host'] ?? '', ['127.0.0.1', 'localhost', '[::1]'], true)) {
            foreach ($list as $r) {
                $q = parse_url($r);
                if ($q && ($q['scheme'] ?? '') === 'http' && ($q['host'] ?? '') === $p['host'] && ($q['path'] ?? '') === ($p['path'] ?? '')) {
                    return true;
                }
            }
        }

        return false;
    }

    public static function pkceOk(string $verifier, string $challenge): bool
    {
        if (! preg_match('/^[A-Za-z0-9\-._~]{43,128}$/', $verifier)) {
            return false;
        }
        $calc = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

        return hash_equals($challenge, $calc);
    }

    /** Codice monouso dopo il consenso. */
    public static function issueCode(object $request, string $userId, string $companyId): string
    {
        $code = Crypto::newToken();
        DB::table('oauth_codes')->insert([
            'code_hash' => Crypto::hashToken($code), 'client_id' => $request->client_id, 'user_id' => $userId, 'company_id' => $companyId,
            'redirect_uri' => $request->redirect_uri, 'code_challenge' => $request->code_challenge, 'scope' => $request->scope,
            'resource' => $request->resource ?: self::resource(), 'expires_at' => Clock::plusSeconds(self::CODE_TTL), 'created_at' => Clock::now(),
        ]);

        return $code;
    }

    /** @return array{access_token:string, token_type:string, expires_in:int, refresh_token:string, scope:string} */
    public static function issueTokens(string $clientId, string $userId, string $companyId, ?string $resource, ?string $grantId = null): array
    {
        $access = 'rqa_'.Crypto::newToken();
        $refresh = 'rqr_'.Crypto::newToken();
        DB::table('oauth_tokens')->insert([
            'id' => (string) Str::uuid(), 'grant_id' => $grantId ?? (string) Str::uuid(),
            'access_hash' => Crypto::hashToken($access), 'refresh_hash' => Crypto::hashToken($refresh),
            'client_id' => $clientId, 'user_id' => $userId, 'company_id' => $companyId, 'scope' => self::SCOPE,
            'resource' => $resource ?: self::resource(),
            'access_expires_at' => Clock::plusSeconds(self::ACCESS_TTL), 'refresh_expires_at' => Clock::plusSeconds(self::REFRESH_TTL),
            'created_at' => Clock::now(),
        ]);
        DB::table('oauth_clients')->where('client_id', $clientId)->update(['last_used_at' => Clock::now()]);

        return ['access_token' => $access, 'token_type' => 'Bearer', 'expires_in' => self::ACCESS_TTL, 'refresh_token' => $refresh, 'scope' => self::SCOPE];
    }

    /**
     * Contesto di chi ha autorizzato il token: stessa persona, stessa azienda, stessi permessi di oggi
     * (se nel frattempo è stato disattivato o tolto dall'azienda il token non vale più).
     *
     * @return array{auth: AuthContext, tokenId: string}|null
     */
    public static function contextForAccessToken(string $token): ?array
    {
        if ($token === '' || strlen($token) > 300) {
            return null;
        }
        $row = DB::table('oauth_tokens as t')
            ->join('users as u', 'u.id', '=', 't.user_id')
            ->join('memberships as m', function ($j) {
                $j->on('m.user_id', '=', 't.user_id')->on('m.company_id', '=', 't.company_id')->where('m.is_active', '=', 1);
            })
            ->join('companies as c', function ($j) {
                $j->on('c.id', '=', 't.company_id')->whereNull('c.archived_at');
            })
            ->where('t.access_hash', Crypto::hashToken($token))
            ->first(['t.id', 't.access_expires_at', 't.revoked_at', 't.resource', 't.last_used_at', 'u.id as user_id', 'u.email', 'u.name', 'u.is_active',
                'm.role', 'm.extra_permissions', 'c.id as company_id', 'c.name as company_name']);
        if (! $row || $row->revoked_at !== null || ! $row->is_active || Clock::isPast($row->access_expires_at) || ! self::resourceMatches($row->resource)) {
            return null;
        }
        if ($row->last_used_at === null || Clock::msSince($row->last_used_at) > 60_000) {
            DB::table('oauth_tokens')->where('id', $row->id)->update(['last_used_at' => Clock::now()]);
        }
        $extra = json_decode($row->extra_permissions ?? '[]', true) ?: [];
        $auth = new AuthContext('oauth:'.$row->id, ['id' => $row->user_id, 'email' => $row->email, 'name' => $row->name, 'isPlatformAdmin' => false],
            ['id' => $row->company_id, 'name' => $row->company_name], $row->role, Permissions::effective($row->role, $extra));

        return ['auth' => $auth, 'tokenId' => $row->id];
    }

    /** Revoca tutta l'autorizzazione (token in corso e rinnovi). */
    public static function revokeGrant(string $grantId): void
    {
        DB::table('oauth_tokens')->where('grant_id', $grantId)->whereNull('revoked_at')->update(['revoked_at' => Clock::now()]);
    }

    /** Pulizia periodica (cron): richieste e codici scaduti, token scaduti da più di 30 giorni. */
    public static function prune(): void
    {
        DB::table('oauth_auth_requests')->where('expires_at', '<', Clock::now())->delete();
        DB::table('oauth_codes')->where('expires_at', '<', Clock::plusSeconds(-3600))->delete();
        DB::table('oauth_tokens')->where('refresh_expires_at', '<', Clock::plusSeconds(-30 * 86400))->delete();
    }
}
