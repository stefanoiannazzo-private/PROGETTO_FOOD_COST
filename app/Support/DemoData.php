<?php

declare(strict_types=1);

namespace App\Support;

use App\Auth\AuthContext;
use App\Auth\Permissions;
use App\Mcp\Api;
use Illuminate\Support\Facades\DB;

/**
 * NUOVO (D42) — riempie un'azienda VUOTA con dati di esempio realistici (trattoria-pizzeria):
 * serve per l'account dimostrativo che i revisori di Claude e ChatGPT usano per provare l'Assistente AI.
 * Passa dalle API dell'app (stesse regole, permessi, licenza e audit). Non tocca aziende che hanno già dati.
 */
final class DemoData
{
    public static function isEmpty(string $companyId): bool
    {
        return ! DB::table('ingredients')->where('company_id', $companyId)->exists() && ! DB::table('recipes')->where('company_id', $companyId)->exists();
    }

    /** @param  array{id: string, email: string, name: string}  $actor  il superadmin che lancia l'operazione (resta nell'audit) */
    public static function fill(string $companyId, array $actor): array
    {
        $company = DB::table('companies')->where('id', $companyId)->first(['id', 'name']);
        $auth = new AuthContext('demo-data', ['id' => $actor['id'], 'email' => $actor['email'], 'name' => $actor['name'], 'isPlatformAdmin' => true],
            ['id' => $company->id, 'name' => $company->name], 'admin', Permissions::effective('admin', []), assist: true);
        $api = new Api($auth);
        $skipped = [];

        $base = date('Y-m-d', strtotime(Clock::today().' -90 days'));
        $recent = date('Y-m-d', strtotime(Clock::today().' -5 days'));
        $ing = function (string $code, string $name, string $cat, string $content, string $unit, string $usage, string $price, string $supplier, array $extra = []) use ($api, $base): string {
            return $api->post('/ingredients', ['code' => $code, 'name' => $name, 'category' => $cat, 'supplier' => $supplier, 'packageContent' => $content, 'packageUnit' => $unit, 'usageUnit' => $usage, ...$extra,
                'initialPrice' => ['packagePrice' => $price, 'validFrom' => $base, 'source' => 'Listino di esempio']])['id'];
        };
        $I = [
            'farina' => $ing('FAR-00', 'Farina 00 per pizza', 'Farine', '25', 'kg', 'g', '21.50', 'Molino Esempio'),
            'lievito' => $ing('LIE-BIR', 'Lievito di birra fresco', 'Farine', '500', 'g', 'g', '1.60', 'Molino Esempio'),
            'pelati' => $ing('POM-PEL', 'Pomodori pelati', 'Conserve', '2.5', 'kg', 'g', '4.50', 'Ortofrutta Esempio'),
            'passata' => $ing('POM-PAS', 'Passata di pomodoro', 'Conserve', '0.7', 'kg', 'g', '1.15', 'Ortofrutta Esempio'),
            'fiordilatte' => $ing('LAT-FDL', 'Mozzarella fiordilatte', 'Latticini', '1', 'kg', 'g', '8.90', 'Caseificio Esempio'),
            'fiordilatte2' => $ing('LAT-FDL2', 'Mozzarella fiordilatte filone', 'Latticini', '1', 'kg', 'g', '7.60', 'Distribuzione Esempio'),
            'bufala' => $ing('LAT-BUF', 'Mozzarella di bufala', 'Latticini', '1', 'kg', 'g', '13.80', 'Caseificio Esempio'),
            'parmigiano' => $ing('LAT-PAR', 'Parmigiano Reggiano 24 mesi', 'Latticini', '1', 'kg', 'g', '21.00', 'Distribuzione Esempio'),
            'pecorino' => $ing('LAT-PEC', 'Pecorino Romano DOP', 'Latticini', '1', 'kg', 'g', '17.50', 'Distribuzione Esempio'),
            'latte' => $ing('LAT-INT', 'Latte intero', 'Latticini', '1', 'l', 'ml', '1.35', 'Distribuzione Esempio'),
            'burro' => $ing('LAT-BUR', 'Burro', 'Latticini', '1', 'kg', 'g', '11.50', 'Distribuzione Esempio'),
            'guanciale' => $ing('SAL-GUA', 'Guanciale stagionato', 'Salumi', '1', 'kg', 'g', '16.00', 'Salumificio Esempio'),
            'carne' => $ing('CAR-MAC', 'Carne macinata mista', 'Carni', '1', 'kg', 'g', '9.80', 'Macelleria Esempio'),
            'rigatoni' => $ing('PAS-RIG', 'Rigatoni di semola', 'Pasta', '5', 'kg', 'g', '9.50', 'Distribuzione Esempio'),
            'sfoglia' => $ing('PAS-SFO', 'Sfoglia fresca all’uovo', 'Pasta', '1', 'kg', 'g', '7.80', 'Distribuzione Esempio'),
            'cipolla' => $ing('VER-CIP', 'Cipolle', 'Verdure', '5', 'kg', 'g', '6.00', 'Ortofrutta Esempio', ['edibleYieldPercent' => '85']),
            'carota' => $ing('VER-CAR', 'Carote', 'Verdure', '5', 'kg', 'g', '5.50', 'Ortofrutta Esempio', ['edibleYieldPercent' => '80']),
            'sedano' => $ing('VER-SED', 'Sedano', 'Verdure', '1', 'kg', 'g', '2.20', 'Ortofrutta Esempio', ['edibleYieldPercent' => '70']),
            'basilico' => $ing('ERB-BAS', 'Basilico fresco', 'Verdure', '100', 'g', 'g', '1.80', 'Ortofrutta Esempio'),
            'olio' => $ing('OLI-EVO', 'Olio extravergine di oliva', 'Condimenti', '5', 'l', 'ml', '42.00', 'Distribuzione Esempio', ['densityKgPerL' => '0.916']),
            'vino' => $ing('VIN-BIA', 'Vino bianco da cucina', 'Condimenti', '0.75', 'l', 'ml', '3.90', 'Distribuzione Esempio'),
            'sale' => $ing('SPE-SAL', 'Sale fino', 'Spezie', '1', 'kg', 'g', '0.45', 'Distribuzione Esempio'),
            'pepe' => $ing('SPE-PEP', 'Pepe nero macinato', 'Spezie', '500', 'g', 'g', '9.00', 'Distribuzione Esempio'),
            'noce' => $ing('SPE-NOC', 'Noce moscata', 'Spezie', '50', 'g', 'g', '3.20', 'Distribuzione Esempio'),
        ];
        // aumenti recenti: si vedono in «variazioni recenti» e nella cronologia dei prezzi
        $api->post('/ingredients/'.$I['guanciale'].'/prices', ['packagePrice' => '17.90', 'validFrom' => $recent, 'source' => 'Fattura di esempio']);
        $api->post('/ingredients/'.$I['fiordilatte'].'/prices', ['packagePrice' => '9.40', 'validFrom' => $recent, 'source' => 'Fattura di esempio']);
        $api->put('/ingredients/'.$I['fiordilatte'].'/favorite', ['favorite' => true]);

        $c = fn (string $k, string $q, string $u) => ['kind' => 'ingredient', 'ingredientId' => $I[$k], 'quantity' => $q, 'unit' => $u];
        $sub = fn (string $id, string $q) => ['kind' => 'recipe', 'recipeId' => $id, 'quantity' => $q, 'unit' => 'g'];
        $recipe = fn (array $b) => $api->post('/recipes', $b)['id'];

        $impasto = $recipe(['code' => 'IMP-PIZ', 'title' => 'Impasto per pizza', 'category' => 'Basi', 'status' => 'active', 'description' => 'Semilavorato: 24 ore di maturazione.',
            'revision' => ['finalQuantity' => '5', 'finalUnit' => 'kg', 'finalWeightKg' => '5',
                'components' => [$c('farina', '3000', 'g'), $c('lievito', '6', 'g'), $c('sale', '75', 'g'), $c('olio', '60', 'ml')]]]);
        $ragu = $recipe(['code' => 'RAGU', 'title' => 'Ragù alla bolognese', 'category' => 'Basi', 'status' => 'active', 'description' => 'Semilavorato per la lasagna.',
            'revision' => ['finalQuantity' => '5', 'finalUnit' => 'kg', 'finalWeightKg' => '5', 'yieldNotes' => 'Cottura lenta: evaporazione circa 30%.',
                'components' => [$c('carne', '2500', 'g'), $c('pelati', '3000', 'g'), $c('cipolla', '300', 'g'), $c('carota', '300', 'g'), $c('sedano', '200', 'g'), $c('olio', '150', 'ml'), $c('vino', '375', 'ml'), $c('sale', '40', 'g')]]]);
        $besc = $recipe(['code' => 'BESC', 'title' => 'Besciamella', 'category' => 'Basi', 'status' => 'active',
            'revision' => ['finalQuantity' => '2.2', 'finalUnit' => 'kg', 'finalWeightKg' => '2.2',
                'components' => [$c('latte', '2', 'l'), $c('burro', '120', 'g'), $c('farina', '120', 'g'), $c('noce', '2', 'g'), $c('sale', '10', 'g')]]]);
        $dishes = [
            'margherita' => [$recipe(['code' => 'PIZ-MAR', 'title' => 'Pizza margherita', 'category' => 'Pizze', 'status' => 'active',
                'revision' => ['finalQuantity' => '1', 'finalUnit' => 'pz', 'portions' => '1',
                    'components' => [$sub($impasto, '250'), $c('passata', '80', 'g'), $c('fiordilatte', '120', 'g'), $c('basilico', '2', 'g'), $c('olio', '5', 'ml')]]]), '8'],
            'bufala' => [$recipe(['code' => 'PIZ-BUF', 'title' => 'Pizza bufala e basilico', 'category' => 'Pizze', 'status' => 'active',
                'revision' => ['finalQuantity' => '1', 'finalUnit' => 'pz', 'portions' => '1',
                    'components' => [$sub($impasto, '250'), $c('passata', '80', 'g'), $c('bufala', '125', 'g'), $c('basilico', '3', 'g'), $c('olio', '5', 'ml')]]]), '11'],
            'amatriciana' => [$recipe(['code' => 'PRI-AMA', 'title' => 'Rigatoni all’amatriciana', 'category' => 'Primi', 'status' => 'active',
                'revision' => ['finalQuantity' => '1', 'finalUnit' => 'pz', 'portions' => '1',
                    'components' => [$c('rigatoni', '100', 'g'), $c('guanciale', '50', 'g'), $c('pelati', '120', 'g'), $c('pecorino', '20', 'g'), $c('vino', '10', 'ml'), $c('pepe', '1', 'g')]]]), '12'],
            'lasagna' => [$recipe(['code' => 'PRI-LAS', 'title' => 'Lasagna alla bolognese', 'category' => 'Primi', 'status' => 'active', 'description' => 'Teglia da 12 porzioni.',
                'revision' => ['finalQuantity' => '1', 'finalUnit' => 'pz', 'finalWeightKg' => '3.6', 'portions' => '12',
                    'components' => [$sub($ragu, '1400'), $sub($besc, '900'), $c('sfoglia', '750', 'g'), $c('parmigiano', '180', 'g'), $c('burro', '30', 'g')]]]), '14'],
        ];

        // redditività: prezzi in menu, costi fissi, giorno di chiusura (solo se la licenza include il servizio)
        try {
            foreach ($dishes as [$id, $price]) {
                $api->put('/profitability/prices/'.$id, ['menuPrice' => $price, 'vatPercent' => '10']);
            }
            foreach ([
                ['name' => 'Affitto locale', 'category' => 'rent', 'amount' => '2500', 'period' => 'monthly', 'validFrom' => $base],
                ['name' => 'Rate forno', 'category' => 'leasing', 'amount' => '380', 'period' => 'monthly', 'validFrom' => $base],
                ['name' => 'Assicurazione', 'category' => 'insurance', 'amount' => '1200', 'period' => 'yearly', 'validFrom' => $base],
                ['name' => 'Commercialista', 'category' => 'services', 'amount' => '250', 'period' => 'monthly', 'validFrom' => $base],
            ] as $fc) {
                $api->post('/profitability/fixed-costs', $fc);
            }
            $api->put('/profitability/settings', ['closedWeekdays' => [1], 'includeStaff' => false, 'referenceRecipeId' => $dishes['lasagna'][0]]);
        } catch (\Throwable $e) {
            $skipped[] = 'redditività';
        }

        return ['products' => count($I), 'recipes' => 3 + count($dishes), 'skipped' => $skipped];
    }
}
