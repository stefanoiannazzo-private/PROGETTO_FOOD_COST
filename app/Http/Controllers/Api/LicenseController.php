<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Audit;
use App\Services\Licensing;
use App\Services\Mailer;
use App\Support\AppError;
use App\Support\Clock;
use App\Support\Modules;
use App\Support\Validation\S;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * NUOVO — licenze. Superadmin: modelli (durata, servizi, prezzo), licenze delle aziende (assegna, rinnova, cambia),
 * incassi (DA PAGARE / PAGATO / SCADUTO / RINNOVATO, a mano), tolleranza dopo la scadenza.
 * Titolare: vede la sua licenza (GET /api/license).
 */
class LicenseController extends Controller
{
    public const STATUSES = ['da_pagare' => 'Da pagare', 'pagato' => 'Pagato', 'scaduto' => 'Scaduto', 'rinnovato' => 'Rinnovato'];

    /* ----------------------------- titolare ----------------------------- */

    public function mine(Request $req): array
    {
        $auth = $this->requireAuth($req);
        if (! $auth->company) {
            throw new AppError(409, 'no_active_company', 'Seleziona un’azienda per continuare.');
        }
        $cid = $auth->companyId();
        $admin = $auth->role === 'admin' || $auth->assist;

        return [
            'state' => Licensing::state($cid),
            'graceDays' => Licensing::graceDays($cid),
            'modules' => Modules::catalog(),
            'periods' => $admin ? DB::table('company_licenses')->where('company_id', $cid)->whereNull('cancelled_at')->orderByDesc('starts_on')->limit(24)->get()
                ->map(fn ($l) => ['planName' => $l->plan_name, 'kind' => $l->kind, 'startsOn' => $l->starts_on, 'endsOn' => $l->ends_on, 'modules' => json_decode($l->modules, true),
                    'price' => $l->price, 'vatPercent' => $l->vat_percent, 'paymentStatus' => $l->payment_status])->all() : [],
        ];
    }

    /* ------------------------------ modelli ------------------------------ */

    private function planBody(): \App\Support\Validation\Schema
    {
        return S::object([
            'name' => S::reqText('Il nome', 80),
            'description' => S::optText(500),
            'kind' => S::enum(['paid', 'trial', 'founders'])->default('paid'),
            'durationMonths' => S::int(1, 120)->nullable()->optional(),
            'durationDays' => S::int(1, 3650)->nullable()->optional(),
            'price' => S::dec(['min' => 0, 'label' => 'Il prezzo']),
            'vatPercent' => S::dec(['min' => 0, 'max' => 100, 'label' => 'L’IVA'])->default('22'),
            'modules' => S::array(S::string())->min(1, 'Scegli almeno un servizio.'),
            'isPublic' => S::bool()->default(false),
            'isActive' => S::bool()->default(true),
        ]);
    }

    private function planRow(array $b): array
    {
        return [
            'name' => $b['name'], 'description' => $b['description'] ?? null, 'kind' => $b['kind'],
            'duration_months' => $b['durationDays'] ?? null ? null : ($b['durationMonths'] ?? null),
            'duration_days' => $b['durationDays'] ?? null,
            'price' => $b['kind'] === 'paid' ? $b['price'] : 0, 'vat_percent' => $b['vatPercent'],
            'modules' => json_encode(Modules::normalize($b['modules'])), 'is_public' => $b['isPublic'], 'is_active' => $b['isActive'], 'updated_at' => Clock::now(),
        ];
    }

    private static function planOut(object $p, int $companies = 0): array
    {
        return ['id' => $p->id, 'name' => $p->name, 'description' => $p->description, 'kind' => $p->kind, 'durationMonths' => $p->duration_months,
            'durationDays' => $p->duration_days, 'price' => $p->price, 'vatPercent' => $p->vat_percent, 'modules' => json_decode($p->modules, true),
            'isPublic' => (bool) $p->is_public, 'isActive' => (bool) $p->is_active, 'companies' => $companies];
    }

    public function plans(Request $req): array
    {
        $this->requirePlatformAdmin($req);
        $today = Licensing::today();
        $inUse = DB::table('company_licenses')->whereNull('cancelled_at')->where('starts_on', '<=', $today)
            ->where(fn ($q) => $q->whereNull('ends_on')->orWhere('ends_on', '>=', $today))->groupBy('plan_id')->pluck(DB::raw('COUNT(DISTINCT company_id)'), 'plan_id');

        return [
            'data' => DB::table('license_plans')->orderBy('is_active', 'desc')->orderBy('sort')->orderBy('name')->get()->map(fn ($p) => self::planOut($p, (int) ($inUse[$p->id] ?? 0)))->all(),
            'modules' => Modules::catalog(),
            'graceDays' => (int) (DB::table('platform_settings')->where('key', 'license_grace_days')->value('value') ?? 7),
            'statuses' => self::STATUSES,
        ];
    }

    public function storePlan(Request $req): array
    {
        $auth = $this->requirePlatformAdmin($req);
        $b = $this->parseBody($req, $this->planBody());
        $this->checkDuration($b);
        $id = (string) Str::uuid();
        DB::table('license_plans')->insert([...$this->planRow($b), 'id' => $id, 'sort' => (int) DB::table('license_plans')->max('sort') + 1, 'created_at' => Clock::now()]);
        Audit::log(null, $auth->userId(), 'license_plan', $id, 'created', ['name' => $b['name']]);

        return ['id' => $id];
    }

    public function updatePlan(Request $req, string $id): array
    {
        $auth = $this->requirePlatformAdmin($req);
        $id = $this->uuid($id);
        $b = $this->parseBody($req, $this->planBody());
        $this->checkDuration($b);
        if (! DB::table('license_plans')->where('id', $id)->update($this->planRow($b)) && ! DB::table('license_plans')->where('id', $id)->exists()) {
            throw AppError::notFound('Modello di licenza');
        }
        Audit::log(null, $auth->userId(), 'license_plan', $id, 'updated', ['name' => $b['name']]);

        return ['ok' => true];
    }

    private function checkDuration(array $b): void
    {
        if ($b['kind'] !== 'founders' && empty($b['durationMonths']) && empty($b['durationDays'])) {
            throw new AppError(422, 'validation_failed', 'Indica la durata in mesi o in giorni.', ['fields' => ['durationMonths' => 'Indica la durata.']]);
        }
        if ($b['kind'] === 'paid' && ! ((float) $b['price'] > 0)) {
            throw new AppError(422, 'validation_failed', 'Indica il prezzo della licenza.', ['fields' => ['price' => 'Indica il prezzo.']]);
        }
    }

    public function settings(Request $req): array
    {
        $auth = $this->requirePlatformAdmin($req);
        $b = $this->parseBody($req, S::object(['graceDays' => S::int(0, 365)]));
        DB::table('platform_settings')->updateOrInsert(['key' => 'license_grace_days'], ['value' => (string) $b['graceDays'], 'updated_at' => Clock::now()]);
        Audit::log(null, $auth->userId(), 'platform', null, 'license_grace_days', ['days' => $b['graceDays']]);

        return ['ok' => true];
    }

    /* ------------------------- licenze dell'azienda ------------------------- */

    private static function periodOut(object $l): array
    {
        return ['id' => $l->id, 'companyId' => $l->company_id, 'planId' => $l->plan_id, 'planName' => $l->plan_name, 'kind' => $l->kind, 'modules' => json_decode($l->modules, true),
            'startsOn' => $l->starts_on, 'endsOn' => $l->ends_on, 'price' => $l->price, 'vatPercent' => $l->vat_percent,
            'total' => number_format((float) $l->price * (1 + (float) $l->vat_percent / 100), 2, '.', ''),
            'paymentStatus' => $l->payment_status, 'paidOn' => $l->paid_on, 'paymentMethod' => $l->payment_method, 'paymentNote' => $l->payment_note,
            'cancelled' => $l->cancelled_at !== null, 'createdAt' => $l->created_at];
    }

    public function company(Request $req, string $id): array
    {
        $this->requirePlatformAdmin($req);
        $id = $this->uuid($id);
        $c = DB::table('companies')->where('id', $id)->first(['id', 'name', 'license_grace_days']);
        if (! $c) {
            throw AppError::notFound('Azienda');
        }

        return [
            'company' => ['id' => $c->id, 'name' => $c->name, 'graceDays' => $c->license_grace_days],
            'state' => Licensing::state($id),
            'graceDays' => Licensing::graceDays($id),
            'periods' => DB::table('company_licenses')->where('company_id', $id)->orderByDesc('starts_on')->orderByDesc('created_at')->get()->map(fn ($l) => self::periodOut($l))->all(),
        ];
    }

    public function assign(Request $req, string $id): array
    {
        $auth = $this->requirePlatformAdmin($req);
        $id = $this->uuid($id);
        $b = $this->parseBody($req, S::object([
            'planId' => S::uuid(),
            'startsOn' => S::isoDate()->nullable()->optional(),
            'endsOn' => S::isoDate()->nullable()->optional(),
            'price' => S::decOpt(['min' => 0, 'label' => 'Il prezzo']),
            'modules' => S::array(S::string())->nullable()->optional(),
        ]));
        if (! DB::table('companies')->where('id', $id)->exists()) {
            throw AppError::notFound('Azienda');
        }
        $opts = ['userId' => $auth->userId()];
        if (isset($b['price'])) {
            $opts['price'] = $b['price'];
        }
        if (! empty($b['modules'])) {
            $opts['modules'] = $b['modules'];
        }
        if (array_key_exists('endsOn', $b) && $b['endsOn']) {
            $opts['endsOn'] = $b['endsOn'];
        }
        $lid = Licensing::assign($id, $b['planId'], $b['startsOn'] ?? null, $opts);
        Audit::log($id, $auth->userId(), 'license', $lid, 'assigned', ['plan' => $b['planId']]);

        return ['id' => $lid];
    }

    /** Periodo successivo dello stesso modello (o di un altro): parte dal giorno dopo la scadenza, oppure da oggi se ormai bloccata. */
    public function renew(Request $req, string $id): array
    {
        $auth = $this->requirePlatformAdmin($req);
        $id = $this->uuid($id);
        $b = $this->parseBody($req, S::object(['planId' => S::uuid()->nullable()->optional(), 'price' => S::decOpt(['min' => 0, 'label' => 'Il prezzo'])]));
        $old = DB::table('company_licenses')->where('id', $id)->whereNull('cancelled_at')->first();
        if (! $old) {
            throw AppError::notFound('Licenza');
        }
        $planId = $b['planId'] ?? $old->plan_id;
        if (! $planId) {
            throw new AppError(422, 'validation_failed', 'Scegli il modello di licenza per il rinnovo.');
        }
        $today = Licensing::today();
        $start = $today;
        if ($old->ends_on) {
            $after = (new \DateTimeImmutable($old->ends_on))->modify('+1 day')->format('Y-m-d');
            $graceEnd = (new \DateTimeImmutable($old->ends_on))->modify('+'.Licensing::graceDays($old->company_id).' days')->format('Y-m-d');
            $start = $today > $graceEnd ? $today : $after;
        }
        $opts = ['userId' => $auth->userId(), 'previousId' => $old->id];
        // stessi servizi del periodo che si rinnova se il modello è lo stesso (anche se il modello nel frattempo è cambiato)
        if ($planId === $old->plan_id) {
            $opts['modules'] = json_decode($old->modules, true);
            $opts['price'] = $old->price;
        }
        if (isset($b['price'])) {
            $opts['price'] = $b['price'];
        }
        $lid = DB::transaction(function () use ($old, $planId, $start, $opts) {
            $lid = Licensing::assign($old->company_id, $planId, $start, $opts);
            if ($old->payment_status === 'pagato') {
                DB::table('company_licenses')->where('id', $old->id)->update(['payment_status' => 'rinnovato', 'updated_at' => Clock::now()]);
            }

            return $lid;
        });
        Audit::log($old->company_id, $auth->userId(), 'license', $lid, 'renewed', ['from' => $old->id]);

        return ['id' => $lid, 'startsOn' => $start];
    }

    /** Modifica di un periodo: servizi, date, prezzo, incasso. */
    public function update(Request $req, string $id): array
    {
        $auth = $this->requirePlatformAdmin($req);
        $id = $this->uuid($id);
        $b = $this->parseBody($req, S::object([
            'modules' => S::array(S::string())->min(1, 'Scegli almeno un servizio.')->optional(),
            'startsOn' => S::isoDate()->optional(),
            'endsOn' => S::isoDate()->nullable()->optional(),
            'price' => S::decOpt(['min' => 0, 'label' => 'Il prezzo']),
            'paymentStatus' => S::enum(array_keys(self::STATUSES))->nullable()->optional(),
            'paidOn' => S::isoDate()->nullable()->optional(),
            'paymentMethod' => S::optText(30),
            'paymentNote' => S::optText(500),
        ]));
        $l = DB::table('company_licenses')->where('id', $id)->first();
        if (! $l) {
            throw AppError::notFound('Licenza');
        }
        $set = ['updated_at' => Clock::now()];
        if (array_key_exists('modules', $b)) {
            $set['modules'] = json_encode(Modules::normalize($b['modules']));
        }
        foreach (['startsOn' => 'starts_on', 'endsOn' => 'ends_on', 'price' => 'price', 'paymentMethod' => 'payment_method', 'paymentNote' => 'payment_note'] as $k => $col) {
            if (array_key_exists($k, $b) && ($k !== 'price' || $b[$k] !== null)) {
                $set[$col] = $b[$k];
            }
        }
        if (array_key_exists('paymentStatus', $b)) {
            $set['payment_status'] = $b['paymentStatus'];
            if ($b['paymentStatus'] === 'pagato' && ! $l->paid_on && ! array_key_exists('paidOn', $b)) {
                $set['paid_on'] = Licensing::today();
            }
            if ($b['paymentStatus'] === 'da_pagare' || $b['paymentStatus'] === 'scaduto') {
                $set['paid_on'] = null;
            }
        }
        if (array_key_exists('paidOn', $b)) {
            $set['paid_on'] = $b['paidOn'];
        }
        $starts = $set['starts_on'] ?? $l->starts_on;
        $ends = array_key_exists('ends_on', $set) ? $set['ends_on'] : $l->ends_on;
        if ($ends !== null && $ends < $starts) {
            throw new AppError(422, 'validation_failed', 'La scadenza non può essere prima dell’inizio.', ['fields' => ['endsOn' => 'Scadenza prima dell’inizio.']]);
        }
        DB::table('company_licenses')->where('id', $id)->update($set);
        Audit::log($l->company_id, $auth->userId(), 'license', $id, 'updated', array_diff_key($b, ['paymentNote' => 1]));

        return ['ok' => true];
    }

    public function cancel(Request $req, string $id): array
    {
        $auth = $this->requirePlatformAdmin($req);
        $id = $this->uuid($id);
        $l = DB::table('company_licenses')->where('id', $id)->whereNull('cancelled_at')->first();
        if (! $l) {
            throw AppError::notFound('Licenza');
        }
        DB::table('company_licenses')->where('id', $id)->update(['cancelled_at' => Clock::now(), 'updated_at' => Clock::now()]);
        Audit::log($l->company_id, $auth->userId(), 'license', $id, 'cancelled');

        return ['ok' => true];
    }

    public function companyGrace(Request $req, string $id): array
    {
        $auth = $this->requirePlatformAdmin($req);
        $id = $this->uuid($id);
        $b = $this->parseBody($req, S::object(['graceDays' => S::int(0, 365)->nullable()]));
        DB::table('companies')->where('id', $id)->update(['license_grace_days' => $b['graceDays']]);
        Audit::log($id, $auth->userId(), 'company', $id, 'license_grace_days', ['days' => $b['graceDays']]);

        return ['ok' => true];
    }

    /* ------------------------------- incassi ------------------------------- */

    public function payments(Request $req)
    {
        $this->requirePlatformAdmin($req);
        $status = (string) $req->query('status', '');
        $q = trim((string) $req->query('q', ''));
        $today = Licensing::today();
        $rows = DB::table('company_licenses as l')->join('companies as c', 'c.id', '=', 'l.company_id')->whereNull('l.cancelled_at')
            ->where('l.kind', 'paid')
            ->when($status !== '' && isset(self::STATUSES[$status]), fn ($w) => $w->where('l.payment_status', $status))
            ->when($q !== '', fn ($w) => $w->where('c.name', 'like', '%'.addcslashes($q, '%_\\').'%'))
            ->orderByDesc('l.starts_on')->limit(2000)->get(['l.*', 'c.name as company_name']);
        $data = $rows->map(fn ($l) => [...self::periodOut($l), 'companyName' => $l->company_name])->all();
        if ($req->query('format') === 'csv') {
            $out = fopen('php://temp', 'w+');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['Azienda', 'Licenza', 'Inizio', 'Scadenza', 'Imponibile', 'IVA %', 'Totale', 'Stato', 'Pagato il', 'Metodo', 'Nota'], ';');
            foreach ($data as $d) {
                fputcsv($out, [$d['companyName'], $d['planName'], $d['startsOn'], $d['endsOn'], str_replace('.', ',', $d['price']), str_replace('.', ',', $d['vatPercent']),
                    str_replace('.', ',', $d['total']), self::STATUSES[$d['paymentStatus']] ?? '', $d['paidOn'], $d['paymentMethod'], $d['paymentNote']], ';');
            }
            rewind($out);

            return response(stream_get_contents($out), 200, ['Content-Type' => 'text/csv; charset=utf-8', 'Content-Disposition' => 'attachment; filename="incassi-licenze.csv"']);
        }
        $month = substr($today, 0, 7);
        $all = DB::table('company_licenses')->whereNull('cancelled_at')->where('kind', 'paid')->get(['price', 'vat_percent', 'payment_status', 'paid_on', 'starts_on', 'ends_on']);
        $tot = fn ($l) => (float) $l->price * (1 + (float) $l->vat_percent / 100);
        $sum = fn ($f) => round($all->filter($f)->sum($tot), 2);
        $limit = (new \DateTimeImmutable($today))->modify('+'.Licensing::WARN_DAYS.' days')->format('Y-m-d');
        $expiring = DB::table('company_licenses as l')->join('companies as c', 'c.id', '=', 'l.company_id')->whereNull('l.cancelled_at')->whereNull('c.archived_at')
            ->whereNotNull('l.ends_on')->whereBetween('l.ends_on', [(new \DateTimeImmutable($today))->modify('-30 days')->format('Y-m-d'), $limit])
            ->whereNotExists(fn ($w) => $w->from('company_licenses as n')->whereColumn('n.company_id', 'l.company_id')->whereNull('n.cancelled_at')->whereColumn('n.starts_on', '>', 'l.starts_on'))
            ->orderBy('l.ends_on')->get(['l.*', 'c.name as company_name'])->map(fn ($l) => [...self::periodOut($l), 'companyName' => $l->company_name, 'state' => Licensing::state($l->company_id)['status']])->all();

        return [
            'data' => $data,
            'totals' => [
                'paidThisMonth' => $sum(fn ($l) => $l->paid_on && str_starts_with($l->paid_on, $month)),
                'toCollect' => $sum(fn ($l) => $l->payment_status === 'da_pagare'),
                'overdue' => $sum(fn ($l) => $l->payment_status === 'scaduto' || ($l->payment_status === 'da_pagare' && $l->ends_on !== null && $l->ends_on < $today)),
                'paidThisYear' => $sum(fn ($l) => $l->paid_on && str_starts_with($l->paid_on, substr($today, 0, 4))),
            ],
            'expiring' => $expiring,
            'statuses' => self::STATUSES,
        ];
    }

    /* ---------------------- avvisi di scadenza (cron) ---------------------- */

    /** Email al titolare 15, 7 e 1 giorno prima della scadenza e il giorno dopo; riepilogo al superadmin. Una volta sola per avviso. */
    public static function notifyExpiring(): int
    {
        $today = Licensing::today();
        $sent = 0;
        foreach ([15, 7, 1, -1] as $d) {
            $day = (new \DateTimeImmutable($today))->modify(($d >= 0 ? '+' : '').$d.' days')->format('Y-m-d');
            $rows = DB::table('company_licenses as l')->join('companies as c', 'c.id', '=', 'l.company_id')->whereNull('l.cancelled_at')->whereNull('c.archived_at')
                ->where('l.ends_on', $day)
                ->whereNotExists(fn ($w) => $w->from('company_licenses as n')->whereColumn('n.company_id', 'l.company_id')->whereNull('n.cancelled_at')->whereColumn('n.starts_on', '>', 'l.starts_on'))
                ->get(['l.id', 'l.company_id', 'l.plan_name', 'l.kind', 'l.ends_on', 'c.name']);
            foreach ($rows as $l) {
                $key = 'license_notice:'.$l->id.':'.$d;
                if (DB::table('platform_settings')->where('key', $key)->exists()) {
                    continue;
                }
                DB::table('platform_settings')->insert(['key' => $key, 'value' => $today]);
                $what = $l->kind === 'trial' ? 'La prova gratuita di Ricetta Quadra' : "La licenza «{$l->plan_name}» di Ricetta Quadra";
                $when = $d === -1 ? 'è scaduta ieri' : ($d === 1 ? 'scade domani' : "scade tra {$d} giorni");
                $date = (new \DateTimeImmutable($l->ends_on))->format('d/m/Y');
                $grace = Licensing::graceDays($l->company_id);
                $body = "Ciao,\n\n{$what} per «{$l->name}» {$when} ({$date}).\n"
                    .($d === -1 ? "Il portale resta in funzione ancora per {$grace} giorni, poi si blocca: i tuoi dati restano al sicuro.\n" : '')
                    ."Per ".($l->kind === 'trial' ? 'continuare con una licenza' : 'rinnovarla')." rispondi a questa email o contatta l'assistenza dal portale.\n\nRicetta Quadra\n";
                foreach (DB::table('memberships as m')->join('users as u', 'u.id', '=', 'm.user_id')->where('m.company_id', $l->company_id)->where('m.role', 'admin')->where('m.is_active', 1)->pluck('u.email') as $to) {
                    try {
                        Mailer::send($to, "Ricetta Quadra — {$what} {$when}", $body);
                        $sent++;
                    } catch (\Throwable) {
                    }
                }
                foreach (DB::table('users')->where('is_platform_admin', true)->pluck('email') as $to) {
                    try {
                        Mailer::send($to, "Licenza {$when}: {$l->name}", "{$what} per «{$l->name}» {$when} ({$date}).\n\nIncassi e rinnovi: ".config('foodcost.app_url')."/piattaforma/incassi\n");
                    } catch (\Throwable) {
                    }
                }
            }
        }

        return $sent;
    }
}
