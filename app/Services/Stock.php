<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\Costing\Calculators;
use App\Domain\Costing\Dec;
use App\Domain\Costing\Units;
use App\Support\Clock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * NUOVO (D49) — Magazzino: movimenti in unità base del prodotto (kg, l, pz), con segno.
 * Parte dal primo inventario; carichi dalle fatture, scarichi dalle comande inviate in cucina (storno se annullate),
 * dalle vendite registrate a mano o da CSV; carichi a mano, sprechi, rettifiche da inventario.
 * Valore = ultimo prezzo d'acquisto per unità base.
 */
final class Stock
{
    /** @var array<string, array<string, Dec>|null> consumo per porzione delle ricette (cache della richiesta) */
    private static array $recipeCache = [];

    public static function startedAt(string $cid): ?string
    {
        return DB::table('stock_settings')->where('company_id', $cid)->value('started_at');
    }

    /** Attivo = modulo in licenza e primo inventario chiuso. */
    public static function active(string $cid): bool
    {
        return self::startedAt($cid) !== null && Licensing::has($cid, 'stock');
    }

    public static function baseUnit(string $packageUnit): string
    {
        return Units::BASE_UNIT[Units::dimensionOf($packageUnit)];
    }

    /** @return array<string, object> prodotti con le colonne utili alle conversioni */
    public static function products(string $cid, array $ids): array
    {
        if (! $ids) {
            return [];
        }

        return DB::table('ingredients')->where('company_id', $cid)->whereIn('id', array_values(array_unique($ids)))
            ->get(['id', 'name', 'category', 'package_unit', 'edible_yield', 'density_kg_per_l', 'unit_weight_kg', 'min_stock', 'archived_at'])->keyBy('id')->all();
    }

    /** Ultimo prezzo d'acquisto per unità base (null se manca o è in un'altra grandezza). @return array<string, ?Dec> */
    public static function unitCosts(string $cid, array $ids, ?string $date = null): array
    {
        $out = [];
        if (! $ids) {
            return $out;
        }
        $prods = self::products($cid, $ids);
        $prices = Costing::latestAt('ingredient_prices', 'ingredient_id', array_keys($prods), $date ?? Clock::today(), ['id', 'ingredient_id', 'package_price', 'package_content', 'package_unit', 'valid_from']);
        foreach ($prods as $id => $p) {
            $pr = $prices[$id] ?? null;
            $out[$id] = null;
            if (! $pr) {
                continue;
            }
            try {
                $base = Units::convertToDimension(Dec::of($pr->package_content), $pr->package_unit, Units::dimensionOf($p->package_unit), [
                    'densityKgPerL' => Costing::dn($p->density_kg_per_l), 'unitWeightKg' => Costing::dn($p->unit_weight_kg),
                ]);
                $out[$id] = $base->gt(0) ? Dec::of($pr->package_price)->div($base) : null;
            } catch (\Throwable) {
                $out[$id] = null;
            }
        }

        return $out;
    }

    /** Quantità lorda (con lo scarto) nell'unità base del prodotto, da una quantità in un'unità qualsiasi. */
    public static function toProductBase(object $p, Dec $qty, string $unit, bool $gross = true): ?Dec
    {
        try {
            $net = Units::convertToDimension($qty, $unit, Units::dimensionOf($p->package_unit), [
                'densityKgPerL' => Costing::dn($p->density_kg_per_l), 'unitWeightKg' => Costing::dn($p->unit_weight_kg),
            ]);
        } catch (\Throwable) {
            return null;
        }
        $y = Dec::of($p->edible_yield ?? '1');

        return $gross && $y->gt(0) && $y->lte(1) ? $net->div($y) : $net;
    }

    public static function record(string $cid, string $ingredientId, Dec $qty, string $baseUnit, string $kind, string $at, ?Dec $unitCost,
        ?string $refType, ?string $refId, ?string $label, ?string $note, ?string $userId): void
    {
        if ($qty->isZero()) {
            return;
        }
        DB::table('stock_movements')->insert([
            'id' => (string) Str::uuid(), 'company_id' => $cid, 'ingredient_id' => $ingredientId, 'moved_at' => $at,
            'qty' => $qty->toDecimalPlaces(6)->toFixed(6), 'base_unit' => $baseUnit, 'kind' => $kind,
            'unit_cost' => $unitCost?->toDecimalPlaces(6)->toFixed(6), 'ref_type' => $refType, 'ref_id' => $refId,
            'ref_label' => $label !== null ? mb_substr($label, 0, 200) : null, 'note' => $note !== null ? mb_substr($note, 0, 300) : null,
            'created_by' => $userId, 'created_at' => Clock::now(),
        ]);
    }

    /* ----------------------------------------------------------------------------------------------
     * Consumi delle ricette
     * ---------------------------------------------------------------------------------------------- */

    /**
     * Prodotti consumati da UNA porzione della ricetta, semilavorati compresi (quantità lorde, unità base del prodotto).
     * Null se la ricetta non dichiara le porzioni.
     *
     * @return array<string, Dec>|null
     */
    public static function recipePortion(string $cid, string $recipeId): ?array
    {
        $k = $cid.'|'.$recipeId;
        if (array_key_exists($k, self::$recipeCache)) {
            return self::$recipeCache[$k];
        }
        try {
            $v = Costing::computeValuation($cid, $recipeId, Clock::today());
        } catch (\Throwable $e) {
            Log::warning('stock recipe', ['recipe' => $recipeId, 'err' => $e->getMessage()]);

            return self::$recipeCache[$k] = null;
        }
        $portions = $v['portions'] ?? null;
        if (! $portions instanceof Dec || ! $portions->gt(0)) {
            return self::$recipeCache[$k] = null;
        }
        $out = [];
        self::walk($v, Dec::of('1')->div($portions), $out);

        return self::$recipeCache[$k] = $out;
    }

    private static function walk(array $v, Dec $mult, array &$out): void
    {
        foreach ($v['ingredientLines'] ?? [] as $l) {
            if (empty($l['ingredientId']) || ! ($l['grossBaseQuantity'] instanceof Dec)) {
                continue;
            }
            $q = $l['grossBaseQuantity']->times($mult);
            $out[$l['ingredientId']] = isset($out[$l['ingredientId']]) ? $out[$l['ingredientId']]->plus($q) : $q;
        }
        foreach ($v['subrecipeLines'] ?? [] as $l) {
            if (! empty($l['sub']) && $l['fraction'] instanceof Dec) {
                self::walk($l['sub'], $mult->times($l['fraction']), $out);
            }
        }
    }

    /**
     * Scarico di una vendita: ricetta (porzioni) o prodotto venduto così com'è (porzione in un'unità qualsiasi).
     *
     * @return array{lines: int, missing: ?string}
     */
    public static function unload(string $cid, string $kind, string $at, ?string $recipeId, ?string $ingredientId, ?string $portionQty, ?string $portionUnit,
        Dec $qty, string $refType, string $refId, string $label, ?string $userId): array
    {
        $need = [];
        if ($recipeId) {
            $per = self::recipePortion($cid, $recipeId);
            if ($per === null) {
                return ['lines' => 0, 'missing' => 'La ricetta non ha il numero di porzioni: non si può scaricare.'];
            }
            foreach ($per as $id => $q) {
                $need[$id] = $q->times($qty);
            }
        } elseif ($ingredientId) {
            $p = self::products($cid, [$ingredientId])[$ingredientId] ?? null;
            if (! $p) {
                return ['lines' => 0, 'missing' => 'Prodotto non trovato.'];
            }
            $base = self::toProductBase($p, Dec::of($portionQty ?: '1'), $portionUnit ?: $p->package_unit, false);
            if ($base === null) {
                return ['lines' => 0, 'missing' => 'Porzione non convertibile nell’unità del prodotto.'];
            }
            $need[$ingredientId] = $base->times($qty);
        }
        $prods = self::products($cid, array_keys($need));
        $costs = self::unitCosts($cid, array_keys($need));
        $n = 0;
        foreach ($need as $id => $q) {
            if (! isset($prods[$id])) {
                continue;
            }
            self::record($cid, $id, $q->neg(), self::baseUnit($prods[$id]->package_unit), $kind, $at, $costs[$id] ?? null, $refType, $refId, $label, null, $userId);
            $n++;
        }

        return ['lines' => $n, 'missing' => null];
    }

    /* ----------------------------------------------------------------------------------------------
     * Carichi dalle fatture
     * ---------------------------------------------------------------------------------------------- */

    /**
     * @param  list<array{ingredientId: string, qty: string, unit: string, n: int, price: ?string}>  $loads  quantità nell'unità indicata
     */
    public static function invoiceLoads(string $cid, object $inv, array $loads, ?string $userId): int
    {
        if (! $loads || ! self::active($cid)) {
            return 0;
        }
        $started = (string) self::startedAt($cid);
        $at = max((string) $inv->invoice_date.' 12:00:00.000', $started);
        if ((string) $inv->invoice_date < substr($started, 0, 10)) {
            return 0; // fattura precedente all'avvio: la merce era già nel primo inventario
        }
        $prods = self::products($cid, array_column($loads, 'ingredientId'));
        $label = 'Fattura '.$inv->supplier_name.' n. '.$inv->number;
        $n = 0;
        foreach ($loads as $l) {
            $p = $prods[$l['ingredientId']] ?? null;
            if (! $p) {
                continue;
            }
            $note = 'riga '.$l['n'];
            if (DB::table('stock_movements')->where('company_id', $cid)->where('ref_type', 'supplier_invoice')->where('ref_id', $inv->id)
                ->where('ingredient_id', $p->id)->where('note', $note)->exists()) {
                continue; // già caricata (fattura confermata in due tempi)
            }
            $base = self::toProductBase($p, Dec::of($l['qty']), $l['unit'], false);
            if ($base === null || ! $base->gt(0)) {
                continue;
            }
            $cost = $l['price'] !== null ? Dec::of($l['price'])->div($base) : null;
            self::record($cid, $p->id, $base, self::baseUnit($p->package_unit), 'invoice', $at, $cost, 'supplier_invoice', $inv->id, $label, $note, $userId);
            $n++;
        }

        return $n;
    }

    /* ----------------------------------------------------------------------------------------------
     * Comande
     * ---------------------------------------------------------------------------------------------- */

    /** Come syncOrders, ma un errore del magazzino non blocca mai la comanda. */
    public static function syncOrdersSafe(string $cid): void
    {
        try {
            self::syncOrders($cid);
        } catch (\Throwable $e) {
            Log::error('stock sync orders', ['company' => $cid, 'err' => $e->getMessage()]);
        }
    }

    /** Scarica le righe inviate in cucina e storna quelle annullate dopo l'invio. Idempotente. */
    public static function syncOrders(string $cid): int
    {
        if (! self::active($cid)) {
            return 0;
        }
        $started = (string) self::startedAt($cid);
        $done = 0;
        $mark = fn (string $id, string $kind) => DB::table('stock_order_marks')->insertOrIgnore(['order_item_id' => $id, 'kind' => $kind, 'company_id' => $cid, 'created_at' => Clock::now()]);
        $rows = DB::table('order_items as o')
            ->leftJoin('menu_items as m', 'm.id', '=', 'o.menu_item_id')
            ->where('o.company_id', $cid)->whereNotNull('o.sent_at')->where('o.sent_at', '>=', $started)
            ->whereNotExists(fn ($q) => $q->from('stock_order_marks as k')->whereColumn('k.order_item_id', 'o.id')->where('k.kind', 'sale'))
            ->limit(500)
            ->get(['o.id', 'o.recipe_id', 'o.ingredient_id', 'o.name', 'o.qty', 'o.sent_at', 'o.waiter_id', 'm.portion_qty', 'm.portion_unit']);
        foreach ($rows as $r) {
            DB::transaction(function () use ($cid, $r, $mark) {
                self::unload($cid, 'sale', (string) $r->sent_at, $r->recipe_id, $r->ingredient_id, $r->portion_qty, $r->portion_unit,
                    Dec::of((string) $r->qty), 'order_item', $r->id, 'Venduti '.$r->qty.' × '.$r->name, $r->waiter_id);
                $mark($r->id, 'sale');
            });
            $done++;
        }
        // annullate dopo l'invio: storno di quanto scaricato
        $cancelled = DB::table('order_items as o')->where('o.company_id', $cid)->where('o.status', 'cancelled')->whereNotNull('o.sent_at')
            ->where('o.sent_at', '>=', $started)
            ->whereExists(fn ($q) => $q->from('stock_order_marks as k')->whereColumn('k.order_item_id', 'o.id')->where('k.kind', 'sale'))
            ->whereNotExists(fn ($q) => $q->from('stock_order_marks as k')->whereColumn('k.order_item_id', 'o.id')->where('k.kind', 'cancel'))
            ->limit(500)->get(['o.id', 'o.name', 'o.qty', 'o.cancelled_at']);
        foreach ($cancelled as $r) {
            DB::transaction(function () use ($cid, $r, $mark) {
                foreach (DB::table('stock_movements')->where('ref_type', 'order_item')->where('ref_id', $r->id)->where('kind', 'sale')->get() as $m) {
                    self::record($cid, $m->ingredient_id, Dec::of($m->qty)->neg(), $m->base_unit, 'sale_cancel', (string) ($r->cancelled_at ?? Clock::now()),
                        $m->unit_cost !== null ? Dec::of($m->unit_cost) : null, 'order_item', $r->id, 'Annullati '.$r->qty.' × '.$r->name, null, null);
                }
                $mark($r->id, 'cancel');
            });
            $done++;
        }

        return $done;
    }

    /* ----------------------------------------------------------------------------------------------
     * Giacenze
     * ---------------------------------------------------------------------------------------------- */

    /** @return array<string, Dec> giacenza per prodotto (unità base) */
    public static function levels(string $cid, ?array $ids = null, ?string $until = null): array
    {
        $started = self::startedAt($cid);
        if ($started === null) {
            return [];
        }
        $q = DB::table('stock_movements')->where('company_id', $cid)->where('moved_at', '>=', $started);
        if ($ids !== null) {
            $q->whereIn('ingredient_id', $ids ?: ['-']);
        }
        if ($until !== null) {
            $q->where('moved_at', '<=', $until);
        }
        $out = [];
        foreach ($q->groupBy('ingredient_id')->get(['ingredient_id', DB::raw('SUM(qty) as q')]) as $r) {
            $out[$r->ingredient_id] = Dec::of((string) $r->q);
        }

        return $out;
    }
}
