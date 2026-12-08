<?php

declare(strict_types=1);

namespace App\Support;

use App\Auth\AuthContext;
use App\Auth\Permissions;
use App\Mcp\Api;
use App\Services\Audit;
use Illuminate\Support\Facades\DB;

/**
 * NUOVO (D45) — 16 ricette di prova (4 antipasti, 4 primi, 4 secondi, 4 dessert) per provare i menu degustazione.
 * Solo su richiesta del superadmin dalla scheda azienda. Passa dalle API dell'app (regole, permessi, audit).
 * Aggiunge e basta: i prodotti già presenti con lo stesso nome vengono riusati, le ricette già presenti con lo stesso titolo saltate.
 */
final class DemoMenuRecipes
{
    /** nome => [categoria, fornitore, contenuto, unità confezione, unità d'uso, prezzo confezione, extra] */
    private const PRODUCTS = [
        'Pane casereccio' => ['Panetteria', 'Forno Esempio', '1', 'kg', 'g', '3.20'],
        'Pomodori ramati' => ['Verdure', 'Ortofrutta Esempio', '1', 'kg', 'g', '2.40'],
        'Aglio' => ['Verdure', 'Ortofrutta Esempio', '1', 'kg', 'g', '6.50'],
        'Basilico fresco' => ['Verdure', 'Ortofrutta Esempio', '100', 'g', 'g', '1.80'],
        'Olio extravergine di oliva' => ['Condimenti', 'Distribuzione Esempio', '5', 'l', 'ml', '42.00', ['densityKgPerL' => '0.916']],
        'Sale fino' => ['Spezie', 'Distribuzione Esempio', '1', 'kg', 'g', '0.45'],
        'Pepe nero macinato' => ['Spezie', 'Distribuzione Esempio', '500', 'g', 'g', '9.00'],
        'Girello di vitello' => ['Carni', 'Macelleria Esempio', '1', 'kg', 'g', '19.50'],
        'Tonno sott’olio' => ['Conserve', 'Distribuzione Esempio', '1', 'kg', 'g', '14.00'],
        'Capperi sotto sale' => ['Conserve', 'Distribuzione Esempio', '500', 'g', 'g', '6.80'],
        'Acciughe sott’olio' => ['Conserve', 'Distribuzione Esempio', '500', 'g', 'g', '12.50'],
        'Uova fresche' => ['Uova', 'Cascina Esempio', '30', 'pz', 'pz', '7.20', ['unitWeightKg' => '0.06']],
        'Vino bianco da cucina' => ['Vini', 'Cantina Esempio', '0.75', 'l', 'ml', '3.90'],
        'Vino rosso Barolo' => ['Vini', 'Cantina Esempio', '0.75', 'l', 'ml', '18.00'],
        'Vin Santo' => ['Vini', 'Cantina Esempio', '0.5', 'l', 'ml', '11.00'],
        'Cipolle' => ['Verdure', 'Ortofrutta Esempio', '5', 'kg', 'g', '6.00', ['edibleYieldPercent' => '85']],
        'Carote' => ['Verdure', 'Ortofrutta Esempio', '5', 'kg', 'g', '5.50', ['edibleYieldPercent' => '80']],
        'Sedano' => ['Verdure', 'Ortofrutta Esempio', '1', 'kg', 'g', '2.20', ['edibleYieldPercent' => '70']],
        'Mozzarella di bufala' => ['Latticini', 'Caseificio Esempio', '1', 'kg', 'g', '13.80'],
        'Prosciutto crudo di Parma' => ['Salumi', 'Salumificio Esempio', '1', 'kg', 'g', '24.00'],
        'Salame Felino' => ['Salumi', 'Salumificio Esempio', '1', 'kg', 'g', '17.00'],
        'Pecorino Romano DOP' => ['Latticini', 'Distribuzione Esempio', '1', 'kg', 'g', '17.50'],
        'Parmigiano Reggiano 24 mesi' => ['Latticini', 'Distribuzione Esempio', '1', 'kg', 'g', '21.00'],
        'Tagliatelle fresche all’uovo' => ['Pasta', 'Pastificio Esempio', '1', 'kg', 'g', '7.50'],
        'Carne macinata mista' => ['Carni', 'Macelleria Esempio', '1', 'kg', 'g', '9.80'],
        'Passata di pomodoro' => ['Conserve', 'Ortofrutta Esempio', '0.7', 'kg', 'g', '1.15'],
        'Riso Carnaroli' => ['Riso e cereali', 'Distribuzione Esempio', '1', 'kg', 'g', '3.90'],
        'Funghi porcini surgelati' => ['Surgelati', 'Distribuzione Esempio', '1', 'kg', 'g', '19.00'],
        'Burro' => ['Latticini', 'Distribuzione Esempio', '1', 'kg', 'g', '11.50'],
        'Brodo vegetale granulare' => ['Condimenti', 'Distribuzione Esempio', '1', 'kg', 'g', '12.00'],
        'Spaghetti di semola' => ['Pasta', 'Distribuzione Esempio', '5', 'kg', 'g', '9.00'],
        'Guanciale stagionato' => ['Salumi', 'Salumificio Esempio', '1', 'kg', 'g', '16.00'],
        'Patate' => ['Verdure', 'Ortofrutta Esempio', '10', 'kg', 'g', '9.00', ['edibleYieldPercent' => '85']],
        'Farina 00' => ['Farine', 'Molino Esempio', '25', 'kg', 'g', '21.50'],
        'Cappello del prete di manzo' => ['Carni', 'Macelleria Esempio', '1', 'kg', 'g', '16.50'],
        'Fettine di vitello' => ['Carni', 'Macelleria Esempio', '1', 'kg', 'g', '22.00'],
        'Salvia fresca' => ['Verdure', 'Ortofrutta Esempio', '100', 'g', 'g', '1.60'],
        'Filetti di branzino' => ['Pesce', 'Pescheria Esempio', '1', 'kg', 'g', '24.00'],
        'Limoni' => ['Frutta', 'Ortofrutta Esempio', '1', 'kg', 'g', '2.80'],
        'Prezzemolo fresco' => ['Verdure', 'Ortofrutta Esempio', '100', 'g', 'g', '1.20'],
        'Pollo a pezzi' => ['Carni', 'Macelleria Esempio', '1', 'kg', 'g', '7.90'],
        'Pomodori pelati' => ['Conserve', 'Ortofrutta Esempio', '2.5', 'kg', 'g', '4.50'],
        'Olive nere taggiasche' => ['Conserve', 'Distribuzione Esempio', '1', 'kg', 'g', '15.00'],
        'Rosmarino fresco' => ['Verdure', 'Ortofrutta Esempio', '100', 'g', 'g', '1.50'],
        'Mascarpone' => ['Latticini', 'Caseificio Esempio', '500', 'g', 'g', '4.20'],
        'Zucchero semolato' => ['Dolciario', 'Distribuzione Esempio', '1', 'kg', 'g', '1.10'],
        'Savoiardi' => ['Dolciario', 'Distribuzione Esempio', '400', 'g', 'g', '3.60'],
        'Caffè espresso in grani' => ['Caffetteria', 'Torrefazione Esempio', '1', 'kg', 'g', '22.00'],
        'Cacao amaro in polvere' => ['Dolciario', 'Distribuzione Esempio', '250', 'g', 'g', '4.50'],
        'Panna fresca' => ['Latticini', 'Distribuzione Esempio', '1', 'l', 'ml', '4.80'],
        'Latte intero' => ['Latticini', 'Distribuzione Esempio', '1', 'l', 'ml', '1.35'],
        'Colla di pesce' => ['Dolciario', 'Distribuzione Esempio', '100', 'g', 'g', '6.00'],
        'Frutti di bosco surgelati' => ['Surgelati', 'Distribuzione Esempio', '1', 'kg', 'g', '9.50'],
        'Pinoli' => ['Frutta secca', 'Distribuzione Esempio', '500', 'g', 'g', '19.00'],
        'Cantucci alle mandorle' => ['Dolciario', 'Forno Esempio', '1', 'kg', 'g', '14.00'],
    ];

    /** categoria, titolo, porzioni, prezzo in menu (IVA incl.), descrizione, [prodotto, quantità, unità]… */
    private const RECIPES = [
        ['Antipasti', 'Bruschette al pomodoro e basilico', 4, '7', 'Pane casereccio tostato, pomodori ramati, aglio e basilico.', [
            ['Pane casereccio', 300, 'g'], ['Pomodori ramati', 400, 'g'], ['Aglio', 5, 'g'], ['Basilico fresco', 10, 'g'], ['Olio extravergine di oliva', 40, 'ml'], ['Sale fino', 4, 'g']]],
        ['Antipasti', 'Vitello tonnato', 8, '12', 'Girello cotto nel vino bianco con salsa tonnata.', [
            ['Girello di vitello', 1000, 'g'], ['Vino bianco da cucina', 200, 'ml'], ['Cipolle', 80, 'g'], ['Carote', 80, 'g'], ['Sedano', 50, 'g'],
            ['Tonno sott’olio', 160, 'g'], ['Capperi sotto sale', 20, 'g'], ['Acciughe sott’olio', 20, 'g'], ['Uova fresche', 2, 'pz'], ['Olio extravergine di oliva', 150, 'ml'], ['Sale fino', 8, 'g']]],
        ['Antipasti', 'Caprese di bufala', 4, '11', 'Mozzarella di bufala, pomodori ramati e basilico.', [
            ['Mozzarella di bufala', 500, 'g'], ['Pomodori ramati', 500, 'g'], ['Basilico fresco', 10, 'g'], ['Olio extravergine di oliva', 40, 'ml'], ['Sale fino', 3, 'g']]],
        ['Antipasti', 'Tagliere di salumi e formaggi', 4, '16', 'Prosciutto crudo, salame, pecorino e parmigiano con pane casereccio.', [
            ['Prosciutto crudo di Parma', 200, 'g'], ['Salame Felino', 150, 'g'], ['Pecorino Romano DOP', 150, 'g'], ['Parmigiano Reggiano 24 mesi', 100, 'g'], ['Pane casereccio', 200, 'g']]],
        ['Primi', 'Tagliatelle al ragù', 4, '13', 'Tagliatelle fresche all’uovo con ragù di carne.', [
            ['Tagliatelle fresche all’uovo', 480, 'g'], ['Carne macinata mista', 300, 'g'], ['Passata di pomodoro', 400, 'g'], ['Cipolle', 50, 'g'], ['Carote', 50, 'g'], ['Sedano', 40, 'g'],
            ['Vino rosso Barolo', 100, 'ml'], ['Olio extravergine di oliva', 30, 'ml'], ['Parmigiano Reggiano 24 mesi', 40, 'g'], ['Sale fino', 8, 'g']]],
        ['Primi', 'Risotto ai funghi porcini', 4, '15', 'Carnaroli mantecato con burro e parmigiano.', [
            ['Riso Carnaroli', 320, 'g'], ['Funghi porcini surgelati', 300, 'g'], ['Cipolle', 60, 'g'], ['Burro', 50, 'g'], ['Parmigiano Reggiano 24 mesi', 60, 'g'],
            ['Vino bianco da cucina', 100, 'ml'], ['Brodo vegetale granulare', 20, 'g'], ['Olio extravergine di oliva', 20, 'ml'], ['Prezzemolo fresco', 5, 'g']]],
        ['Primi', 'Spaghetti alla carbonara', 4, '12', 'Guanciale croccante, uova, pecorino e pepe.', [
            ['Spaghetti di semola', 400, 'g'], ['Guanciale stagionato', 150, 'g'], ['Uova fresche', 5, 'pz'], ['Pecorino Romano DOP', 80, 'g'], ['Pepe nero macinato', 3, 'g'], ['Sale fino', 10, 'g']]],
        ['Primi', 'Gnocchi di patate al pomodoro', 4, '11', 'Gnocchi fatti in casa con pomodoro, basilico e parmigiano.', [
            ['Patate', 1000, 'g'], ['Farina 00', 250, 'g'], ['Uova fresche', 1, 'pz'], ['Passata di pomodoro', 400, 'g'], ['Basilico fresco', 8, 'g'],
            ['Olio extravergine di oliva', 30, 'ml'], ['Parmigiano Reggiano 24 mesi', 40, 'g'], ['Sale fino', 10, 'g']]],
        ['Secondi', 'Brasato al Barolo', 6, '19', 'Cappello del prete brasato a lungo nel Barolo.', [
            ['Cappello del prete di manzo', 1200, 'g'], ['Vino rosso Barolo', 750, 'ml'], ['Cipolle', 150, 'g'], ['Carote', 120, 'g'], ['Sedano', 80, 'g'],
            ['Burro', 40, 'g'], ['Olio extravergine di oliva', 30, 'ml'], ['Rosmarino fresco', 3, 'g'], ['Sale fino', 12, 'g']]],
        ['Secondi', 'Saltimbocca alla romana', 4, '16', 'Fettine di vitello con prosciutto crudo e salvia.', [
            ['Fettine di vitello', 500, 'g'], ['Prosciutto crudo di Parma', 100, 'g'], ['Salvia fresca', 5, 'g'], ['Burro', 40, 'g'], ['Vino bianco da cucina', 100, 'ml'], ['Farina 00', 30, 'g'], ['Sale fino', 4, 'g']]],
        ['Secondi', 'Branzino al forno con patate', 4, '20', 'Filetti di branzino con patate, limone e prezzemolo.', [
            ['Filetti di branzino', 600, 'g'], ['Patate', 600, 'g'], ['Olio extravergine di oliva', 50, 'ml'], ['Limoni', 100, 'g'], ['Prezzemolo fresco', 10, 'g'], ['Aglio', 5, 'g'], ['Sale fino', 8, 'g']]],
        ['Secondi', 'Pollo alla cacciatora', 4, '15', 'Pollo in umido con pomodoro, olive e rosmarino.', [
            ['Pollo a pezzi', 1200, 'g'], ['Pomodori pelati', 400, 'g'], ['Olive nere taggiasche', 80, 'g'], ['Rosmarino fresco', 3, 'g'], ['Aglio', 8, 'g'],
            ['Vino bianco da cucina', 150, 'ml'], ['Olio extravergine di oliva', 40, 'ml'], ['Sale fino', 10, 'g']]],
        ['Dessert', 'Tiramisù', 8, '7', 'Savoiardi al caffè e crema al mascarpone.', [
            ['Mascarpone', 500, 'g'], ['Uova fresche', 4, 'pz'], ['Zucchero semolato', 100, 'g'], ['Savoiardi', 300, 'g'], ['Caffè espresso in grani', 30, 'g'], ['Cacao amaro in polvere', 15, 'g']]],
        ['Dessert', 'Panna cotta ai frutti di bosco', 6, '6', 'Panna cotta con salsa ai frutti di bosco.', [
            ['Panna fresca', 500, 'ml'], ['Latte intero', 100, 'ml'], ['Zucchero semolato', 100, 'g'], ['Colla di pesce', 8, 'g'], ['Frutti di bosco surgelati', 200, 'g']]],
        ['Dessert', 'Torta della nonna', 10, '6', 'Frolla con crema pasticcera e pinoli.', [
            ['Farina 00', 300, 'g'], ['Burro', 150, 'g'], ['Zucchero semolato', 250, 'g'], ['Uova fresche', 6, 'pz'], ['Latte intero', 500, 'ml'], ['Limoni', 50, 'g'], ['Pinoli', 40, 'g']]],
        ['Dessert', 'Cantucci e Vin Santo', 6, '8', 'Cantucci alle mandorle da intingere nel Vin Santo.', [
            ['Cantucci alle mandorle', 300, 'g'], ['Vin Santo', 300, 'ml']]],
    ];

    /** @param  array{id: string, email: string, name: string}  $actor */
    public static function fill(string $companyId, array $actor): array
    {
        $company = DB::table('companies')->where('id', $companyId)->first(['id', 'name']);
        $auth = new AuthContext('demo-menu', ['id' => $actor['id'], 'email' => $actor['email'], 'name' => $actor['name'], 'isPlatformAdmin' => true],
            ['id' => $company->id, 'name' => $company->name], 'admin', Permissions::effective('admin', []), assist: true);
        $api = new Api($auth);
        $base = date('Y-m-d', strtotime(Clock::today().' -30 days'));

        // prodotti: riusati se esiste già un prodotto attivo con lo stesso nome
        $existing = [];
        foreach (DB::table('ingredients')->where('company_id', $companyId)->whereNull('archived_at')->get(['id', 'name']) as $r) {
            $existing[self::key($r->name)] ??= $r->id;
        }
        $ids = [];
        $created = 0;
        foreach (self::PRODUCTS as $name => $p) {
            if (isset($existing[self::key($name)])) {
                $ids[$name] = $existing[self::key($name)];

                continue;
            }
            [$cat, $sup, $content, $unit, $usage, $price] = $p;
            $ids[$name] = $api->post('/ingredients', ['name' => $name, 'category' => $cat, 'supplier' => $sup, 'packageContent' => $content, 'packageUnit' => $unit, 'usageUnit' => $usage, ...($p[6] ?? []),
                'initialPrice' => ['packagePrice' => $price, 'validFrom' => $base, 'source' => 'Listino di prova']])['id'];
            $created++;
        }

        // ricette: saltate se c'è già una ricetta con lo stesso titolo
        $titles = array_flip(array_map(fn ($t) => self::key($t), DB::table('recipes')->where('company_id', $companyId)->pluck('title')->all()));
        $recipes = 0;
        $skipped = [];
        $priced = true;
        foreach (self::RECIPES as [$cat, $title, $portions, $price, $desc, $lines]) {
            if (isset($titles[self::key($title)])) {
                $skipped[] = $title;

                continue;
            }
            $id = $api->post('/recipes', ['title' => $title, 'category' => $cat, 'status' => 'active', 'description' => $desc, 'revision' => [
                'portions' => (string) $portions,
                'components' => array_map(fn ($l) => ['kind' => 'ingredient', 'ingredientId' => $ids[$l[0]], 'quantity' => (string) $l[1], 'unit' => $l[2]], $lines),
            ]])['id'];
            $recipes++;
            if ($priced) {
                try {
                    $api->put('/profitability/prices/'.$id, ['menuPrice' => $price, 'vatPercent' => '10']);
                } catch (\Throwable) {
                    $priced = false; // Redditività non inclusa nella licenza
                }
            }
        }

        return ['products' => $created, 'reused' => count(self::PRODUCTS) - $created, 'recipes' => $recipes, 'skipped' => $skipped];
    }

    /**
     * NUOVO (D55) — «Elimina le ricette di prova»: toglie solo le ricette di prova rimaste come create
     * (stesso titolo, una sola versione, stessi ingredienti e quantità). Quelle modificate dal cliente restano;
     * quelle già usate (menu, comande, vendite, semilavorato, menu degustazione, costo fissato) vengono archiviate.
     * Poi elimina i prodotti di prova con il solo «Listino di prova» e non più usati da nessuna parte.
     *
     * @return array{deleted: int, archived: int, kept: list<string>, products: int}
     */
    public static function remove(string $companyId, ?string $userId): array
    {
        $demo = [];
        foreach (self::RECIPES as [, $title, , , , $lines]) {
            $demo[self::key($title)] = array_map(fn ($l) => self::key($l[0]).'|'.rtrim(rtrim(number_format((float) $l[1], 4, '.', ''), '0'), '.').'|'.$l[2], $lines);
        }
        $deleted = 0;
        $archived = 0;
        $kept = [];
        foreach (DB::table('recipes')->where('company_id', $companyId)->get(['id', 'title', 'status', 'code', 'current_revision_id']) as $r) {
            $k = self::key($r->title);
            if (! isset($demo[$k]) || ! $r->current_revision_id) {
                continue;
            }
            $revs = DB::table('recipe_revisions')->where('recipe_id', $r->id)->count();
            $lines = DB::table('recipe_components as c')->join('ingredients as i', 'i.id', '=', 'c.ingredient_id')->where('c.revision_id', $r->current_revision_id)
                ->get(['i.name', 'c.quantity', 'c.unit'])->map(fn ($c) => self::key($c->name).'|'.rtrim(rtrim(number_format((float) $c->quantity, 4, '.', ''), '0'), '.').'|'.$c->unit)->all();
            $want = $demo[$k];
            sort($want);
            sort($lines);
            $subs = DB::table('recipe_components')->where('revision_id', $r->current_revision_id)->whereNotNull('sub_recipe_id')->exists();
            if ($revs !== 1 || $lines !== $want || $subs) {
                $kept[] = $r->title; // modificata dal cliente: è sua

                continue;
            }
            $inUse = DB::table('recipe_components')->where('sub_recipe_id', $r->id)->exists()
                || DB::table('cost_snapshots')->where('recipe_id', $r->id)->exists()
                || DB::table('tasting_menu_items')->where('recipe_id', $r->id)->exists()
                || DB::table('menu_items')->where('recipe_id', $r->id)->exists()
                || DB::table('order_items')->where('recipe_id', $r->id)->exists()
                || DB::table('stock_sales')->where('recipe_id', $r->id)->exists();
            if ($inUse) {
                if ($r->status !== 'archived') {
                    DB::table('recipes')->where('id', $r->id)->update(['status' => 'archived', 'updated_at' => Clock::now()]);
                    Audit::log($companyId, $userId, 'recipe', $r->id, 'demo_archived', ['code' => $r->code]);
                    $archived++;
                }

                continue;
            }
            DB::table('recipes')->where('id', $r->id)->update(['current_revision_id' => null]);
            DB::table('recipes')->where('duplicated_from_id', $r->id)->update(['duplicated_from_id' => null]);
            DB::table('comparison_group_items')->where('recipe_id', $r->id)->delete();
            $revIds = DB::table('recipe_revisions')->where('recipe_id', $r->id)->pluck('id')->all();
            foreach (['recipe_equipment_uses', 'recipe_labor', 'recipe_components', 'recipe_phases'] as $t) {
                DB::table($t)->whereIn('revision_id', $revIds)->delete();
            }
            DB::table('recipe_template_slots')->where('recipe_id', $r->id)->delete();
            DB::table('recipe_cost_cache')->where('recipe_id', $r->id)->delete();
            DB::table('change_alerts')->where('entity_type', 'recipe')->where('entity_id', $r->id)->delete();
            DB::table('recipe_revisions')->where('recipe_id', $r->id)->delete();
            DB::table('recipes')->where('id', $r->id)->delete(); // recipe_prices: cancellati a cascata
            Audit::log($companyId, $userId, 'recipe', $r->id, 'demo_deleted', ['code' => $r->code, 'title' => $r->title]);
            $deleted++;
        }

        // prodotti di prova: solo il prezzo «Listino di prova», non usati da nessuna parte
        $products = 0;
        $names = array_map(fn ($n) => self::key($n), array_keys(self::PRODUCTS));
        foreach (DB::table('ingredients')->where('company_id', $companyId)->get(['id', 'name', 'code']) as $i) {
            if (! in_array(self::key($i->name), $names, true)) {
                continue;
            }
            $sources = DB::table('ingredient_prices')->where('ingredient_id', $i->id)->pluck('source')->all();
            if ($sources !== ['Listino di prova']) {
                continue;
            }
            $used = DB::table('recipe_components')->where('ingredient_id', $i->id)->exists()
                || DB::table('menu_items')->where('ingredient_id', $i->id)->exists()
                || DB::table('tasting_menu_items')->where('ingredient_id', $i->id)->exists()
                || DB::table('order_items')->where('ingredient_id', $i->id)->exists()
                || DB::table('stock_movements')->where('ingredient_id', $i->id)->exists()
                || DB::table('stock_count_lines')->where('ingredient_id', $i->id)->exists()
                || DB::table('invoice_line_maps')->where('ingredient_id', $i->id)->exists()
                || DB::table('recipe_template_maps')->where('ingredient_id', $i->id)->exists();
            if ($used) {
                continue;
            }
            DB::table('ingredient_prices')->where('ingredient_id', $i->id)->delete();
            DB::table('change_alerts')->where('entity_type', 'ingredient')->where('entity_id', $i->id)->delete();
            DB::table('ingredients')->where('id', $i->id)->delete();
            Audit::log($companyId, $userId, 'ingredient', $i->id, 'demo_deleted', ['code' => $i->code, 'name' => $i->name]);
            $products++;
        }

        return ['deleted' => $deleted, 'archived' => $archived, 'kept' => $kept, 'products' => $products];
    }

    /** Quante ricette di prova ci sono nell'azienda (per mostrare il pulsante). */
    public static function count(string $companyId): int
    {
        $titles = array_map(fn ($r) => self::key($r[1]), self::RECIPES);

        return DB::table('recipes')->where('company_id', $companyId)->where('status', '<>', 'archived')->get(['title'])->filter(fn ($r) => in_array(self::key($r->title), $titles, true))->count();
    }

    private static function key(string $s): string
    {
        return mb_strtolower(trim(str_replace('\'', '’', $s)));
    }
}
