<?php

declare(strict_types=1);

namespace App\Services\EInvoices;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * NUOVO (D47) — Aruba Fatturazione Elettronica, API REST v2 (solo account Premium, o Base delegati a un Premium).
 * Accesso: POST /auth/signin (utente e password del cliente) → token di 30 minuti, rinnovabile con il refresh token.
 * Elenco: /services/invoice/in/findByUsername; file: /services/invoice/in/getByFilename (base64, anche .p7m).
 * Aruba consente UN accesso al minuto per indirizzo IP: il token resta nello stato cifrato del collegamento e gli
 * accessi di tutti i locali passano da un unico semaforo (al massimo uno ogni 61 secondi).
 */
final class Aruba implements Provider
{
    private const PAGE_SIZE = 100;

    private const MAX_PAGES = 10;

    public static function authUrl(): string
    {
        return config('foodcost.einvoice.aruba_demo') ? 'https://demoauth.fatturazioneelettronica.aruba.it' : 'https://auth.fatturazioneelettronica.aruba.it';
    }

    public static function wsUrl(): string
    {
        return config('foodcost.einvoice.aruba_demo') ? 'https://demows.fatturazioneelettronica.aruba.it' : 'https://ws.fatturazioneelettronica.aruba.it';
    }

    public function test(array $cred, array &$state): string
    {
        $this->list($cred, $state, new \DateTimeImmutable('-2 days'), 1);

        return 'Utente '.$cred['username'];
    }

    public function list(array $cred, array &$state, \DateTimeImmutable $since, int $maxPages = self::MAX_PAGES): array
    {
        $out = [];
        for ($page = 1; $page <= $maxPages; $page++) {
            $q = [
                'username' => $cred['username'],
                'page' => $page,
                'size' => self::PAGE_SIZE,
                'startDate' => $since->setTime(0, 0)->format('Y-m-d\TH:i:s.vP'),
                'endDate' => (new \DateTimeImmutable)->format('Y-m-d\TH:i:s.vP'),
            ];
            // filtro sul destinatario (obbligatorio per i Premium con più aziende); se Aruba lo rifiuta per le
            // deleghe (account con una sola azienda o Base delegato) si riprova senza e lo si ricorda
            $withVat = ($cred['vat'] ?? '') !== '' && empty($state['noReceiverFilter']);
            if ($withVat) {
                $q['countryReceiver'] = 'IT';
                $q['vatcodeReceiver'] = $cred['vat'];
            }
            try {
                $data = $this->get($cred, $state, '/services/invoice/in/findByUsername', $q);
            } catch (ProviderError $e) {
                if (! $withVat || ! preg_match('/deleg/i', $e->getMessage())) {
                    throw $e;
                }
                unset($q['countryReceiver'], $q['vatcodeReceiver']);
                try {
                    $data = $this->get($cred, $state, '/services/invoice/in/findByUsername', $q);
                } catch (ProviderError $e2) {
                    if (preg_match('/deleg/i', $e2->getMessage())) {
                        throw new ProviderError('Aruba: questo utente non ha le API attive per la partita IVA indicata. Le API sono per gli account Premium, o per gli account Base con delega a un Premium: controlla piano e deleghe nel pannello Aruba (o chiedi all’assistenza Aruba di attivarle).', auth: true);
                    }
                    throw $e2;
                }
                $state['noReceiverFilter'] = true;
            }
            foreach ($data['content'] ?? [] as $c) {
                $name = (string) ($c['filename'] ?? '');
                if ($name === '') {
                    continue;
                }
                $out[] = ['id' => $name, 'name' => $name, 'supplier' => (string) ($c['sender']['description'] ?? '')];
            }
            if (($data['last'] ?? true) || $page >= (int) ($data['totalPages'] ?? 1)) {
                break;
            }
        }

        return $out;
    }

    public function download(array $cred, array &$state, array $item): array
    {
        $data = $this->get($cred, $state, '/services/invoice/in/getByFilename', ['filename' => $item['id'], 'includeFile' => 'true']);
        $bytes = base64_decode((string) ($data['file'] ?? ''), true);
        if ($bytes === false || $bytes === '') {
            throw new ProviderError('Aruba non ha restituito il file della fattura '.$item['name'].'.');
        }

        return ['name' => $item['name'], 'content' => $bytes];
    }

    private function get(array $cred, array &$state, string $path, array $query): array
    {
        $token = $this->token($cred, $state);
        try {
            $res = Http::timeout(60)->acceptJson()->withToken($token)->get(self::wsUrl().$path, $query);
        } catch (ConnectionException) {
            throw new ProviderError('Aruba non risponde in questo momento.', retry: true);
        }
        if ($res->status() === 401) {
            unset($state['accessToken'], $state['accessExpires']); // al prossimo giro si rinnova

            throw new ProviderError('Aruba ha rifiutato l’accesso: riprovo al prossimo giro.', retry: true);
        }
        if ($res->status() === 429) {
            throw new ProviderError('Aruba limita le richieste: riprovo tra poco.', retry: true);
        }
        if ($res->status() === 403) {
            throw new ProviderError('Il tuo account Aruba non può usare le API (serve il piano Premium o la delega a un Premium).', auth: true);
        }
        $data = $res->json();
        if (! $res->successful() || ! is_array($data)) {
            throw new ProviderError('Errore Aruba (HTTP '.$res->status().').', retry: $res->serverError());
        }
        $code = (string) ($data['errorCode'] ?? '');
        if ($code !== '' && $code !== '0000') {
            throw new ProviderError('Errore Aruba: '.mb_substr((string) ($data['errorDescription'] ?? $code), 0, 200));
        }

        return $data;
    }

    private function token(array $cred, array &$state): string
    {
        $now = time();
        if (($state['accessToken'] ?? '') !== '' && (int) ($state['accessExpires'] ?? 0) > $now + 60) {
            return $state['accessToken'];
        }
        if (! Cache::add('einvoice:aruba:signin', 1, 61)) {
            throw new ProviderError('Aruba consente un accesso al minuto: riprovo tra poco.', retry: true);
        }
        $refresh = ($state['refreshToken'] ?? '') !== '' && (int) ($state['refreshExpires'] ?? 0) > $now + 30;
        $form = $refresh
            ? ['grant_type' => 'refresh_token', 'refresh_token' => $state['refreshToken']]
            : ['grant_type' => 'password', 'username' => $cred['username'], 'password' => $cred['password']];
        try {
            $res = Http::timeout(30)->asForm()->acceptJson()->post(self::authUrl().'/auth/signin', $form);
        } catch (ConnectionException) {
            throw new ProviderError('Aruba non risponde in questo momento.', retry: true);
        }
        $data = $res->json();
        if (! $res->successful() || ! is_array($data) || empty($data['access_token'])) {
            unset($state['refreshToken'], $state['refreshExpires']);
            if ($refresh) {
                throw new ProviderError('Sessione Aruba scaduta: riprovo con utente e password tra un minuto.', retry: true);
            }
            if ($res->status() === 429) {
                throw new ProviderError('Aruba limita gli accessi: riprovo tra poco.', retry: true);
            }
            throw new ProviderError('Utente o password Aruba non validi.', auth: true);
        }
        $state['accessToken'] = (string) $data['access_token'];
        $state['accessExpires'] = $now + max(60, (int) ($data['expires_in'] ?? 1800));
        $state['refreshToken'] = (string) ($data['refresh_token'] ?? '');
        $state['refreshExpires'] = $now + 3600;

        return $state['accessToken'];
    }
}
