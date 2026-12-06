<?php

declare(strict_types=1);

namespace App\Services\EInvoices;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * NUOVO (D47) — Fatture in Cloud (TeamSystem), API v2 con OAuth2 (codice di autorizzazione).
 * Il ristoratore preme «Collega», accede a Fatture in Cloud e autorizza la sola lettura dei documenti ricevuti
 * (scope received_documents:r); nessuna password passa da Ricetta Quadra. Token di 24 ore, rinnovato con il refresh token.
 * Si leggono le spese registrate (fatture elettroniche) e quelle «da registrare» arrivate dallo SDI;
 * il file allegato (XML o P7M) diventa una bozza. Gli allegati non XML (PDF, scontrini) vengono saltati.
 */
final class FattureInCloud implements Provider
{
    public const BASE = 'https://api-v2.fattureincloud.it';

    public const SCOPE = 'received_documents:r';

    private const PER_PAGE = 50;

    private const MAX_PAGES = 10;

    public static function configured(): bool
    {
        return config('foodcost.einvoice.fic_client_id') !== '' && config('foodcost.einvoice.fic_client_secret') !== '';
    }

    public static function redirectUri(): string
    {
        return config('foodcost.app_url').'/api/public/einvoice/fic/callback';
    }

    public static function authorizeUrl(string $state): string
    {
        return self::BASE.'/oauth/authorize?'.http_build_query([
            'response_type' => 'code',
            'client_id' => config('foodcost.einvoice.fic_client_id'),
            'redirect_uri' => self::redirectUri(),
            'scope' => self::SCOPE,
            'state' => $state,
        ]);
    }

    /** Scambia il codice ricevuto con i token e sceglie l'azienda di Fatture in Cloud (la prima, o quella con la stessa P.IVA). */
    public function exchange(string $code, array &$state): string
    {
        $this->tokenRequest([
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => self::redirectUri(),
        ], $state);

        return $this->test([], $state);
    }

    public function test(array $cred, array &$state): string
    {
        $data = $this->get($state, '/user/companies');
        $companies = [];
        foreach ($data['data']['companies'] ?? [] as $c) {
            $companies[] = ['id' => (int) $c['id'], 'name' => (string) ($c['name'] ?? 'Azienda '.$c['id'])];
        }
        if ($companies === []) {
            throw new ProviderError('Nessuna azienda disponibile su questo account Fatture in Cloud.', auth: true);
        }
        $state['companies'] = $companies;
        $chosen = null;
        foreach ($companies as $c) {
            if ($c['id'] === (int) ($state['companyId'] ?? 0)) {
                $chosen = $c;
            }
        }
        $chosen ??= $companies[0];
        $state['companyId'] = $chosen['id'];

        return $chosen['name'];
    }

    public function list(array $cred, array &$state, \DateTimeImmutable $since): array
    {
        $cid = (int) ($state['companyId'] ?? 0);
        $out = [];
        // 1) spese registrate: si tengono solo le fatture elettroniche
        for ($page = 1; $page <= self::MAX_PAGES; $page++) {
            $data = $this->get($state, "/c/{$cid}/received_documents", [
                'type' => 'expense', 'fieldset' => 'basic', 'sort' => '-date', 'page' => $page, 'per_page' => self::PER_PAGE,
                'q' => "date >= '".$since->format('Y-m-d')."'",
            ]);
            foreach ($data['data'] ?? [] as $d) {
                if (($d['e_invoice'] ?? false) !== true) {
                    continue;
                }
                $out[] = ['id' => 'exp:'.$d['id'], 'name' => 'fic-'.$d['id'].'.xml', 'supplier' => (string) ($d['entity']['name'] ?? '')];
            }
            if ($page >= (int) ($data['last_page'] ?? 1)) {
                break;
            }
        }
        // 2) documenti da registrare arrivati dallo SDI
        for ($page = 1; $page <= self::MAX_PAGES; $page++) {
            $data = $this->get($state, "/c/{$cid}/received_documents/pending", [
                'type' => 'agyo', 'fieldset' => 'basic', 'page' => $page, 'per_page' => self::PER_PAGE,
            ]);
            foreach ($data['data'] ?? [] as $d) {
                $date = (string) ($d['date'] ?? $d['emssion_date'] ?? '');
                if ($date !== '' && $date < $since->format('Y-m-d')) {
                    continue;
                }
                $out[] = ['id' => 'pend:'.$d['id'], 'name' => (string) ($d['filename'] ?? '') ?: 'fic-'.$d['id'].'.xml', 'supplier' => (string) ($d['supplier_name'] ?? '')];
            }
            if ($page >= (int) ($data['last_page'] ?? 1)) {
                break;
            }
        }

        return $out;
    }

    public function download(array $cred, array &$state, array $item): array
    {
        $cid = (int) ($state['companyId'] ?? 0);
        [$kind, $id] = explode(':', $item['id'], 2);
        $path = $kind === 'pend' ? "/c/{$cid}/received_documents/pending/{$id}" : "/c/{$cid}/received_documents/{$id}";
        $data = $this->get($state, $path, ['fieldset' => 'detailed']);
        $url = (string) ($data['data']['attachment_url'] ?? '');
        if ($url === '' || ! str_starts_with($url, 'https://')) {
            throw new ProviderError('Documento senza file allegato su Fatture in Cloud.');
        }
        try {
            $res = Http::timeout(60)->get($url);
        } catch (ConnectionException) {
            throw new ProviderError('Fatture in Cloud non risponde in questo momento.', retry: true);
        }
        if (! $res->successful() || $res->body() === '') {
            throw new ProviderError('File della fattura non scaricabile da Fatture in Cloud.', retry: $res->serverError());
        }
        $name = (string) ($data['data']['filename'] ?? '') ?: $item['name'];
        if (preg_match('/filename="?([^";]+)"?/i', (string) $res->header('Content-Disposition'), $m)) {
            $name = $m[1];
        }

        return ['name' => $name, 'content' => $res->body()];
    }

    private function get(array &$state, string $path, array $query = []): array
    {
        $token = $this->token($state);
        try {
            $res = Http::timeout(60)->acceptJson()->withToken($token)->get(self::BASE.$path, $query);
        } catch (ConnectionException) {
            throw new ProviderError('Fatture in Cloud non risponde in questo momento.', retry: true);
        }
        if ($res->status() === 401) {
            unset($state['accessToken']);
            throw new ProviderError('Autorizzazione di Fatture in Cloud scaduta o revocata: ricollega l’account.', auth: true);
        }
        if ($res->status() === 403) {
            throw new ProviderError('Fatture in Cloud non consente di leggere i documenti ricevuti con questo account.', auth: true);
        }
        if ($res->status() === 429) {
            throw new ProviderError('Fatture in Cloud limita le richieste: riprovo tra poco.', retry: true);
        }
        $data = $res->json();
        if (! $res->successful() || ! is_array($data)) {
            throw new ProviderError('Errore Fatture in Cloud (HTTP '.$res->status().').', retry: $res->serverError());
        }

        return $data;
    }

    private function token(array &$state): string
    {
        if (($state['accessToken'] ?? '') !== '' && (int) ($state['accessExpires'] ?? 0) > time() + 120) {
            return $state['accessToken'];
        }
        if (($state['refreshToken'] ?? '') === '') {
            throw new ProviderError('Collegamento a Fatture in Cloud da rifare.', auth: true);
        }
        $this->tokenRequest(['grant_type' => 'refresh_token', 'refresh_token' => $state['refreshToken']], $state);

        return $state['accessToken'];
    }

    private function tokenRequest(array $params, array &$state): void
    {
        try {
            $res = Http::timeout(30)->acceptJson()->asJson()->post(self::BASE.'/oauth/token', $params + [
                'client_id' => config('foodcost.einvoice.fic_client_id'),
                'client_secret' => config('foodcost.einvoice.fic_client_secret'),
            ]);
        } catch (ConnectionException) {
            throw new ProviderError('Fatture in Cloud non risponde in questo momento.', retry: true);
        }
        $data = $res->json();
        if (! $res->successful() || ! is_array($data) || empty($data['access_token'])) {
            if ($res->serverError()) {
                throw new ProviderError('Fatture in Cloud non risponde in questo momento.', retry: true);
            }
            unset($state['accessToken'], $state['refreshToken']);
            throw new ProviderError('Autorizzazione di Fatture in Cloud non valida: ricollega l’account.', auth: true);
        }
        $state['accessToken'] = (string) $data['access_token'];
        $state['accessExpires'] = time() + max(300, (int) ($data['expires_in'] ?? 86400));
        if (! empty($data['refresh_token'])) {
            $state['refreshToken'] = (string) $data['refresh_token'];
        }
    }
}
