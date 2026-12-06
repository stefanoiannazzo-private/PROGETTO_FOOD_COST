<?php

declare(strict_types=1);

namespace App\Services\EInvoices;

use App\Services\Audit;
use App\Services\Invoices\Ingest;
use App\Services\Jobs;
use App\Services\Licensing;
use App\Support\Clock;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * NUOVO (D47) — collegamenti ai provider di fatturazione elettronica e lettura periodica delle fatture ricevute.
 *
 * - Credenziali e stato (token) sono cifrati con la chiave dell'app e non tornano mai al browser.
 * - Il cron dell'hosting accoda una lettura per collegamento al massimo una volta l'ora (job «einvoice.sync»).
 * - Ogni documento letto è ricordato in einvoice_seen: non viene riscaricato; i doppioni per fornitore + numero + data
 *   sono comunque saltati da Ingest (per esempio la stessa fattura caricata a mano).
 * - Nulla viene modificato sul provider (niente stato «scaricata»: il commercialista continua a vedere tutto come prima).
 */
final class Connections
{
    public const PROVIDERS = [
        'namirial' => ['label' => 'Namirial', 'fields' => ['customerCode', 'password', 'officeCode']],
        'aruba' => ['label' => 'Aruba', 'fields' => ['username', 'password', 'vat']],
        'fic' => ['label' => 'Fatture in Cloud', 'fields' => []],
    ];

    /** Documenti scaricati al massimo in una lettura (il resto al giro successivo, accodato subito). */
    public const MAX_PER_RUN = 40;

    /** Giorni riletti a ogni giro prima dell'ultima lettura riuscita (fatture arrivate in ritardo allo SDI). */
    private const OVERLAP_DAYS = 3;

    public static function driver(string $provider): Provider
    {
        return match ($provider) {
            'namirial' => new Namirial,
            'aruba' => new Aruba,
            'fic' => new FattureInCloud,
        };
    }

    public static function encrypt(array $data): string
    {
        return Crypt::encryptString(json_encode($data, JSON_UNESCAPED_UNICODE));
    }

    public static function decrypt(?string $data): array
    {
        if ($data === null || $data === '') {
            return [];
        }
        try {
            return json_decode(Crypt::decryptString($data), true) ?: [];
        } catch (\Throwable) {
            return []; // chiave dell'app cambiata: il collegamento va rifatto
        }
    }

    /** Vista per l'interfaccia: mai credenziali o token. */
    public static function view(?object $c, string $provider): array
    {
        $state = $c ? self::decrypt($c->state) : [];
        $cred = $c ? self::decrypt($c->credentials) : [];

        return [
            'provider' => $provider,
            'label' => self::PROVIDERS[$provider]['label'],
            'connected' => $c !== null && $c->status !== 'pending',
            'status' => $c->status ?? 'none',
            'account' => $c->label ?? null,
            'syncFrom' => $c->sync_from ?? null,
            'lastSyncAt' => ($c->last_sync_at ?? null) ? Clock::iso($c->last_sync_at) : null,
            'lastOkAt' => ($c->last_ok_at ?? null) ? Clock::iso($c->last_ok_at) : null,
            'lastError' => $c->last_error ?? null,
            'lastCount' => (int) ($c->last_count ?? 0),
            'totalCount' => (int) ($c->total_count ?? 0),
            // dati non segreti, per precompilare il modulo di modifica
            'hints' => array_filter([
                'customerCode' => $cred['customerCode'] ?? null,
                'officeCode' => $cred['officeCode'] ?? null,
                'username' => $cred['username'] ?? null,
                'vat' => $cred['vat'] ?? null,
            ]),
            'companies' => $provider === 'fic' ? ($state['companies'] ?? []) : [],
            'companyId' => $provider === 'fic' ? ($state['companyId'] ?? null) : null,
            'available' => $provider !== 'fic' || FattureInCloud::configured(),
        ];
    }

    /** Accoda le letture dovute (chiamato dal cron dell'hosting). */
    public static function enqueueDue(): int
    {
        $every = max(15, (int) config('foodcost.einvoice.sync_minutes'));
        $n = 0;
        $rows = DB::table('einvoice_connections')->whereIn('status', ['active', 'error'])->get(['id', 'company_id', 'status', 'last_sync_at']);
        foreach ($rows as $c) {
            // dopo un errore di credenziali si riprova di rado (ogni 6 ore) per non bloccare l'account del cliente
            $wait = $c->status === 'error' ? 360 : $every;
            if ($c->last_sync_at && $c->last_sync_at > Clock::plusSeconds(-$wait * 60 + 60)) {
                continue;
            }
            if (! Licensing::has($c->company_id, 'food_cost')) {
                continue;
            }
            $slot = intdiv(time(), $wait * 60);
            if (Jobs::enqueue('einvoice.sync', ['connectionId' => $c->id], "einvoice:{$c->id}:{$slot}")) {
                $n++;
            }
        }

        return $n;
    }

    /**
     * Legge le fatture nuove di un collegamento.
     *
     * @return array{created: int, duplicates: int, skipped: int, more: bool, error: ?string}
     */
    public static function sync(string $connectionId): array
    {
        $c = DB::table('einvoice_connections')->where('id', $connectionId)->first();
        $result = ['created' => 0, 'duplicates' => 0, 'skipped' => 0, 'more' => false, 'error' => null, 'auto' => null];
        $newIds = [];
        if (! $c || $c->status === 'pending' || $c->status === 'paused') {
            return $result;
        }
        $cred = self::decrypt($c->credentials);
        $state = self::decrypt($c->state);
        $driver = self::driver($c->provider);
        $since = new \DateTimeImmutable((string) $c->sync_from);
        if ($c->last_ok_at) {
            $since = max($since, (new \DateTimeImmutable((string) $c->last_ok_at))->modify('-'.self::OVERLAP_DAYS.' days')->setTime(0, 0));
        }
        $update = ['last_sync_at' => Clock::now(), 'updated_at' => Clock::now()];
        $first = null;
        try {
            $items = $driver->list($cred, $state, $since);
            $seen = DB::table('einvoice_seen')->where('connection_id', $c->id)
                ->whereIn('external_id', array_map(fn ($i) => $i['id'], $items) ?: ['-'])->pluck('external_id')->flip();
            $todo = array_values(array_filter($items, fn ($i) => ! isset($seen[$i['id']])));
            $result['more'] = count($todo) > self::MAX_PER_RUN;
            foreach (array_slice($todo, 0, self::MAX_PER_RUN) as $item) {
                $note = null;
                $invoiceId = null;
                try {
                    $file = $driver->download($cred, $state, $item);
                    $r = Ingest::file($c->company_id, $c->created_by, $file['name'], $file['content'], $c->provider);
                    $invoiceId = $r['created'][0] ?? ($r['duplicates'][0]['id'] ?? null);
                    $result['created'] += count($r['created']);
                    array_push($newIds, ...$r['created']);
                    $result['duplicates'] += count($r['duplicates']);
                    if ($r['created'] === [] && $r['duplicates'] === []) {
                        $note = mb_substr($r['errors'][0]['message'] ?? 'Nessuna fattura nel file.', 0, 250);
                        $result['skipped']++;
                    }
                    $first ??= $r['created'][0] ?? null;
                } catch (ProviderError $e) {
                    if ($e->auth || $e->retry) {
                        throw $e; // problema dell'account o temporaneo: si interrompe il giro
                    }
                    $note = mb_substr($e->getMessage(), 0, 250);
                    $result['skipped']++;
                }
                DB::table('einvoice_seen')->insertOrIgnore([
                    'connection_id' => $c->id, 'external_id' => mb_substr($item['id'], 0, 191), 'invoice_id' => $invoiceId,
                    'note' => $note, 'created_at' => Clock::now(),
                ]);
            }
            $update += ['status' => 'active', 'last_error' => null, 'last_count' => $result['created'],
                'total_count' => DB::raw('total_count + '.$result['created'])];
            if (! $result['more']) {
                $update['last_ok_at'] = Clock::now();
            }
        } catch (ProviderError $e) {
            $result['error'] = $e->getMessage();
            $update += ['last_error' => mb_substr($e->getMessage(), 0, 500), 'last_count' => $result['created'],
                'total_count' => DB::raw('total_count + '.$result['created'])];
            if ($e->auth) {
                $update['status'] = 'error';
            }
        } catch (\Throwable $e) {
            Log::error('einvoice sync', ['connection' => $c->id, 'err' => $e->getMessage()]);
            $result['error'] = 'Lettura non riuscita: riprovo al prossimo giro.';
            $update += ['last_error' => $result['error']];
        }
        $update['state'] = self::encrypt($state);
        // NUOVO (D48): le fatture arrivate dal provider vengono importate subito, senza conferme
        if ($newIds) {
            try {
                $result['auto'] = \App\Http\Controllers\Api\SupplierInvoiceController::autoImport($c->company_id, $c->created_by, $newIds);
            } catch (\Throwable $e) {
                Log::error('einvoice auto import', ['connection' => $c->id, 'err' => $e->getMessage()]);
            }
        }
        DB::table('einvoice_connections')->where('id', $c->id)->update($update);
        if ($result['created'] > 0) {
            Audit::log($c->company_id, $c->created_by, 'supplier_invoice', $first, 'received', ['provider' => $c->provider, 'count' => $result['created']]);
        }
        if ($result['more']) {
            Jobs::enqueue('einvoice.sync', ['connectionId' => $c->id], "einvoice:{$c->id}:more:".microtime(true));
        }

        return $result;
    }
}
