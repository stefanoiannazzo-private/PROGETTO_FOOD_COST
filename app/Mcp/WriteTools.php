<?php

declare(strict_types=1);

namespace App\Mcp;

use App\Services\Licensing;
use App\Support\Clock;
use Illuminate\Http\UploadedFile;

/**
 * NUOVO (D41, fase 2) — strumenti che modificano i dati. Regola: senza conferma=true restituiscono solo un'ANTEPRIMA
 * (niente viene salvato); l'assistente la mostra e richiama lo strumento con conferma=true dopo un «sì» esplicito.
 * Passano dalle stesse API dell'app: permessi, licenza, validazioni, avvisi di variazione e audit restano gli stessi.
 */
final class WriteTools
{
    private const UUID = ['type' => 'string', 'pattern' => '^[0-9a-fA-F-]{36}$'];

    private const CONFIRM = ['type' => 'boolean', 'description' => 'true per salvare, solo dopo che la persona ha visto l’anteprima e ha risposto di sì. Senza, lo strumento restituisce solo l’anteprima e non salva nulla.'];

    private const CODE = ['type' => 'string', 'description' => 'Il codice_conferma restituito dall’anteprima: obbligatorio con conferma=true. Si ottiene solo chiamando prima lo strumento senza conferma.'];

    /** NUOVO (D56) — secondi minimi tra anteprima e conferma: chi conferma deve aver avuto il tempo di leggerla. */
    public const MIN_WAIT = 4;

    /** NUOVO (D56) — validità del codice di conferma (secondi). */
    public const MAX_AGE = 1800;

    private const COMPONENT = ['type' => 'object', 'properties' => [
        'prodotto_id' => self::UUID + ['description' => 'Prodotto (da cerca_prodotti)'],
        'ricetta_id' => self::UUID + ['description' => 'Oppure un semilavorato (da cerca_ricette)'],
        'quantita' => ['type' => 'number', 'exclusiveMinimum' => 0],
        'unita' => ['type' => 'string', 'enum' => ['g', 'kg', 'ml', 'cl', 'l', 'pz'], 'description' => 'Unità della quantità'],
    ], 'required' => ['quantita', 'unita']];

    /** @return list<Tool> */
    public static function all(): array
    {
        return [
            new Tool('registra_prezzo', 'Registra un prezzo', 'Registra un nuovo prezzo pagato per un prodotto (senza IVA), valido da una data: aggiorna i costi di tutte le ricette che lo usano. Il prezzo è per la confezione con cui il prodotto è registrato (indicata nella scheda del prodotto), salvo indicare un’altra confezione della stessa grandezza. Prima mostra l’anteprima.',
                ['properties' => [
                    'prodotto_id' => self::UUID,
                    'prezzo' => ['type' => 'number', 'minimum' => 0, 'description' => 'Prezzo senza IVA della confezione'],
                    'data' => ['type' => 'string', 'format' => 'date', 'description' => 'Da quando vale (AAAA-MM-GG). Predefinita: oggi'],
                    'contenuto_confezione' => ['type' => 'number', 'exclusiveMinimum' => 0, 'description' => 'Facoltativo: contenuto della confezione pagata, se diversa da quella registrata'],
                    'unita_confezione' => ['type' => 'string', 'enum' => ['g', 'kg', 'ml', 'cl', 'l', 'pz']],
                    'fonte' => ['type' => 'string', 'description' => 'Facoltativo: es. «fattura 123», «listino ottobre»'],
                    'conferma' => self::CONFIRM, 'codice_conferma' => self::CODE,
                ], 'required' => ['prodotto_id', 'prezzo']],
                fn (Api $api, array $a) => self::addPrice($api, $a), readOnly: false, ui: 'ui://ricettaquadra/anteprima.html', perms: ['ingredients.manage', 'costs.read']),

            new Tool('segna_preferito', 'Segna come preferito', 'Accende o spegne la stellina «preferito» di un prodotto: i preferiti compaiono per primi quando si cerca un ingrediente in ricetta.',
                ['properties' => ['prodotto_id' => self::UUID, 'preferito' => ['type' => 'boolean']], 'required' => ['prodotto_id', 'preferito']],
                fn (Api $api, array $a) => self::favorite($api, $a), readOnly: false, perms: ['ingredients.manage']),

            new Tool('crea_prodotto', 'Crea un prodotto', 'Crea un nuovo prodotto (ingrediente o materiale). Come si paga: al kg, al litro, al pezzo (con il peso del pezzo) o a confezione (contenuto, es. 24 pz, 1,5 kg, 750 ml; per le confezioni a pezzi serve il peso di un pezzo, tranne per i prodotti non alimentari). Prima mostra l’anteprima.',
                ['properties' => [
                    'nome' => ['type' => 'string'], 'categoria' => ['type' => 'string'], 'fornitore' => ['type' => 'string'],
                    'come_si_paga' => ['type' => 'string', 'enum' => ['kg', 'litro', 'pezzo', 'confezione']],
                    'contenuto_confezione' => ['type' => 'number', 'exclusiveMinimum' => 0, 'description' => 'Solo per «confezione»'],
                    'unita_confezione' => ['type' => 'string', 'enum' => ['g', 'kg', 'ml', 'cl', 'l', 'pz'], 'description' => 'Solo per «confezione»'],
                    'peso_pezzo_g' => ['type' => 'number', 'exclusiveMinimum' => 0, 'description' => 'Peso (o ml) di un pezzo: per «pezzo» e per confezioni a pezzi'],
                    'prezzo' => ['type' => 'number', 'minimum' => 0, 'description' => 'Facoltativo: prezzo senza IVA (al kg, al litro, al pezzo o della confezione)'],
                    'data_prezzo' => ['type' => 'string', 'format' => 'date'],
                    'conferma' => self::CONFIRM, 'codice_conferma' => self::CODE,
                ], 'required' => ['nome', 'categoria', 'fornitore', 'come_si_paga']],
                fn (Api $api, array $a) => self::createProduct($api, $a), readOnly: false, ui: 'ui://ricettaquadra/anteprima.html', perms: ['ingredients.manage']),

            new Tool('crea_ricetta', 'Crea una ricetta', 'Crea una nuova ricetta in BOZZA con i suoi ingredienti (prodotti o semilavorati) e mostra subito il costo. Manodopera, strumenti e fasi si aggiungono poi nell’app. Prima mostra l’anteprima con il costo.',
                ['properties' => [
                    'titolo' => ['type' => 'string'], 'categoria' => ['type' => 'string'],
                    'porzioni' => ['type' => 'number', 'exclusiveMinimum' => 0], 'peso_finale_kg' => ['type' => 'number', 'exclusiveMinimum' => 0, 'description' => 'Facoltativo: peso dopo la cottura'],
                    'componenti' => ['type' => 'array', 'items' => self::COMPONENT, 'minItems' => 1],
                    'istruzioni' => ['type' => 'string'],
                    'prezzo_menu' => ['type' => 'number', 'minimum' => 0, 'description' => 'Facoltativo, IVA inclusa (solo amministratore)'],
                    'iva_percento' => ['type' => 'number', 'minimum' => 0, 'maximum' => 100, 'default' => 10],
                    'conferma' => self::CONFIRM, 'codice_conferma' => self::CODE,
                ], 'required' => ['titolo', 'componenti']],
                fn (Api $api, array $a) => self::createRecipe($api, $a), readOnly: false, ui: 'ui://ricettaquadra/anteprima.html', perms: ['recipes.manage']),

            new Tool('modifica_ricetta', 'Modifica una ricetta', 'Modifica gli ingredienti di una ricetta (aggiungi, cambia quantità, togli), il titolo o le porzioni; il resto (fasi, strumenti, manodopera) resta com’è. Salva una nuova revisione. Prima mostra il costo prima e dopo.',
                ['properties' => [
                    'ricetta_id' => self::UUID,
                    'titolo' => ['type' => 'string'], 'porzioni' => ['type' => 'number', 'exclusiveMinimum' => 0], 'peso_finale_kg' => ['type' => 'number', 'exclusiveMinimum' => 0],
                    'aggiungi' => ['type' => 'array', 'items' => self::COMPONENT],
                    'cambia' => ['type' => 'array', 'items' => self::COMPONENT, 'description' => 'Componenti già presenti (stesso prodotto_id o ricetta_id) con la nuova quantità'],
                    'togli' => ['type' => 'array', 'items' => self::UUID, 'description' => 'prodotto_id o ricetta_id da togliere'],
                    'conferma' => self::CONFIRM, 'codice_conferma' => self::CODE,
                ], 'required' => ['ricetta_id']],
                fn (Api $api, array $a) => self::editRecipe($api, $a), readOnly: false, ui: 'ui://ricettaquadra/anteprima.html', perms: ['recipes.manage']),

            new Tool('imposta_prezzo_menu', 'Prezzo in menu', 'Imposta il prezzo in menu (IVA inclusa) di una ricetta: cambia food cost %, margine e pareggio. Solo per l’amministratore. Prima mostra l’anteprima.',
                ['properties' => ['ricetta_id' => self::UUID, 'prezzo_con_iva' => ['type' => 'number', 'minimum' => 0], 'iva_percento' => ['type' => 'number', 'minimum' => 0, 'maximum' => 100, 'default' => 10], 'conferma' => self::CONFIRM, 'codice_conferma' => self::CODE],
                    'required' => ['ricetta_id', 'prezzo_con_iva']],
                fn (Api $api, array $a) => self::menuPrice($api, $a), readOnly: false, ui: 'ui://ricettaquadra/anteprima.html'),

            new Tool('carica_fattura', 'Carica una fattura', 'Legge una fattura elettronica del fornitore (XML FatturaPA; anche .p7m o .zip in base64) e restituisce le righe con la proposta per ognuna: prodotto esistente, nuovo prodotto o da ignorare. Non registra prezzi: la registrazione è un passo separato, con lo strumento conferma_fattura.',
                ['properties' => [
                    'contenuto_xml' => ['type' => 'string', 'description' => 'Testo XML della fattura'],
                    'file_base64' => ['type' => 'string', 'description' => 'In alternativa: il file (.xml, .xml.p7m, .zip) codificato in base64'],
                    'nome_file' => ['type' => 'string'],
                ]],
                fn (Api $api, array $a) => self::uploadInvoice($api, $a), readOnly: false, ui: 'ui://ricettaquadra/fattura.html', perms: ['imports.manage', 'ingredients.manage', 'costs.read']),

            new Tool('conferma_fattura', 'Registra la fattura', 'Registra i prezzi di una fattura caricata con carica_fattura, alla data della fattura. Per ogni riga si può cambiare la proposta: azione «esistente» (con prodotto_id), «nuovo» (con nome, categoria e come si paga) o «ignora». Senza conferma=true mostra il riepilogo.',
                ['properties' => [
                    'fattura_id' => self::UUID,
                    'righe' => ['type' => 'array', 'description' => 'Solo le righe da cambiare rispetto alla proposta', 'items' => ['type' => 'object', 'properties' => [
                        'n' => ['type' => 'integer', 'description' => 'Numero di riga'],
                        'azione' => ['type' => 'string', 'enum' => ['esistente', 'nuovo', 'ignora']],
                        'prodotto_id' => self::UUID, 'nome' => ['type' => 'string'], 'categoria' => ['type' => 'string'],
                        'come_si_paga' => ['type' => 'string', 'enum' => ['kg', 'litro', 'confezione']],
                        'contenuto_confezione' => ['type' => 'number'], 'unita_confezione' => ['type' => 'string', 'enum' => ['g', 'kg', 'ml', 'cl', 'l', 'pz']],
                        'peso_pezzo' => ['type' => 'number'], 'unita_pezzo' => ['type' => 'string', 'enum' => ['g', 'ml']],
                    ], 'required' => ['n', 'azione']]],
                    'conferma' => self::CONFIRM, 'codice_conferma' => self::CODE,
                ], 'required' => ['fattura_id']],
                fn (Api $api, array $a) => self::confirmInvoice($api, $a), readOnly: false, ui: 'ui://ricettaquadra/fattura.html', perms: ['imports.manage', 'ingredients.manage', 'costs.read']),
        ];
    }

    private static function preview(string $what, array $data, string $text, ?string $code = null, string $note = ''): ToolResult
    {
        $data = [...$data, 'codice_conferma' => $code];
        $how = $code ? "Mostra l’anteprima alla persona e aspetta la sua risposta. Solo dopo un «sì» esplicito, in un messaggio successivo, richiama lo stesso strumento con gli stessi parametri, conferma=true e codice_conferma={$code}."
            : 'Per salvare servono prima i dati mancanti.';

        return new ToolResult(trim("ANTEPRIMA: nulla è stato salvato. {$note} {$text}")."\n{$how}", ['anteprima' => true, 'azione' => $what, ...$data]);
    }

    private static function confirmed(array $a): bool
    {
        return ($a['conferma'] ?? false) === true || ($a['conferma'] ?? null) === 'true';
    }

    /**
     * NUOVO (D56) — la conferma vale solo con il codice di un'anteprima della stessa persona, stesso strumento e stessi
     * parametri, data da almeno MIN_WAIT secondi: l'assistente non può salvare con una sola chiamata né subito dopo
     * l'anteprima, senza che la persona l'abbia vista. Senza stato: il codice è firmato con la chiave dell'app.
     * Restituisce null se si può salvare, altrimenti l'anteprima da mostrare.
     */
    private static function gate(string $what, Api $api, array $a, array $data, string $text): ?ToolResult
    {
        $now = now()->getTimestamp();
        $fresh = self::code($what, $api, $a, $now);
        if (! self::confirmed($a)) {
            return self::preview($what, $data, $text, $fresh);
        }
        $given = (string) ($a['codice_conferma'] ?? '');
        if (! preg_match('/^(\d{9,11})-([0-9a-f]{16})$/', $given, $m) || ! hash_equals(self::code($what, $api, $a, (int) $m[1]), $given)) {
            return self::preview($what, $data, $text, $fresh, 'Per salvare serve il codice di un’anteprima già mostrata alla persona con questi stessi parametri.');
        }
        $age = $now - (int) $m[1];
        if ($age < self::MIN_WAIT) {
            return self::preview($what, $data, $text, $given, 'La persona non ha ancora avuto modo di vedere l’anteprima.');
        }
        if ($age > self::MAX_AGE) {
            return self::preview($what, $data, $text, $fresh, 'L’anteprima precedente è scaduta: eccola aggiornata.');
        }

        return null;
    }

    private static function code(string $what, Api $api, array $a, int $issued): string
    {
        $auth = $api->auth();
        $args = $a;
        unset($args['conferma'], $args['codice_conferma']);
        $payload = implode('|', [$what, $auth->userId(), $auth->companyId(), $issued, json_encode(self::canon($args))]);

        return $issued.'-'.substr(hash_hmac('sha256', $payload, (string) config('app.key')), 0, 16);
    }

    /** Parametri in forma canonica: chiavi ordinate, numeri senza zeri superflui, valori vuoti tolti. */
    private static function canon(mixed $v): mixed
    {
        if (is_array($v)) {
            $v = array_filter($v, fn ($x) => $x !== null && $x !== '' && $x !== []);
            if (! array_is_list($v)) {
                ksort($v);
            }

            return array_map(fn ($x) => self::canon($x), $v);
        }

        return is_int($v) || is_float($v) || (is_string($v) && is_numeric($v)) ? self::dec($v) : $v;
    }

    private static function dec(mixed $v): string
    {
        return rtrim(rtrim(number_format((float) $v, 6, '.', ''), '0'), '.');
    }

    private static function unitPriceOf(float $price, float $content, string $unit): array
    {
        [$base, $f] = match ($unit) {
            'g' => ['kg', 0.001], 'kg' => ['kg', 1.0], 'ml' => ['l', 0.001], 'cl' => ['l', 0.01], 'l' => ['l', 1.0], default => ['pz', 1.0],
        };
        $q = $content * $f;

        return [$q > 0 ? round($price / $q, 4) : null, $base];
    }

    // ───────────────────────── prezzi e prodotti ─────────────────────────

    private static function addPrice(Api $api, array $a): ToolResult
    {
        $p = $api->get('/ingredients/'.$a['prodotto_id']);
        $date = isset($a['data']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $a['data']) ? (string) $a['data'] : Clock::today();
        $content = isset($a['contenuto_confezione']) ? (float) $a['contenuto_confezione'] : (float) $p['packageContent'];
        $unit = (string) ($a['unita_confezione'] ?? $p['packageUnit']);
        $price = (float) $a['prezzo'];
        [$newUnit, $base] = self::unitPriceOf($price, $content, $unit);
        $cur = $p['currentPrice'] ?? null;
        $oldUnit = $cur ? self::unitPriceOf((float) $cur['package_price'], (float) $cur['package_content'], (string) $cur['package_unit'])[0] : null;
        $data = [
            'prodotto' => ['id' => $p['id'], 'nome' => $p['name'], 'fornitore' => $p['supplier']],
            'prezzo' => ['confezione' => round($price, 4), 'per' => Fmt::per(self::dec($content), $unit), 'unitario' => $newUnit, 'unita' => $base, 'dal' => $date],
            'prima' => $cur ? ['confezione' => Fmt::n($cur['package_price'], 4), 'per' => Fmt::per($cur['package_content'], $cur['package_unit']), 'unitario' => $oldUnit, 'dal' => $cur['valid_from']] : null,
            'variazione_percento' => $oldUnit ? round(($newUnit / $oldUnit - 1) * 100, 1) : null,
            'ricette_interessate' => count($p['usedIn'] ?? []),
        ];
        $txt = "{$p['name']}: ".Fmt::eur($price).' '.$data['prezzo']['per'].' dal '.$date.' ('.Fmt::eur($newUnit).'/'.$base.')'
            .($data['prima'] ? ', prima '.Fmt::eur($data['prima']['unitario']).'/'.$base.' ('.($data['variazione_percento'] >= 0 ? '+' : '').Fmt::pct($data['variazione_percento']).')' : '')
            .'. Ricette che lo usano: '.$data['ricette_interessate'].'.';
        if ($data['variazione_percento'] !== null && abs($data['variazione_percento']) >= 50) {
            $txt .= ' ATTENZIONE: variazione molto grande, controlla che la confezione sia giusta.';
        }
        if ($gate = self::gate('registra_prezzo', $api, $a, $data, $txt)) {
            return $gate;
        }
        $body = ['packagePrice' => self::dec($price), 'validFrom' => $date, 'source' => isset($a['fonte']) ? mb_substr((string) $a['fonte'], 0, 120) : 'Assistente AI'];
        if (isset($a['contenuto_confezione']) || isset($a['unita_confezione'])) {
            $body['packageContent'] = self::dec($content);
            $body['packageUnit'] = $unit;
        }
        $api->post('/ingredients/'.$p['id'].'/prices', $body);

        return new ToolResult("Fatto: registrato il prezzo. {$txt}", ['salvato' => true, 'azione' => 'registra_prezzo', ...$data]);
    }

    private static function favorite(Api $api, array $a): ToolResult
    {
        $on = (bool) $a['preferito'];
        $api->put('/ingredients/'.$a['prodotto_id'].'/favorite', ['favorite' => $on]);
        $p = $api->get('/ingredients/'.$a['prodotto_id']);

        return new ToolResult(($on ? 'Stellina accesa su ' : 'Stellina tolta da ').$p['name'].'.', ['id' => $p['id'], 'nome' => $p['name'], 'preferito' => $on]);
    }

    private static function createProduct(Api $api, array $a): ToolResult
    {
        $how = (string) $a['come_si_paga'];
        $piece = isset($a['peso_pezzo_g']) ? (float) $a['peso_pezzo_g'] : null;
        $body = ['name' => trim((string) $a['nome']), 'category' => trim((string) $a['categoria']), 'supplier' => trim((string) $a['fornitore'])];
        switch ($how) {
            case 'kg':
                $body += ['purchaseUnit' => 'kg', 'packageContent' => '1', 'packageUnit' => 'kg', 'usageUnit' => 'g'];
                break;
            case 'litro':
                $body += ['purchaseUnit' => 'litro', 'packageContent' => '1', 'packageUnit' => 'l', 'usageUnit' => 'ml'];
                break;
            case 'pezzo':
                if (! $piece) {
                    return ToolResult::error('Per un prodotto pagato al pezzo indica peso_pezzo_g (quanto pesa un pezzo in grammi).');
                }
                $body += ['purchaseUnit' => 'pezzo', 'packageContent' => self::dec($piece), 'packageUnit' => 'g', 'usageUnit' => 'g'];
                break;
            default:
                $c = isset($a['contenuto_confezione']) ? (float) $a['contenuto_confezione'] : 0.0;
                $u = (string) ($a['unita_confezione'] ?? '');
                if ($c <= 0 || $u === '') {
                    return ToolResult::error('Per un prodotto a confezione indica contenuto_confezione e unita_confezione (es. 24 pz, 1,5 kg, 750 ml).');
                }
                $usage = in_array($u, ['g', 'kg'], true) ? 'g' : (in_array($u, ['ml', 'cl', 'l'], true) ? 'ml' : ($piece ? 'g' : 'pz'));
                $body += ['purchaseUnit' => 'confezione', 'packageContent' => self::dec($c), 'packageUnit' => $u, 'usageUnit' => $usage];
                if ($u === 'pz' && $piece) {
                    $body['unitWeightKg'] = self::dec($piece / 1000);
                }
        }
        if (isset($a['prezzo']) && is_numeric($a['prezzo'])) {
            $body['initialPrice'] = ['packagePrice' => self::dec($a['prezzo']), 'validFrom' => isset($a['data_prezzo']) ? (string) $a['data_prezzo'] : Clock::today(), 'source' => 'Assistente AI'];
        }
        $similar = $api->get('/ingredients', ['q' => mb_substr($body['name'], 0, 30), 'pageSize' => 5]);
        $dups = array_map(fn ($r) => ['id' => $r['id'], 'nome' => $r['name'], 'fornitore' => $r['supplier']], $similar['data'] ?? []);
        [$unitPrice, $base] = isset($body['initialPrice']) ? self::unitPriceOf((float) $a['prezzo'], (float) $body['packageContent'], $body['packageUnit']) : [null, null];
        $data = ['prodotto' => ['nome' => $body['name'], 'categoria' => $body['category'], 'fornitore' => $body['supplier'], 'come_si_paga' => $how,
            'confezione' => Fmt::per($body['packageContent'], $body['packageUnit']), 'peso_pezzo_g' => $piece, 'prezzo' => isset($a['prezzo']) ? (float) $a['prezzo'] : null, 'prezzo_unitario' => $unitPrice, 'unita' => $base],
            'simili_gia_presenti' => $dups];
        $txt = "Nuovo prodotto «{$body['name']}» ({$body['category']}, {$body['supplier']}), ".($how === 'confezione' ? 'a confezione '.Fmt::num($body['packageContent'], 3).' '.$body['packageUnit'] : 'pagato '.['kg' => 'al kg', 'litro' => 'al litro', 'pezzo' => 'al pezzo'][$how])
            .($unitPrice !== null ? ', prezzo '.Fmt::eur($a['prezzo']).' ('.Fmt::eur($unitPrice).'/'.$base.')' : ', senza prezzo').'.'
            .($dups ? ' Ci sono già prodotti simili: '.implode(', ', array_map(fn ($d) => $d['nome'].' ('.($d['fornitore'] ?? '—').')', $dups)).' — chiedi se non è meglio usare uno di quelli.' : '');
        if ($gate = self::gate('crea_prodotto', $api, $a, $data, $txt)) {
            return $gate;
        }
        $out = $api->post('/ingredients', $body);

        return new ToolResult("Fatto: creato il prodotto «{$body['name']}» (id {$out['id']}).", ['salvato' => true, 'azione' => 'crea_prodotto', 'id' => $out['id'], ...$data]);
    }

    // ───────────────────────── ricette ─────────────────────────

    /** Componenti dell'assistente → formato delle API. */
    private static function components(array $list): array
    {
        $out = [];
        foreach ($list as $i => $c) {
            $isRecipe = ! empty($c['ricetta_id']);
            if (! $isRecipe && empty($c['prodotto_id'])) {
                throw new \App\Support\AppError(422, 'validation_failed', 'Componente '.($i + 1).': indica prodotto_id oppure ricetta_id.');
            }
            $out[] = ['kind' => $isRecipe ? 'recipe' : 'ingredient', 'ingredientId' => $isRecipe ? null : $c['prodotto_id'], 'recipeId' => $isRecipe ? $c['ricetta_id'] : null,
                'quantity' => self::dec($c['quantita']), 'unit' => (string) $c['unita'], 'note' => null];
        }

        return $out;
    }

    private static function costLine(array $v): array
    {
        $portions = isset($v['portions']) && (float) $v['portions'] > 0 ? (float) $v['portions'] : null;

        return ['totale' => Fmt::n($v['total'] ?? null), 'porzione' => $portions ? round((float) $v['total'] / $portions, 2) : null, 'al_kg' => Fmt::n($v['costPerKg'] ?? null),
            'completo' => (bool) ($v['complete'] ?? false), 'avvisi' => array_values(array_map(fn ($i) => $i['message'], array_filter($v['issues'] ?? [], fn ($i) => in_array($i['severity'] ?? '', ['warning', 'error'], true))))];
    }

    private static function createRecipe(Api $api, array $a): ToolResult
    {
        $rev = ['components' => self::components($a['componenti'] ?? []), 'phases' => [], 'equipmentUses' => [], 'labor' => [],
            'portions' => isset($a['porzioni']) ? self::dec($a['porzioni']) : null, 'finalWeightKg' => isset($a['peso_finale_kg']) ? self::dec($a['peso_finale_kg']) : null,
            'instructions' => isset($a['istruzioni']) ? (string) $a['istruzioni'] : null];
        $title = trim((string) $a['titolo']);
        $canCost = $api->auth()->can('costs.read');
        $cost = $canCost ? self::costLine($api->post('/recipes/preview', ['title' => $title, 'revision' => $rev])) : null;
        $names = [];
        foreach ($a['componenti'] as $c) {
            $n = ! empty($c['ricetta_id']) ? ($api->get('/recipes/'.$c['ricetta_id'])['title'] ?? '?') : ($api->get('/ingredients/'.$c['prodotto_id'])['name'] ?? '?');
            $names[] = ['nome' => $n, 'quantita' => (float) $c['quantita'], 'unita' => $c['unita']];
        }
        $isAdmin = $api->auth()->role === 'admin';
        $menu = isset($a['prezzo_menu']) && $isAdmin ? ['con_iva' => (float) $a['prezzo_menu'], 'iva_percento' => (float) ($a['iva_percento'] ?? 10)] : null;
        if ($menu && $cost && $cost['porzione']) {
            $net = $menu['con_iva'] / (1 + $menu['iva_percento'] / 100);
            $menu['food_cost_percento'] = $net > 0 ? round($cost['porzione'] / $net * 100, 1) : null;
        }
        $data = ['ricetta' => ['titolo' => $title, 'categoria' => $a['categoria'] ?? null, 'porzioni' => $a['porzioni'] ?? null, 'stato' => 'bozza'], 'ingredienti' => $names, 'costo' => $cost, 'prezzo_menu' => $menu];
        $txt = "Nuova ricetta «{$title}» (bozza) con ".count($names).' componenti: '.implode(', ', array_map(fn ($n) => $n['nome'].' '.Fmt::num($n['quantita'], 3).' '.$n['unita'], $names)).'.'
            .($cost ? ' Costo ingredienti '.Fmt::eur($cost['totale']).($cost['porzione'] !== null ? ', '.Fmt::eur($cost['porzione']).' a porzione' : '').($cost['completo'] ? '' : ' (incompleto: '.implode('; ', array_slice($cost['avvisi'], 0, 3)).')').'.' : '')
            .($menu && isset($menu['food_cost_percento']) ? ' Food cost con prezzo '.Fmt::eur($menu['con_iva']).': '.Fmt::pct($menu['food_cost_percento']).'.' : '')
            .' Manodopera, strumenti e fasi si aggiungono poi nell’app.';
        if ($gate = self::gate('crea_ricetta', $api, $a, $data, $txt)) {
            return $gate;
        }
        $out = $api->post('/recipes', ['title' => $title, 'category' => $a['categoria'] ?? null, 'status' => 'draft', 'revision' => $rev]);
        if ($menu) {
            $api->put('/profitability/prices/'.$out['id'], ['menuPrice' => self::dec($menu['con_iva']), 'vatPercent' => self::dec($menu['iva_percento'])]);
        }
        $url = config('foodcost.app_url').'/ricette/'.$out['id'];

        return new ToolResult("Fatto: creata la ricetta «{$title}» in bozza (codice {$out['code']}). Si apre qui: {$url}", ['salvato' => true, 'azione' => 'crea_ricetta', 'id' => $out['id'], 'codice' => $out['code'], 'link' => $url, ...$data]);
    }

    /** Revisione attuale nel formato delle API (senza i campi di sola lettura). */
    private static function revisionBody(array $r): array
    {
        $pick = fn (array $x, array $keys) => array_intersect_key($x, array_flip($keys));

        return [
            'instructions' => $r['instructions'] ?? null, 'finalQuantity' => $r['finalQuantity'] ?? null, 'finalUnit' => $r['finalUnit'] ?? null,
            'finalWeightKg' => $r['finalWeightKg'] ?? null, 'portions' => $r['portions'] ?? null, 'declaredDurationMinutes' => $r['declaredDurationMinutes'] ?? null,
            'yieldNotes' => $r['yieldNotes'] ?? null,
            'phases' => array_map(fn ($p) => $pick($p, ['key', 'name', 'description', 'startOffsetMinutes', 'durationMinutes', 'waiting', 'storageEquipmentId', 'storageSharePercent']), $r['phases'] ?? []),
            'components' => array_map(fn ($c) => $pick($c, ['kind', 'ingredientId', 'recipeId', 'quantity', 'unit', 'note']), $r['components'] ?? []),
            'equipmentUses' => array_map(fn ($u) => $pick($u, ['phaseKey', 'equipmentId', 'segment', 'minutes', 'sharePercent', 'sources', 'measuredElectricKwh', 'measuredGasQuantity', 'measuredGasUnit', 'note']), $r['equipmentUses'] ?? []),
            'labor' => array_map(fn ($l) => $pick($l, ['phaseKey', 'employeeId', 'activeMinutes', 'sharePercent', 'note']), $r['labor'] ?? []),
        ];
    }

    private static function editRecipe(Api $api, array $a): ToolResult
    {
        $d = $api->get('/recipes/'.$a['ricetta_id']);
        $rev = self::revisionBody($d['revision']);
        $changes = [];
        $refOf = fn ($c) => $c['kind'] === 'recipe' ? $c['recipeId'] : $c['ingredientId'];
        foreach ($a['togli'] ?? [] as $id) {
            $before = count($rev['components']);
            $rev['components'] = array_values(array_filter($rev['components'], fn ($c) => $refOf($c) !== $id));
            if ($before === count($rev['components'])) {
                return ToolResult::error("Da togliere: {$id} non è tra i componenti della ricetta.");
            }
            $changes[] = 'tolto '.self::nameOf($d, $id);
        }
        foreach (self::components($a['cambia'] ?? []) as $c) {
            $found = false;
            foreach ($rev['components'] as &$x) {
                if ($refOf($x) === $refOf($c)) {
                    $x['quantity'] = $c['quantity'];
                    $x['unit'] = $c['unit'];
                    $found = true;
                }
            }
            unset($x);
            if (! $found) {
                return ToolResult::error('Da cambiare: '.$refOf($c).' non è tra i componenti della ricetta (per aggiungerlo usa «aggiungi»).');
            }
            $changes[] = self::nameOf($d, $refOf($c)).' → '.Fmt::num($c['quantity'], 3).' '.$c['unit'];
        }
        foreach (self::components($a['aggiungi'] ?? []) as $c) {
            $rev['components'][] = $c;
            $name = $c['kind'] === 'recipe' ? ($api->get('/recipes/'.$c['recipeId'])['title'] ?? '?') : ($api->get('/ingredients/'.$c['ingredientId'])['name'] ?? '?');
            $changes[] = "aggiunto {$name} ".Fmt::num($c['quantity'], 3).' '.$c['unit'];
        }
        if (isset($a['porzioni'])) {
            $rev['portions'] = self::dec($a['porzioni']);
            $changes[] = 'porzioni → '.Fmt::num($a['porzioni']);
        }
        if (isset($a['peso_finale_kg'])) {
            $rev['finalWeightKg'] = self::dec($a['peso_finale_kg']);
            $changes[] = 'peso finale → '.Fmt::num($a['peso_finale_kg'], 3).' kg';
        }
        $title = isset($a['titolo']) && trim((string) $a['titolo']) !== '' ? trim((string) $a['titolo']) : $d['title'];
        if ($title !== $d['title']) {
            $changes[] = "titolo → «{$title}»";
        }
        if (! $changes) {
            return ToolResult::error('Non hai indicato nessuna modifica (aggiungi, cambia, togli, porzioni, peso_finale_kg o titolo).');
        }
        $canCost = $api->auth()->can('costs.read');
        $before = $canCost && $d['valuation'] ? self::costLine($d['valuation']) : null;
        $after = $canCost ? self::costLine($api->post('/recipes/preview', ['recipeId' => $d['id'], 'title' => $title, 'revision' => $rev])) : null;
        $data = ['ricetta' => ['id' => $d['id'], 'titolo' => $d['title'], 'stato' => $d['status'] === 'draft' ? 'bozza' : 'attiva'], 'modifiche' => $changes, 'costo_prima' => $before, 'costo_dopo' => $after,
            'usata_in' => array_map(fn ($u) => $u['title'] ?? '', $d['usedBy'] ?? [])];
        $txt = "Modifiche a «{$d['title']}»: ".implode('; ', $changes).'.'
            .($before && $after ? ' Costo '.Fmt::eur($before['totale']).' → '.Fmt::eur($after['totale']).($after['porzione'] !== null ? ' ('.Fmt::eur($before['porzione']).' → '.Fmt::eur($after['porzione']).' a porzione)' : '').'.' : '')
            .($data['usata_in'] ? ' Cambia anche il costo di: '.implode(', ', $data['usata_in']).'.' : '');
        if ($gate = self::gate('modifica_ricetta', $api, $a, $data, $txt)) {
            return $gate;
        }
        $api->put('/recipes/'.$d['id'], ['code' => $d['code'], 'title' => $title, 'category' => $d['category'], 'description' => $d['description'], 'lockVersion' => (int) $d['lockVersion'], 'revision' => $rev]);

        return new ToolResult("Fatto: salvata una nuova revisione di «{$title}». {$txt}", ['salvato' => true, 'azione' => 'modifica_ricetta', 'link' => config('foodcost.app_url').'/ricette/'.$d['id'], ...$data]);
    }

    private static function nameOf(array $d, string $id): string
    {
        foreach ($d['revision']['components'] ?? [] as $c) {
            if (($c['ingredientId'] ?? $c['recipeId'] ?? null) === $id || ($c['recipeId'] ?? null) === $id) {
                return $c['ref']['name'] ?? $id;
            }
        }

        return $id;
    }

    private static function menuPrice(Api $api, array $a): ToolResult
    {
        $auth = $api->auth();
        if ($auth->role !== 'admin' || ! Licensing::has($auth->companyId(), 'profitability')) {
            return ToolResult::error('Solo l’amministratore, con il servizio Redditività, può impostare i prezzi in menu.');
        }
        $d = $api->get('/recipes/'.$a['ricetta_id']);
        $s = ReadTools::recipeSummary($d);
        $gross = (float) $a['prezzo_con_iva'];
        $vat = (float) ($a['iva_percento'] ?? ($d['menuPrice']['vatPercent'] ?? 10));
        $net = $gross / (1 + $vat / 100);
        $portion = $s['costo']['porzione'] ?? null;
        $data = ['ricetta' => ['id' => $d['id'], 'titolo' => $d['title']], 'prima' => $s['prezzo_menu'],
            'dopo' => ['con_iva' => round($gross, 2), 'iva_percento' => $vat, 'netto' => round($net, 2), 'food_cost_percento' => $portion && $net > 0 ? round($portion / $net * 100, 1) : null, 'margine_porzione' => $portion !== null ? round($net - $portion, 2) : null]];
        $txt = "Prezzo in menu di «{$d['title']}»: ".($s['prezzo_menu'] ? Fmt::eur($s['prezzo_menu']['con_iva']).' → ' : '').Fmt::eur($gross).' IVA '.Fmt::num($vat).'% inclusa'
            .($data['dopo']['food_cost_percento'] !== null ? ', food cost '.($s['prezzo_menu']['food_cost_percento'] ?? null ? Fmt::pct($s['prezzo_menu']['food_cost_percento']).' → ' : '').Fmt::pct($data['dopo']['food_cost_percento']).', margine '.Fmt::eur($data['dopo']['margine_porzione']).' a porzione' : '').'.';
        if ($gate = self::gate('imposta_prezzo_menu', $api, $a, $data, $txt)) {
            return $gate;
        }
        $api->put('/profitability/prices/'.$d['id'], ['menuPrice' => self::dec($gross), 'vatPercent' => self::dec($vat)]);

        return new ToolResult("Fatto: prezzo in menu aggiornato. {$txt}", ['salvato' => true, 'azione' => 'imposta_prezzo_menu', ...$data]);
    }

    // ───────────────────────── fatture ─────────────────────────

    private static function uploadInvoice(Api $api, array $a): ToolResult
    {
        if (! empty($a['file_base64'])) {
            $bin = base64_decode(preg_replace('/^data:[^,]*,/', '', (string) $a['file_base64']) ?? '', true);
            if ($bin === false || $bin === '') {
                return ToolResult::error('Il file in base64 non è valido.');
            }
            $name = (string) ($a['nome_file'] ?? 'fattura.xml');
        } elseif (! empty($a['contenuto_xml'])) {
            $bin = (string) $a['contenuto_xml'];
            $name = (string) ($a['nome_file'] ?? 'fattura.xml');
        } else {
            // nessun file: la scheda interattiva mostra dove caricarlo (nelle app che non la supportano, il testo spiega cosa fare)
            return new ToolResult('Carica il file della fattura (.xml, .p7m o .zip) nella scheda qui sotto, oppure incolla qui il contenuto XML.', ['richiedi_file' => true]);
        }
        if (strlen($bin) > (int) config('foodcost.bill_max_bytes')) {
            return ToolResult::error('File troppo grande.');
        }
        $name = preg_replace('/[^\w.\- ]/u', '_', mb_substr(basename($name), 0, 120)) ?: 'fattura.xml';
        $tmp = tempnam(sys_get_temp_dir(), 'rqf');
        file_put_contents($tmp, $bin);
        try {
            $up = $api->upload('/supplier-invoices', ['file' => new UploadedFile($tmp, $name, null, null, true)]);
        } finally {
            @unlink($tmp);
        }
        $out = ['caricate' => [], 'gia_importate' => array_map(fn ($d) => ['fornitore' => $d['supplier'], 'numero' => $d['number'], 'data' => $d['date']], $up['duplicates'] ?? []),
            'errori' => array_map(fn ($e) => $e['file'].': '.$e['message'], $up['errors'] ?? [])];
        foreach ($up['created'] ?? [] as $id) {
            $out['caricate'][] = self::invoiceView($api->get('/supplier-invoices/'.$id));
        }
        if (! $out['caricate']) {
            return new ToolResult($out['gia_importate'] ? 'Questa fattura è già stata importata.' : 'Nessuna fattura letta: '.implode('; ', $out['errori']), $out, ! $out['gia_importate']);
        }
        $t = [];
        foreach ($out['caricate'] as $f) {
            $t[] = "Fattura {$f['fornitore']} n. {$f['numero']} del {$f['data']} (".Fmt::eur($f['totale'])."), {$f['righe_totali']} righe: "
                ."{$f['conteggio']['esistente']} su prodotti esistenti, {$f['conteggio']['nuovo']} nuovi prodotti, {$f['conteggio']['ignora']} da ignorare"
                .($f['da_completare'] ? ". Da completare: {$f['da_completare']} righe (manca il peso del pezzo o la categoria)" : '').'. Id fattura: '.$f['id'];
        }

        return new ToolResult(implode("\n", $t)."\nPer registrare i prezzi usa conferma_fattura (prima senza conferma per il riepilogo).", $out);
    }

    /** Proposta per ogni riga (uguale a quella della pagina Importazioni) più le modifiche indicate. */
    private static function plan(array $inv, array $overrides = []): array
    {
        $byN = [];
        foreach ($overrides as $o) {
            $byN[(int) $o['n']] = $o;
        }
        $products = collect($inv['products'] ?? [])->keyBy('id');
        $lines = [];
        foreach ($inv['lines'] as $l) {
            $s = $l['suggestion'] ?? null;
            $o = $byN[(int) $l['n']] ?? null;
            $action = $o ? ['esistente' => 'existing', 'nuovo' => 'new', 'ignora' => 'ignore'][$o['azione']] ?? 'ignore' : ($s['action'] ?? ($l['skip'] ? 'ignore' : 'new'));
            $mode = $o && isset($o['come_si_paga']) ? ['kg' => 'kg', 'litro' => 'l', 'confezione' => 'conf'][$o['come_si_paga']] : ($s['mode'] ?? $l['mode'] ?? 'conf');
            $content = $o['contenuto_confezione'] ?? $s['packageContent'] ?? $l['packageContent'] ?? null;
            $unit = $o['unita_confezione'] ?? $s['packageUnit'] ?? $l['packageUnit'] ?? null;
            if ($mode === 'conf' && ($content === null || $unit === null)) {
                $content = '1';
                $unit = 'pz';
            }
            $line = ['n' => (int) $l['n'], 'action' => $action, 'remember' => true];
            if ($action === 'existing') {
                $line['ingredientId'] = $o['prodotto_id'] ?? $s['ingredientId'] ?? null;
                foreach (['mode', 'packageContent', 'packageUnit', 'purchaseUnit'] as $k) {
                    if (isset($s[$k]) && ! $o) {
                        $line[$k] = $s[$k];
                    }
                }
            } elseif ($action === 'new') {
                $line += ['name' => mb_substr((string) ($o['nome'] ?? $l['suggestedName'] ?? $l['description']), 0, 160), 'category' => $o['categoria'] ?? null, 'mode' => $mode,
                    'packageContent' => $mode === 'conf' ? self::dec($content) : null, 'packageUnit' => $mode === 'conf' ? $unit : null, 'purchaseUnit' => $mode === 'kg' ? 'kg' : ($mode === 'l' ? 'litro' : 'confezione')];
                if (isset($o['peso_pezzo'])) {
                    $line['pieceSize'] = self::dec($o['peso_pezzo']);
                    $line['pieceUnit'] = $o['unita_pezzo'] ?? 'g';
                }
            }
            $missing = [];
            if ($action === 'existing' && empty($line['ingredientId'])) {
                $missing[] = 'prodotto_id';
            }
            if ($action === 'new' && empty($line['category'])) {
                $missing[] = 'categoria';
            }
            if ($action === 'new' && $mode === 'conf' && $unit === 'pz' && empty($line['pieceSize'])) {
                $missing[] = 'peso_pezzo (salvo prodotti non alimentari)';
            }
            $prod = isset($line['ingredientId']) ? $products->get($line['ingredientId']) : null;
            $lines[] = ['api' => $line, 'vista' => [
                'n' => (int) $l['n'], 'descrizione' => $l['description'], 'quantita' => Fmt::n($l['quantity'] ?? null, 3), 'um' => $l['um'] ?? null,
                'prezzo_unitario_netto' => Fmt::n($l['netUnitPrice'] ?? null, 4), 'totale' => Fmt::n($l['total'] ?? null),
                'azione' => ['existing' => 'esistente', 'new' => 'nuovo', 'ignore' => 'ignora'][$action],
                'prodotto' => $prod ? ['id' => $prod['id'], 'nome' => $prod['name']] : null,
                'nuovo' => $action === 'new' ? ['nome' => $line['name'], 'categoria' => $line['category'], 'come_si_paga' => ['kg' => 'kg', 'l' => 'litro', 'conf' => 'confezione'][$mode], 'confezione' => $mode === 'conf' ? Fmt::per($line['packageContent'], $line['packageUnit']) : null] : null,
                'ricordata' => (bool) ($s['remembered'] ?? false), 'mancano' => $missing,
                'omaggio' => (bool) ($s['free'] ?? false), 'nota' => $s['reason'] ?? null,
            ]];
        }

        return $lines;
    }

    private static function invoiceView(array $inv, array $overrides = []): array
    {
        $plan = self::plan($inv, $overrides);
        $v = array_column($plan, 'vista');
        $count = ['esistente' => 0, 'nuovo' => 0, 'ignora' => 0];
        foreach ($v as $l) {
            $count[$l['azione']]++;
        }

        return ['id' => $inv['id'], 'stato' => $inv['status'] === 'applied' ? 'registrata' : 'da registrare', 'fornitore' => $inv['supplier'], 'numero' => $inv['number'], 'data' => $inv['date'],
            'totale' => Fmt::n($inv['total'] ?? null), 'righe_totali' => count($v), 'conteggio' => $count, 'da_completare' => count(array_filter($v, fn ($l) => $l['mancano'])), 'righe' => $v,
            'categorie' => $inv['categories'] ?? []];
    }

    private static function confirmInvoice(Api $api, array $a): ToolResult
    {
        $inv = $api->get('/supplier-invoices/'.$a['fattura_id']);
        if ($inv['status'] === 'applied') {
            return ToolResult::error('Questa fattura è già stata registrata.');
        }
        $view = self::invoiceView($inv, $a['righe'] ?? []);
        $txt = "Fattura {$view['fornitore']} n. {$view['numero']} del {$view['data']}: {$view['conteggio']['esistente']} prezzi su prodotti esistenti, {$view['conteggio']['nuovo']} nuovi prodotti, {$view['conteggio']['ignora']} righe ignorate.";
        if ($view['da_completare']) {
            $miss = array_filter($view['righe'], fn ($l) => $l['mancano']);

            return new ToolResult($txt.' Prima di registrare servono dei dati per queste righe: '.implode('; ', array_map(fn ($l) => "riga {$l['n']} «".mb_substr($l['descrizione'], 0, 50).'»: '.implode(', ', $l['mancano']), $miss))
                .'. Chiedili alla persona e richiama conferma_fattura con «righe».', ['anteprima' => true, 'azione' => 'conferma_fattura', 'fattura' => $view]);
        }
        if ($gate = self::gate('conferma_fattura', $api, $a, ['fattura' => $view], $txt)) {
            return $gate;
        }
        $res = $api->post('/supplier-invoices/'.$inv['id'].'/confirm', ['lines' => array_column(self::plan($inv, $a['righe'] ?? []), 'api')]);

        return new ToolResult("Fatto: fattura registrata. {$txt}", ['salvato' => true, 'fattura' => $view, 'riepilogo' => $res['summary'] ?? $res]);
    }
}
