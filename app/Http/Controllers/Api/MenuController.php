<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Audit;
use App\Services\Menus;
use App\Services\Pdf\MenuPdf;
use App\Support\AppError;
use App\Support\Clock;
use App\Support\Row;
use App\Support\Validation\S;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * NUOVO (D45) — Menu degustazione (servizio «menus»): elenco, editor con costo a persona,
 * PDF con il logo del locale e scelta del menu nelle prenotazioni.
 * Lettura con recipes.read (i costi solo con costs.read), modifica con recipes.manage.
 */
class MenuController extends Controller
{
    public function index(Request $req): array
    {
        $ctx = $this->requireCompany($req, 'recipes.read');
        $cid = $ctx->companyId();
        $q = $this->parseQuery($req, S::object(['q' => S::optText(100), 'status' => S::enum(['active', 'archived'])->default('active'), 'kind' => S::enum(array_keys(Menus::KINDS))->optional()]));
        $rows = DB::table('tasting_menus')->where('company_id', $cid)->where('status', $q['status'])
            ->when(! empty($q['kind']), fn ($w) => $w->where('kind', $q['kind']))
            ->when(! empty($q['q']), fn ($w) => $w->whereRaw(Row::likeSql('name'), [Row::like($q['q'])]))
            ->orderByRaw('valid_to is null')->orderByDesc('valid_from')->orderBy('name')->limit(300)->get();
        $costs = $ctx->can('costs.read');
        $counts = DB::table('tasting_menu_items')->whereIn('menu_id', $rows->pluck('id')->all() ?: ['-'])->where('kind', '<>', 'extra')
            ->groupBy('menu_id')->get(['menu_id', DB::raw('COUNT(*) as n'), DB::raw('COUNT(DISTINCT course) as c')])->keyBy('menu_id');

        return ['data' => $rows->map(function ($m) use ($cid, $costs, $counts) {
            $out = Menus::row($m) + ['dishes' => (int) ($counts[$m->id]->n ?? 0), 'courses' => (int) ($counts[$m->id]->c ?? 0)];
            if ($costs) {
                $c = Menus::costs($cid, Menus::items($cid, $m->id), Menus::guestsFor($m), $out['pricePerPerson'], $out['vatPercent']);
                $out['cost'] = ['perPerson' => $c['perPerson']['total'], 'complete' => $c['complete'], 'costPercent' => $c['price']['costPercent'] ?? null, 'margin' => $c['price']['margin'] ?? null];
            }

            return $out;
        })->all(), 'kinds' => Menus::KINDS];
    }

    /** Menu attivi da proporre in una prenotazione (senza costi): anche per chi gestisce solo l'agenda. */
    public function options(Request $req): array
    {
        $ctx = $this->requireCompany($req);
        if (! $ctx->can('agenda.read') && ! $ctx->can('recipes.read')) {
            throw AppError::forbidden();
        }
        $today = Clock::today();
        $rows = DB::table('tasting_menus')->where('company_id', $ctx->companyId())->where('status', 'active')->orderBy('name')->get();

        return ['data' => $rows->map(fn ($m) => [
            'id' => $m->id, 'name' => $m->name, 'kind' => $m->kind, 'kindLabel' => Menus::KINDS[$m->kind] ?? $m->kind,
            'pricePerPerson' => $m->price_per_person !== null ? number_format((float) $m->price_per_person, 2, '.', '') : null,
            'minGuests' => $m->min_guests !== null ? (int) $m->min_guests : null,
            'validFrom' => $m->valid_from, 'validTo' => $m->valid_to,
            'current' => (! $m->valid_from || $m->valid_from <= $today) && (! $m->valid_to || $m->valid_to >= $today),
        ])->all()];
    }

    public function show(Request $req, string $id): array
    {
        $ctx = $this->requireCompany($req, 'recipes.read');
        $cid = $ctx->companyId();
        $m = Menus::find($cid, $this->uuid($id));
        $q = $this->parseQuery($req, S::object(['guests' => S::coerceInt(1, 5000)->optional()]));
        $items = Menus::items($cid, $m->id);
        $out = Menus::row($m) + ['items' => $items, 'reservations' => DB::table('reservations')->where('menu_id', $m->id)->count()];
        if ($ctx->can('costs.read')) {
            $out['costs'] = Menus::costs($cid, $items, Menus::guestsFor($m, $q['guests'] ?? null), $out['pricePerPerson'], $out['vatPercent']);
        }

        return $out;
    }

    /** Costi di un menu non ancora salvato (riepilogo dell'editor). */
    public function preview(Request $req): array
    {
        $ctx = $this->requireCompany($req, 'recipes.read', 'costs.read');
        $cid = $ctx->companyId();
        $raw = (array) $req->json()->all();
        $b = $this->parseBody($req, Menus::schema());
        Menus::validateRefs($cid, $b);
        $guests = max(1, min(5000, (int) ($raw['guests'] ?? 0) ?: (int) ($b['defaultGuests'] ?? $b['minGuests'] ?? 10)));

        return Menus::costs($cid, $this->withRefs($cid, $b['items']), $guests, $b['pricePerPerson'] ?? null, $b['vatPercent']);
    }

    public function store(Request $req): array
    {
        $ctx = $this->requireCompany($req, 'recipes.manage');
        $cid = $ctx->companyId();
        $b = $this->parseBody($req, Menus::schema());
        Menus::validateRefs($cid, $b);
        $id = (string) Str::uuid();
        DB::transaction(function () use ($ctx, $cid, $id, $b) {
            DB::table('tasting_menus')->insert(['id' => $id, 'company_id' => $cid, ...Menus::columns($b), 'status' => 'active', 'created_by' => $ctx->userId(), 'created_at' => Clock::now(), 'updated_at' => Clock::now()]);
            Menus::saveItems($cid, $id, $b['items']);
            Audit::log($cid, $ctx->userId(), 'menu', $id, 'created', ['name' => $b['name']]);
        });

        return ['id' => $id];
    }

    public function update(Request $req, string $id): array
    {
        $ctx = $this->requireCompany($req, 'recipes.manage');
        $cid = $ctx->companyId();
        $m = Menus::find($cid, $this->uuid($id));
        $b = $this->parseBody($req, Menus::schema());
        Menus::validateRefs($cid, $b);
        DB::transaction(function () use ($ctx, $cid, $m, $b) {
            DB::table('tasting_menus')->where('id', $m->id)->update([...Menus::columns($b), 'updated_at' => Clock::now()]);
            Menus::saveItems($cid, $m->id, $b['items']);
            Audit::log($cid, $ctx->userId(), 'menu', $m->id, 'updated', ['name' => $b['name']]);
        });

        return ['ok' => true];
    }

    public function duplicate(Request $req, string $id): array
    {
        $ctx = $this->requireCompany($req, 'recipes.manage');
        $cid = $ctx->companyId();
        $m = Menus::find($cid, $this->uuid($id));
        $new = (string) Str::uuid();
        DB::transaction(function () use ($ctx, $cid, $m, $new) {
            $row = (array) $m;
            DB::table('tasting_menus')->insert([...$row, 'id' => $new, 'name' => mb_substr($m->name.' (copia)', 0, 160), 'status' => 'active', 'created_by' => $ctx->userId(), 'created_at' => Clock::now(), 'updated_at' => Clock::now()]);
            $items = DB::table('tasting_menu_items')->where('menu_id', $m->id)->orderBy('position')->get();
            if ($items->isNotEmpty()) {
                DB::table('tasting_menu_items')->insert($items->map(fn ($i) => [...(array) $i, 'id' => (string) Str::uuid(), 'menu_id' => $new])->all());
            }
            Audit::log($cid, $ctx->userId(), 'menu', $new, 'duplicated', ['from' => $m->id]);
        });

        return ['id' => $new];
    }

    public function archive(Request $req, string $id): array
    {
        return $this->setStatus($req, $id, 'archived');
    }

    public function restore(Request $req, string $id): array
    {
        return $this->setStatus($req, $id, 'active');
    }

    private function setStatus(Request $req, string $id, string $status): array
    {
        $ctx = $this->requireCompany($req, 'recipes.manage');
        $m = Menus::find($ctx->companyId(), $this->uuid($id));
        DB::table('tasting_menus')->where('id', $m->id)->update(['status' => $status, 'updated_at' => Clock::now()]);
        Audit::log($ctx->companyId(), $ctx->userId(), 'menu', $m->id, $status === 'archived' ? 'archived' : 'restored', null);

        return ['ok' => true];
    }

    /** Eliminazione solo se nessuna prenotazione lo usa (altrimenti si archivia, e lo storico resta). */
    public function destroy(Request $req, string $id): array
    {
        $ctx = $this->requireCompany($req, 'recipes.manage');
        $m = Menus::find($ctx->companyId(), $this->uuid($id));
        if (DB::table('reservations')->where('menu_id', $m->id)->exists()) {
            throw AppError::conflict('in_use', 'Il menu è collegato a delle prenotazioni: archivialo invece di eliminarlo.');
        }
        DB::transaction(function () use ($ctx, $m) {
            DB::table('tasting_menu_items')->where('menu_id', $m->id)->delete();
            DB::table('tasting_menus')->where('id', $m->id)->delete();
            Audit::log($ctx->companyId(), $ctx->userId(), 'menu', $m->id, 'deleted', ['name' => $m->name]);
        });

        return ['ok' => true];
    }

    /** PDF del menu (layout fisso con il logo del locale). Anche chi gestisce solo l'agenda può scaricarlo. */
    public function pdf(Request $req, string $id)
    {
        $ctx = $this->requireCompany($req);
        if (! $ctx->can('agenda.read') && ! $ctx->can('recipes.read')) {
            throw AppError::forbidden();
        }
        $m = Menus::find($ctx->companyId(), $this->uuid($id));
        $pdf = MenuPdf::render($ctx->companyId(), $m);

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.MenuPdf::filename($m).'"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /* ------------------------------- logo ------------------------------- */

    public function branding(Request $req): array
    {
        $ctx = $this->requireCompany($req, 'recipes.read');
        $logo = Menus::logo($ctx->companyId());

        return ['logo' => $logo ? 'data:image/jpeg;base64,'.base64_encode($logo['data']) : null];
    }

    public function saveBranding(Request $req): array
    {
        $ctx = $this->requireCompany($req, 'recipes.manage');
        $b = $this->parseBody($req, S::object(['logo' => S::string()->max(4_000_000)->nullable()->optional()]));
        $cid = $ctx->companyId();
        if (empty($b['logo'])) {
            DB::table('company_branding')->updateOrInsert(['company_id' => $cid], ['logo' => null, 'logo_width' => null, 'logo_height' => null, 'updated_at' => Clock::now()]);
            Audit::log($cid, $ctx->userId(), 'branding', $cid, 'logo_removed', null);

            return ['logo' => null];
        }
        if (! preg_match('#^data:image/[a-z+.-]+;base64,(.+)$#i', $b['logo'], $mm) || ($bytes = base64_decode($mm[1], true)) === false) {
            throw AppError::badRequest('bad_image', 'Immagine non valida.');
        }
        if (strlen($bytes) > 3 * 1024 * 1024) {
            throw AppError::badRequest('bad_image', 'Il logo supera 3 MB: usa un’immagine più leggera.');
        }
        $img = Menus::normalizeLogo($bytes);
        DB::table('company_branding')->updateOrInsert(['company_id' => $cid], ['logo' => base64_encode($img['data']), 'logo_width' => $img['w'], 'logo_height' => $img['h'], 'updated_at' => Clock::now()]);
        Audit::log($cid, $ctx->userId(), 'branding', $cid, 'logo_updated', null);

        return ['logo' => 'data:image/jpeg;base64,'.base64_encode($img['data'])];
    }

    /** Nomi di ricette e prodotti per le righe dell'editor non ancora salvate. */
    private function withRefs(string $cid, array $items): array
    {
        $rec = DB::table('recipes')->where('company_id', $cid)->whereIn('id', array_filter(array_column($items, 'recipeId')) ?: ['-'])->pluck('title', 'id');
        $ing = DB::table('ingredients')->where('company_id', $cid)->whereIn('id', array_filter(array_column($items, 'ingredientId')) ?: ['-'])->pluck('name', 'id');

        return array_map(fn ($i) => $i + [
            'recipeId' => null, 'ingredientId' => null, 'quantity' => null, 'unit' => null, 'amount' => null, 'per' => null, 'label' => null,
            'ref' => ['name' => $i['kind'] === 'recipe' ? ($rec[$i['recipeId']] ?? '') : ($i['kind'] === 'ingredient' ? ($ing[$i['ingredientId']] ?? '') : '')],
        ], $items);
    }
}
