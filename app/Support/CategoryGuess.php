<?php

declare(strict_types=1);

namespace App\Support;

use App\Services\Imports\PriceList;
use Illuminate\Support\Facades\DB;

/**
 * NUOVO (D46) — categoria proposta per un prodotto nuovo, senza mai inventare categorie:
 *   A. impara dal locale: il prodotto già categorizzato con le parole più simili;
 *   B. dizionario di parole chiave → categoria del locale con il nome più vicino, altrimenti una categoria
 *      del catalogo fisso qui sotto (sempre le stesse, mai create al volo);
 *   C. la categoria più frequente dei prodotti dello stesso fornitore;
 *   E. «Da classificare».
 * Ogni proposta ha un'affidabilità: «high» si usa da sola, «medium» e «none» vanno confermate.
 */
final class CategoryGuess
{
    public const UNCLASSIFIED = 'Da classificare';

    /**
     * Catalogo fisso: categoria standard => [alias per riconoscere la categoria del locale, regex di parole chiave].
     * L'ordine conta: vince il primo gruppo che riconosce il nome (es. «aceto di vino» è un condimento, non un vino).
     */
    private const GROUPS = [
        'Detergenti' => [['detergent', 'deterg', 'pulizi', 'igiene'], '(detergent|deterg|sgrassant|brillantant|rinse|anticalcar|igienizz|sapone|candeggin|lavastovigl|lavapiatt|disinfett|cleaner|solid\s+mega|ammorbid|smacchiat|lavapavim)'],
        'Materiali di consumo' => [['material', 'consumo', 'monouso', 'imballag', 'packaging', 'non aliment'], '(box\b|tovagli|cannucc|cann\.|bicchier|posat|forchett|coltell[io]|cucchiai(?!o\s)|sacchett|\bbust[ae]\b|shopper|pellicol|allumini|carta\s+forno|\bcarta\b|rotol[io]|\bcont\.|contenitor|sac\s+a\s+poche|guant|scatol|bobin|stuzzicadent|\blegna\b|carbonell|pellet|vaschette\s+all|coperchi|etichett)'],
        'Condimenti e preparati' => [['condiment', 'preparat', 'spezi', 'salse', 'oli'], '(\bolio\b|\bolii?\b|aceto|\bsale\b|fior\s+di\s+sale|\bpepe\b|spezi|origano\s+secco|paprik|curry|maionese|ketchup|senape|\bsals[ae]\b|\bsugo\b|pesto|brodo|\bdado|fondo\s+bruno|tartufat|glassa|tabasco|worcester|zafferan|noce\s+moscata|condiment|peperoncino\s+(secco|macinato))'],
        'Caffetteria' => [['caff', 'bar'], '(caff[eè]|cialde|capsul|orzo\s+solubile|camomill|tisan|\bthe\b|\btè\b|ginseng|zucchero\s+in\s+bustin)'],
        'Vini e alcolici' => [['vin', 'alcol', 'liquor', 'distillat', 'cantina'], '(\bvino\b|\bvini\b|prosecco|spumante|champagne|barolo|chianti|barbera|dolcetto|nebbiolo|lambrusco|montepulciano|grappa|\bamaro\b|limoncello|liquor|\brum\b|\bgin\b|vodka|whisk|vermouth|aperol|campari|marsala|vin\s+santo|brandy|cognac)'],
        'Bevande' => [['bevand', 'bibit', 'acque'], '(acqua\s+(minerale|natur|friz|gas|oligo)|coca|aranciata|chinotto|\bsucc[oh]i?\b|bibit|\bbirr[ae]|tonica|te\s+freddo|energy|sprite|fanta|lemonsoda|gassosa|\bacqua\b)'],
        'Lieviti' => [['lievit'], '(lievit)'],
        'Farine' => [['farin', 'sfarinat'], '(farin|semola\b|semola\s+rimac|\btipo\s+0?0?\s*[01]?\b|manitoba|fecola|amido|maizena|\bf\s+tipo)'],
        'Uova' => [['uov'], '(\buova\b|(?<!all\'|all’|all )\buovo\b|tuorl|albume)'],
        'Latte e derivati' => [['latt', 'formagg', 'casear', 'derivat'], '(\blatte\b|\bpanna\b|\bburro\b|yogurt|mozzarell|\bmozz\b|bocconcin|fiordilatte|fior\s+di\s+latte|burrat|stracciatell|ricott|mascarpon|stracchin|crescenz|gorgonzol|parmigian|\bgrana\b|pecorin|provolon|scamorz|fontina|asiago|taleggio|\bbrie\b|edamer|emmental|caciocavall|caciott|formagg|grattugiat|spalmabil|philadelphia|cream\s+plus|primosale|gran\s+biraghi|montasio|robiola|quartirolo)'],
        'Pasta e riso' => [['pasta', 'riso', 'cereal'], '(\bpasta\b|spaghett|\bpenne\b|rigat[ei]\b|maccheron|farfall|fusill|tagliatell|taglioli|tagliolin|lasagn|gnocch|raviol|tortell|agnolott|scialat|paccher|linguin|bucatin|orecchiett|\briso\b|carnaroli|arborio|basmati|cous\s*cous|orzo\s+perlato|mezze\s+manich|trofie|strozzapret|pappardell)'],
        'Pesce e molluschi' => [['pesce', 'ittic', 'mare', 'mollusch', 'crostace'], '(pesce|\btonno\b|salmon|merluzz|baccal|stoccafiss|branzin|spigol|\borat[ae]\b|\balici\b|acciug|sardin|gamber|scamp|mazzancoll|calamar|totan|seppi|polp[oi]\b|polip|\bcozz|vongol|lupin|cannolicch|ostric|capesant|surimi|trota|sogliol|platessa|halibut|frittura\s+di\s+mare|astic|aragost|cernia|dentice|ricciola|sgombr)'],
        'Salumi' => [['salum', 'affettat', 'insaccat'], '(prosciutt|salam[ei]|mortadell|bresaol|\bspeck\b|\bcoppa\b|pancett|guancial|\blardo\b|nduja|w[uü]rstel|culatell|soppressat|cotechin|zampone|porchetta)'],
        'Pane e prodotti da forno' => [['pane', 'forno', 'panific', 'panetteri'], '(\bpane\b|panin|panbrioche|focacc|grissin|cracker|fette\s+biscott|\btoast\b|piadin|base\s+pizza|pan\s+carr|bauletto|baguette|ciabatt|tarall|cornett|croissant|\bpinsa\b|frisell|pangratt|burger\s+pan)'],
        'Carne' => [['carn', 'macelleri'], '(\bmanzo\b|bovin|\bbov\b|vitell|maiale|suin|lonza|costat|bistecc|hamburger|\bburger\b|\bpollo\b|tacchin|anatra|conigli|agnell|capretto|salsicc|macinat|\btrito\b|spezzatin|arrosto|cotolett|polpett|paillard|sottofilett|scamone|girello|\bfesa\b|cappello\s+del\s+prete|ossobuc|stinco|rustichell|spiedin|\bali\s+di\b|\bcosce\b|petto\s+di|\bcarne\b|filetto\s+di\s+(manzo|maiale|vitello)|kebab|faraona|quaglie|tagliata|picanha|entrecote|roast\s*beef)'],
        'Zuccheri e preparati dolci' => [['zuccher', 'dolc', 'pasticceri', 'dessert'], '(zuccher|\bmiele\b|cioccolat|cacao|topping|nutella|crema\s+pasticc|marmellat|confettur|vanigli|savoiard|biscott|cantucc|colla\s+di\s+pesce|gelatina|canditi|amarett|wafer|panettone|pandoro|colomba|meringh|granella|preparato\s+per\s+dolci|glucosio|destrosio)'],
        'Frutta secca' => [['frutta secca', 'secca'], '(mandorl|\bnoci\b|\bnoce\b|nocciol|pistacch|pinoli|arachid|anacard|castagn|uvetta|uva\s+passa|datter[io]\s+secch|fichi\s+secch)'],
        'Conserve vegetali' => [['conserv', 'scatola', 'sottol', 'sottacet'], '(passat|\bpolpa\b|pelati|concentrato|pomodori\s+secch|\bolive\b|capperi|sottacet|sottol|carciofin|giardinier|trifolat|in\s+scatola|conserva|cetriolin|crema\s+di\s+(carciofi|peperoni|olive|funghi))'],
        'Legumi in conserva' => [['legum'], '(\bceci\b|fagiol(?!in)|lenticch|cicerch|\bfave\b\s+(lessat|in\s+scatola))'],
        'Verdura ed erbe aromatiche' => [['verdur', 'ortaggi', 'ortofrutt', 'erbe'], '(insalat|lattug|rucola|scarola|indivia|radicch|cicori|spinac|bietol|cavol|verza|broccol|finocch|sedano|carot|cipoll|scalogn|\bporri?\b|\baglio\b|patat|zucchin|\bzucca\b|melanzan|peperon|friggitell|pomodor|ciliegin|datterin|cetriol|funghi|champignon|porcini|carciof|asparag|fagiolin|piselli|\bfave\b|\bcardi\b|topinambur|\brap[ae]\b|ravanell|barbabietol|basilic|prezzemol|rosmarin|salvia|\btimo\b|\bmenta\b|origano\s+fresco|erba\s+cipollina|aneto|songino|valeriana|germogli|belga|catalogn|puntarell|zenzero)'],
        'Frutta fresca' => [['frutta', 'frutt'], '(aranc|limon|\blime\b|mandarin|clementin|pompelm|\bmel[ae]\b|\bpere\b|\bpera\b|banan|fragol|lampon|mirtill|ribes|frutti\s+di\s+bosco|\bkiwi\b|ananas|\bmang(o|hi)\b|\buva\b|\bpesche\b|\bpesca\b|ciliegie|albicocc|prugn|susin|melone|anguria|cocco|\bfichi\b|cachi|melograno|avocado)'],
    ];

    /** Marcatori del surgelato: con una verdura → «Verdure surgelate». */
    private const FROZEN = '(surg|congel|\biqf\b|fry\'?n)';

    private array $company = [];   // categorie del locale (nome originale) con numero di prodotti

    private array $learned = [];   // [stems, category]

    private array $bySupplier = []; // supplierKey => [category => n]

    public function __construct(private string $companyId)
    {
        $rows = DB::table('ingredients')->where('company_id', $companyId)->whereNull('archived_at')
            ->whereNotNull('category')->where('category', '<>', '')->where('category', '<>', self::UNCLASSIFIED)
            ->get(['name', 'category', 'supplier']);
        foreach (DB::table('ingredient_categories')->where('company_id', $companyId)->pluck('name') as $n) {
            if ($n !== self::UNCLASSIFIED) {
                $this->company[$n] = 0; // categorie impostate in «Categorie», anche senza prodotti
            }
        }
        foreach ($rows as $r) {
            $this->company[$r->category] = ($this->company[$r->category] ?? 0) + 1;
            $st = array_values(array_unique(PriceList::stems((string) $r->name)));
            if ($st) {
                $this->learned[] = [$st, $r->category, mb_strtolower(trim((string) $r->name))];
            }
            if ($r->supplier) {
                $k = PriceList::supplierKey((string) $r->supplier);
                $this->bySupplier[$k][$r->category] = ($this->bySupplier[$k][$r->category] ?? 0) + 1;
            }
        }
    }

    /** @return array{category: string, confidence: 'high'|'medium'|'none', source: string, hint: string} */
    public function guess(string $name, ?string $supplier = null): array
    {
        $st = array_values(array_unique(PriceList::stems($name)));
        // A forte: stesso nome o quasi tutte le parole in comune con un prodotto già categorizzato
        [$best, $score, $common] = $this->closest($name, $st);
        if ($best && ($score >= 0.99 || ($score >= 0.75 && $common >= 2))) {
            return ['category' => $best[1], 'confidence' => 'high', 'source' => 'locale', 'hint' => 'come «'.$best[2].'»'];
        }
        // B: dizionario
        $group = self::group($name);
        if ($group) {
            return ['category' => $this->mapGroup($group), 'confidence' => 'high', 'source' => 'dizionario', 'hint' => ''];
        }
        // A debole
        if ($best && $score >= 0.5) {
            return ['category' => $best[1], 'confidence' => 'medium', 'source' => 'locale', 'hint' => 'simile a «'.$best[2].'»'];
        }
        // C: categoria abituale del fornitore
        if ($supplier) {
            $cats = $this->bySupplier[PriceList::supplierKey($supplier)] ?? [];
            $tot = array_sum($cats);
            if ($tot >= 3) {
                arsort($cats);
                $top = array_key_first($cats);
                if ($cats[$top] / $tot >= 0.7) {
                    return ['category' => $top, 'confidence' => 'medium', 'source' => 'fornitore', 'hint' => 'categoria abituale del fornitore'];
                }
            }
        }

        return ['category' => self::UNCLASSIFIED, 'confidence' => 'none', 'source' => 'nessuna', 'hint' => ''];
    }

    /** Gruppo standard riconosciuto dalle parole chiave (null se nessuno). */
    public static function group(string $name): ?string
    {
        $n = ' '.mb_strtolower($name).' ';
        $n = (string) preg_replace('/\s+/', ' ', $n);
        $frozen = (bool) preg_match('/'.self::FROZEN.'/iu', $n);
        foreach (self::GROUPS as $cat => [, $re]) {
            if (preg_match('/'.$re.'/iu', $n)) {
                if ($frozen && in_array($cat, ['Verdura ed erbe aromatiche', 'Legumi in conserva'], true)) {
                    return 'Verdure surgelate';
                }

                return $cat;
            }
        }

        return null;
    }

    /** Categoria del locale per un gruppo standard (la più usata tra quelle col nome simile), altrimenti il nome standard. */
    private function mapGroup(string $group): string
    {
        if (isset($this->company[$group])) {
            return $group;
        }
        $aliases = $group === 'Verdure surgelate' ? ['surgel'] : (self::GROUPS[$group][0] ?? []);
        $found = [];
        foreach ($this->company as $cat => $n) {
            $c = mb_strtolower($cat);
            foreach ($aliases as $a) {
                if (str_contains($c, $a)) {
                    $found[$cat] = $n;
                    break;
                }
            }
        }
        if ($group === 'Verdure surgelate' && ! $found) {
            return $this->mapGroup('Verdura ed erbe aromatiche') === 'Verdura ed erbe aromatiche' ? 'Verdure surgelate' : $this->mapGroup('Verdura ed erbe aromatiche');
        }
        if ($found) {
            arsort($found);

            return (string) array_key_first($found);
        }

        return $group;
    }

    /** @return array{0: ?array, 1: float, 2: int} */
    private function closest(string $name, array $st): array
    {
        $lower = mb_strtolower(trim($name));
        $best = null;
        $bestScore = 0.0;
        $bestCommon = 0;
        if (! $st) {
            return [null, 0.0, 0];
        }
        foreach ($this->learned as $l) {
            if ($l[2] === $lower) {
                return [$l, 1.0, count($st)];
            }
            $common = count(array_intersect($st, $l[0]));
            if (! $common) {
                continue;
            }
            $score = $common / max(count($st), count($l[0]));
            if ($score > $bestScore || ($score === $bestScore && $common > $bestCommon)) {
                [$best, $bestScore, $bestCommon] = [$l, $score, $common];
            }
        }

        return [$best, $bestScore, $bestCommon];
    }

    /** Categorie standard del catalogo fisso (per i suggerimenti nei menu a tendina). */
    public static function standard(): array
    {
        return [...array_keys(self::GROUPS), 'Verdure surgelate'];
    }
}
