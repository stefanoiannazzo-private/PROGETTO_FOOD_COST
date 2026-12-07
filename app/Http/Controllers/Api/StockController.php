<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\Costing\Dec;
use App\Domain\Costing\Units;
use App\Http\Controllers\Controller;
use App\Http\Requests\Schemas;
use App\Services\Audit;
use App\Services\Stock;
use App\Support\AppError;
use App\Support\Clock;
use App\Support\Validation\S;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * NUOVO (D49) — Magazzino: giacenze, movimenti, carichi e sprechi a mano, scorta minima, inventari,
 * differenze, vendite registrate a mano o da CSV (per chi non usa le comande).
 */
final class StockController extends Controller
{
    private const PERM = 'ingredients.manage';

    private const KINDS = ['invoice' => 'Carico da fattura', 'sale' => 'Vendita', 'sale_cancel' => 'Vendita annullata', 'manual_sale' => 'Vendita registrata',
        'manual_in' => 'Carico a mano', 'waste' => 'Spreco', 'inventory' => 'Rettifica da inventario'];

    /* ------------------------------------------------------------------ giacenze */

    public function summary(Request $req): array
    {
        $ctx = $this->requireCompany($req, self::PERM);
        $q = $this->parseQuery($req, Schemas::listQuery([
            'filter' => S::enum(['all', 'low', 'stocked', 'negative'])->default('all'),
        ]));
        $cid = $ctx->companyId();
        Stock::syncOrdersSafe($cid);
        $started = Stock::startedAt($cid);
        $showCosts = $ctx->can('costs.read');
        $levels = Stock::levels($cid);
        $prods = DB::table('ingredients')->where('company_id', $cid)->whereNull('archived_at')
            ->when($q['q'] ?? null, fn ($w, $s) => $w->where(fn ($x) => $x->where('name', 'like', "%{$s}%")->orWhere('code', 'like', "%{$s}%")))
            ->when($q['category'] ?? null, fn ($w, $c) => $w->where('category', $c))
            ->orderBy('name')->get(['id', 'code', 'name', 'category', 'package_unit', 'min_stock', 'non_food', 'resale']);
        $costs = $showCosts ? Stock::unitCosts($cid, $prods->pluck('id')->all()) : [];
        $rows = [];
        $value = Dec::zero();
        $low = 0;
        foreach ($prods as $p) {
            $lvl = $levels[$p->id] ?? Dec::zero();
            $min = $p->min_stock !== null ? Dec::of($p->min_stock) : null;
            $isLow = $min !== null && $lvl->lt($min);
            $low += $isLow ? 1 : 0;
            $val = isset($costs[$p->id]) && $costs[$p->id] !== null && $lvl->gt(0) ? $lvl->times($costs[$p->id]) : null;
            if ($val) {
                $value = $value->plus($val);
            }
            $ok = match ($q['filter']) {
                'low' => $isLow,
                'stocked' => ! $lvl->isZero(),
                'negative' => $lvl->lt(0),
                default => true,
            };
            if (! $ok) {
                continue;
            }
            $rows[] = [
                'id' => $p->id, 'code' => $p->code, 'name' => $p->name, 'category' => $p->category,
                'unit' => Stock::baseUnit($p->package_unit), 'qty' => $lvl->toDecimalPlaces(3)->toFixed(),
                'minStock' => $min?->toDecimalPlaces(3)->toFixed(), 'low' => $isLow,
                'value' => $val?->toDecimalPlaces(2)->toFixed(2), 'unitCost' => isset($costs[$p->id]) ? $costs[$p->id]?->toDecimalPlaces(4)->toFixed() : null,
            ];
        }
        $total = count($rows);
        $page = array_slice($rows, ($q['page'] - 1) * $q['pageSize'], $q['pageSize']);

        return [
            'started' => $started ? Clock::iso($started) : null,
            'openCount' => DB::table('stock_counts')->where('company_id', $cid)->where('status', 'open')->value('id'),
            'data' => $page,
            'meta' => ['total' => $total, 'page' => $q['page'], 'pageSize' => $q['pageSize'], 'value' => $showCosts ? $value->toDecimalPlaces(2)->toFixed(2) : null, 'low' => $low],
        ];
    }

    public function minStock(Request $req, string $id): array
    {
        $ctx = $this->requireCompany($req, self::PERM);
        $b = $this->parseBody($req, S::object(['minStock' => S::decOpt(['min' => 0, 'label' => 'La scorta minima'])]));
        $n = DB::table('ingredients')->where('company_id', $ctx->companyId())->where('id', $this->uuid($id))
            ->update(['min_stock' => $b['minStock'] !== null ? Dec::of($b['minStock'])->toFixed(6) : null]);
        if (! $n) {
            throw AppError::notFound('Prodotto');
        }

        return ['ok' => true];
    }

    /* ------------------------------------------------------------------ movimenti */

    public function movements(Request $req): array
    {
        $ctx = $this->requireCompany($req, self::PERM);
        $q = $this->parseQuery($req, Schemas::listQuery([
            'ingredientId' => S::uuid()->optional(),
            'kind' => S::enum(['all', ...array_keys(self::KINDS)])->default('all'),
            'from' => S::isoDate()->optional(),
            'to' => S::isoDate()->optional(),
        ]));
        $cid = $ctx->companyId();
        $showCosts = $ctx->can('costs.read');
        $w = DB::table('stock_movements as m')->join('ingredients as i', 'i.id', '=', 'm.ingredient_id')->where('m.company_id', $cid)
            ->when($q['ingredientId'] ?? null, fn ($x, $v) => $x->where('m.ingredient_id', $v))
            ->when($q['kind'] !== 'all', fn ($x) => $x->where('m.kind', $q['kind']))
            ->when($q['from'] ?? null, fn ($x, $v) => $x->where('m.moved_at', '>=', $v.' 00:00:00'))
            ->when($q['to'] ?? null, fn ($x, $v) => $x->where('m.moved_at', '<=', $v.' 23:59:59.999'))
            ->when($q['q'] ?? null, fn ($x, $s) => $x->where(fn ($y) => $y->where('i.name', 'like', "%{$s}%")->orWhere('m.ref_label', 'like', "%{$s}%")));
        $total = (clone $w)->count();
        $rows = $w->orderByDesc('m.moved_at')->orderByDesc('m.created_at')->limit($q['pageSize'])->offset(($q['page'] - 1) * $q['pageSize'])
            ->get(['m.*', 'i.name']);

        return [
            'data' => $rows->map(fn ($m) => [
                'id' => $m->id, 'ingredientId' => $m->ingredient_id, 'name' => $m->name, 'at' => Clock::iso($m->moved_at),
                'qty' => Dec::of($m->qty)->toDecimalPlaces(3)->toFixed(), 'unit' => $m->base_unit, 'kind' => $m->kind, 'kindLabel' => self::KINDS[$m->kind] ?? $m->kind,
                'label' => $m->ref_label, 'note' => $m->note, 'refType' => $m->ref_type, 'refId' => $m->ref_id,
                'value' => $showCosts && $m->unit_cost !== null ? Dec::of($m->qty)->times(Dec::of($m->unit_cost))->toDecimalPlaces(2)->toFixed(2) : null,
            ])->all(),
            'meta' => ['total' => $total, 'page' => $q['page'], 'pageSize' => $q['pageSize']],
        ];
    }

    /** Carico a mano o spreco. */
    public function addMovement(Request $req): array
    {
        $ctx = $this->requireCompany($req, self::PERM);
        $b = $this->parseBody($req, S::object([
            'ingredientId' => S::uuid(),
            'kind' => S::enum(['manual_in', 'waste']),
            'qty' => S::dec(['gt' => 0, 'label' => 'La quantità']),
            'unit' => S::measureUnit(),
            'note' => S::optText(300),
            'date' => S::isoDate()->optional(),
        ]));
        $cid = $ctx->companyId();
        $this->requireStarted($cid);
        $p = Stock::products($cid, [$b['ingredientId']])[$b['ingredientId']] ?? null;
        if (! $p) {
            throw AppError::notFound('Prodotto');
        }
        $base = Stock::toProductBase($p, Dec::of($b['qty']), $b['unit'], false);
        if ($base === null) {
            throw AppError::badRequest('unit_conversion', 'Unità non convertibile in quella del prodotto ('.Stock::baseUnit($p->package_unit).'): indica il peso del pezzo nella scheda del prodotto.');
        }
        $at = ! empty($b['date']) && $b['date'] !== Clock::today() ? $b['date'].' 12:00:00.000' : Clock::now();
        $at = max($at, (string) Stock::startedAt($cid));
        $cost = Stock::unitCosts($cid, [$p->id])[$p->id] ?? null;
        Stock::record($cid, $p->id, $b['kind'] === 'waste' ? $base->neg() : $base, Stock::baseUnit($p->package_unit), $b['kind'], $at, $cost,
            null, null, $b['kind'] === 'waste' ? 'Spreco' : 'Carico a mano', $b['note'] ?? null, $ctx->userId());
        Audit::log($cid, $ctx->userId(), 'ingredient', $p->id, $b['kind'] === 'waste' ? 'stock_waste' : 'stock_in', ['qty' => $b['qty'].' '.$b['unit']]);

        return ['ok' => true];
    }

    public function deleteMovement(Request $req, string $id): array
    {
        $ctx = $this->requireCompany($req, self::PERM);
        $m = DB::table('stock_movements')->where('company_id', $ctx->companyId())->where('id', $this->uuid($id))->first();
        if (! $m) {
            throw AppError::notFound('Movimento');
        }
        if (! in_array($m->kind, ['manual_in', 'waste'], true)) {
            throw AppError::badRequest('not_manual', 'Si possono eliminare solo i carichi a mano e gli sprechi: gli altri movimenti dipendono da fatture, vendite e inventari.');
        }
        DB::table('stock_movements')->where('id', $m->id)->delete();
        Audit::log($ctx->companyId(), $ctx->userId(), 'ingredient', $m->ingredient_id, 'stock_movement_deleted', ['kind' => $m->kind, 'qty' => Audit::normalizeNum($m->qty)]);

        return ['ok' => true];
    }

    /* ------------------------------------------------------------------ inventari */

    public function counts(Request $req): array
    {
        $ctx = $this->requireCompany($req, self::PERM);
        $rows = DB::table('stock_counts as c')->where('c.company_id', $ctx->companyId())->orderByDesc('c.created_at')->limit(50)
            ->get(['c.*', DB::raw('(SELECT COUNT(*) FROM stock_count_lines l WHERE l.count_id = c.id) as line_count')]);

        return ['data' => $rows->map(fn ($c) => ['id' => $c->id, 'status' => $c->status, 'initial' => (bool) $c->is_initial, 'lines' => (int) $c->line_count,
            'createdAt' => Clock::iso($c->created_at), 'closedAt' => $c->closed_at ? Clock::iso($c->closed_at) : null, 'notes' => $c->notes])->all()];
    }

    public function openCount(Request $req): array
    {
        $ctx = $this->requireCompany($req, self::PERM);
        $cid = $ctx->companyId();
        $open = DB::table('stock_counts')->where('company_id', $cid)->where('status', 'open')->value('id');
        if ($open) {
            return ['id' => $open];
        }
        $id = (string) Str::uuid();
        DB::table('stock_counts')->insert(['id' => $id, 'company_id' => $cid, 'status' => 'open', 'is_initial' => Stock::startedAt($cid) === null,
            'created_by' => $ctx->userId(), 'created_at' => Clock::now()]);

        return ['id' => $id];
    }

    /** Prodotti da contare (per categoria) con il contato e, a magazzino avviato, la giacenza teorica. */
    public function showCount(Request $req, string $id): array
    {
        $ctx = $this->requireCompany($req, self::PERM);
        $cid = $ctx->companyId();
        $c = $this->count($cid, $id);
        Stock::syncOrdersSafe($cid);
        $lines = DB::table('stock_count_lines')->where('count_id', $c->id)->get()->keyBy('ingredient_id');
        $prods = DB::table('ingredients')->where('company_id', $cid)
            ->where(fn ($w) => $w->whereNull('archived_at')->orWhereIn('id', $lines->keys()->all() ?: ['-']))
            ->orderBy('category')->orderBy('name')->get(['id', 'code', 'name', 'category', 'package_unit']);
        $levels = $c->status === 'open' ? Stock::levels($cid) : [];

        return [
            'id' => $c->id, 'status' => $c->status, 'initial' => (bool) $c->is_initial, 'createdAt' => Clock::iso($c->created_at),
            'closedAt' => $c->closed_at ? Clock::iso($c->closed_at) : null,
            'products' => $prods->map(function ($p) use ($lines, $levels, $c) {
                $l = $lines[$p->id] ?? null;
                $theo = $c->status === 'open' ? ($levels[$p->id] ?? Dec::zero()) : ($l && $l->theoretical !== null ? Dec::of($l->theoretical) : null);

                return ['id' => $p->id, 'code' => $p->code, 'name' => $p->name, 'category' => $p->category ?: 'Senza categoria', 'unit' => Stock::baseUnit($p->package_unit),
                    'counted' => $l ? Dec::of($l->counted)->toDecimalPlaces(3)->toFixed() : null, 'theoretical' => $theo?->toDecimalPlaces(3)->toFixed()];
            })->all(),
        ];
    }

    public function setCountLine(Request $req, string $id): array
    {
        $ctx = $this->requireCompany($req, self::PERM);
        $b = $this->parseBody($req, S::object(['ingredientId' => S::uuid(), 'counted' => S::decOpt(['min' => 0, 'label' => 'La quantità contata'])]));
        $c = $this->count($ctx->companyId(), $id);
        if ($c->status !== 'open') {
            throw AppError::conflict('count_closed', 'Questo inventario è già chiuso.');
        }
        if (! DB::table('ingredients')->where('company_id', $ctx->companyId())->where('id', $b['ingredientId'])->exists()) {
            throw AppError::notFound('Prodotto');
        }
        if ($b['counted'] === null) {
            DB::table('stock_count_lines')->where('count_id', $c->id)->where('ingredient_id', $b['ingredientId'])->delete();
        } else {
            DB::table('stock_count_lines')->upsert([['count_id' => $c->id, 'ingredient_id' => $b['ingredientId'], 'counted' => Dec::of($b['counted'])->toFixed(6), 'updated_at' => Clock::now()]],
                ['count_id', 'ingredient_id'], ['counted', 'updated_at']);
        }

        return ['ok' => true];
    }

    /** Chiude l'inventario: rettifica la giacenza dei prodotti contati (il primo inventario avvia il magazzino). */
    public function closeCount(Request $req, string $id): array
    {
        $ctx = $this->requireCompany($req, self::PERM);
        $cid = $ctx->companyId();
        $c = $this->count($cid, $id);
        if ($c->status !== 'open') {
            throw AppError::conflict('count_closed', 'Questo inventario è già chiuso.');
        }
        $lines = DB::table('stock_count_lines')->where('count_id', $c->id)->get();
        if ($lines->isEmpty()) {
            throw AppError::badRequest('empty_count', 'Conta almeno un prodotto prima di chiudere l’inventario.');
        }
        Stock::syncOrdersSafe($cid);
        $now = Clock::now();
        $result = DB::transaction(function () use ($cid, $c, $lines, $now, $ctx) {
            if (Stock::startedAt($cid) === null) {
                DB::table('stock_settings')->upsert([['company_id' => $cid, 'started_at' => $now, 'started_by' => $ctx->userId(), 'updated_at' => $now]], ['company_id'], ['started_at', 'started_by', 'updated_at']);
            }
            $ids = $lines->pluck('ingredient_id')->all();
            $levels = Stock::levels($cid, $ids);
            $prods = Stock::products($cid, $ids);
            $costs = Stock::unitCosts($cid, $ids);
            $diffValue = Dec::zero();
            $changed = 0;
            foreach ($lines as $l) {
                $p = $prods[$l->ingredient_id] ?? null;
                if (! $p) {
                    continue;
                }
                $theo = $levels[$l->ingredient_id] ?? Dec::zero();
                $diff = Dec::of($l->counted)->minus($theo);
                DB::table('stock_count_lines')->where('id', $l->id)->update(['theoretical' => $theo->toFixed(6)]);
                if (! $diff->isZero()) {
                    Stock::record($cid, $p->id, $diff, Stock::baseUnit($p->package_unit), 'inventory', $now, $costs[$p->id] ?? null, 'stock_count', $c->id,
                        $c->is_initial ? 'Primo inventario' : 'Inventario', null, $ctx->userId());
                    $changed++;
                    if (! $c->is_initial && isset($costs[$p->id]) && $costs[$p->id] !== null) {
                        $diffValue = $diffValue->plus($diff->times($costs[$p->id]));
                    }
                }
            }
            DB::table('stock_counts')->where('id', $c->id)->update(['status' => 'closed', 'closed_at' => $now]);

            return ['counted' => $lines->count(), 'adjusted' => $changed, 'diffValue' => $diffValue->toDecimalPlaces(2)->toFixed(2)];
        });
        Audit::log($cid, $ctx->userId(), 'stock_count', $c->id, 'closed', ['initial' => (bool) $c->is_initial, ...$result]);

        return ['ok' => true, ...$result, 'initial' => (bool) $c->is_initial, 'diffValue' => $ctx->can('costs.read') ? $result['diffValue'] : null];
    }

    public function deleteCount(Request $req, string $id): array
    {
        $ctx = $this->requireCompany($req, self::PERM);
        $c = $this->count($ctx->companyId(), $id);
        if ($c->status !== 'open') {
            throw AppError::conflict('count_closed', 'Un inventario chiuso non si elimina: le sue rettifiche sono già nel magazzino.');
        }
        DB::table('stock_counts')->where('id', $c->id)->delete();

        return ['ok' => true];
    }

    /* ------------------------------------------------------------------ differenze */

    /** Rettifiche da inventario e sprechi nel periodo, per prodotto (ammanchi e consumi non registrati). */
    public function differences(Request $req): array
    {
        $ctx = $this->requireCompany($req, self::PERM);
        $q = $this->parseQuery($req, S::object(['from' => S::isoDate()->optional(), 'to' => S::isoDate()->optional()]));
        $cid = $ctx->companyId();
        $from = $q['from'] ?? date('Y-m-01');
        $to = $q['to'] ?? Clock::today();
        $rows = DB::table('stock_movements as m')->join('ingredients as i', 'i.id', '=', 'm.ingredient_id')->where('m.company_id', $cid)
            ->whereIn('m.kind', ['inventory', 'waste'])->where('m.moved_at', '>=', $from.' 00:00:00')->where('m.moved_at', '<=', $to.' 23:59:59.999')
            ->where(fn ($w) => $w->where('m.kind', 'waste')->orWhere('m.ref_label', '<>', 'Primo inventario'))
            ->groupBy('m.ingredient_id', 'i.name', 'm.base_unit', 'm.kind')
            ->get(['m.ingredient_id', 'i.name', 'm.base_unit', 'm.kind', DB::raw('SUM(m.qty) as q'), DB::raw('SUM(m.qty * COALESCE(m.unit_cost, 0)) as v')]);
        $by = [];
        foreach ($rows as $r) {
            $k = $r->ingredient_id;
            $by[$k] ??= ['id' => $k, 'name' => $r->name, 'unit' => $r->base_unit, 'inventory' => '0', 'waste' => '0', 'value' => '0'];
            $by[$k][$r->kind === 'waste' ? 'waste' : 'inventory'] = Dec::of((string) $r->q)->toDecimalPlaces(3)->toFixed();
            $by[$k]['value'] = Dec::of($by[$k]['value'])->plus(Dec::of((string) $r->v))->toDecimalPlaces(2)->toFixed(2);
        }
        $list = array_values($by);
        usort($list, fn ($a, $b) => Dec::of($a['value'])->cmp(Dec::of($b['value'])));
        $show = $ctx->can('costs.read');

        return ['from' => $from, 'to' => $to, 'data' => array_map(fn ($r) => $show ? $r : [...$r, 'value' => null], $list),
            'total' => $show ? Dec::sum(array_map(fn ($r) => Dec::of($r['value']), $list))->toDecimalPlaces(2)->toFixed(2) : null];
    }

    /* ------------------------------------------------------------------ vendite senza comande */

    /** Piatti e prodotti vendibili: ricette con porzioni e voci del menu (anche prodotti di rivendita). */
    public function sellables(Request $req): array
    {
        $ctx = $this->requireCompany($req, self::PERM);
        $q = $this->parseQuery($req, S::object(['q' => S::string()->trim()->max(100)->optional()]));
        $cid = $ctx->companyId();
        $s = $q['q'] ?? '';
        $recipes = DB::table('recipes')->where('company_id', $cid)->where('status', '<>', 'archived')
            ->when($s !== '', fn ($w) => $w->where(fn ($x) => $x->where('title', 'like', "%{$s}%")->orWhere('code', 'like', "%{$s}%")))
            ->orderBy('title')->limit(30)->get(['id', 'code', 'title']);
        $items = DB::table('menu_items')->where('company_id', $cid)->whereNull('archived_at')->where('source_type', 'ingredient')
            ->when($s !== '', fn ($w) => $w->where('name', 'like', "%{$s}%"))->orderBy('name')->limit(20)
            ->get(['id', 'name', 'ingredient_id', 'portion_qty', 'portion_unit']);

        return ['data' => [
            ...$recipes->map(fn ($r) => ['type' => 'recipe', 'id' => $r->id, 'name' => $r->title, 'code' => $r->code])->all(),
            ...$items->map(fn ($m) => ['type' => 'menu_item', 'id' => $m->id, 'name' => $m->name, 'code' => null])->all(),
        ]];
    }

    /** Vendite del giorno registrate a mano. */
    public function addSales(Request $req): array
    {
        $ctx = $this->requireCompany($req, self::PERM);
        $b = $this->parseBody($req, S::object([
            'soldOn' => S::isoDate(),
            'lines' => S::array(S::object(['type' => S::enum(['recipe', 'menu_item']), 'id' => S::uuid(), 'qty' => S::dec(['gt' => 0, 'label' => 'La quantità venduta'])]))->min(1)->max(300),
        ]));
        $cid = $ctx->companyId();
        $this->requireStarted($cid);

        return $this->registerSales($cid, $ctx->userId(), $b['soldOn'], array_map(fn ($l) => [...$l, 'name' => null], $b['lines']), 'manual', null);
    }

    public function salesTemplate(Request $req)
    {
        $this->requireCompany($req, self::PERM);
        $csv = "\u{FEFF}data;piatto o prodotto;quantita\n".date('d/m/Y').";Margherita;14\n".date('d/m/Y').";Tiramisù;6\n";

        return response($csv, 200, ['Content-Type' => 'text/csv; charset=utf-8', 'Content-Disposition' => 'attachment; filename="modello-vendite-magazzino.csv"']);
    }

    /**
     * File delle vendite della cassa (CSV: data; piatto o prodotto; quantità). Senza «confirm» restituisce solo
     * l'anteprima con le righe abbinate e quelle non riconosciute; con «confirm» registra le vendite abbinate.
     */
    public function importSales(Request $req): array
    {
        $ctx = $this->requireCompany($req, self::PERM);
        $cid = $ctx->companyId();
        $this->requireStarted($cid);
        $file = $req->file('file');
        if (! $file || $file->getSize() > 2 * 1024 * 1024) {
            throw AppError::badRequest('invalid_file', 'Carica il file CSV delle vendite (massimo 2 MB).');
        }
        $text = (string) file_get_contents($file->getRealPath());
        $text = preg_replace('/^\xEF\xBB\xBF/', '', $text);
        if (! mb_check_encoding($text, 'UTF-8')) {
            $text = mb_convert_encoding($text, 'UTF-8', 'Windows-1252');
        }
        $rows = array_values(array_filter(preg_split('/\r\n|\r|\n/', $text), fn ($l) => trim($l) !== ''));
        if (! $rows) {
            throw AppError::badRequest('empty_file', 'Il file è vuoto.');
        }
        $sep = substr_count($rows[0], ';') >= substr_count($rows[0], ',') ? ';' : ',';
        $recipes = DB::table('recipes')->where('company_id', $cid)->where('status', '<>', 'archived')->get(['id', 'code', 'title']);
        $items = DB::table('menu_items')->where('company_id', $cid)->whereNull('archived_at')->get(['id', 'name', 'recipe_id', 'source_type']);
        $norm = fn (string $s) => mb_strtolower(trim(preg_replace('/\s+/', ' ', $s)));
        $byName = [];
        foreach ($recipes as $r) {
            $byName[$norm($r->title)] ??= ['type' => 'recipe', 'id' => $r->id, 'name' => $r->title];
            if ($r->code) {
                $byName[$norm($r->code)] ??= ['type' => 'recipe', 'id' => $r->id, 'name' => $r->title];
            }
        }
        foreach ($items as $m) {
            $byName[$norm($m->name)] ??= $m->source_type === 'recipe' && $m->recipe_id ? ['type' => 'recipe', 'id' => $m->recipe_id, 'name' => $m->name] : ['type' => 'menu_item', 'id' => $m->id, 'name' => $m->name];
        }
        $ok = [];
        $bad = [];
        foreach ($rows as $i => $line) {
            $cols = array_map('trim', str_getcsv($line, $sep));
            if ($i === 0 && preg_match('/data|date/i', $cols[0] ?? '') && ! preg_match('/\d/', $cols[0] ?? '')) {
                continue; // intestazione
            }
            [$d, $name, $qty] = [$cols[0] ?? '', $cols[1] ?? '', str_replace(',', '.', $cols[2] ?? '')];
            $date = preg_match('#^(\d{1,2})[/.-](\d{1,2})[/.-](\d{2,4})$#', $d, $m) ? sprintf('%04d-%02d-%02d', strlen($m[3]) === 2 ? 2000 + (int) $m[3] : (int) $m[3], $m[2], $m[1])
                : (preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) ? $d : null);
            $target = $byName[$norm($name)] ?? null;
            $err = ! $date || ! checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4)) ? 'data non valida'
                : (! is_numeric($qty) || (float) $qty <= 0 ? 'quantità non valida' : (! $target ? 'piatto o prodotto non trovato tra ricette e menu' : null));
            if ($err) {
                $bad[] = ['row' => $i + 1, 'text' => mb_substr($line, 0, 120), 'error' => $err];

                continue;
            }
            $ok[] = ['row' => $i + 1, 'soldOn' => $date, 'type' => $target['type'], 'id' => $target['id'], 'name' => $target['name'], 'qty' => $qty];
        }
        if (! $req->boolean('confirm')) {
            return ['preview' => true, 'ok' => array_slice($ok, 0, 300), 'okCount' => count($ok), 'errors' => array_slice($bad, 0, 100), 'errorCount' => count($bad)];
        }
        $batch = (string) Str::uuid();
        $tot = ['sales' => 0, 'lines' => 0, 'missing' => []];
        foreach (collect($ok)->groupBy('soldOn') as $day => $lines) {
            $r = $this->registerSales($cid, $ctx->userId(), (string) $day, $lines->all(), 'csv', $batch);
            $tot['sales'] += $r['sales'];
            $tot['lines'] += $r['movements'];
            array_push($tot['missing'], ...$r['missing']);
        }

        return ['preview' => false, 'sales' => $tot['sales'], 'movements' => $tot['lines'], 'missing' => array_values(array_unique($tot['missing'])), 'errorCount' => count($bad)];
    }

    /** @param list<array{type: string, id: string, qty: string, name: ?string}> $lines */
    private function registerSales(string $cid, ?string $userId, string $soldOn, array $lines, string $source, ?string $batch): array
    {
        $started = (string) Stock::startedAt($cid);
        $at = max($soldOn.' 21:00:00.000', $started);
        $out = ['sales' => 0, 'movements' => 0, 'missing' => []];
        DB::transaction(function () use ($cid, $userId, $soldOn, $lines, $source, $batch, $at, &$out) {
            foreach ($lines as $l) {
                if ($l['type'] === 'recipe') {
                    $r = DB::table('recipes')->where('company_id', $cid)->where('id', $l['id'])->first(['id', 'title']);
                    if (! $r) {
                        continue;
                    }
                    [$recipeId, $ingId, $pq, $pu, $name] = [$r->id, null, null, null, $r->title];
                } else {
                    $m = DB::table('menu_items')->where('company_id', $cid)->where('id', $l['id'])->first(['id', 'name', 'recipe_id', 'ingredient_id', 'portion_qty', 'portion_unit']);
                    if (! $m) {
                        continue;
                    }
                    [$recipeId, $ingId, $pq, $pu, $name] = [$m->recipe_id, $m->recipe_id ? null : $m->ingredient_id, $m->portion_qty, $m->portion_unit, $m->name];
                }
                $sid = (string) Str::uuid();
                DB::table('stock_sales')->insert(['id' => $sid, 'company_id' => $cid, 'sold_on' => $soldOn, 'recipe_id' => $recipeId, 'ingredient_id' => $ingId,
                    'portion_qty' => $pq, 'portion_unit' => $pu, 'name' => mb_substr($name, 0, 200), 'qty' => Dec::of($l['qty'])->toFixed(3),
                    'source' => $source, 'batch_id' => $batch, 'created_by' => $userId, 'created_at' => Clock::now()]);
                $res = Stock::unload($cid, 'manual_sale', $at, $recipeId, $ingId, $pq, $pu, Dec::of($l['qty']), 'stock_sale', $sid,
                    'Venduti '.Dec::of($l['qty'])->toDecimalPlaces(3)->toFixed().' × '.$name.' ('.($source === 'csv' ? 'file della cassa' : 'a mano').')', $userId);
                $out['sales']++;
                $out['movements'] += $res['lines'];
                if ($res['missing']) {
                    $out['missing'][] = $name.': '.$res['missing'];
                }
            }
        });
        Audit::log($cid, $userId, 'stock_sale', null, $source === 'csv' ? 'imported' : 'registered', ['day' => $soldOn, 'lines' => $out['sales']]);

        return $out;
    }

    /** Vendite registrate (a mano o da CSV) di un giorno, eliminabili in blocco. */
    public function sales(Request $req): array
    {
        $ctx = $this->requireCompany($req, self::PERM);
        $q = $this->parseQuery($req, S::object(['day' => S::isoDate()->optional()]));
        $rows = DB::table('stock_sales')->where('company_id', $ctx->companyId())->when($q['day'] ?? null, fn ($w, $d) => $w->where('sold_on', $d))
            ->orderByDesc('sold_on')->orderBy('name')->limit(200)->get();

        return ['data' => $rows->map(fn ($r) => ['id' => $r->id, 'soldOn' => $r->sold_on, 'name' => $r->name, 'qty' => Dec::of($r->qty)->toDecimalPlaces(3)->toFixed(), 'source' => $r->source])->all()];
    }

    public function deleteSale(Request $req, string $id): array
    {
        $ctx = $this->requireCompany($req, self::PERM);
        $s = DB::table('stock_sales')->where('company_id', $ctx->companyId())->where('id', $this->uuid($id))->first();
        if (! $s) {
            throw AppError::notFound('Vendita');
        }
        DB::transaction(function () use ($s) {
            DB::table('stock_movements')->where('ref_type', 'stock_sale')->where('ref_id', $s->id)->delete();
            DB::table('stock_sales')->where('id', $s->id)->delete();
        });

        return ['ok' => true];
    }

    /* ------------------------------------------------------------------ utilità */

    private function requireStarted(string $cid): void
    {
        if (Stock::startedAt($cid) === null) {
            throw AppError::conflict('stock_not_started', 'Il magazzino parte dal primo inventario: contalo e chiudilo, poi registra carichi, sprechi e vendite.');
        }
    }

    private function count(string $cid, string $id): object
    {
        $c = DB::table('stock_counts')->where('company_id', $cid)->where('id', $this->uuid($id))->first();
        if (! $c) {
            throw AppError::notFound('Inventario');
        }

        return $c;
    }
}
