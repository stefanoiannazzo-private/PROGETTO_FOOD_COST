<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\Costing\Dec;
use App\Support\AppError;
use App\Support\Clock;
use App\Support\Validation\S;
use App\Support\Validation\Schema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * NUOVO (D45) — Menu degustazione: un livello sopra le ricette.
 * Righe: ricette (porzioni a persona), prodotti venduti così come sono (bevande, a persona) e costi extra
 * (a persona o a evento, divisi per le persone del calcolo). Il costo a persona somma ingredienti, energia e
 * manodopera delle ricette come nella scheda della ricetta.
 */
final class Menus
{
    public const KINDS = ['restaurant' => 'Ristorante', 'catering' => 'Catering', 'shop' => 'Gastronomia e macelleria'];

    public static function schema(): Schema
    {
        return S::object([
            'name' => S::reqText('Il nome del menu', 160),
            'kind' => S::enum(array_keys(self::KINDS))->default('restaurant'),
            'description' => S::optText(2000),
            'pricePerPerson' => S::decOpt(['min' => 0, 'label' => 'Il prezzo a persona']),
            'vatPercent' => S::decOpt(['min' => 0, 'max' => 100, 'label' => 'L’IVA'])->transform(fn ($v) => $v ?? '10'),
            'minGuests' => S::int(1, 5000)->nullable()->optional(),
            'defaultGuests' => S::int(1, 5000)->nullable()->optional(),
            'validFrom' => S::isoDate()->nullable()->optional(),
            'validTo' => S::isoDate()->nullable()->optional(),
            'pdfNotes' => S::optText(1000),
            'items' => S::array(S::object([
                'course' => S::reqText('La portata', 60),
                'kind' => S::enum(['recipe', 'ingredient', 'extra']),
                'recipeId' => S::uuid()->nullable()->optional(),
                'ingredientId' => S::uuid()->nullable()->optional(),
                'label' => S::optText(160),
                'note' => S::optText(300),
                'quantity' => S::decOpt(['gt' => 0, 'label' => 'La quantità a persona']),
                'unit' => S::measureUnit()->nullable()->optional(),
                'amount' => S::decOpt(['min' => 0, 'label' => 'L’importo']),
                'per' => S::enum(['person', 'event'])->nullable()->optional(),
                'showInPdf' => S::bool()->default(true),
            ])->refine(fn ($i) => match ($i['kind']) {
                'recipe' => ! empty($i['recipeId']),
                'ingredient' => ! empty($i['ingredientId']) && ! empty($i['unit']),
                default => ! empty($i['label']),
            }, 'Riga incompleta: scegli la ricetta o il prodotto (per un costo extra scrivi il nome).'))->max(120)->default([]),
        ])->refine(fn ($b) => empty($b['validFrom']) || empty($b['validTo']) || $b['validFrom'] <= $b['validTo'], 'La data di fine viene prima di quella di inizio.', ['validTo']);
    }

    /** Ricette e prodotti devono essere dell'azienda. */
    public static function validateRefs(string $cid, array $b): void
    {
        $rec = array_values(array_unique(array_filter(array_map(fn ($i) => $i['kind'] === 'recipe' ? $i['recipeId'] : null, $b['items']))));
        $ing = array_values(array_unique(array_filter(array_map(fn ($i) => $i['kind'] === 'ingredient' ? $i['ingredientId'] : null, $b['items']))));
        if ($rec && DB::table('recipes')->where('company_id', $cid)->whereIn('id', $rec)->count() !== count($rec)) {
            throw AppError::badRequest('invalid_reference', 'Una o più ricette non esistono in questa azienda.');
        }
        if ($ing && DB::table('ingredients')->where('company_id', $cid)->whereIn('id', $ing)->count() !== count($ing)) {
            throw AppError::badRequest('invalid_reference', 'Uno o più prodotti non esistono in questa azienda.');
        }
    }

    public static function columns(array $b): array
    {
        return [
            'name' => $b['name'], 'kind' => $b['kind'], 'description' => $b['description'] ?? null,
            'price_per_person' => $b['pricePerPerson'] ?? null, 'vat_percent' => $b['vatPercent'],
            'min_guests' => $b['minGuests'] ?? null, 'default_guests' => $b['defaultGuests'] ?? null,
            'valid_from' => $b['validFrom'] ?? null, 'valid_to' => $b['validTo'] ?? null, 'pdf_notes' => $b['pdfNotes'] ?? null,
        ];
    }

    public static function saveItems(string $cid, string $menuId, array $items): void
    {
        DB::table('tasting_menu_items')->where('menu_id', $menuId)->delete();
        $rows = [];
        foreach (array_values($items) as $i => $it) {
            $kind = $it['kind'];
            $rows[] = [
                'id' => (string) Str::uuid(), 'company_id' => $cid, 'menu_id' => $menuId, 'position' => $i,
                'course' => $it['course'], 'kind' => $kind,
                'recipe_id' => $kind === 'recipe' ? $it['recipeId'] : null,
                'ingredient_id' => $kind === 'ingredient' ? $it['ingredientId'] : null,
                'label' => $it['label'] ?? null, 'note' => $it['note'] ?? null,
                'quantity' => $kind === 'extra' ? null : ($it['quantity'] ?? ($kind === 'recipe' ? '1' : null)),
                'unit' => $kind === 'ingredient' ? $it['unit'] : null,
                'amount' => $kind === 'extra' ? ($it['amount'] ?? null) : null,
                'per' => $kind === 'extra' ? ($it['per'] ?? 'person') : null,
                'show_in_pdf' => $kind === 'extra' ? false : ($it['showInPdf'] ?? true),
            ];
        }
        if ($rows) {
            DB::table('tasting_menu_items')->insert($rows);
        }
    }

    public static function find(string $cid, string $id): object
    {
        $m = DB::table('tasting_menus')->where('company_id', $cid)->where('id', $id)->first();
        if (! $m) {
            throw AppError::notFound('Menu');
        }

        return $m;
    }

    /** Righe salvate nel formato dell'editor, con il nome di ricette e prodotti. */
    public static function items(string $cid, string $menuId): array
    {
        $rows = DB::table('tasting_menu_items as i')
            ->leftJoin('recipes as r', 'r.id', '=', 'i.recipe_id')
            ->leftJoin('ingredients as g', 'g.id', '=', 'i.ingredient_id')
            ->where('i.company_id', $cid)->where('i.menu_id', $menuId)->orderBy('i.position')
            ->get(['i.*', 'r.title as recipe_title', 'r.code as recipe_code', 'r.status as recipe_status', 'g.name as ing_name', 'g.code as ing_code', 'g.archived_at as ing_archived']);

        return $rows->map(fn ($i) => [
            'course' => $i->course, 'kind' => $i->kind, 'recipeId' => $i->recipe_id, 'ingredientId' => $i->ingredient_id,
            'label' => $i->label, 'note' => $i->note,
            'quantity' => $i->quantity !== null ? Dec::of($i->quantity)->toFixed() : null, 'unit' => $i->unit,
            'amount' => $i->amount !== null ? Dec::of($i->amount)->toFixed() : null, 'per' => $i->per, 'showInPdf' => (bool) $i->show_in_pdf,
            'ref' => $i->kind === 'recipe' ? ['name' => $i->recipe_title, 'code' => $i->recipe_code, 'archived' => $i->recipe_status === 'archived']
                : ($i->kind === 'ingredient' ? ['name' => $i->ing_name, 'code' => $i->ing_code, 'archived' => $i->ing_archived !== null] : null),
        ])->all();
    }

    /** Nome mostrato nel menu: quello scritto sulla riga oppure il nome della ricetta/prodotto. */
    public static function displayName(array $it): string
    {
        $l = trim((string) ($it['label'] ?? ''));

        return $l !== '' ? $l : (string) ($it['ref']['name'] ?? '');
    }

    /**
     * Costi del menu per $guests persone. Le righe in ingresso sono nel formato di items() (con 'ref').
     * @return array{perPerson: array, lines: list<array>, complete: bool, issues: list<string>, guests: int, price: ?array, totalForGuests: array}
     */
    public static function costs(string $cid, array $items, int $guests, ?string $price, string $vat, ?string $date = null): array
    {
        $date ??= Clock::today();
        $guests = max(1, $guests);
        $recIds = array_values(array_unique(array_filter(array_map(fn ($i) => $i['kind'] === 'recipe' ? $i['recipeId'] : null, $items))));
        $vals = $recIds ? Costing::currentValuations($cid, $recIds, $date) : [];
        $sum = ['ingredients' => Dec::zero(), 'energy' => Dec::zero(), 'labor' => Dec::zero(), 'extras' => Dec::zero()];
        $lines = [];
        $issues = [];
        foreach ($items as $idx => $it) {
            $name = self::displayName($it);
            $line = ['index' => $idx, 'cost' => null, 'unitCost' => null, 'issue' => null];
            if ($it['kind'] === 'recipe') {
                $v = $vals[$it['recipeId']] ?? null;
                $portions = $v && isset($v['portions']) ? Dec::of($v['portions']) : null;
                $qty = Dec::of($it['quantity'] ?? '1');
                if (! $v || ! $portions || ! $portions->gt(0)) {
                    $line['issue'] = "«{$name}»: indica nella ricetta quante porzioni rende.";
                } else {
                    $p = [
                        'ingredients' => Dec::of($v['expanded']['ingredients'])->div($portions),
                        'energy' => Dec::of($v['expanded']['energy'])->div($portions),
                        'labor' => Dec::of($v['expanded']['labor'])->div($portions),
                    ];
                    foreach ($p as $k => $x) {
                        $sum[$k] = $sum[$k]->plus($x->times($qty));
                    }
                    $unit = $p['ingredients']->plus($p['energy'])->plus($p['labor']);
                    $line['unitCost'] = $unit->toFixed();
                    $line['cost'] = $unit->times($qty)->toFixed();
                    if (empty($v['complete'])) {
                        $line['issue'] = "«{$name}»: il costo della ricetta è incompleto (mancano prezzi o dati).";
                    }
                }
            } elseif ($it['kind'] === 'ingredient') {
                $c = $it['quantity'] ? Costing::ingredientPortionCost($cid, $it['ingredientId'], $it['quantity'], (string) $it['unit'], $date) : null;
                if ($c === null) {
                    $line['issue'] = $it['quantity'] ? "«{$name}»: manca il prezzo del prodotto o l’unità non è convertibile." : "«{$name}»: indica la quantità a persona.";
                } else {
                    $sum['ingredients'] = $sum['ingredients']->plus($c);
                    $line['cost'] = $c->toFixed();
                }
            } else {
                $amount = $it['amount'] !== null && $it['amount'] !== '' ? Dec::of($it['amount']) : Dec::zero();
                $c = ($it['per'] ?? 'person') === 'event' ? $amount->div($guests) : $amount;
                $sum['extras'] = $sum['extras']->plus($c);
                $line['cost'] = $c->toFixed();
            }
            if ($line['issue']) {
                $issues[] = $line['issue'];
            }
            $lines[] = $line;
        }
        $total = $sum['ingredients']->plus($sum['energy'])->plus($sum['labor'])->plus($sum['extras']);
        $money = fn (Dec $d) => $d->toDecimalPlaces(4)->toFixed();
        $per = array_map($money, $sum) + ['total' => $money($total)];
        $priceOut = null;
        $for = ['cost' => $money($total->times($guests)), 'revenue' => null, 'revenueNet' => null, 'margin' => null];
        if ($price !== null && $price !== '') {
            $gross = Dec::of($price);
            $net = $gross->div(Dec::one()->plus(Dec::of($vat)->div(100)));
            $priceOut = [
                'gross' => $money($gross), 'net' => $money($net), 'vat' => $money($gross->minus($net)),
                'margin' => $money($net->minus($total)),
                'costPercent' => $net->gt(0) ? $total->div($net)->times(100)->toDecimalPlaces(1)->toFixed() : null,
                'foodCostPercent' => $net->gt(0) ? $sum['ingredients']->div($net)->times(100)->toDecimalPlaces(1)->toFixed() : null,
            ];
            $for = ['cost' => $money($total->times($guests)), 'revenue' => $money($gross->times($guests)), 'revenueNet' => $money($net->times($guests)), 'margin' => $money($net->minus($total)->times($guests))];
        }

        return ['guests' => $guests, 'perPerson' => $per, 'lines' => $lines, 'complete' => ! $issues, 'issues' => array_values(array_unique($issues)), 'price' => $priceOut, 'totalForGuests' => $for];
    }

    public static function guestsFor(object $m, ?int $asked = null): int
    {
        return $asked ?? (int) ($m->default_guests ?? $m->min_guests ?? 10);
    }

    public static function row(object $m): array
    {
        return [
            'id' => $m->id, 'name' => $m->name, 'kind' => $m->kind, 'kindLabel' => self::KINDS[$m->kind] ?? $m->kind,
            'description' => $m->description,
            'pricePerPerson' => $m->price_per_person !== null ? Dec::of($m->price_per_person)->toFixed(2) : null,
            'vatPercent' => Dec::of($m->vat_percent)->toFixed(),
            'minGuests' => $m->min_guests !== null ? (int) $m->min_guests : null, 'defaultGuests' => $m->default_guests !== null ? (int) $m->default_guests : null,
            'validFrom' => $m->valid_from, 'validTo' => $m->valid_to, 'pdfNotes' => $m->pdf_notes, 'status' => $m->status,
            'updatedAt' => $m->updated_at,
        ];
    }

    /* ------------------------------- logo ------------------------------- */

    /** @return array{data:string,w:int,h:int}|null JPEG del logo */
    public static function logo(string $cid): ?array
    {
        $b = DB::table('company_branding')->where('company_id', $cid)->first();
        if (! $b || ! $b->logo) {
            return null;
        }
        $data = base64_decode($b->logo, true);

        return $data === false ? null : ['data' => $data, 'w' => (int) $b->logo_width, 'h' => (int) $b->logo_height];
    }

    /**
     * Normalizza un'immagine caricata (PNG, JPEG, WebP, GIF) in JPEG su fondo bianco, al massimo 800 px.
     * @return array{data:string,w:int,h:int}
     */
    public static function normalizeLogo(string $bytes): array
    {
        $info = @getimagesizefromstring($bytes);
        if (! $info || ! in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP, IMAGETYPE_GIF], true)) {
            throw AppError::badRequest('bad_image', 'Formato non riconosciuto: usa un’immagine PNG o JPEG.');
        }
        [$w, $h] = [(int) $info[0], (int) $info[1]];
        if ($w < 16 || $h < 16 || $w > 6000 || $h > 6000) {
            throw AppError::badRequest('bad_image', 'Dimensioni del logo non valide.');
        }
        if (! function_exists('imagecreatefromstring')) {
            if ($info[2] !== IMAGETYPE_JPEG) {
                throw AppError::badRequest('bad_image', 'Su questo server il logo va caricato in JPEG.');
            }

            return ['data' => $bytes, 'w' => $w, 'h' => $h];
        }
        $src = @imagecreatefromstring($bytes);
        if (! $src) {
            throw AppError::badRequest('bad_image', 'Immagine danneggiata o non leggibile.');
        }
        $scale = min(1, 800 / max($w, $h));
        $nw = max(1, (int) round($w * $scale));
        $nh = max(1, (int) round($h * $scale));
        $dst = imagecreatetruecolor($nw, $nh);
        imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));
        imagealphablending($dst, true);
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
        ob_start();
        imagejpeg($dst, null, 90);
        $out = (string) ob_get_clean();
        imagedestroy($src);
        imagedestroy($dst);

        return ['data' => $out, 'w' => $nw, 'h' => $nh];
    }
}
