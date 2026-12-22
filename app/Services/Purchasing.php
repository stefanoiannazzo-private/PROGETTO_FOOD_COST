<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\Costing\Dec;
use App\Support\Clock;
use Illuminate\Support\Facades\DB;

/**
 * NUOVO (D57) — Ordini ai fornitori: prodotti ordinabili e anagrafica dei fornitori.
 *
 * - Ordinabile = prodotto non archiviato con almeno un prezzo (acquistato almeno una volta).
 * - Fornitore del prodotto = quello del prodotto, altrimenti quello dell'ultimo prezzo.
 * - Unità d'ordine (vendita minima) = la confezione dell'ultimo prezzo: «cartone 6 kg», «confezione 12 pz».
 * - Prezzo = quello dell'ultimo acquisto (indicativo, IVA esclusa).
 * - Codice articolo del fornitore, se noto, dagli abbinamenti delle fatture (riga con codice).
 */
final class Purchasing
{
    public const NO_SUPPLIER = 'Senza fornitore';

    /**
     * @return array<string, array{id:string, name:string, category:?string, supplier:?string, packLabel:string, packContent:string,
     *   packUnit:string, purchaseUnit:string, packPrice:?string, unitPrice:?string, lastPurchase:string, supplierCode:?string}>
     */
    public static function products(string $cid, ?array $onlyIds = null): array
    {
        $prods = DB::table('ingredients')->where('company_id', $cid)->whereNull('archived_at')
            ->when($onlyIds !== null, fn ($q) => $q->whereIn('id', $onlyIds ?: ['-']))
            ->orderBy('name')->get(['id', 'name', 'category', 'supplier', 'purchase_unit']);
        if ($prods->isEmpty()) {
            return [];
        }
        $last = \App\Services\Costing::latestAt('ingredient_prices', 'ingredient_id', $prods->pluck('id')->all(), Clock::today(),
            ['ingredient_id', 'package_price', 'package_content', 'package_unit', 'valid_from', 'supplier']);
        $codes = [];
        foreach (DB::table('invoice_line_maps')->where('company_id', $cid)->where('action', 'product')->where('match_key', 'like', 'c:%')
            ->whereIn('ingredient_id', array_keys($last) ?: ['-'])->orderByDesc('updated_at')->get(['ingredient_id', 'match_key']) as $m) {
            $codes[$m->ingredient_id] ??= mb_strtoupper(mb_substr($m->match_key, 2));
        }
        $out = [];
        foreach ($prods as $p) {
            $pr = $last[$p->id] ?? null;
            if (! $pr) {
                continue;
            }
            $supplier = trim((string) ($p->supplier ?: $pr->supplier ?: '')) ?: null;
            $content = Dec::of($pr->package_content);
            $out[$p->id] = [
                'id' => $p->id,
                'name' => $p->name,
                'category' => $p->category,
                'supplier' => $supplier,
                'packLabel' => self::packLabel((string) $p->purchase_unit, $content, (string) $pr->package_unit),
                'packContent' => $content->toFixed(3),
                'packUnit' => (string) $pr->package_unit,
                'purchaseUnit' => self::purchaseUnit((string) $p->purchase_unit, $content, (string) $pr->package_unit),
                'packPrice' => Dec::of($pr->package_price)->toFixed(2),
                ...self::unitPrice(Dec::of($pr->package_price), $content, (string) $pr->package_unit),
                'lastPurchase' => substr((string) $pr->valid_from, 0, 10),
                'supplierCode' => $codes[$p->id] ?? null,
            ];
        }

        return $out;
    }

    /** Prezzo per kg, litro o pezzo (grammi, ml e cl si riportano a kg e litri). */
    private static function unitPrice(Dec $price, Dec $content, string $unit): array
    {
        if (! $content->gt(0)) {
            return ['unitPrice' => null, 'unitPriceUnit' => null];
        }
        [$factor, $base] = match ($unit) {
            'g' => ['0.001', 'kg'], 'ml' => ['0.001', 'l'], 'cl' => ['0.01', 'l'], default => ['1', $unit],
        };

        return ['unitPrice' => $price->div($content->times($factor))->toFixed(2), 'unitPriceUnit' => $base];
    }

    /** «cartone 6 kg», «confezione 12 pz»; se la confezione è 1 kg/l/pz venduta a peso o a pezzo: «kg», «pz». */
    public static function packLabel(string $purchaseUnit, Dec $content, string $unit): string
    {
        $pu = self::purchaseUnit($purchaseUnit, $content, $unit);
        if ($content->eq(1) && ($pu === $unit || in_array(mb_strtolower($pu), ['kg', 'l', 'pz', 'pezzo', 'litro', 'chilo'], true))) {
            return $unit;
        }

        return $pu.' '.self::num($content).' '.$unit;
    }

    public static function purchaseUnit(string $purchaseUnit, Dec $content, string $unit): string
    {
        $pu = trim(mb_strtolower($purchaseUnit));

        return $pu !== '' ? $pu : ($content->eq(1) ? $unit : 'confezione');
    }

    public static function num(Dec|string $v): string
    {
        $s = rtrim(rtrim(Dec::of($v)->toFixed(3), '0'), '.');

        return str_replace('.', ',', $s);
    }

    /**
     * Fornitori conosciuti: dai prodotti (anche archiviati non contano), dagli ultimi prezzi e dall'anagrafica.
     *
     * @return array<string, array{name:string, vat:?string, agentName:?string, email:?string, phone:?string, notes:?string}>
     */
    public static function suppliers(string $cid, array $products): array
    {
        $names = [];
        foreach ($products as $p) {
            if ($p['supplier']) {
                $names[mb_strtolower($p['supplier'])] ??= $p['supplier'];
            }
        }
        $rows = DB::table('suppliers')->where('company_id', $cid)->get();
        foreach ($rows as $r) {
            $names[mb_strtolower($r->name)] ??= $r->name;
        }
        $byName = [];
        foreach ($rows as $r) {
            $byName[mb_strtolower($r->name)] = $r;
        }
        $vats = [];
        foreach (DB::table('supplier_invoices')->where('company_id', $cid)->orderBy('created_at')->get(['supplier_name', 'supplier_vat']) as $i) {
            $vats[mb_strtolower(trim((string) $i->supplier_name))] = $i->supplier_vat;
        }
        // agente più recente registrato sui prezzi, come suggerimento se l'anagrafica è vuota
        $agents = [];
        foreach (DB::table('ingredient_prices')->where('company_id', $cid)->whereNotNull('agent_name')->where('agent_name', '<>', '')
            ->orderBy('valid_from')->get(['supplier', 'agent_name']) as $a) {
            if ($a->supplier) {
                $agents[mb_strtolower(trim($a->supplier))] = $a->agent_name;
            }
        }
        $out = [];
        foreach ($names as $k => $name) {
            $r = $byName[$k] ?? null;
            $out[$k] = [
                'name' => $name,
                'vat' => $vats[$k] ?? null,
                'agentName' => $r->agent_name ?? null,
                'suggestedAgent' => ($r->agent_name ?? null) ? null : ($agents[$k] ?? null),
                'email' => $r->email ?? null,
                'phone' => $r->phone ?? null,
                'notes' => $r->notes ?? null,
            ];
        }
        uasort($out, fn ($a, $b) => strcasecmp($a['name'], $b['name']));

        return $out;
    }

    /** Nome del fornitore così come è registrato (stesse maiuscole), oppure null se non esiste. */
    public static function knownSupplier(string $cid, string $name): ?string
    {
        $name = trim($name);
        if ($name === '') {
            return null;
        }
        $hit = DB::table('suppliers')->where('company_id', $cid)->where('name', $name)->value('name')
            ?? DB::table('ingredients')->where('company_id', $cid)->where('supplier', $name)->value('supplier')
            ?? DB::table('ingredient_prices')->where('company_id', $cid)->where('supplier', $name)->value('supplier');

        return $hit !== null ? (string) $hit : null;
    }
}
