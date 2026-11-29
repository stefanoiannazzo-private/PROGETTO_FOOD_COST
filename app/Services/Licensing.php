<?php

declare(strict_types=1);

namespace App\Services;

use App\Auth\AuthContext;
use App\Support\AppError;
use App\Support\Modules;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * NUOVO — stato della licenza di un'azienda e blocco dei servizi.
 *
 * - attiva fino a ends_on (null = senza scadenza); «in scadenza» negli ultimi 15 giorni;
 * - poi **tolleranza** di N giorni (generale in platform_settings, oppure dell'azienda) con tutto funzionante e avviso;
 * - poi **blocco totale**: restano solo accesso, informazioni sulla licenza e assistenza.
 * Il superadmin in «Assisti» non è mai bloccato. Lo stato degli incassi non blocca: conta solo la data.
 */
final class Licensing
{
    public const WARN_DAYS = 15;

    /** parti dell'app sempre raggiungibili anche a licenza scaduta */
    private const ALWAYS = ['auth', 'license', 'support', 'companies'];

    public static function today(): string
    {
        return now('Europe/Rome')->format('Y-m-d');
    }

    public static function graceDays(string $companyId): int
    {
        $own = DB::table('companies')->where('id', $companyId)->value('license_grace_days');
        if ($own !== null) {
            return (int) $own;
        }

        return (int) (DB::table('platform_settings')->where('key', 'license_grace_days')->value('value') ?? 7);
    }

    /** periodo in corso: il più recente già iniziato e non annullato */
    public static function current(string $companyId): ?object
    {
        return DB::table('company_licenses')->where('company_id', $companyId)->whereNull('cancelled_at')
            ->where('starts_on', '<=', self::today())->orderByDesc('starts_on')->orderByDesc('created_at')->first();
    }

    /**
     * @return array{status:string, modules:list<string>, planName:?string, kind:?string, startsOn:?string, endsOn:?string,
     *   graceUntil:?string, daysLeft:?int, nextStartsOn:?string, licenseId:?string}
     *   status: active | expiring | grace | blocked | none
     */
    public static function state(string $companyId): array
    {
        $today = self::today();
        $cur = self::current($companyId);
        $next = DB::table('company_licenses')->where('company_id', $companyId)->whereNull('cancelled_at')->where('starts_on', '>', $today)->orderBy('starts_on')->value('starts_on');
        if (! $cur) {
            return ['status' => 'none', 'modules' => [], 'planName' => null, 'kind' => null, 'startsOn' => null, 'endsOn' => null,
                'graceUntil' => null, 'daysLeft' => null, 'nextStartsOn' => $next, 'licenseId' => null];
        }
        $modules = Modules::normalize(json_decode($cur->modules, true) ?: []);
        $status = 'active';
        $graceUntil = null;
        $daysLeft = null;
        if ($cur->ends_on !== null) {
            $end = new \DateTimeImmutable($cur->ends_on);
            $daysLeft = (int) (new \DateTimeImmutable($today))->diff($end)->format('%r%a');
            $graceUntil = $end->modify('+'.self::graceDays($companyId).' days')->format('Y-m-d');
            if ($today > $graceUntil) {
                $status = 'blocked';
            } elseif ($today > $cur->ends_on) {
                $status = 'grace';
            } elseif ($daysLeft <= self::WARN_DAYS && ! $next) {
                $status = 'expiring';
            }
        }

        return ['status' => $status, 'modules' => $modules, 'planName' => $cur->plan_name, 'kind' => $cur->kind,
            'startsOn' => $cur->starts_on, 'endsOn' => $cur->ends_on, 'graceUntil' => $graceUntil, 'daysLeft' => $daysLeft, 'nextStartsOn' => $next, 'licenseId' => $cur->id];
    }

    public static function has(string $companyId, string $module): bool
    {
        $s = self::state($companyId);

        return $s['status'] !== 'blocked' && $s['status'] !== 'none' && in_array($module, $s['modules'], true);
    }

    /** Chiamato per ogni richiesta che riguarda un'azienda (Controller::requireCompany). */
    public static function enforce(AuthContext $auth, Request $req): void
    {
        if ($auth->assist) {
            return; // il superadmin che assiste vede sempre tutto
        }
        $path = '/'.ltrim($req->path(), '/');
        $seg = explode('/', trim(preg_replace('#^/?api/#', '', $path) ?? '', '/'))[0] ?? '';
        $state = self::state($auth->companyId());
        if (in_array($state['status'], ['blocked', 'none'], true) && ! in_array($seg, self::ALWAYS, true)) {
            throw new AppError(402, 'license_expired', $state['status'] === 'none'
                ? 'Questa azienda non ha una licenza attiva. Contatta Ricetta Quadra per attivarla.'
                : 'La licenza di questa azienda è scaduta. Contatta Ricetta Quadra per rinnovarla.');
        }
        $module = Modules::forApiPath($path);
        if (is_string($module) && ! in_array($module, $state['modules'], true)) {
            throw new AppError(403, 'module_not_included', 'Il servizio «'.Modules::ALL[$module]['label'].'» non è incluso nella licenza. Contatta Ricetta Quadra per aggiungerlo.');
        }
    }

    /**
     * Assegna un modello di licenza a un'azienda (nuovo periodo). Servizi copiati dal modello (o quelli indicati),
     * prezzo del modello salvo prezzo concordato. Stato incasso: DA PAGARE per le licenze a pagamento.
     */
    public static function assign(string $companyId, string $planId, ?string $startsOn = null, array $opts = []): string
    {
        $plan = DB::table('license_plans')->where('id', $planId)->first();
        if (! $plan) {
            throw AppError::notFound('Modello di licenza');
        }
        $startsOn ??= self::today();
        $modules = Modules::normalize($opts['modules'] ?? (json_decode($plan->modules, true) ?: []));
        $price = $opts['price'] ?? $plan->price;
        $id = (string) \Illuminate\Support\Str::uuid();
        $now = \App\Support\Clock::now();
        // una licenza senza scadenza (es. Fondatori) si chiude il giorno prima della nuova
        DB::table('company_licenses')->where('company_id', $companyId)->whereNull('cancelled_at')->whereNull('ends_on')->where('starts_on', '<', $startsOn)
            ->update(['ends_on' => (new \DateTimeImmutable($startsOn))->modify('-1 day')->format('Y-m-d'), 'updated_at' => $now]);
        DB::table('company_licenses')->insert([
            'id' => $id, 'company_id' => $companyId, 'plan_id' => $plan->id, 'plan_name' => $plan->name, 'kind' => $plan->kind,
            'modules' => json_encode($modules), 'starts_on' => $startsOn,
            'ends_on' => array_key_exists('endsOn', $opts) ? $opts['endsOn'] : self::endFor($startsOn, $plan->duration_months, $plan->duration_days),
            'price' => $price, 'vat_percent' => $plan->vat_percent,
            'payment_status' => $plan->kind === 'paid' && (float) $price > 0 ? 'da_pagare' : null,
            'previous_id' => $opts['previousId'] ?? null, 'created_by' => $opts['userId'] ?? null, 'created_at' => $now, 'updated_at' => $now,
        ]);

        return $id;
    }

    public static function trialPlanId(): ?string
    {
        return DB::table('license_plans')->where('kind', 'trial')->where('is_active', 1)->orderBy('sort')->value('id');
    }

    /** Fine di un periodo che inizia il giorno indicato. */
    public static function endFor(string $startsOn, ?int $months, ?int $days): ?string
    {
        $d = new \DateTimeImmutable($startsOn);
        if ($days) {
            return $d->modify('+'.($days - 1).' days')->format('Y-m-d');
        }
        if ($months) {
            return $d->modify('+'.$months.' months')->modify('-1 day')->format('Y-m-d');
        }

        return null;
    }
}
