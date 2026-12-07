<?php

declare(strict_types=1);

namespace App\Support;

use App\Domain\Costing\Dec;
use App\Domain\Costing\Units;
use Illuminate\Support\Facades\DB;

/**
 * NUOVO (R31) — «Formati da controllare»: prodotti il cui nome dice chiaramente «N pezzi (da X g)»
 * («Gr90 P48», «GR.90PZ.20», «PZ24») ma che sono registrati in un altro modo, per esempio come una confezione
 * da 90 g (il prezzo al kg risulta 48 volte più alto). Propone il formato giusto; si applica solo con la conferma.
 */
final class FormatCheck
{
    /** @return list<array> proposte per i prodotti attivi del locale */
    public static function find(string $cid, ?array $ids = null): array
    {
        $q = DB::table('ingredients')->where('company_id', $cid)->whereNull('archived_at')
            ->select(['id', 'name', 'package_content', 'package_unit', 'purchase_unit', 'unit_weight_kg', 'density_kg_per_l', 'non_food']);
        if ($ids !== null) {
            $q->whereIn('id', $ids ?: ['-']);
        }
        $rows = $q->orderBy('name')->get();
        $last = [];
        foreach (DB::table('ingredient_prices')->where('company_id', $cid)->whereIn('ingredient_id', $rows->pluck('id')->all() ?: ['-'])
            ->orderBy('valid_from')->get(['ingredient_id', 'package_price', 'package_content', 'package_unit']) as $p) {
            $last[$p->ingredient_id] = $p;
        }
        $out = [];
        foreach ($rows as $r) {
            $p = self::proposal($r);
            if ($p === null) {
                continue;
            }
            $price = $last[$r->id] ?? null;
            $out[] = [
                'id' => $r->id,
                'name' => $r->name,
                'current' => ['content' => Dec::of($r->package_content)->toFixed(), 'unit' => $r->package_unit, 'pieceWeightG' => $r->unit_weight_kg !== null ? Dec::of($r->unit_weight_kg)->times(1000)->toFixed() : null],
                'proposed' => $p,
                'price' => $price ? self::prices($price, $p) : null,
            ];
        }

        return $out;
    }

    /** Proposta di formato per un prodotto, o null se il formato va già bene o il nome non dice nulla di sicuro. */
    public static function proposal(object $r): ?array
    {
        if (in_array($r->purchase_unit, ['kg', 'litro'], true)) {
            return null; // venduto a peso o a volume: la sigla dei pezzi non conta
        }
        $pc = PackSize::pieces($r->name);
        if (! $pc) {
            return null;
        }
        $piece = $pc['piece'];
        $pieceDim = $piece ? Units::dimensionOf($piece['unit']) : null;
        $curDim = Units::dimensionOf((string) $r->package_unit);
        $content = Dec::of($r->package_content);
        $reason = null;
        if ($curDim === 'count') {
            if (! $content->eq(Dec::of((string) $pc['count']))) {
                $reason = 'pieces';
            } elseif ($piece && $r->unit_weight_kg === null && $pieceDim !== 'count') {
                $reason = 'weight';
            }
        } elseif ($piece && $pieceDim === $curDim
            && Units::toBase($content, (string) $r->package_unit)->eq(Units::toBase(Dec::of($piece['qty']), $piece['unit']))) {
            $reason = 'single_piece'; // registrato come un solo pezzo («90 g» invece di 48 × 90 g)
        }
        if ($reason === null) {
            return null;
        }
        $grams = null;
        if ($piece && $pieceDim === 'mass') {
            $grams = Units::toBase(Dec::of($piece['qty']), $piece['unit'])->times(1000)->toFixed(); // grammi (base: kg)
        } elseif ($piece && $pieceDim === 'volume') {
            $grams = Units::toBase(Dec::of($piece['qty']), $piece['unit'])->times(1000)->toFixed(); // ml ≈ g (densità 1)
        }

        return ['reason' => $reason, 'count' => $pc['count'], 'piece' => $piece, 'pieceGrams' => $grams, 'pieceIsVolume' => $pieceDim === 'volume'];
    }

    private static function prices(object $price, array $p): array
    {
        $pp = Dec::of($price->package_price);
        $base = Units::toBase(Dec::of($price->package_content), $price->package_unit);
        $dim = Units::dimensionOf($price->package_unit);
        $now = $base->gt(0) ? ['value' => $pp->div($base)->toDecimalPlaces(4)->toFixed(), // base: pz, kg o l
            'per' => $dim === 'count' ? 'pz' : ($dim === 'mass' ? 'kg' : 'l')] : null;
        $perPiece = $pp->div(Dec::of((string) $p['count']));
        $perKg = $p['pieceGrams'] ? $perPiece->div(Dec::of($p['pieceGrams']))->times(1000)->toDecimalPlaces(4)->toFixed() : null;

        return ['packagePrice' => $pp->toDecimalPlaces(2)->toFixed(2), 'now' => $now, 'perPiece' => $perPiece->toDecimalPlaces(4)->toFixed(), 'perKg' => $perKg, 'perKgUnit' => $p['pieceIsVolume'] ? 'l' : 'kg'];
    }
}
