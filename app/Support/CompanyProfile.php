<?php

declare(strict_types=1);

namespace App\Support;

use App\Support\Validation\S;

/** NUOVO — anagrafica del locale (D38): stessi campi per superadmin, titolare, «Nuova azienda» e registrazione. */
final class CompanyProfile
{
    /** campo API => colonna */
    public const FIELDS = ['phone' => 'phone', 'address' => 'address', 'city' => 'city', 'postalCode' => 'postal_code', 'province' => 'province'];

    /** Regole di validazione (tutti facoltativi) da unire a quelle del modulo. */
    public static function rules(): array
    {
        return [
            'phone' => S::string()->trim()->max(40)->refine(fn ($v) => $v === null || $v === '' || preg_match('/^[+0-9 ().\/-]{5,40}$/', $v) === 1, 'Numero di telefono non valido.')->nullable()->optional(),
            'address' => S::string()->trim()->max(160)->nullable()->optional(),
            'city' => S::string()->trim()->max(80)->nullable()->optional(),
            'postalCode' => S::string()->trim()->max(10)->refine(fn ($v) => $v === null || $v === '' || preg_match('/^[0-9A-Za-z -]{3,10}$/', $v) === 1, 'CAP non valido.')->nullable()->optional(),
            'province' => S::string()->trim()->toUpperCase()->max(4, 'Usa la sigla della provincia (es. TO).')->nullable()->optional(),
        ];
    }

    /** Solo i campi presenti nel corpo, pronti per l'update (vuoto = null). */
    public static function toDb(array $body): array
    {
        $set = [];
        foreach (self::FIELDS as $k => $col) {
            if (array_key_exists($k, $body)) {
                $v = $body[$k];
                $set[$col] = ($v === null || $v === '') ? null : $v;
            }
        }

        return $set;
    }

    public static function toApi(object $c): array
    {
        $out = [];
        foreach (self::FIELDS as $k => $col) {
            $out[$k] = $c->{$col} ?? null;
        }

        return $out;
    }

    /** Copia telefono e città dalle richieste approvate sulle aziende che non li hanno ancora (non sovrascrive). */
    public static function backfillFromRequests(): int
    {
        $n = 0;
        $rows = \Illuminate\Support\Facades\DB::table('signup_requests')->where('status', 'approved')->whereNotNull('company_id')->orderBy('created_at')->get(['company_id', 'phone', 'city']);
        foreach ($rows as $r) {
            $c = \Illuminate\Support\Facades\DB::table('companies')->where('id', $r->company_id)->first(['phone', 'city']);
            if (! $c) {
                continue;
            }
            $set = [];
            if ($c->phone === null && trim((string) $r->phone) !== '') {
                $set['phone'] = trim((string) $r->phone);
            }
            if ($c->city === null && trim((string) $r->city) !== '') {
                $set['city'] = trim((string) $r->city);
            }
            if ($set) {
                \Illuminate\Support\Facades\DB::table('companies')->where('id', $r->company_id)->update($set);
                $n++;
            }
        }

        return $n;
    }
}
