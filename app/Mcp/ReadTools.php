<?php

declare(strict_types=1);

namespace App\Mcp;

use App\Services\Licensing;
use App\Support\Modules;

/**
 * NUOVO (D41) — strumenti in sola lettura: cercare prodotti e ricette, costi, confronti, simulazioni, redditività.
 * Tutti passano dalle API dell'app (Api), quindi chi non vede i costi non li vede nemmeno qui.
 */
final class ReadTools
{
    private const UUID = ['type' => 'string', 'description' => 'Identificativo (id) restituito dalle ricerche', 'pattern' => '^[0-9a-fA-F-]{36}$'];

    /** @return list<Tool> */
    public static function all(): array
    {
        return [
            new Tool('info_locale', 'Il mio locale', 'Dati del locale collegato: nome, chi sta usando l’assistente, ruolo, se vede i costi, licenza e servizi inclusi, data di oggi. Usalo all’inizio se non sai in che locale stai lavorando.',
                ['properties' => new \stdClass()], fn (Api $api, array $a) => self::info($api)),

            new Tool('cerca_prodotti', 'Cerca prodotti', 'Cerca tra i prodotti (ingredienti e materiali acquistati) per nome, codice o fornitore. Restituisce id, fornitore, prezzo attuale (al kg, al litro o al pezzo e della confezione), data dell’ultimo acquisto e preferito. I preferiti e i comprati più di recente vengono per primi.',
                ['properties' => [
                    'testo' => ['type' => 'string', 'description' => 'Parte del nome, codice o fornitore (es. «gorgonzola», «MARR»)'],
                    'solo_preferiti' => ['type' => 'boolean', 'description' => 'Solo i prodotti segnati con la stellina'],
                    'categoria' => ['type' => 'string', 'description' => 'Categoria esatta (es. «Latticini»)'],
                    'limite' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50, 'default' => 20],
                ]], fn (Api $api, array $a) => self::searchProducts($api, $a), ui: 'ui://ricettaquadra/prodotti.html'),

            new Tool('dettaglio_prodotto', 'Scheda prodotto', 'Scheda di un prodotto: come si compra (confezione, peso del pezzo), fornitore, prezzo attuale, storico dei prezzi pagati con data e fornitore, ricette in cui è usato.',
                ['properties' => ['prodotto_id' => self::UUID], 'required' => ['prodotto_id']], fn (Api $api, array $a) => self::product($api, $a), ui: 'ui://ricettaquadra/prodotto.html'),

            new Tool('confronta_prezzi', 'Confronta prezzi', 'Confronta il prezzo al kg (o al litro o al pezzo) dei prodotti che corrispondono a una ricerca, anche di fornitori diversi, dal più conveniente. Utile per «quale gorgonzola mi conviene?».',
                ['properties' => ['testo' => ['type' => 'string', 'description' => 'Cosa confrontare (es. «gorgonzola», «mozzarella fior di latte»)']], 'required' => ['testo']],
                fn (Api $api, array $a) => self::compare($api, $a), ui: 'ui://ricettaquadra/prodotti.html'),

            new Tool('cerca_ricette', 'Cerca ricette', 'Cerca le ricette e i semilavorati per nome, codice o categoria. Restituisce id, stato (bozza/attiva), porzioni, costo totale, costo a porzione e al kg di oggi.',
                ['properties' => [
                    'testo' => ['type' => 'string', 'description' => 'Parte del nome o del codice'],
                    'categoria' => ['type' => 'string'],
                    'stato' => ['type' => 'string', 'enum' => ['tutte', 'attive', 'bozze'], 'default' => 'tutte'],
                    'limite' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50, 'default' => 20],
                ]], fn (Api $api, array $a) => self::searchRecipes($api, $a)),

            new Tool('costo_ricetta', 'Costo della ricetta', 'Costo di oggi di una ricetta con il dettaglio: ingredienti (quantità e costo), semilavorati, manodopera, energia degli strumenti, costo a porzione e al kg, avvisi sui dati mancanti; se c’è il prezzo in menu anche food cost % e margine a porzione.',
                ['properties' => ['ricetta_id' => self::UUID], 'required' => ['ricetta_id']], fn (Api $api, array $a) => self::recipeCost($api, $a), ui: 'ui://ricettaquadra/ricetta.html'),

            new Tool('simula_variazione_prezzo', 'Simula un aumento di prezzo', 'Simula cosa succede se il prezzo di un prodotto cambia (in percentuale o con un nuovo prezzo al kg/litro/pezzo): costo prima e dopo di ogni ricetta che lo usa (anche attraverso i semilavorati), food cost % e quanti piatti in più servono per andare in pari. Non modifica nulla.',
                ['properties' => [
                    'prodotto_id' => self::UUID,
                    'variazione_percentuale' => ['type' => 'number', 'description' => 'Es. 10 per +10%, -5 per -5%'],
                    'nuovo_prezzo_unitario' => ['type' => 'number', 'description' => 'Nuovo prezzo senza IVA nell’unità indicata da cerca_prodotti (al kg, al litro o al pezzo)'],
                ], 'required' => ['prodotto_id']], fn (Api $api, array $a) => self::simulate($api, $a), ui: 'ui://ricettaquadra/simulazione.html'),

            new Tool('redditivita', 'Redditività e pareggio', 'Costi fissi del locale (settimanali, mensili, per giorno di apertura), quanti piatti di riferimento servono per andare in pari, margine di ogni piatto con prezzo in menu e, se c’è l’area Ordini, l’andamento della settimana. Solo per l’amministratore.',
                ['properties' => new \stdClass()], fn (Api $api, array $a) => self::profitability($api), ui: 'ui://ricettaquadra/pareggio.html'),

            new Tool('variazioni_recenti', 'Variazioni di costo recenti', 'Prodotti e ricette il cui costo è cambiato di recente (nuovi prezzi, fatture, bollette, personale…) e che chi sta usando l’assistente non ha ancora visto: prima → dopo e motivo.',
                ['properties' => ['limite' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 20, 'default' => 10]]], fn (Api $api, array $a) => self::changes($api, $a)),
        ];
    }

    // ───────────────────────── implementazioni ─────────────────────────

    private static function info(Api $api): ToolResult
    {
        $a = $api->auth();
        $st = Licensing::state($a->companyId());
        $labels = array_map(fn ($m) => Modules::ALL[$m]['label'], $st['modules']);
        $data = [
            'locale' => $a->company['name'],
            'utente' => $a->user['name'],
            'ruolo' => \App\Auth\Permissions::ROLE_LABELS[$a->role] ?? $a->role,
            'vede_costi' => $a->can('costs.read'),
            'puo_modificare_prodotti' => $a->can('ingredients.manage'),
            'puo_modificare_ricette' => $a->can('recipes.manage'),
            'licenza' => ['modello' => $st['planName'], 'stato' => $st['status'], 'scade_il' => $st['endsOn'], 'servizi' => $labels],
            'oggi' => \App\Support\Clock::today(),
            'valuta' => 'EUR',
            'note' => 'I prezzi dei prodotti sono senza IVA; i prezzi in menu sono con IVA.',
        ];

        return new ToolResult("Locale: {$data['locale']} · {$data['utente']} ({$data['ruolo']}) · licenza {$st['planName']} ({$st['status']}).", $data);
    }

    private static function productRow(array $r): array
    {
        $p = $r['price'] ?? null;

        return [
            'id' => $r['id'], 'nome' => $r['name'], 'codice' => $r['code'], 'categoria' => $r['category'], 'fornitore' => $r['supplier'],
            'preferito' => (bool) ($r['favorite'] ?? false),
            'prezzo' => $p ? [
                'unitario' => Fmt::n($p['unitPrice'] ?? null, 4), 'unita' => $p['baseUnit'] ?? null, 'stato' => $p['status'] ?? null,
                'confezione' => $p['packagePrice'] !== null ? Fmt::n($p['packagePrice'], 4) : null, 'per' => Fmt::per($p['priceContent'] ?? null, $p['priceUnit'] ?? null),
                'dal' => $p['validFrom'] ?? null,
            ] : null,
            'ultimo_acquisto' => $r['lastPurchaseAt'] ?? null,
            'non_alimentare' => (bool) ($r['nonFood'] ?? false),
            'manca_peso_pezzo' => (bool) ($r['needsWeight'] ?? false),
        ];
    }

    private static function searchProducts(Api $api, array $a): ToolResult
    {
        $res = $api->get('/ingredients', [
            'q' => $a['testo'] ?? null, 'favorite' => ! empty($a['solo_preferiti']) ? '1' : null, 'category' => $a['categoria'] ?? null,
            'pageSize' => min(50, max(1, (int) ($a['limite'] ?? 20))), 'sort' => 'picker',
        ]);
        $rows = array_map([self::class, 'productRow'], $res['data'] ?? []);
        $total = (int) ($res['meta']['total'] ?? count($rows));
        $lines = array_map(fn ($r) => '- '.($r['preferito'] ? '★ ' : '').$r['nome'].' ('.($r['fornitore'] ?? 'senza fornitore').')'
            .($r['prezzo'] && $r['prezzo']['unitario'] !== null ? ': '.Fmt::eur($r['prezzo']['unitario']).'/'.$r['prezzo']['unita'] : ($r['prezzo'] ? ': senza prezzo' : '')), array_slice($rows, 0, 10));
        $text = $total === 0 ? 'Nessun prodotto trovato.' : "Trovati {$total} prodotti".($total > count($rows) ? ' (mostro i primi '.count($rows).')' : '').":\n".implode("\n", $lines);

        return new ToolResult($text, ['totale' => $total, 'prodotti' => $rows, 'prezzi_visibili' => $api->auth()->can('costs.read')]);
    }

    /** Prezzo di una riga di prezzo riportato all'unità base (kg, l, pz). */
    private static function unitPrice(array $p, ?float $unitWeightKg): array
    {
        $content = (float) ($p['package_content'] ?? 1) ?: 1.0;
        $unit = (string) ($p['package_unit'] ?? 'kg');
        $price = (float) ($p['package_price'] ?? 0);
        [$base, $factor] = match ($unit) {
            'g' => ['kg', 0.001], 'kg' => ['kg', 1.0], 'ml' => ['l', 0.001], 'cl' => ['l', 0.01], 'l' => ['l', 1.0],
            default => ['pz', 1.0],
        };
        $qty = $content * $factor;

        return ['unitario' => $qty > 0 ? round($price / $qty, 4) : null, 'unita' => $base];
    }

    private static function product(Api $api, array $a): ToolResult
    {
        $d = $api->get('/ingredients/'.$a['prodotto_id']);
        $uw = isset($d['unitWeightKg']) ? (float) $d['unitWeightKg'] : null;
        $prices = array_map(fn ($p) => [
            'dal' => $p['valid_from'], 'prezzo_confezione' => Fmt::n($p['package_price'], 4), 'per' => Fmt::per($p['package_content'], $p['package_unit']),
            ...self::unitPrice($p, $uw), 'fornitore' => $p['supplier'] ?? null, 'agente' => $p['agent_name'] ?? null, 'fonte' => $p['source'] ?? null,
        ], $d['prices'] ?? []);
        $data = [
            'id' => $d['id'], 'nome' => $d['name'], 'codice' => $d['code'], 'categoria' => $d['category'], 'fornitore' => $d['supplier'], 'preferito' => (bool) $d['favorite'],
            'acquisto' => ['come' => $d['purchaseUnit'], 'confezione' => Fmt::num($d['packageContent'], 3).' '.$d['packageUnit'], 'peso_pezzo_kg' => Fmt::n($d['unitWeightKg'] ?? null, 4),
                'resa_pulito_percento' => Fmt::n($d['edibleYieldPercent'] ?? null, 1), 'unita_in_ricetta' => $d['usageUnit']],
            'prezzi_visibili' => (bool) ($d['priceVisible'] ?? false),
            'prezzo_attuale' => $prices[0] ?? null,
            'storico_prezzi' => array_slice($prices, 0, 24),
            'usato_in' => array_map(fn ($r) => ['id' => $r['id'], 'titolo' => $r['title'], 'stato' => $r['status']], $d['usedIn'] ?? []),
            'archiviato' => (bool) ($d['archived'] ?? false),
            'link' => config('foodcost.app_url').'/ingredienti/'.$d['id'],
        ];
        $cur = $data['prezzo_attuale'];
        $text = "{$data['nome']} ({$data['fornitore']})".($cur ? ': '.Fmt::eur($cur['prezzo_confezione']).' '.$cur['per'].' dal '.$cur['dal'].' ('.Fmt::eur($cur['unitario']).'/'.$cur['unita'].')' : ($data['prezzi_visibili'] ? ': nessun prezzo registrato' : ''))
            .'. Usato in '.count($data['usato_in']).' ricette.';

        return new ToolResult($text, $data);
    }

    private static function compare(Api $api, array $a): ToolResult
    {
        $res = $api->get('/ingredients', ['q' => $a['testo'], 'pageSize' => 50, 'sort' => 'picker']);
        $rows = array_values(array_filter(array_map([self::class, 'productRow'], $res['data'] ?? []), fn ($r) => $r['prezzo'] && $r['prezzo']['unitario'] !== null && $r['prezzo']['unitario'] > 0));
        if (! $rows) {
            return new ToolResult($api->auth()->can('costs.read') ? 'Nessun prodotto con prezzo trovato per «'.$a['testo'].'».' : 'Il tuo ruolo non vede i prezzi.', ['gruppi' => []]);
        }
        $groups = [];
        foreach ($rows as $r) {
            $groups[$r['prezzo']['unita']][] = $r;
        }
        $out = [];
        $text = [];
        foreach ($groups as $unit => $list) {
            usort($list, fn ($x, $y) => $x['prezzo']['unitario'] <=> $y['prezzo']['unitario']);
            $min = $list[0]['prezzo']['unitario'];
            foreach ($list as &$r) {
                $r['differenza_percento'] = $min > 0 ? round(($r['prezzo']['unitario'] / $min - 1) * 100, 1) : null;
            }
            unset($r);
            $out[] = ['unita' => $unit, 'prodotti' => $list];
            $text[] = "Al {$unit}, dal più conveniente:\n".implode("\n", array_map(fn ($r) => '- '.$r['nome'].' ('.($r['fornitore'] ?? '—').'): '.Fmt::eur($r['prezzo']['unitario']).($r['differenza_percento'] ? ' (+'.Fmt::pct($r['differenza_percento']).')' : '').($r['ultimo_acquisto'] ? ', ultimo acquisto '.$r['ultimo_acquisto'] : ''), array_slice($list, 0, 10)));
        }

        return new ToolResult(implode("\n\n", $text), ['ricerca' => $a['testo'], 'gruppi' => $out]);
    }

    private static function searchRecipes(Api $api, array $a): ToolResult
    {
        $status = ['attive' => 'active', 'bozze' => 'draft'][$a['stato'] ?? 'tutte'] ?? 'all';
        $res = $api->get('/recipes', ['q' => $a['testo'] ?? null, 'category' => $a['categoria'] ?? null, 'status' => $status, 'pageSize' => min(50, max(1, (int) ($a['limite'] ?? 20)))]);
        $rows = array_map(fn ($r) => [
            'id' => $r['id'], 'titolo' => $r['title'], 'codice' => $r['code'], 'categoria' => $r['category'], 'stato' => $r['status'] === 'draft' ? 'bozza' : ($r['status'] === 'active' ? 'attiva' : $r['status']),
            'porzioni' => Fmt::n($r['portions'] ?? null, 2), 'resa' => $r['finalQuantity'] !== null ? Fmt::num($r['finalQuantity'], 3).' '.$r['finalUnit'] : null,
            'costo' => isset($r['cost']) && $r['cost'] ? ['totale' => Fmt::n($r['cost']['total'] ?? null), 'porzione' => Fmt::n($r['cost']['costPerPortion'] ?? null), 'al_kg' => Fmt::n($r['cost']['costPerKg'] ?? null), 'completo' => (bool) ($r['cost']['complete'] ?? false)] : null,
        ], $res['data'] ?? []);
        $total = (int) ($res['meta']['total'] ?? count($rows));
        $text = $total === 0 ? 'Nessuna ricetta trovata.' : "Trovate {$total} ricette:\n".implode("\n", array_map(fn ($r) => '- '.$r['titolo'].' ['.$r['stato'].']'
            .($r['costo'] ? ': '.($r['costo']['porzione'] !== null ? Fmt::eur($r['costo']['porzione']).' a porzione' : Fmt::eur($r['costo']['totale']).' in totale') : ''), array_slice($rows, 0, 15)));

        return new ToolResult($text, ['totale' => $total, 'ricette' => $rows]);
    }

    /** Riepilogo leggibile della valutazione di una ricetta (stessi numeri della scheda nell'app). */
    public static function recipeSummary(array $d): array
    {
        $v = $d['valuation'] ?? null;
        $rev = $d['revision'] ?? [];
        $costs = (bool) ($d['permissions']['costsVisible'] ?? $v !== null);
        $menu = $d['menuPrice'] ?? null;
        $portion = $v && isset($v['costPerPortion']) && $v['costPerPortion'] !== null ? (float) $v['costPerPortion'] : null;
        $menuOut = null;
        if ($menu && $menu['menuPrice'] !== null) {
            $gross = (float) $menu['menuPrice'];
            $vat = (float) ($menu['vatPercent'] ?? 10);
            $net = $gross / (1 + $vat / 100);
            $menuOut = ['con_iva' => round($gross, 2), 'iva_percento' => $vat, 'netto' => round($net, 2),
                'food_cost_percento' => $portion !== null && $net > 0 ? round($portion / $net * 100, 1) : null,
                'margine_porzione' => $portion !== null ? round($net - $portion, 2) : null];
        }
        $lines = fn (string $k) => $v[$k] ?? [];

        return [
            'id' => $d['id'], 'codice' => $d['code'], 'titolo' => $d['title'], 'categoria' => $d['category'], 'stato' => $d['status'] === 'draft' ? 'bozza' : ($d['status'] === 'active' ? 'attiva' : $d['status']),
            'data_costi' => $d['valuationDate'] ?? null,
            'resa' => ['porzioni' => Fmt::n($rev['portions'] ?? null, 2), 'quantita_finale' => Fmt::n($rev['finalQuantity'] ?? null, 3), 'unita_finale' => $rev['finalUnit'] ?? null,
                'peso_finale_kg' => Fmt::n($v['finalWeightKg'] ?? $rev['finalWeightKg'] ?? null, 3), 'peso_porzione_kg' => Fmt::n($v['portionWeightKg'] ?? null, 3)],
            'costi_visibili' => $costs,
            'costo' => $v ? [
                'totale' => Fmt::n($v['total'], 2), 'porzione' => Fmt::n($v['costPerPortion'] ?? null, 2), 'al_kg' => Fmt::n($v['costPerKg'] ?? null, 2),
                'ingredienti' => Fmt::n($v['expanded']['ingredients'] ?? null, 2), 'manodopera' => Fmt::n($v['expanded']['labor'] ?? null, 2), 'energia' => Fmt::n($v['expanded']['energy'] ?? null, 2),
                'completo' => (bool) ($v['complete'] ?? false),
            ] : null,
            'prezzo_menu' => $menuOut,
            'ingredienti' => array_map(fn ($l) => ['id' => $l['ingredientId'], 'nome' => $l['name'], 'quantita' => Fmt::n($l['quantity'], 3), 'unita' => $l['unit'],
                'costo' => Fmt::n($l['cost'] ?? null, 3), 'prezzo_unitario' => Fmt::n($l['unitPrice'] ?? null, 4), 'unita_base' => $l['baseUnit'] ?? null], $lines('ingredientLines')),
            'semilavorati' => array_map(fn ($l) => ['id' => $l['recipeId'], 'nome' => $l['name'], 'quantita' => Fmt::n($l['quantity'], 3), 'unita' => $l['unit'], 'costo' => Fmt::n($l['cost'] ?? null, 3)], $lines('subrecipeLines')),
            'manodopera' => array_map(fn ($l) => ['nome' => $l['name'], 'minuti' => Fmt::n($l['activeMinutes'] ?? null, 1), 'costo' => Fmt::n($l['cost'] ?? null, 3)], $lines('laborLines')),
            'strumenti' => array_map(fn ($l) => ['nome' => $l['name'], 'minuti' => Fmt::n($l['minutes'] ?? null, 1), 'costo' => Fmt::n($l['cost'] ?? null, 3)], $lines('equipmentLines')),
            'avvisi' => array_values(array_map(fn ($i) => $i['message'], array_filter($v['issues'] ?? [], fn ($i) => in_array($i['severity'] ?? '', ['warning', 'error'], true)))),
            'componenti' => $v ? [] : array_map(fn ($c) => ['tipo' => $c['kind'] === 'recipe' ? 'semilavorato' : 'prodotto', 'id' => $c['ingredientId'] ?? $c['recipeId'], 'nome' => $c['ref']['name'] ?? null,
                'quantita' => Fmt::n($c['quantity'], 3), 'unita' => $c['unit']], $rev['components'] ?? []),
            'usato_in' => array_map(fn ($r) => ['id' => $r['id'], 'titolo' => $r['title'] ?? null], $d['usedBy'] ?? []),
            'link' => config('foodcost.app_url').'/ricette/'.$d['id'],
        ];
    }

    private static function recipeCost(Api $api, array $a): ToolResult
    {
        $s = self::recipeSummary($api->get('/recipes/'.$a['ricetta_id']));
        if (! $s['costo']) {
            return new ToolResult("{$s['titolo']}: il tuo ruolo non vede i costi. Ingredienti: ".implode(', ', array_map(fn ($c) => $c['nome'].' '.Fmt::num($c['quantita'], 3).' '.$c['unita'], $s['componenti'])).'.', $s);
        }
        $c = $s['costo'];
        $t = "{$s['titolo']}: costo totale ".Fmt::eur($c['totale'])
            .($c['porzione'] !== null ? ', '.Fmt::eur($c['porzione']).' a porzione ('.Fmt::num($s['resa']['porzioni']).' porzioni)' : '')
            .($c['al_kg'] !== null ? ', '.Fmt::eur($c['al_kg']).' al kg' : '')
            .'. Ingredienti '.Fmt::eur($c['ingredienti']).', manodopera '.Fmt::eur($c['manodopera']).', energia '.Fmt::eur($c['energia']).'.';
        if ($s['prezzo_menu']) {
            $m = $s['prezzo_menu'];
            $t .= ' Prezzo in menu '.Fmt::eur($m['con_iva']).' (netto '.Fmt::eur($m['netto']).')'.($m['food_cost_percento'] !== null ? ': food cost '.Fmt::pct($m['food_cost_percento']).', margine '.Fmt::eur($m['margine_porzione']).' a porzione.' : '.');
        }
        if (! $c['completo']) {
            $t .= ' Attenzione: il costo è incompleto (mancano prezzi o pesi).';
        }

        return new ToolResult($t, $s);
    }

    /** Quanto pesa un prodotto nel costo di una valutazione (anche dentro i semilavorati, in proporzione alla quota usata). */
    private static function contribution(array $v, string $ingredientId): float
    {
        $sum = 0.0;
        foreach ($v['ingredientLines'] ?? [] as $l) {
            if (($l['ingredientId'] ?? null) === $ingredientId) {
                $sum += (float) ($l['cost'] ?? 0);
            }
        }
        foreach ($v['subrecipeLines'] ?? [] as $l) {
            if (isset($l['sub']) && is_array($l['sub'])) {
                $sum += (float) ($l['fraction'] ?? 0) * self::contribution($l['sub'], $ingredientId);
            }
        }

        return $sum;
    }

    private static function simulate(Api $api, array $a): ToolResult
    {
        if (! $api->auth()->can('costs.read')) {
            return ToolResult::error('Il tuo ruolo non vede i costi: non posso simulare variazioni di prezzo.');
        }
        $p = $api->get('/ingredients/'.$a['prodotto_id']);
        $list = $api->get('/ingredients', ['q' => $p['code'] ?: $p['name'], 'pageSize' => 50]);
        $row = collect($list['data'] ?? [])->firstWhere('id', $p['id']);
        $old = isset($row['price']['unitPrice']) ? (float) $row['price']['unitPrice'] : 0.0;
        $base = $row['price']['baseUnit'] ?? 'kg';
        if ($old <= 0) {
            return ToolResult::error("{$p['name']} non ha un prezzo: registra prima un prezzo per simulare una variazione.");
        }
        if (isset($a['nuovo_prezzo_unitario']) && is_numeric($a['nuovo_prezzo_unitario'])) {
            $new = (float) $a['nuovo_prezzo_unitario'];
        } elseif (isset($a['variazione_percentuale']) && is_numeric($a['variazione_percentuale'])) {
            $new = $old * (1 + (float) $a['variazione_percentuale'] / 100);
        } else {
            return ToolResult::error('Indica variazione_percentuale (es. 10) oppure nuovo_prezzo_unitario.');
        }
        $factor = $new / $old;

        // ricette che lo usano direttamente e, risalendo, quelle che usano quei semilavorati
        $queue = array_column($p['usedIn'] ?? [], 'id');
        $seen = [];
        $recipes = [];
        while ($queue && count($seen) < 40) {
            $id = array_shift($queue);
            if (isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            $d = $api->get('/recipes/'.$id);
            $recipes[] = $d;
            foreach ($d['usedBy'] ?? [] as $u) {
                $queue[] = $u['id'];
            }
        }
        $prof = null;
        if ($api->auth()->role === 'admin' && Licensing::has($api->auth()->companyId(), 'profitability')) {
            try {
                $prof = $api->get('/profitability');
            } catch (\Throwable) {
                $prof = null;
            }
        }
        $dishes = collect($prof['dishes'] ?? [])->keyBy('recipeId');
        $fixedWeekly = isset($prof['totals']['weekly']) ? (float) $prof['totals']['weekly'] : null;

        $out = [];
        foreach ($recipes as $d) {
            $v = $d['valuation'] ?? null;
            if (! $v) {
                continue;
            }
            $contrib = self::contribution($v, $p['id']);
            if ($contrib <= 0) {
                continue;
            }
            $delta = $contrib * ($factor - 1);
            $total = (float) $v['total'];
            $portions = isset($v['portions']) && (float) $v['portions'] > 0 ? (float) $v['portions'] : null;
            $s = self::recipeSummary($d);
            $item = [
                'id' => $d['id'], 'titolo' => $d['title'],
                'costo_prima' => round($total, 2), 'costo_dopo' => round($total + $delta, 2),
                'porzione_prima' => $portions ? round($total / $portions, 3) : null, 'porzione_dopo' => $portions ? round(($total + $delta) / $portions, 3) : null,
                'variazione_percento' => $total > 0 ? round($delta / $total * 100, 2) : null,
                'peso_prodotto_nel_costo_percento' => $total > 0 ? round($contrib / $total * 100, 1) : null,
            ];
            if ($s['prezzo_menu'] && $portions) {
                $net = (float) $d['menuPrice']['menuPrice'] / (1 + (float) ($d['menuPrice']['vatPercent'] ?? 10) / 100);
                $item['food_cost_prima'] = round($total / $portions / $net * 100, 1);
                $item['food_cost_dopo'] = round(($total + $delta) / $portions / $net * 100, 1);
            }
            $dish = $dishes->get($d['id']);
            if ($dish && $fixedWeekly && $portions && isset($dish['margin']) && $dish['margin'] !== null) {
                $m0 = (float) $dish['margin'];
                $m1 = $m0 - $delta / $portions;
                $item['pareggio_settimana_prima'] = $m0 > 0 ? (int) ceil($fixedWeekly / $m0) : null;
                $item['pareggio_settimana_dopo'] = $m1 > 0 ? (int) ceil($fixedWeekly / $m1) : null;
            }
            $out[] = $item;
        }
        usort($out, fn ($x, $y) => ($y['variazione_percento'] ?? 0) <=> ($x['variazione_percento'] ?? 0));
        $data = ['prodotto' => ['id' => $p['id'], 'nome' => $p['name'], 'unita' => $base, 'prezzo_attuale' => round($old, 4), 'prezzo_simulato' => round($new, 4), 'variazione_percento' => round(($factor - 1) * 100, 2)],
            'ricette' => $out, 'nota' => 'Simulazione: nessun dato è stato modificato.'];
        $t = "Simulazione {$p['name']}: da ".Fmt::eur($old)." a ".Fmt::eur($new)."/{$base} (".($factor >= 1 ? '+' : '').Fmt::pct(($factor - 1) * 100).'). ';
        $t .= $out ? count($out).' ricette interessate:'."\n".implode("\n", array_map(fn ($r) => '- '.$r['titolo'].': '.Fmt::eur($r['costo_prima']).' → '.Fmt::eur($r['costo_dopo'])
            .(isset($r['food_cost_dopo']) ? ', food cost '.Fmt::pct($r['food_cost_prima']).' → '.Fmt::pct($r['food_cost_dopo']) : '')
            .(isset($r['pareggio_settimana_dopo']) ? ', pareggio '.$r['pareggio_settimana_prima'].' → '.$r['pareggio_settimana_dopo'].' a settimana' : ''), array_slice($out, 0, 15)))
            : 'Nessuna ricetta usa questo prodotto.';

        return new ToolResult($t, $data);
    }

    private static function profitability(Api $api): ToolResult
    {
        $p = $api->get('/profitability');
        $ref = $p['settings']['referenceRecipeId'] ?? null;
        $dishes = collect($p['dishes'] ?? []);
        $mapDish = fn ($d) => [
            'id' => $d['recipeId'], 'titolo' => $d['title'], 'categoria' => $d['category'], 'prezzo_menu' => Fmt::n($d['menuPrice'] ?? null), 'iva_percento' => Fmt::n($d['vatPercent'] ?? null, 1),
            'prezzo_netto' => Fmt::n($d['netPrice'] ?? null), 'costo_variabile' => Fmt::n($d['variableCost'] ?? null), 'margine' => Fmt::n($d['margin'] ?? null), 'margine_percento' => Fmt::n($d['marginPercent'] ?? null, 1),
            'pareggio_settimana' => isset($d['perWeek']) && $d['perWeek'] !== null ? (int) ceil((float) $d['perWeek']) : null,
            'pareggio_giorno' => isset($d['perOpenDay']) && $d['perOpenDay'] !== null ? (int) ceil((float) $d['perOpenDay']) : null,
            'problema' => $d['issue'] ?? null,
        ];
        $refDish = $ref ? $dishes->firstWhere('recipeId', $ref) : null;
        $w = $p['week'] ?? [];
        $data = [
            'data' => $p['date'] ?? null, 'giorni_apertura_settimana' => $p['openDaysPerWeek'] ?? null,
            'costi_fissi' => ['mensili' => Fmt::n($p['totals']['monthly'] ?? null), 'settimanali' => Fmt::n($p['totals']['weekly'] ?? null), 'per_giorno_apertura' => Fmt::n($p['totals']['perOpenDay'] ?? null)],
            'voci' => array_map(fn ($l) => ['voce' => $l['label'], 'dettaglio' => $l['detail'] ?? null, 'mensile' => Fmt::n($l['monthly'] ?? null)], $p['lines'] ?? []),
            'piatto_riferimento' => $refDish ? $mapDish($refDish) : null,
            'settimana' => ['dal' => $w['from'] ?? null, 'al' => $w['to'] ?? null, 'con_vendite' => (bool) ($w['hasSales'] ?? false), 'incasso' => Fmt::n($w['revenue'] ?? null),
                'margine_realizzato' => Fmt::n($w['contribution'] ?? null), 'mancano_al_pareggio' => Fmt::n($w['gap'] ?? null), 'piatti_venduti' => $w['dishesSold'] ?? 0, 'coperti' => $w['covers'] ?? 0],
            'piatti' => $dishes->filter(fn ($d) => ($d['margin'] ?? null) !== null)->sortByDesc(fn ($d) => (float) $d['margin'])->take(30)->map($mapDish)->values()->all(),
            'senza_prezzo_o_porzioni' => $dishes->filter(fn ($d) => ($d['issue'] ?? null) !== null)->count(),
            'link' => config('foodcost.app_url').'/redditivita',
        ];
        $t = 'Costi fissi: '.Fmt::eur($data['costi_fissi']['settimanali']).' a settimana ('.Fmt::eur($data['costi_fissi']['per_giorno_apertura']).' per giorno di apertura).';
        if ($data['piatto_riferimento'] && $data['piatto_riferimento']['pareggio_settimana']) {
            $r = $data['piatto_riferimento'];
            $t .= " Per andare in pari servono {$r['pareggio_settimana']} {$r['titolo']} a settimana ({$r['pareggio_giorno']} al giorno), margine ".Fmt::eur($r['margine']).' ciascuna.';
        }
        if ($data['settimana']['con_vendite']) {
            $t .= ' Questa settimana: incasso '.Fmt::eur($data['settimana']['incasso']).', mancano '.Fmt::eur($data['settimana']['mancano_al_pareggio']).' al pareggio.';
        }

        return new ToolResult($t, $data);
    }

    private static function changes(Api $api, array $a): ToolResult
    {
        if (! $api->auth()->can('costs.read')) {
            return new ToolResult('Il tuo ruolo non vede i costi, quindi non ci sono variazioni da mostrare.', ['variazioni' => []]);
        }
        $lim = min(20, max(1, (int) ($a['limite'] ?? 10)));
        $al = $api->get('/alerts');
        $items = [];
        foreach (array_slice($al['recipes'] ?? [], 0, $lim) as $r) {
            $d = $api->get('/recipes/'.$r['id']);
            $items[] = ['tipo' => 'ricetta', 'id' => $d['id'], 'nome' => $d['title'], 'variazioni' => array_map(fn ($c) => ['quando' => $c['createdAt'], 'cosa' => $c['lines'], 'motivo' => $c['source'] ?? null,
                'prima' => Fmt::n($c['before'] ?? null), 'dopo' => Fmt::n($c['after'] ?? null), 'porzione_prima' => Fmt::n($c['beforePortion'] ?? null), 'porzione_dopo' => Fmt::n($c['afterPortion'] ?? null)], array_slice($d['changes'] ?? [], 0, 5))];
        }
        foreach (array_slice($al['ingredients'] ?? [], 0, $lim) as $r) {
            $d = $api->get('/ingredients/'.$r['id']);
            $items[] = ['tipo' => 'prodotto', 'id' => $d['id'], 'nome' => $d['name'], 'variazioni' => array_map(fn ($c) => ['quando' => $c['createdAt'], 'cosa' => $c['lines'], 'motivo' => $c['source'] ?? null,
                'prima' => Fmt::n($c['before'] ?? null, 4), 'dopo' => Fmt::n($c['after'] ?? null, 4)], array_slice($d['changes'] ?? [], 0, 5))];
        }
        $t = $items ? count($items)." elementi con variazioni non ancora viste:\n".implode("\n", array_map(fn ($i) => "- {$i['nome']} ({$i['tipo']}): ".implode('; ', array_merge(...array_map(fn ($c) => $c['cosa'], array_slice($i['variazioni'], 0, 1)))), $items))
            : 'Nessuna variazione di costo da vedere.';

        return new ToolResult($t, ['variazioni' => $items]);
    }
}
