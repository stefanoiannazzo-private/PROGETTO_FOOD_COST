<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Audit;
use App\Services\Mailer;
use App\Support\Agenda;
use App\Support\AppError;
use App\Support\Clock;
use App\Support\Validation\S;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * NUOVO (D43) — Agenda: prenotazioni per servizio (pranzo/cena) con i posti di Sala e tavoli,
 * anagrafica clienti con lo storico (allergie, bambini, cani, disabilità) ed email di conferma
 * con il link per cancellare i propri dati.
 */
class AgendaController extends Controller
{
    /* ------------------------------- giorno ------------------------------- */

    public function day(Request $req): array
    {
        $ctx = $this->requireCompany($req, 'agenda.read');
        $cid = $ctx->companyId();
        $q = $this->parseQuery($req, S::object(['date' => S::isoDate()->optional()]));
        $date = $q['date'] ?? Clock::today();
        $rows = DB::table('reservations as r')->leftJoin('customers as c', 'c.id', '=', 'r.customer_id')
            ->where('r.company_id', $cid)->where('r.date', $date)
            ->orderBy('r.time')->orderBy('r.created_at')
            ->get(['r.*', 'c.first_name', 'c.last_name', 'c.phone', 'c.email']);
        $visits = $this->visits($cid, $rows->pluck('customer_id')->filter()->unique()->all());

        return [
            'date' => $date,
            'settings' => Agenda::settings($cid),
            'services' => Agenda::occupancy($cid, $date),
            'reservations' => $rows->map(fn ($r) => $this->row($r, $visits))->all(),
        ];
    }

    /** Posti prenotati per giorno e servizio, per la striscia della settimana e il mese. */
    public function range(Request $req): array
    {
        $ctx = $this->requireCompany($req, 'agenda.read');
        $cid = $ctx->companyId();
        $q = $this->parseQuery($req, S::object(['from' => S::isoDate(), 'to' => S::isoDate()]));
        if ($q['to'] < $q['from'] || (strtotime($q['to']) - strtotime($q['from'])) > 62 * 86400) {
            throw AppError::badRequest('bad_range', 'Intervallo di date non valido (al massimo due mesi).');
        }
        $seats = Agenda::capacity($cid);
        $out = [];
        foreach (DB::table('reservations')->where('company_id', $cid)->whereBetween('date', [$q['from'], $q['to']])->whereIn('status', Agenda::ACTIVE)
            ->groupBy('date', 'service')->get(['date', 'service', DB::raw('SUM(people) as people'), DB::raw('COUNT(*) as n')]) as $r) {
            $out[$r->date][$r->service] = ['people' => (int) $r->people, 'reservations' => (int) $r->n];
        }

        return ['seats' => $seats, 'closed' => Agenda::settings($cid)['closedServices'], 'days' => $out];
    }

    /* ---------------------------- prenotazioni ---------------------------- */

    public function store(Request $req): array
    {
        $ctx = $this->requireCompany($req, 'agenda.manage');
        $cid = $ctx->companyId();
        $b = $this->parseBody($req, $this->reservationSchema(true));
        $customer = $this->customerOf($cid, $b['customerId']);
        $menu = $this->menuColumns($cid, $b, null);
        $service = Agenda::serviceFor($cid, $b['time']);
        $this->checkCapacity($cid, $b['date'], $service, $b['people'], null, $b['force']);
        $id = (string) Str::uuid();
        $over = Agenda::free($cid, $b['date'], $service) < $b['people'];
        DB::transaction(function () use ($id, $cid, $ctx, $b, $service, $over, $customer, $menu) {
            DB::table('reservations')->insert([
                'id' => $id, 'company_id' => $cid, 'customer_id' => $customer->id, 'service' => $service,
                ...$this->reservationColumns($b), ...$menu, 'over_capacity' => $over,
                'created_by' => $ctx->userId(), 'created_at' => Clock::now(), 'updated_at' => Clock::now(),
            ]);
            // le ultime allergie dichiarate restano sul cliente, per proporle la volta dopo
            if (array_key_exists('allergies', $b)) {
                DB::table('customers')->where('id', $customer->id)->update(['allergies' => json_encode($b['allergies']), 'allergy_notes' => $b['allergyNotes'] ?? null, 'updated_at' => Clock::now()]);
            }
            Audit::log($cid, $ctx->userId(), 'reservation', $id, 'created', ['date' => $b['date'], 'time' => $b['time'], 'people' => $b['people'], 'over' => $over]);
        });
        $mail = $b['sendEmail'] ? $this->sendConfirmation($cid, $id, $b['attachMenu']) : 'skipped';

        return ['id' => $id, 'service' => $service, 'overCapacity' => $over, 'email' => $mail];
    }

    public function update(Request $req, string $id): array
    {
        $ctx = $this->requireCompany($req, 'agenda.manage');
        $cid = $ctx->companyId();
        $res = $this->reservation($cid, $id);
        $b = $this->parseBody($req, $this->reservationSchema(false));
        $data = ['updated_at' => Clock::now()];
        if (isset($b['status'])) {
            $data['status'] = $b['status'];
        }
        if (isset($b['date'], $b['time'], $b['people'])) {
            $customer = $this->customerOf($cid, $b['customerId'] ?? $res->customer_id);
            $service = Agenda::serviceFor($cid, $b['time']);
            $active = in_array($b['status'] ?? $res->status, Agenda::ACTIVE, true);
            if ($active) {
                $this->checkCapacity($cid, $b['date'], $service, $b['people'], $res->id, $b['force']);
            }
            $data += ['customer_id' => $customer->id, 'service' => $service, ...$this->reservationColumns($b), ...$this->menuColumns($cid, $b, $res),
                'over_capacity' => $active && Agenda::free($cid, $b['date'], $service, $res->id) < $b['people']];
            if (array_key_exists('allergies', $b)) {
                DB::table('customers')->where('id', $customer->id)->update(['allergies' => json_encode($b['allergies']), 'allergy_notes' => $b['allergyNotes'] ?? null, 'updated_at' => Clock::now()]);
            }
        } elseif (isset($b['status']) && in_array($b['status'], Agenda::ACTIVE, true) && ! in_array($res->status, Agenda::ACTIVE, true)) {
            // riattivare una prenotazione annullata ricontrolla i posti
            $this->checkCapacity($cid, $res->date, $res->service, (int) $res->people, $res->id, $b['force']);
        }
        DB::table('reservations')->where('id', $res->id)->update($data);
        $mail = ! empty($b['sendEmail']) && isset($b['date'], $b['time'], $b['people']) && ($b['resendEmail'] ?? false) ? $this->sendConfirmation($cid, $res->id, $b['attachMenu']) : null;
        Audit::log($cid, $ctx->userId(), 'reservation', $res->id, isset($b['status']) && count($data) <= 3 ? 'status' : 'updated', ['status' => $b['status'] ?? null]);

        return ['ok' => true, 'email' => $mail];
    }

    public function resend(Request $req, string $id): array
    {
        $ctx = $this->requireCompany($req, 'agenda.manage');
        $res = $this->reservation($ctx->companyId(), $id);
        $b = $req->getContent() !== '' ? $this->parseBody($req, S::object(['attachMenu' => S::bool()->default(true)])) : ['attachMenu' => true];

        return ['email' => $this->sendConfirmation($ctx->companyId(), $res->id, $b['attachMenu'])];
    }

    /** NUOVO (D45) — PDF del menu proposto in una prenotazione, con i dati della prenotazione. */
    public function menuPdf(Request $req, string $id)
    {
        $ctx = $this->requireCompany($req, 'agenda.read');
        $cid = $ctx->companyId();
        $res = $this->reservation($cid, $id);
        $menu = $res->menu_id ? DB::table('tasting_menus')->where('company_id', $cid)->where('id', $res->menu_id)->first() : null;
        if (! $menu) {
            throw AppError::notFound('Menu');
        }
        $pdf = \App\Services\Pdf\MenuPdf::render($cid, $this->menuForReservation($menu, $res), $this->pdfReservation($res));

        return response($pdf, 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="'.\App\Services\Pdf\MenuPdf::filename($menu).'"', 'Cache-Control' => 'private, no-store']);
    }

    /* ------------------------------ impostazioni ------------------------------ */

    public function settings(Request $req): array
    {
        $ctx = $this->requireCompany($req, 'agenda.read');

        return [...Agenda::settings($ctx->companyId()), 'tableSeats' => Agenda::tableSeats($ctx->companyId())];
    }

    public function saveSettings(Request $req): array
    {
        $ctx = $this->requireCompany($req, 'agenda.manage');
        if ($ctx->role !== 'admin' && ! $ctx->isPlatformAdmin()) {
            throw AppError::forbidden('Solo il titolare può cambiare orari e posti dell’agenda.');
        }
        $time = S::string()->refine(fn ($v) => (bool) preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $v), 'Ora non valida (es. 19:30).');
        $b = $this->parseBody($req, S::object([
            'lunchFrom' => $time, 'lunchTo' => $time, 'dinnerFrom' => $time, 'dinnerTo' => $time,
            'lunchSeats' => S::int(0, 2000)->nullable()->optional(), 'dinnerSeats' => S::int(0, 2000)->nullable()->optional(),
            'closedServices' => S::array(S::string()->refine(fn ($v) => (bool) preg_match('/^[1-7]-(lunch|dinner)$/', $v), 'Valore non valido.'))->max(14)->default([]),
        ]));
        if ($b['lunchFrom'] >= $b['lunchTo'] || $b['dinnerFrom'] >= $b['dinnerTo'] || $b['lunchTo'] > $b['dinnerFrom']) {
            throw AppError::badRequest('validation_failed', 'Controlla gli orari: il pranzo deve finire prima che inizi la cena.', ['fields' => ['lunchTo' => 'Orari non validi.']]);
        }
        DB::table('agenda_settings')->updateOrInsert(['company_id' => $ctx->companyId()], [
            'lunch_from' => $b['lunchFrom'], 'lunch_to' => $b['lunchTo'], 'dinner_from' => $b['dinnerFrom'], 'dinner_to' => $b['dinnerTo'],
            'lunch_seats' => $b['lunchSeats'] ?? null, 'dinner_seats' => $b['dinnerSeats'] ?? null,
            'closed_services' => json_encode(array_values(array_unique($b['closedServices']))), 'updated_at' => Clock::now(),
        ]);

        return ['ok' => true];
    }

    /* -------------------------------- clienti -------------------------------- */

    public function customers(Request $req): array
    {
        $ctx = $this->requireCompany($req, 'agenda.read');
        $cid = $ctx->companyId();
        $q = $this->parseQuery($req, S::object(['q' => S::optText(80), 'limit' => S::coerceInt(1, 200)->default(30)]));
        $rows = DB::table('customers')->where('company_id', $cid)->whereNull('archived_at');
        $text = trim((string) ($q['q'] ?? ''));
        if ($text !== '') {
            $digits = preg_replace('/\D/', '', $text);
            $rows->where(function ($w) use ($text, $digits) {
                foreach (preg_split('/\s+/', $text) ?: [] as $word) {
                    $like = '%'.addcslashes($word, '%_\\').'%';
                    $w->where(fn ($x) => $x->where('first_name', 'like', $like)->orWhere('last_name', 'like', $like)->orWhere('email', 'like', $like));
                }
                if (strlen((string) $digits) >= 3) {
                    $w->orWhereRaw("REPLACE(REPLACE(REPLACE(phone, ' ', ''), '+', ''), '.', '') like ?", ['%'.$digits.'%']);
                }
            });
        }
        $list = $rows->orderBy('last_name')->orderBy('first_name')->limit($q['limit'])->get();
        $visits = $this->visits($cid, $list->pluck('id')->all());

        return ['items' => $list->map(fn ($c) => $this->customerRow($c, $visits))->all()];
    }

    public function customer(Request $req, string $id): array
    {
        $ctx = $this->requireCompany($req, 'agenda.read');
        $cid = $ctx->companyId();
        $c = $this->customerOf($cid, $id);
        $history = DB::table('reservations')->where('company_id', $cid)->where('customer_id', $c->id)->orderByDesc('date')->orderByDesc('time')->limit(200)->get();

        return [...$this->customerRow($c, $this->visits($cid, [$c->id])),
            'history' => $history->map(fn ($r) => $this->row($r, []))->all()];
    }

    public function storeCustomer(Request $req): array
    {
        $ctx = $this->requireCompany($req, 'agenda.manage');
        $b = $this->parseBody($req, $this->customerSchema());
        $this->duplicateCheck($ctx->companyId(), $b);
        $id = (string) Str::uuid();
        DB::table('customers')->insert(['id' => $id, 'company_id' => $ctx->companyId(), ...$this->customerColumns($b),
            'privacy' => 'verbal', 'privacy_at' => Clock::now(), 'created_by' => $ctx->userId(), 'created_at' => Clock::now(), 'updated_at' => Clock::now()]);
        Audit::log($ctx->companyId(), $ctx->userId(), 'customer', $id, 'created', null);
        $c = DB::table('customers')->where('id', $id)->first();

        return $this->customerRow($c, []);
    }

    public function updateCustomer(Request $req, string $id): array
    {
        $ctx = $this->requireCompany($req, 'agenda.manage');
        $c = $this->customerOf($ctx->companyId(), $id);
        $b = $this->parseBody($req, $this->customerSchema());
        $this->duplicateCheck($ctx->companyId(), $b, $c->id);
        DB::table('customers')->where('id', $c->id)->update([...$this->customerColumns($b), 'updated_at' => Clock::now()]);
        Audit::log($ctx->companyId(), $ctx->userId(), 'customer', $c->id, 'updated', null);

        return ['ok' => true];
    }

    /** Cancellazione dei dati di un cliente chiesta al ristoratore (a voce, per telefono…): stessa procedura del link nell'email. */
    public function destroyCustomer(Request $req, string $id): array
    {
        $ctx = $this->requireCompany($req, 'agenda.manage');
        $c = $this->customerOf($ctx->companyId(), $id);
        $n = Agenda::erase($c, 'restaurant', null);
        Audit::log($ctx->companyId(), $ctx->userId(), 'customer', $c->id, 'erased', ['reservations' => $n]);

        return ['ok' => true, 'reservations' => $n];
    }

    /* ------------------------------- interni ------------------------------- */

    private function reservationSchema(bool $create): \App\Support\Validation\Schema
    {
        $time = S::string()->refine(fn ($v) => (bool) preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $v), 'Ora non valida (es. 20:30).');
        $shape = [
            'customerId' => $create ? S::uuid() : S::uuid()->optional(),
            'date' => $create ? S::isoDate() : S::isoDate()->optional(),
            'time' => $create ? $time : $time->optional(),
            'people' => $create ? S::int(1, 500) : S::int(1, 500)->optional(),
            'children' => S::int(0, 500)->default(0),
            'dog' => S::bool()->default(false),
            'disability' => S::bool()->default(false),
            'allergies' => S::array(S::enum(array_keys(Agenda::ALLERGENS)))->max(14)->optional(), // assenti = non toccare quelle del cliente
            'allergyNotes' => S::optText(300),
            'deposit' => S::bool()->default(false),
            'depositAmount' => S::decOpt(['gt' => 0, 'label' => 'La caparra'])->optional(),
            'notes' => S::optText(1000),
            'force' => S::bool()->default(false),
            'sendEmail' => S::bool()->default(true),
            // NUOVO (D45): menu proposto (null = nessuno) e PDF allegato alla conferma
            'menuId' => S::uuid()->nullable()->optional(),
            'attachMenu' => S::bool()->default(true),
        ];
        if (! $create) {
            $shape['resendEmail'] = S::bool()->default(false);
        }
        if (! $create) {
            $shape['status'] = S::enum(['confirmed', 'arrived', 'no_show', 'cancelled'])->optional();
        }

        return S::object($shape)->refine(fn ($b) => ! isset($b['people']) || ($b['children'] ?? 0) <= $b['people'], 'I bambini non possono essere più delle persone.', ['children']);
    }

    private function reservationColumns(array $b): array
    {
        return [
            'date' => $b['date'], 'time' => $b['time'], 'people' => $b['people'], 'children' => $b['children'],
            'dog' => $b['dog'], 'disability' => $b['disability'],
            'allergies' => json_encode(array_values(array_unique($b['allergies'] ?? []))), 'allergy_notes' => $b['allergyNotes'] ?? null,
            'deposit' => $b['deposit'], 'deposit_amount' => $b['deposit'] && isset($b['depositAmount']) ? $b['depositAmount'] : null,
            'notes' => $b['notes'] ?? null,
        ];
    }

    private function customerSchema(): \App\Support\Validation\Schema
    {
        return S::object([
            'firstName' => S::reqText('Il nome', 80),
            'lastName' => S::optText(80),
            'phone' => S::optText(40)->refine(fn ($v) => $v === null || preg_match('/^[+\d][\d\s.\/-]{4,}$/', $v), 'Numero di telefono non valido.'),
            'email' => S::optText(160)->refine(fn ($v) => $v === null || filter_var($v, FILTER_VALIDATE_EMAIL) !== false, 'Email non valida.'),
            'notes' => S::optText(1000),
        ])->refine(fn ($b) => ($b['phone'] ?? null) !== null || ($b['email'] ?? null) !== null, 'Indica almeno un telefono o un’email per poter contattare il cliente.', ['phone']);
    }

    private function customerColumns(array $b): array
    {
        $email = $b['email'] ?? null;

        return ['first_name' => $b['firstName'], 'last_name' => $b['lastName'] ?? null, 'phone' => $b['phone'] ?? null, 'email' => $email !== null ? mb_strtolower($email) : null, 'notes' => $b['notes'] ?? null];
    }

    private function duplicateCheck(string $cid, array $b, ?string $except = null): void
    {
        $phone = Agenda::phoneKey($b['phone'] ?? null);
        $email = isset($b['email']) ? mb_strtolower($b['email']) : null;
        if ($phone === null && $email === null) {
            return;
        }
        foreach (DB::table('customers')->where('company_id', $cid)->whereNull('archived_at')->when($except, fn ($q) => $q->where('id', '<>', $except))
            ->where(fn ($w) => $w->whereNotNull('phone')->orWhereNotNull('email'))->get(['id', 'first_name', 'last_name', 'phone', 'email']) as $c) {
            if (($phone !== null && Agenda::phoneKey($c->phone) === $phone) || ($email !== null && $c->email === $email)) {
                throw AppError::conflict('customer_exists', 'Esiste già un cliente con questo telefono o email: '.trim($c->first_name.' '.$c->last_name).'.', ['id' => $c->id]);
            }
        }
    }

    private function checkCapacity(string $cid, string $date, string $service, int $people, ?string $except, bool $force): void
    {
        if (in_array(Agenda::weekday($date).'-'.$service, Agenda::settings($cid)['closedServices'], true) && ! $force) {
            throw AppError::conflict('service_closed', 'In questo giorno il '.Agenda::label($service).' è chiuso. Vuoi salvarla lo stesso?', ['closed' => true]);
        }
        $seats = Agenda::capacity($cid)[$service];
        if ($seats === 0 || $force) {
            return;
        }
        $free = Agenda::free($cid, $date, $service, $except);
        if ($free < $people) {
            throw AppError::conflict('over_capacity', $free > 0
                ? "Per il {$this->lbl($service)} restano solo {$free} posti su {$seats}. Vuoi salvarla lo stesso?"
                : "Il {$this->lbl($service)} è al completo ({$seats} posti). Vuoi salvarla lo stesso?", ['free' => $free, 'seats' => $seats]);
        }
    }

    private function lbl(string $s): string
    {
        return Agenda::label($s);
    }

    private function sendConfirmation(string $cid, string $id, bool $attachMenu = true): string
    {
        $r = DB::table('reservations as r')->join('customers as c', 'c.id', '=', 'r.customer_id')->where('r.id', $id)->first(['r.*', 'c.first_name', 'c.last_name', 'c.email', 'c.id as cust']);
        if (! $r || ! $r->email) {
            return 'no_email';
        }
        $co = DB::table('companies')->where('id', $cid)->first(['name', 'phone', 'address', 'city']);
        $when = Agenda::dateLabel($r->date).' alle '.$r->time;
        $lines = ["Ciao {$r->first_name},", '', "la tua prenotazione da {$co->name} è confermata.", '',
            "Quando: {$when}", 'Persone: '.$r->people.($r->children ? " (di cui {$r->children} bambini)" : '')];
        $allergies = Agenda::allergyText(json_decode((string) $r->allergies, true) ?: [], $r->allergy_notes);
        if ($allergies !== '') {
            $lines[] = 'Allergie e intolleranze segnalate: '.$allergies;
        }
        $extra = array_filter([$r->dog ? 'con un cane' : null, $r->disability ? 'accessibilità per persona con disabilità' : null]);
        if ($extra) {
            $lines[] = 'Note: '.implode(', ', $extra);
        }
        if ($r->deposit) {
            $lines[] = 'Caparra: '.($r->deposit_amount ? number_format((float) $r->deposit_amount, 2, ',', '.').' €' : 'sì');
        }
        // NUOVO (D45): menu proposto, con il PDF in allegato
        $files = [];
        $menu = $r->menu_id ? DB::table('tasting_menus')->where('company_id', $cid)->where('id', $r->menu_id)->first() : null;
        if ($menu) {
            $m = $this->menuForReservation($menu, $r);
            $lines[] = 'Menu: '.$m->name.($m->price_per_person !== null ? ' ('.number_format((float) $m->price_per_person, 2, ',', '.').' € a persona)' : '');
            if ($attachMenu) {
                try {
                    $files[] = ['name' => \App\Services\Pdf\MenuPdf::filename($menu), 'data' => \App\Services\Pdf\MenuPdf::render($cid, $m, $this->pdfReservation($r)), 'mime' => 'application/pdf'];
                    $lines[] = 'Trovi il menu completo nel PDF allegato.';
                } catch (\Throwable $e) {
                    report($e);
                }
            }
        }
        $lines[] = '';
        $lines[] = 'Per cambiare o annullare la prenotazione contatta direttamente il locale'.($co->phone ? " al {$co->phone}" : '').'.';
        $lines[] = '';
        $lines[] = 'Sui tuoi dati: come ci hai autorizzato a voce, '.$co->name.' conserva il tuo nome, i tuoi contatti e le informazioni che ci hai dato (allergie, intolleranze, esigenze particolari) per gestire le tue prenotazioni. Il servizio è gestito da Ricetta Quadra (Cometoweb srl) per conto del locale. Puoi chiedere in qualsiasi momento di cancellare i tuoi dati con il pulsante qui sotto.';
        $url = Agenda::dataLink($r->cust);
        try {
            $status = Mailer::send($r->email, "Prenotazione confermata · {$co->name} · {$when}", implode("\n", $lines), ['button' => ['label' => 'Cancella i miei dati', 'url' => $url], 'attachments' => $files]);
        } catch (\Throwable $e) {
            report($e);

            return 'failed';
        }
        DB::table('reservations')->where('id', $id)->update(['email_sent_at' => Clock::now()]);
        DB::table('customers')->where('id', $r->cust)->update(['last_email_at' => Clock::now()]);

        return $status;
    }

    /**
     * NUOVO (D45) — colonne del menu della prenotazione. Assente nel corpo = non toccare; null = nessun menu.
     * Il nome e il prezzo restano com'erano al momento della scelta (lo storico non cambia se il menu cambia).
     */
    private function menuColumns(string $cid, array $b, ?object $res): array
    {
        if (! array_key_exists('menuId', $b)) {
            return [];
        }
        if (empty($b['menuId'])) {
            return ['menu_id' => null, 'menu_name' => null, 'menu_price' => null];
        }
        if ($res && $res->menu_id === $b['menuId']) {
            return []; // stesso menu: prezzo e nome restano quelli concordati
        }
        if (! \App\Services\Licensing::has($cid, 'menus')) {
            throw AppError::forbidden('Il servizio Menu degustazione non è incluso nella licenza.');
        }
        $m = DB::table('tasting_menus')->where('company_id', $cid)->where('id', $b['menuId'])->where('status', 'active')->first();
        if (! $m) {
            throw AppError::badRequest('invalid_reference', 'Il menu scelto non esiste o è archiviato.', ['fields' => ['menuId' => 'Menu non valido.']]);
        }

        return ['menu_id' => $m->id, 'menu_name' => $m->name, 'menu_price' => $m->price_per_person];
    }

    /** Il menu come concordato nella prenotazione (nome e prezzo salvati con la prenotazione). */
    private function menuForReservation(object $menu, object $r): object
    {
        $m = clone $menu;
        if ($r->menu_name) {
            $m->name = $r->menu_name;
        }
        if ($r->menu_price !== null) {
            $m->price_per_person = $r->menu_price;
        }

        return $m;
    }

    private function pdfReservation(object $r): array
    {
        $name = $r->customer_id ? trim(($r->first_name ?? '').' '.($r->last_name ?? '')) : '';
        if ($name === '' && $r->customer_id) {
            $c = DB::table('customers')->where('id', $r->customer_id)->first(['first_name', 'last_name']);
            $name = $c ? trim($c->first_name.' '.$c->last_name) : '';
        }

        return ['customer' => $name, 'date' => $r->date, 'time' => $r->time, 'people' => (int) $r->people];
    }

    private function reservation(string $cid, string $id): object
    {
        $r = DB::table('reservations')->where('id', $this->uuid($id))->where('company_id', $cid)->first();
        if (! $r) {
            throw AppError::notFound('Prenotazione');
        }

        return $r;
    }

    private function customerOf(string $cid, ?string $id): object
    {
        $c = $id ? DB::table('customers')->where('id', $this->uuid($id))->where('company_id', $cid)->whereNull('archived_at')->first() : null;
        if (! $c) {
            throw AppError::notFound('Cliente');
        }

        return $c;
    }

    /** @return array<string, array{n:int,last:?string}> */
    private function visits(string $cid, array $ids): array
    {
        if (! $ids) {
            return [];
        }
        $out = [];
        foreach (DB::table('reservations')->where('company_id', $cid)->whereIn('customer_id', $ids)->whereIn('status', ['confirmed', 'arrived'])
            ->where('date', '<=', Clock::today())->groupBy('customer_id')->get(['customer_id', DB::raw('COUNT(*) as n'), DB::raw('MAX(date) as last')]) as $v) {
            $out[$v->customer_id] = ['n' => (int) $v->n, 'last' => $v->last];
        }

        return $out;
    }

    private function customerRow(object $c, array $visits): array
    {
        return [
            'id' => $c->id, 'firstName' => $c->first_name, 'lastName' => $c->last_name, 'phone' => $c->phone, 'email' => $c->email,
            'allergies' => json_decode((string) $c->allergies, true) ?: [], 'allergyNotes' => $c->allergy_notes, 'notes' => $c->notes,
            'privacy' => $c->privacy, 'privacyAt' => $c->privacy_at, 'lastEmailAt' => $c->last_email_at,
            'visits' => $visits[$c->id]['n'] ?? 0, 'lastVisit' => $visits[$c->id]['last'] ?? null,
        ];
    }

    private function row(object $r, array $visits): array
    {
        return [
            'id' => $r->id, 'date' => $r->date, 'time' => $r->time, 'service' => $r->service, 'people' => (int) $r->people, 'children' => (int) $r->children,
            'dog' => (bool) $r->dog, 'disability' => (bool) $r->disability,
            'allergies' => json_decode((string) $r->allergies, true) ?: [], 'allergyNotes' => $r->allergy_notes,
            'deposit' => (bool) $r->deposit, 'depositAmount' => $r->deposit_amount !== null ? (string) $r->deposit_amount : null,
            'notes' => $r->notes, 'status' => $r->status, 'overCapacity' => (bool) $r->over_capacity, 'emailSentAt' => $r->email_sent_at,
            'menu' => $r->menu_id ? ['id' => $r->menu_id, 'name' => $r->menu_name, 'pricePerPerson' => $r->menu_price !== null ? number_format((float) $r->menu_price, 2, '.', '') : null] : null,
            'customer' => $r->customer_id ? [
                'id' => $r->customer_id,
                'firstName' => $r->first_name ?? null, 'lastName' => $r->last_name ?? null, 'phone' => $r->phone ?? null, 'email' => $r->email ?? null,
                'visits' => $visits[$r->customer_id]['n'] ?? null,
            ] : null,
        ];
    }
}
