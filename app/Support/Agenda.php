<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\DB;

/** NUOVO (D43) — regole dell'Agenda: servizi, posti, allergeni, cancellazione dei dati di un cliente. */
final class Agenda
{
    /** Prenotazioni che occupano posti. */
    public const ACTIVE = ['confirmed', 'arrived'];

    /** I 14 allergeni del Reg. UE 1169/2011 (etichetta breve per l'interfaccia). */
    public const ALLERGENS = [
        'gluten' => 'glutine', 'crustaceans' => 'crostacei', 'eggs' => 'uova', 'fish' => 'pesce', 'peanuts' => 'arachidi',
        'soy' => 'soia', 'milk' => 'latte e lattosio', 'nuts' => 'frutta a guscio', 'celery' => 'sedano', 'mustard' => 'senape',
        'sesame' => 'sesamo', 'sulphites' => 'solfiti', 'lupin' => 'lupini', 'molluscs' => 'molluschi',
    ];

    public static function settings(string $cid): array
    {
        $s = DB::table('agenda_settings')->where('company_id', $cid)->first();

        return [
            'lunchFrom' => $s->lunch_from ?? '12:00', 'lunchTo' => $s->lunch_to ?? '15:00',
            'dinnerFrom' => $s->dinner_from ?? '19:00', 'dinnerTo' => $s->dinner_to ?? '23:30',
            'lunchSeats' => isset($s->lunch_seats) ? (int) $s->lunch_seats : null,
            'dinnerSeats' => isset($s->dinner_seats) ? (int) $s->dinner_seats : null,
            'closedServices' => $s ? (json_decode((string) $s->closed_services, true) ?: []) : [],
        ];
    }

    /** Posti dei tavoli attivi in Sala e tavoli. */
    public static function tableSeats(string $cid): int
    {
        return (int) DB::table('dining_tables')->where('company_id', $cid)->where('is_active', true)->sum('seats');
    }

    /** Posti per servizio: quelli indicati nelle impostazioni o, se non indicati, la somma dei tavoli (0 = nessun limite). */
    public static function capacity(string $cid): array
    {
        $s = self::settings($cid);
        $tables = null;

        return [
            'lunch' => $s['lunchSeats'] ?? ($tables ??= self::tableSeats($cid)),
            'dinner' => $s['dinnerSeats'] ?? ($tables ??= self::tableSeats($cid)),
        ];
    }

    public static function booked(string $cid, string $date, string $service, ?string $except = null): int
    {
        return (int) DB::table('reservations')->where('company_id', $cid)->where('date', $date)->where('service', $service)
            ->whereIn('status', self::ACTIVE)->when($except, fn ($q) => $q->where('id', '<>', $except))->sum('people');
    }

    /** Posti liberi (PHP_INT_MAX se il servizio non ha un limite). */
    public static function free(string $cid, string $date, string $service, ?string $except = null): int
    {
        $seats = self::capacity($cid)[$service];

        return $seats === 0 ? PHP_INT_MAX : $seats - self::booked($cid, $date, $service, $except);
    }

    public static function occupancy(string $cid, string $date): array
    {
        $s = self::settings($cid);
        $cap = self::capacity($cid);
        $out = [];
        foreach (['lunch', 'dinner'] as $sv) {
            $out[] = [
                'service' => $sv, 'label' => ucfirst(self::label($sv)), 'from' => $s[$sv.'From'], 'to' => $s[$sv.'To'],
                'seats' => $cap[$sv], 'booked' => self::booked($cid, $date, $sv),
                'closed' => in_array(self::weekday($date).'-'.$sv, $s['closedServices'], true),
            ];
        }

        return $out;
    }

    /** Pranzo o cena dall'ora: dentro uno dei due orari, altrimenti il più vicino. */
    public static function serviceFor(string $cid, string $time): string
    {
        $s = self::settings($cid);
        if ($time >= $s['dinnerFrom']) {
            return 'dinner';
        }
        if ($time <= $s['lunchTo']) {
            return 'lunch';
        }
        $mid = self::minutes($s['lunchTo']) + intdiv(self::minutes($s['dinnerFrom']) - self::minutes($s['lunchTo']), 2);

        return self::minutes($time) < $mid ? 'lunch' : 'dinner';
    }

    public static function label(string $service): string
    {
        return $service === 'lunch' ? 'pranzo' : 'cena';
    }

    /** 1 = lunedì … 7 = domenica */
    public static function weekday(string $date): int
    {
        return (int) date('N', strtotime($date));
    }

    public static function dateLabel(string $date): string
    {
        $days = [1 => 'lunedì', 'martedì', 'mercoledì', 'giovedì', 'venerdì', 'sabato', 'domenica'];
        $months = [1 => 'gennaio', 'febbraio', 'marzo', 'aprile', 'maggio', 'giugno', 'luglio', 'agosto', 'settembre', 'ottobre', 'novembre', 'dicembre'];
        $t = strtotime($date);

        return $days[(int) date('N', $t)].' '.(int) date('j', $t).' '.$months[(int) date('n', $t)].' '.date('Y', $t);
    }

    public static function allergyText(array $keys, ?string $notes): string
    {
        $list = array_values(array_filter(array_map(fn ($k) => self::ALLERGENS[$k] ?? null, $keys)));
        if ($notes) {
            $list[] = $notes;
        }

        return implode(', ', $list);
    }

    /* --------------------- link «cancella i miei dati» --------------------- */

    /** Token stabile per cliente (si può rigenerare per ogni email senza invalidare i link già inviati). */
    public static function dataToken(string $customerId): string
    {
        $key = (string) config('app.key');

        return rtrim(strtr(base64_encode(hash_hmac('sha256', 'customer-data:'.$customerId, $key, true)), '+/', '-_'), '=');
    }

    public static function dataLink(string $customerId): string
    {
        $token = self::dataToken($customerId);
        DB::table('customers')->where('id', $customerId)->update(['data_token_hash' => hash('sha256', $token)]);

        return rtrim((string) config('foodcost.app_url'), '/').'/dati-cliente?t='.$token;
    }

    public static function customerByToken(string $token): ?object
    {
        if (! preg_match('/^[A-Za-z0-9_-]{20,80}$/', $token)) {
            return null;
        }

        return DB::table('customers')->where('data_token_hash', hash('sha256', $token))->whereNull('archived_at')->first();
    }

    /**
     * Cancella i dati personali di un cliente: la scheda sparisce, le prenotazioni restano solo come numeri
     * (data, ora, persone) senza nome, allergie, note né esigenze. Restituisce quante prenotazioni ha toccato.
     */
    public static function erase(object $customer, string $reason, ?string $note): int
    {
        return DB::transaction(function () use ($customer, $reason, $note) {
            $n = DB::table('reservations')->where('customer_id', $customer->id)->update([
                'customer_id' => null, 'allergies' => null, 'allergy_notes' => null, 'notes' => null, 'dog' => false, 'disability' => false,
                'updated_at' => Clock::now(),
            ]);
            DB::table('customers')->where('id', $customer->id)->delete();
            DB::table('customer_erasures')->insert([
                'id' => (string) \Illuminate\Support\Str::uuid(), 'company_id' => $customer->company_id,
                'reason' => mb_substr($reason, 0, 40), 'note' => $note !== null ? mb_substr($note, 0, 300) : null,
                'reservations' => $n, 'created_at' => Clock::now(),
            ]);

            return $n;
        });
    }

    /** Numero confrontabile: solo cifre, senza prefisso italiano (+39 / 0039). */
    public static function phoneKey(?string $phone): ?string
    {
        $d = preg_replace('/\D/', '', (string) $phone) ?? '';
        if (str_starts_with($d, '0039')) {
            $d = substr($d, 4);
        } elseif (str_starts_with($d, '39') && strlen($d) >= 11) {
            $d = substr($d, 2);
        }

        return strlen($d) >= 5 ? $d : null;
    }

    private static function minutes(string $hm): int
    {
        [$h, $m] = array_map('intval', explode(':', $hm));

        return $h * 60 + $m;
    }
}
