<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * NUOVO (R32) — prodotti di rivendita (si vendono così come arrivano: gelati confezionati, bibite, cornetti surgelati…).
 * Vale l'eccezione sul prodotto, poi la regola della categoria (impostata dal titolare; nessun riconoscimento dal nome).
 */
final class Resale
{
    /** @return array<string, bool> categorie di rivendita (chiave: nome in minuscolo) */
    public static function categoryMap(string $companyId): array
    {
        $out = [];
        foreach (DB::table('ingredient_categories')->where('company_id', $companyId)->where('resale', 1)->pluck('name') as $n) {
            $out[mb_strtolower(trim($n))] = true;
        }

        return $out;
    }

    public static function isCategory(string $companyId, ?string $category, ?array $map = null): bool
    {
        $k = mb_strtolower(trim((string) $category));
        if ($k === '') {
            return false;
        }
        $map ??= self::categoryMap($companyId);

        return isset($map[$k]);
    }

    /** nomi (originali) delle categorie di rivendita, per i filtri SQL */
    public static function categories(string $companyId): array
    {
        return DB::table('ingredient_categories')->where('company_id', $companyId)->where('resale', 1)->pluck('name')->all();
    }

    public static function effective(?bool $override, bool $category): bool
    {
        return $override ?? $category;
    }

    /** Condizione SQL «è di rivendita» (eccezione sul prodotto, altrimenti la categoria). */
    public static function where($query, string $companyId, string $alias = 'i', bool $is = true): void
    {
        $cats = self::categories($companyId) ?: ['__nessuna__'];
        // COALESCE: con NULL il NOT di SQL escluderebbe anche i prodotti che non sono di rivendita
        $cond = fn ($w) => $w->whereRaw("COALESCE({$alias}.resale, 0) = 1")->orWhere(fn ($x) => $x->whereNull("{$alias}.resale")->whereNotNull("{$alias}.category")->whereIn("{$alias}.category", $cats));
        $is ? $query->where($cond) : $query->whereNot($cond);
    }
}
