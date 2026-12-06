<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Audit;
use App\Services\EInvoices\Connections;
use App\Services\EInvoices\FattureInCloud;
use App\Services\EInvoices\ProviderError;
use App\Services\Jobs;
use App\Support\AppError;
use App\Support\Clock;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * NUOVO (D47) — collegamenti ai provider di fatturazione elettronica (Importazioni → «Ricezione automatica»).
 * Solo l'amministratore del locale collega o scollega (le credenziali sono dell'azienda); chi gestisce le
 * importazioni vede lo stato e può chiedere una lettura immediata.
 */
final class EInvoiceController extends Controller
{
    private const PERMS = ['imports.manage', 'ingredients.manage', 'costs.read'];

    public function index(Request $req): array
    {
        $ctx = $this->requireCompany($req, ...self::PERMS);
        $rows = DB::table('einvoice_connections')->where('company_id', $ctx->companyId())->get()->keyBy('provider');

        return [
            'data' => array_map(fn ($p) => Connections::view($rows[$p] ?? null, $p), array_keys(Connections::PROVIDERS)),
            'canManage' => $ctx->role === 'admin',
        ];
    }

    /** Namirial e Aruba: salva le credenziali dopo averle provate. Password vuota = resta quella salvata. */
    public function save(Request $req, string $provider): array
    {
        $ctx = $this->admin($req);
        if (! in_array($provider, ['namirial', 'aruba'], true)) {
            throw AppError::notFound();
        }
        $cid = $ctx->companyId();
        $existing = DB::table('einvoice_connections')->where('company_id', $cid)->where('provider', $provider)->first();
        $old = $existing ? Connections::decrypt($existing->credentials) : [];
        $in = fn (string $k, int $max = 120) => mb_substr(trim((string) $req->input($k, '')), 0, $max);
        if ($provider === 'namirial') {
            $cred = ['customerCode' => $in('customerCode'), 'password' => $in('password', 500) ?: ($old['password'] ?? ''), 'officeCode' => strtoupper($in('officeCode', 7))];
            if ($cred['customerCode'] === '' || $cred['password'] === '' || ! preg_match('/^[A-Z0-9]{6,7}$/', $cred['officeCode'])) {
                throw AppError::badRequest('invalid_credentials', 'Inserisci codice cliente, password dei servizi e codice ufficio (6–7 caratteri).');
            }
        } else {
            $vat = preg_replace('/^IT/i', '', preg_replace('/\s+/', '', $in('vat', 20)));
            $cred = ['username' => $in('username'), 'password' => $in('password', 500) ?: ($old['password'] ?? ''), 'vat' => $vat];
            if ($cred['username'] === '' || $cred['password'] === '' || ! preg_match('/^\d{11}$/', $vat)) {
                throw AppError::badRequest('invalid_credentials', 'Inserisci utente e password Aruba e la partita IVA del locale (11 cifre).');
            }
        }
        $syncFrom = $this->syncFrom($req, $existing->sync_from ?? null);
        // si riparte da zero se cambia l'account
        $sameAccount = $existing && ($old['customerCode'] ?? $old['username'] ?? null) === ($cred['customerCode'] ?? $cred['username']);
        $state = $sameAccount ? Connections::decrypt($existing->state) : [];
        try {
            $label = Connections::driver($provider)->test($cred, $state);
        } catch (ProviderError $e) {
            throw AppError::badRequest('connection_failed', $e->getMessage());
        }
        $id = $this->store($ctx, $existing, $provider, [
            'status' => 'active', 'credentials' => Connections::encrypt($cred), 'state' => Connections::encrypt($state),
            'label' => mb_substr($label, 0, 160), 'sync_from' => $syncFrom, 'last_error' => null,
        ] + ($existing && $syncFrom < $existing->sync_from ? ['last_ok_at' => null] : []), ! $sameAccount);
        // la prima lettura parte dall'interfaccia subito dopo (altrimenti la fa il cron entro un'ora)

        return ['connection' => Connections::view(DB::table('einvoice_connections')->where('id', $id)->first(), $provider)];
    }

    /** Fatture in Cloud: indirizzo di autorizzazione (OAuth2). */
    public function ficAuthorize(Request $req): array
    {
        $ctx = $this->admin($req);
        if (! FattureInCloud::configured()) {
            throw AppError::badRequest('not_configured', 'Il collegamento a Fatture in Cloud non è ancora attivo su Ricetta Quadra.');
        }
        $cid = $ctx->companyId();
        $existing = DB::table('einvoice_connections')->where('company_id', $cid)->where('provider', 'fic')->first();
        $state = $existing ? Connections::decrypt($existing->state) : [];
        $nonce = Str::random(40);
        $state['oauth'] = ['hash' => hash('sha256', $nonce), 'exp' => time() + 900, 'user' => $ctx->userId(), 'syncFrom' => $this->syncFrom($req, $existing->sync_from ?? null)];
        $id = $this->store($ctx, $existing, 'fic', ['state' => Connections::encrypt($state)] + ($existing ? [] : ['status' => 'pending', 'sync_from' => $state['oauth']['syncFrom']]), false);

        return ['url' => FattureInCloud::authorizeUrl($id.'.'.$nonce)];
    }

    /** Ritorno da Fatture in Cloud dopo l'autorizzazione (rotta pubblica: il legame è il parametro state). */
    public function ficCallback(Request $req): RedirectResponse
    {
        $back = fn (string $q) => redirect(config('foodcost.app_url').'/importazioni?collegamento=fic&esito='.$q);
        [$id, $nonce] = array_pad(explode('.', (string) $req->query('state', ''), 2), 2, '');
        $c = Str::isUuid($id) ? DB::table('einvoice_connections')->where('id', $id)->where('provider', 'fic')->first() : null;
        $state = $c ? Connections::decrypt($c->state) : [];
        $oauth = $state['oauth'] ?? null;
        if (! $c || ! $oauth || $nonce === '' || ! hash_equals($oauth['hash'], hash('sha256', $nonce)) || $oauth['exp'] < time()) {
            return $back('scaduto');
        }
        unset($state['oauth']);
        $code = (string) $req->query('code', '');
        if ($code === '' || $req->query('error')) {
            DB::table('einvoice_connections')->where('id', $id)->update(['state' => Connections::encrypt($state), 'updated_at' => Clock::now()]);

            return $back('annullato');
        }
        $wasActive = $c->status !== 'pending';
        $prevCompany = $state['companyId'] ?? null;
        try {
            $label = (new FattureInCloud)->exchange($code, $state);
        } catch (ProviderError $e) {
            DB::table('einvoice_connections')->where('id', $id)->update(['state' => Connections::encrypt($state), 'last_error' => mb_substr($e->getMessage(), 0, 500), 'updated_at' => Clock::now()]);

            return $back('errore');
        }
        if ($wasActive && $prevCompany !== null && $prevCompany !== ($state['companyId'] ?? null)) {
            DB::table('einvoice_seen')->where('connection_id', $id)->delete();
        }
        DB::table('einvoice_connections')->where('id', $id)->update([
            'status' => 'active', 'state' => Connections::encrypt($state), 'label' => mb_substr($label, 0, 160),
            'sync_from' => $oauth['syncFrom'], 'last_error' => null, 'created_by' => $oauth['user'], 'updated_at' => Clock::now(),
        ]);
        Audit::log($c->company_id, $oauth['user'], 'einvoice_connection', $id, 'connected', ['provider' => 'fic']);
        // la prima lettura parte dall'interfaccia subito dopo (altrimenti la fa il cron entro un'ora)

        return $back('ok');
    }

    /** Fatture in Cloud con più aziende sullo stesso account: sceglie quella da leggere. */
    public function ficCompany(Request $req): array
    {
        $ctx = $this->admin($req);
        $c = $this->find($ctx->companyId(), 'fic');
        $state = Connections::decrypt($c->state);
        $pick = (int) $req->input('companyId');
        $match = array_values(array_filter($state['companies'] ?? [], fn ($x) => $x['id'] === $pick));
        if ($match === []) {
            throw AppError::badRequest('invalid_company', 'Azienda non trovata su questo account.');
        }
        if (($state['companyId'] ?? null) !== $pick) {
            DB::table('einvoice_seen')->where('connection_id', $c->id)->delete();
        }
        $state['companyId'] = $pick;
        DB::table('einvoice_connections')->where('id', $c->id)->update(['state' => Connections::encrypt($state), 'label' => mb_substr($match[0]['name'], 0, 160), 'last_ok_at' => null, 'updated_at' => Clock::now()]);
        Jobs::enqueue('einvoice.sync', ['connectionId' => $c->id], "einvoice:{$c->id}:first:".time());

        return ['connection' => Connections::view(DB::table('einvoice_connections')->where('id', $c->id)->first(), 'fic')];
    }

    /** Lettura immediata («Leggi ora»), al massimo una al minuto per collegamento. */
    public function sync(Request $req, string $provider): array
    {
        $ctx = $this->requireCompany($req, ...self::PERMS);
        $c = $this->find($ctx->companyId(), $provider);
        if ($c->status === 'pending') {
            throw AppError::badRequest('not_connected', 'Collegamento non completato.');
        }
        if ($c->last_sync_at && $c->last_sync_at > Clock::plusSeconds(-60)) {
            throw AppError::badRequest('too_soon', 'Lettura appena fatta: riprova tra un minuto.');
        }
        @set_time_limit(180);
        $result = Connections::sync($c->id);

        return ['result' => $result, 'connection' => Connections::view(DB::table('einvoice_connections')->where('id', $c->id)->first(), $provider)];
    }

    /** Scollega: le fatture già arrivate restano; le credenziali vengono cancellate. */
    public function destroy(Request $req, string $provider): array
    {
        $ctx = $this->admin($req);
        $c = $this->find($ctx->companyId(), $provider);
        DB::table('einvoice_seen')->where('connection_id', $c->id)->delete();
        DB::table('einvoice_connections')->where('id', $c->id)->delete();
        Audit::log($ctx->companyId(), $ctx->userId(), 'einvoice_connection', $c->id, 'disconnected', ['provider' => $provider]);

        return ['ok' => true];
    }

    private function admin(Request $req): \App\Auth\AuthContext
    {
        $ctx = $this->requireCompany($req, ...self::PERMS);
        if ($ctx->role !== 'admin') {
            throw AppError::forbidden();
        }

        return $ctx;
    }

    private function find(string $cid, string $provider): object
    {
        $c = isset(Connections::PROVIDERS[$provider])
            ? DB::table('einvoice_connections')->where('company_id', $cid)->where('provider', $provider)->first() : null;
        if (! $c) {
            throw AppError::notFound();
        }

        return $c;
    }

    /** Prima data da leggere: quella scelta (al massimo un anno indietro), altrimenti 30 giorni fa. */
    private function syncFrom(Request $req, ?string $current): string
    {
        $v = (string) $req->input('syncFrom', '');
        $min = (new \DateTimeImmutable('-1 year'))->format('Y-m-d');
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && checkdate((int) substr($v, 5, 2), (int) substr($v, 8, 2), (int) substr($v, 0, 4))) {
            return max($min, min($v, date('Y-m-d')));
        }

        return $current ?? (new \DateTimeImmutable('-30 days'))->format('Y-m-d');
    }

    private function store(\App\Auth\AuthContext $ctx, ?object $existing, string $provider, array $values, bool $reset): string
    {
        if ($existing) {
            if ($reset) {
                DB::table('einvoice_seen')->where('connection_id', $existing->id)->delete();
                $values += ['last_ok_at' => null, 'total_count' => 0];
            }
            DB::table('einvoice_connections')->where('id', $existing->id)->update($values + ['created_by' => $ctx->userId(), 'updated_at' => Clock::now()]);
            $id = $existing->id;
        } else {
            $id = (string) Str::uuid();
            DB::table('einvoice_connections')->insert($values + [
                'id' => $id, 'company_id' => $ctx->companyId(), 'provider' => $provider,
                'sync_from' => (new \DateTimeImmutable('-30 days'))->format('Y-m-d'),
                'created_by' => $ctx->userId(), 'created_at' => Clock::now(),
            ]);
        }
        if (($values['status'] ?? null) === 'active') {
            Audit::log($ctx->companyId(), $ctx->userId(), 'einvoice_connection', $id, 'connected', ['provider' => $provider]);
        }

        return $id;
    }
}
