<?php

declare(strict_types=1);

namespace App\Services;

use App\Auth\AuthContext;
use App\Domain\Costing\Units;
use App\Support\AppError;
use App\Support\Clock;
use App\Support\TemplateCatalog;
use App\Services\DishPhotos;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * NUOVO (D50) — Catalogo di ricette modello.
 * Un modello ha solo voci generiche («Guanciale», 150 g): il locale le sostituisce con i suoi prodotti.
 * - copertura: quante voci il locale copre già con i suoi prodotti (parole, abbreviazioni, categoria, abbinamenti ricordati);
 * - «Usa questo modello»: ricetta in bozza con le voci coperte già come componenti e le altre come «voci da sostituire»;
 *   finché ne resta una la ricetta non si attiva (niente costo finto);
 * - proposta del cliente: una sua ricetta diventa un modello «in attesa», che il superadmin approva rendendo generiche le voci.
 */
final class RecipeTemplates
{
    public const COURSES = ['Antipasti', 'Primi', 'Secondi', 'Contorni', 'Dessert', 'Pizze', 'Impasti', 'Piatti unici', 'Bevande', 'Altro'];

    public const SEGMENTS = ['ristorante' => 'Trattoria e ristorante', 'pizzeria' => 'Pizzeria', 'bar' => 'Bar e caffetteria'];

    private const STOP = ['di', 'del', 'della', 'dello', 'dei', 'degli', 'delle', 'da', 'per', 'in', 'al', 'alla', 'allo', 'ai', 'alle', 'con', 'e', 'o', 'a', 'il', 'la', 'lo', 'le', 'gli', 'un', 'una', 'sott', 'olio', 'fresco', 'fresca', 'freschi', 'fresche', 'intero', 'acqua', 'cottura', 'frittura', 'fino', 'fine', 'grosso', 'dop', 'igp', 'cat', 'per', 'tipo'];

    /** parole comuni intere: non valgono come abbreviazione di parole più lunghe (pepe ≠ peperoni, vino ≠ vinaccia) */
    private const WHOLE = ['pepe', 'sale', 'pane', 'riso', 'vino', 'olio', 'uova', 'uovo', 'latte', 'burro', 'miele', 'pera', 'mela', 'noce', 'fico', 'pasta', 'carne', 'pesce', 'pollo', 'farina', 'panna', 'salsa', 'grana', 'grani', 'acqua', 'aceto', 'zucca', 'cotto', 'crudo', 'rosso', 'bianco', 'nero', 'nere', 'verde'];

    private const ROLE_WORDS = ['cuoco' => ['cuoc', 'chef', 'cucina'], 'aiuto cuoco' => ['aiuto', 'commis', 'cucina'], 'pizzaiolo' => ['pizza'], 'pasticcere' => ['pastic', 'dolci']];

    private const EQ_WORDS = [
        'fuochi' => ['fuoc', 'fornell', 'piano cottura', 'cucina a gas', 'induzione'],
        'forno' => ['forno', 'combinat', 'convezion'],
        'forno pizza' => ['forno pizza', 'forno a legna', 'pizza', 'forno'],
        'friggitrice' => ['friggit'],
        'planetaria' => ['planetar', 'sbattit'],
        'impastatrice' => ['impastat', 'spiral'],
        'abbattitore' => ['abbatt'],
        'frigorifero' => ['frigo', 'cella', 'armadio frigo'],
        'piastra' => ['piastr', 'griglia', 'fry top', 'frytop', 'grill'],
        'affettatrice' => ['affettat'],
        'cuocipasta' => ['cuocipasta', 'cuoci pasta', 'cuocipast'],
        'vaporiera' => ['vapor', 'combinat'],
        'frullatore' => ['frull', 'mixer', 'blender'],
        'frullatore a immersione' => ['immersione', 'minipimer', 'frull', 'mixer'],
        'tritatutto' => ['trita', 'cutter'],
        'microonde' => ['microonde', 'micro onde'],
        'bollitore' => ['bollit'],
        'macchina da caffè' => ['caff', 'espresso'],
    ];

    /* ------------------------------------------------------------------ contenuto iniziale */

    /** Carica i modelli di TemplateCatalog mancanti (per slug). Non tocca quelli già presenti. */
    public static function seed(): int
    {
        $have = array_flip(DB::table('recipe_templates')->whereNotNull('slug')->pluck('slug')->all());
        $n = 0;
        foreach (TemplateCatalog::all() as [$slug, $title, $course, $segment, $portions, $desc, $items, $phases]) {
            if (isset($have[$slug])) {
                continue;
            }
            DB::table('recipe_templates')->insert([
                'id' => (string) Str::uuid(), 'slug' => $slug, 'title' => $title, 'course' => $course, 'segment' => $segment,
                'description' => $desc, 'portions' => $portions, 'status' => 'published', 'published_at' => Clock::now(),
                'body' => json_encode(['items' => array_map(fn ($i) => self::item($i), $items), 'phases' => array_map(fn ($p) => self::phase($p), $phases)], JSON_UNESCAPED_UNICODE),
                'created_at' => Clock::now(), 'updated_at' => Clock::now(),
            ]);
            $n++;
        }

        return $n + self::seedJson();
    }

    /**
     * Ricettari in database/data/*.json (es. le 100 schede scritte dal titolare): già nel formato del modello.
     * Solo aggiunte per slug; se un nostro modello iniziale ha lo stesso titolo, viene nascosto (vale la versione del ricettario).
     */
    public static function seedJson(): int
    {
        $have = array_flip(DB::table('recipe_templates')->whereNotNull('slug')->pluck('slug')->all());
        $n = 0;
        foreach (glob(database_path('data/ricettario_*.json')) ?: [] as $file) {
            foreach (json_decode((string) file_get_contents($file), true) ?: [] as $r) {
                if (isset($have[$r['slug']])) {
                    continue;
                }
                $items = array_map(fn ($i) => [...$i, 'key' => self::key($i['name'])], $r['items']);
                DB::table('recipe_templates')->insert([
                    'id' => (string) Str::uuid(), 'slug' => $r['slug'], 'title' => $r['title'], 'course' => $r['course'], 'segment' => $r['segment'] ?? 'ristorante',
                    'description' => $r['description'], 'portions' => $r['portions'], 'status' => 'published', 'published_at' => Clock::now(),
                    'body' => json_encode(['items' => $items, 'phases' => $r['phases']], JSON_UNESCAPED_UNICODE),
                    'created_at' => Clock::now(), 'updated_at' => Clock::now(),
                ]);
                $have[$r['slug']] = true;
                $n++;
                // il nostro modello iniziale con lo stesso titolo lascia il posto a quello del ricettario
                foreach (DB::table('recipe_templates')->where('status', 'published')->whereNotNull('slug')->where('slug', 'not like', 'rq-%')->get(['id', 'title']) as $old) {
                    if (self::key($old->title) === self::key($r['title'])) {
                        DB::table('recipe_templates')->where('id', $old->id)->update(['status' => 'hidden', 'updated_at' => Clock::now()]);
                    }
                }
            }
        }

        return $n;
    }

    private static function item(array $i): array
    {
        return ['key' => self::key($i[0]), 'name' => $i[0], 'quantity' => (string) $i[1], 'unit' => $i[2], 'category' => $i[3] ?? null, 'optional' => (bool) ($i[4] ?? false), 'keywords' => array_values($i[5] ?? [])];
    }

    private static function phase(array $p): array
    {
        $o = $p[2] ?? [];

        return ['name' => $p[0], 'minutes' => (string) $p[1], 'waiting' => (bool) ($o['wait'] ?? false), 'description' => $o['desc'] ?? null,
            'role' => $o['role'][0] ?? null, 'roleMinutes' => isset($o['role']) ? (string) $o['role'][1] : null,
            'equipment' => $o['eq'][0] ?? null, 'equipmentMinutes' => isset($o['eq']) ? (string) $o['eq'][1] : null];
    }

    /* ------------------------------------------------------------------ abbinamento */

    public static function key(string $s): string
    {
        return mb_substr(trim(preg_replace('/[^a-z0-9]+/', ' ', self::fold($s)) ?? ''), 0, 120);
    }

    private static function fold(string $s): string
    {
        $s = mb_strtolower(str_replace(['’', '\''], ' ', $s));

        return strtr($s, ['à' => 'a', 'á' => 'a', 'è' => 'e', 'é' => 'e', 'ì' => 'i', 'í' => 'i', 'ò' => 'o', 'ó' => 'o', 'ù' => 'u', 'ú' => 'u', 'ü' => 'u', 'ö' => 'o', 'ä' => 'a']);
    }

    /** @return list<string> */
    private static function words(string $s): array
    {
        $w = preg_split('/[^a-z0-9]+/', self::fold($s), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_filter($w, fn ($x) => strlen($x) >= 3 && ! in_array($x, self::STOP, true) && ! ctype_digit($x)));
    }

    /** due parole si equivalgono: uguali, una abbreviazione dell'altra (≥ 4 lettere) o singolare/plurale */
    private static function same(string $a, string $b): bool
    {
        if ($a === $b) {
            return true;
        }
        $short = strlen($a) <= strlen($b) ? $a : $b;
        if (in_array($short, self::WHOLE, true)) {
            return false;
        }
        $min = strlen($short);
        if ($min >= 4 && (str_starts_with($a, $b) || str_starts_with($b, $a))) {
            return true;
        }

        return $min >= 4 && substr($a, 0, -1) === substr($b, 0, -1) && abs(strlen($a) - strlen($b)) <= 1;
    }

    /** Prodotti del locale utili all'abbinamento (attivi), con preferiti e ultimo acquisto. */
    public static function products(string $cid): array
    {
        $last = DB::table('ingredient_prices')->where('company_id', $cid)->groupBy('ingredient_id')->selectRaw('ingredient_id, MAX(valid_from) as d')->pluck('d', 'ingredient_id');
        $out = [];
        foreach (DB::table('ingredients')->where('company_id', $cid)->whereNull('archived_at')
            ->get(['id', 'name', 'category', 'package_unit', 'density_kg_per_l', 'unit_weight_kg', 'favorite']) as $r) {
            $out[$r->id] = ['id' => $r->id, 'name' => $r->name, 'category' => $r->category, 'words' => self::words($r->name), 'fold' => ' '.self::key($r->name).' ',
                'dim' => Units::dimensionOf($r->package_unit), 'density' => $r->density_kg_per_l !== null && (float) $r->density_kg_per_l > 0,
                'unitWeight' => $r->unit_weight_kg !== null && (float) $r->unit_weight_kg > 0, 'favorite' => (bool) $r->favorite, 'last' => $last[$r->id] ?? null];
        }

        return $out;
    }

    public static function maps(string $cid): array
    {
        return DB::table('recipe_template_maps')->where('company_id', $cid)->pluck('ingredient_id', 'item_key')->all();
    }

    private static function compatible(array $item, array $p): bool
    {
        $d = Units::dimensionOf($item['unit']);
        if ($d === $p['dim']) {
            return true;
        }
        $pair = [$d, $p['dim']];
        sort($pair);

        return match ($pair) {
            ['mass', 'volume'] => $p['density'],
            ['count', 'mass'] => $p['unitWeight'],
            ['count', 'volume'] => $p['unitWeight'] && $p['density'],
            default => false,
        };
    }

    /** @var array{0:string,1:array<string,list<string>>}|null */
    private static ?array $idxCache = null;

    /** Indice prefisso (3 lettere) → prodotti, ricostruito quando cambia l'insieme dei prodotti. */
    private static function index(array $products): array
    {
        $sig = count($products).'|'.array_key_first($products).'|'.array_key_last($products);
        if (self::$idxCache && self::$idxCache[0] === $sig) {
            return self::$idxCache[1];
        }
        $idx = [];
        foreach ($products as $id => $p) {
            foreach ($p['words'] as $w) {
                $idx[substr($w, 0, 3)][] = (string) $id;
            }
        }
        self::$idxCache = [$sig, $idx];

        return $idx;
    }

    /** Il prodotto del locale più adatto alla voce (o null). */
    public static function match(array $item, array $products, array $maps): ?array
    {
        if (isset($maps[$item['key']], $products[$maps[$item['key']]])) {
            return $products[$maps[$item['key']]];
        }
        $nameWords = self::words($item['name']);
        if (! $nameWords) {
            return null;
        }
        $head = $nameWords[0];
        $phrases = array_map(fn ($k) => self::key($k), $item['keywords'] ?? []);
        $best = null;
        $bestScore = 0;
        // solo i prodotti che condividono le prime 3 lettere di una parola (indice per locale)
        $idx = self::index($products);
        $cand = [];
        foreach ([...$nameWords, ...array_merge(...array_map(fn ($k) => explode(' ', $k), $phrases ?: ['']))] as $w) {
            foreach ($idx[substr($w, 0, 3)] ?? [] as $id) {
                $cand[$id] = true;
            }
        }
        foreach (array_keys($cand) as $cid) {
            $p = $products[$cid];
            if (! self::compatible($item, $p)) {
                continue;
            }
            $hit = 0;
            $headHit = false;
            foreach ($p['words'] as $w) {
                if (self::same($w, $head)) {
                    $headHit = true;
                }
                foreach ($nameWords as $nw) {
                    if (self::same($w, $nw)) {
                        $hit++;
                        break;
                    }
                }
            }
            $kwHit = false;
            foreach ($phrases as $k) {
                if ($k === '') {
                    continue;
                }
                if (str_contains($k, ' ')) {
                    if (str_contains($p['fold'], ' '.$k.' ')) {
                        $kwHit = true;
                        break;
                    }

                    continue;
                }
                // parola singola: vale se il prodotto è della stessa categoria, oppure se è la prima parola del suo nome (es. «MOZZ.FDL…»)
                $sameCat = $p['category'] === null || $item['category'] === null || self::key($p['category']) === self::key($item['category']);
                $words = $sameCat ? $p['words'] : array_slice($p['words'], 0, 1);
                if (array_filter($words, fn ($w) => self::same($w, $k))) {
                    $kwHit = true;
                    break;
                }
            }
            $allHit = $hit === count($nameWords);
            if (! $allHit && ! $kwHit) {
                continue;
            }
            $score = ($allHit ? 4 : 0) + ($headHit ? 1 : 0) + ($kwHit ? 3 : 0) + $hit
                + ($p['category'] !== null && $item['category'] !== null && self::key($p['category']) === self::key($item['category']) ? 2 : 0)
                + ($p['favorite'] ? 1 : 0) + ($p['last'] !== null ? 1 : 0);
            if ($score > $bestScore || ($score === $bestScore && $best && ($p['last'] ?? '') > ($best['last'] ?? ''))) {
                $best = $p;
                $bestScore = $score;
            }
        }

        return $best;
    }

    /* ------------------------------------------------------------------ catalogo */

    public static function bodyOf(object $t): array
    {
        $b = json_decode($t->body, true) ?: [];

        return ['items' => $b['items'] ?? [], 'phases' => $b['phases'] ?? []];
    }

    /** Elenco dei modelli pubblicati con la copertura del locale. */
    public static function catalog(string $cid, array $q): array
    {
        $query = DB::table('recipe_templates')->where('status', 'published');
        if (! empty($q['course'])) {
            $query->where('course', $q['course']);
        }
        if (! empty($q['segment'])) {
            $query->where('segment', $q['segment']);
        }
        $rows = $query->orderBy('title')->get();
        $products = self::products($cid);
        $maps = self::maps($cid);
        $s = isset($q['q']) ? self::key($q['q']) : '';
        $out = [];
        foreach ($rows as $t) {
            $b = self::bodyOf($t);
            if ($s !== '' && ! str_contains(self::key($t->title.' '.implode(' ', array_column($b['items'], 'name'))), $s)) {
                continue;
            }
            $req = array_values(array_filter($b['items'], fn ($i) => ! $i['optional']));
            $have = count(array_filter($req, fn ($i) => self::match($i, $products, $maps) !== null));
            $out[] = ['id' => $t->id, 'title' => $t->title, 'course' => $t->course, 'segment' => $t->segment, 'description' => $t->description,
                'portions' => $t->portions, 'videoUrl' => $t->video_url, 'videoKind' => self::videoKind($t->video_url),
                'phases' => count($b['phases']), 'minutes' => (string) array_sum(array_map(fn ($p) => (float) $p['minutes'], $b['phases'])),
                'have' => $have, 'needed' => count($req), 'community' => $t->source_company_id !== null, 'photoAt' => Clock::iso($t->photo_at), ...self::effort($b['phases'])];
        }
        if (($q['sort'] ?? 'coverage') === 'coverage') {
            usort($out, fn ($a, $b) => [($b['needed'] ? $b['have'] / $b['needed'] : 0), $a['title']] <=> [($a['needed'] ? $a['have'] / $a['needed'] : 0), $b['title']]);
        }

        return $out;
    }

    /** Minuti di lavoro (fasi non di attesa, minuti della persona se indicati) e difficoltà: Facile ≤ 30, Media ≤ 90, poi Elaborata. */
    public static function effort(array $phases): array
    {
        $work = 0.0;
        foreach ($phases as $p) {
            if (! empty($p['waiting'])) {
                continue;
            }
            $work += (float) ($p['roleMinutes'] ?? 0) ?: (float) ($p['minutes'] ?? 0);
        }

        return ['workMinutes' => (string) round($work), 'difficulty' => $work <= 30 ? 'Facile' : ($work <= 90 ? 'Media' : 'Elaborata')];
    }

    public static function find(string $id, bool $publishedOnly = true): object
    {
        $q = DB::table('recipe_templates')->where('id', $id);
        if ($publishedOnly) {
            $q->where('status', 'published');
        }

        return $q->first() ?? throw AppError::notFound('Modello');
    }

    /** Scheda del modello riscalata sulle porzioni, con il prodotto del locale proposto per ogni voce. */
    public static function detail(string $cid, object $t, ?string $portions): array
    {
        $b = self::bodyOf($t);
        $f = self::factor($t, $portions);
        $products = self::products($cid);
        $maps = self::maps($cid);

        return ['id' => $t->id, 'title' => $t->title, 'course' => $t->course, 'segment' => $t->segment, 'description' => $t->description,
            'portions' => $portions ?? (string) $t->portions, 'basePortions' => $t->portions, 'videoUrl' => $t->video_url, 'videoKind' => self::videoKind($t->video_url),
            'community' => $t->source_company_id !== null, 'photoAt' => Clock::iso($t->photo_at), 'photoSource' => $t->photo_source, ...self::effort($b['phases']),
            'minutes' => (string) array_sum(array_map(fn ($p) => (float) $p['minutes'], $b['phases'])),
            'items' => array_map(function ($i) use ($f, $products, $maps) {
                $m = self::match($i, $products, $maps);

                return ['key' => $i['key'], 'name' => $i['name'], 'category' => $i['category'], 'quantity' => self::scale($i['quantity'], $f), 'unit' => $i['unit'], 'optional' => $i['optional'],
                    'match' => $m ? ['id' => $m['id'], 'name' => $m['name']] : null];
            }, $b['items']),
            'phases' => array_map(fn ($p) => [...$p, 'minutes' => $p['minutes']], $b['phases'])];
    }

    private static function factor(object $t, ?string $portions): float
    {
        $base = (float) $t->portions;

        return $portions !== null && $base > 0 ? (float) $portions / $base : 1.0;
    }

    private static function scale(string $q, float $f): string
    {
        $v = (float) $q * $f;

        return rtrim(rtrim(number_format($v, $v < 10 ? 2 : 1, '.', ''), '0'), '.');
    }

    public static function videoKind(?string $url): ?string
    {
        if (! $url) {
            return null;
        }
        $h = strtolower((string) parse_url($url, PHP_URL_HOST));

        return match (true) {
            str_contains($h, 'youtu') => 'youtube',
            str_contains($h, 'instagram') => 'instagram',
            str_contains($h, 'tiktok') => 'tiktok',
            default => null,
        };
    }

    /* ------------------------------------------------------------------ «Usa questo modello» */

    /** @return array{id: string, code: string, slots: int, matched: int} */
    public static function use(AuthContext $ctx, object $t, ?string $portions): array
    {
        $cid = $ctx->companyId();
        $b = self::bodyOf($t);
        $f = self::factor($t, $portions);
        $products = self::products($cid);
        $maps = self::maps($cid);

        $components = [];
        $slots = [];
        foreach ($b['items'] as $pos => $i) {
            $q = self::scale($i['quantity'], $f);
            $m = self::match($i, $products, $maps);
            if ($m) {
                $components[] = ['kind' => 'ingredient', 'ingredientId' => $m['id'], 'recipeId' => null, 'quantity' => $q, 'unit' => $i['unit'], 'note' => null];
            } else {
                $slots[] = [...$i, 'quantity' => $q, 'position' => $pos];
            }
        }

        // strumenti e persone del locale per i ruoli e gli strumenti consigliati
        $equipment = DB::table('equipment')->where('company_id', $cid)->whereNull('archived_at')->where('status', 'active')->get(['id', 'name', 'category']);
        $employees = DB::table('employees')->where('company_id', $cid)->whereNull('archived_at')->where('status', 'active')->orderBy('last_name')->get(['id', 'job_title']);
        $phases = [];
        $uses = [];
        $labor = [];
        foreach ($b['phases'] as $n => $p) {
            $key = 'p'.($n + 1);
            $notes = [];
            $eqList = $p['equipments'] ?? ($p['equipment'] ? [[$p['equipment'], $p['equipmentMinutes']]] : []);
            foreach ($eqList as [$type, $mins]) {
                $eq = self::pickEquipment($type, $equipment);
                if ($eq) {
                    $uses[] = ['phaseKey' => $key, 'equipmentId' => $eq, 'segment' => 'work', 'minutes' => self::scaleTime($mins, $f, $type), 'sharePercent' => '100', 'sources' => null,
                        'measuredElectricKwh' => null, 'measuredGasQuantity' => null, 'measuredGasUnit' => null, 'note' => null];
                } else {
                    $notes[] = 'Strumento consigliato: '.$type;
                }
            }
            if ($p['role'] && ! $p['waiting']) {
                $emp = self::pickEmployee($p['role'], $employees);
                if ($emp) {
                    $labor[] = ['phaseKey' => $key, 'employeeId' => $emp, 'activeMinutes' => self::scaleTime($p['roleMinutes'], $f, null), 'sharePercent' => '100', 'note' => null];
                }
                $notes[] = 'Chi: '.$p['role'];
            }
            $phases[] = ['key' => $key, 'name' => $p['name'], 'description' => trim(implode("\n", array_filter([$p['description'] ?? null, implode(' · ', $notes)]))) ?: null,
                'startOffsetMinutes' => null, 'durationMinutes' => self::scaleTime($p['minutes'], $f, $p['waiting'] ? 'attesa' : $p['equipment']), 'waiting' => $p['waiting']];
        }

        $rev = [
            'instructions' => trim('Dal modello «'.$t->title.'» del catalogo Ricetta Quadra.'.($t->video_url ? "\nVideo: ".$t->video_url : '')),
            'finalQuantity' => null, 'finalUnit' => null, 'finalWeightKg' => null, 'portions' => $portions ?? (string) $t->portions,
            'declaredDurationMinutes' => null, 'yieldNotes' => null,
            'phases' => $phases, 'components' => $components, 'equipmentUses' => $uses, 'labor' => $labor,
        ];
        Recipes::validateRevision($cid, null, $rev);

        return DB::transaction(function () use ($ctx, $cid, $t, $rev, $slots) {
            $code = Codes::next('recipes', $cid, 'RIC');
            $id = (string) Str::uuid();
            $title = mb_substr($t->title, 0, 160);
            if (DB::table('recipes')->where('company_id', $cid)->where('title', $title)->where('status', '<>', 'archived')->exists()) {
                $title = mb_substr($t->title.' (modello)', 0, 160);
            }
            DB::table('recipes')->insert([
                'id' => $id, 'company_id' => $cid, 'code' => $code, 'title' => $title, 'category' => $t->course, 'description' => $t->description,
                'status' => 'draft', 'template_id' => $t->id, 'created_at' => Clock::now(), 'updated_at' => Clock::now(),
            ]);
            Recipes::insertRevision($cid, $ctx->userId(), $id, $rev);
            foreach ($slots as $s) {
                DB::table('recipe_template_slots')->insert([
                    'id' => (string) Str::uuid(), 'company_id' => $cid, 'recipe_id' => $id, 'template_id' => $t->id, 'item_key' => $s['key'], 'name' => $s['name'],
                    'category' => $s['category'], 'quantity' => $s['quantity'], 'unit' => $s['unit'], 'optional' => $s['optional'],
                    'keywords' => json_encode($s['keywords'] ?? [], JSON_UNESCAPED_UNICODE), 'position' => $s['position'], 'created_at' => Clock::now(),
                ]);
            }
            Audit::log($cid, $ctx->userId(), 'recipe', $id, 'created_from_template', ['code' => $code, 'template' => $t->title, 'slots' => count($slots)]);

            return ['id' => $id, 'code' => $code, 'slots' => count($slots), 'matched' => count($rev['components'])];
        });
    }

    /** I tempi di attesa e delle macchine non si moltiplicano con le porzioni; il lavoro sì, ma meno che in proporzione. */
    private static function scaleTime(?string $m, float $f, ?string $what): ?string
    {
        if ($m === null || (float) $m <= 0) {
            return null;
        }
        if ($what === 'attesa' || in_array($what, ['forno', 'forno pizza', 'frigorifero', 'abbattitore', 'vaporiera', 'microonde'], true) || abs($f - 1) < 0.001) {
            return self::scale($m, 1);
        }
        $v = (float) $m * (0.4 + 0.6 * $f); // parte fissa (preparazione, pulizia) + parte proporzionale

        return self::scale((string) max(1, round($v)), 1);
    }

    private static function pickEquipment(string $type, $equipment): ?string
    {
        foreach (self::EQ_WORDS[$type] ?? [$type] as $w) {
            foreach ($equipment as $e) {
                if (str_contains(self::fold($e->name.' '.($e->category ?? '')), $w)) {
                    return $e->id;
                }
            }
        }

        return null;
    }

    private static function pickEmployee(string $role, $employees): ?string
    {
        foreach (self::ROLE_WORDS[$role] ?? [$role] as $w) {
            foreach ($employees as $e) {
                if ($e->job_title && str_contains(self::fold($e->job_title), $w)) {
                    return $e->id;
                }
            }
        }

        return $employees->first()?->id;
    }

    /* ------------------------------------------------------------------ voci da sostituire */

    public static function slots(string $cid, string $recipeId): array
    {
        $rows = DB::table('recipe_template_slots')->where('company_id', $cid)->where('recipe_id', $recipeId)->orderBy('position')->get();
        if ($rows->isEmpty()) {
            return [];
        }
        $products = self::products($cid);
        $maps = self::maps($cid);

        return $rows->map(function ($s) use ($products, $maps) {
            $item = ['key' => $s->item_key, 'name' => $s->name, 'unit' => $s->unit, 'category' => $s->category, 'keywords' => json_decode((string) $s->keywords, true) ?: []];
            $m = self::match($item, $products, $maps);

            return ['id' => $s->id, 'name' => $s->name, 'category' => $s->category, 'quantity' => $s->quantity, 'unit' => $s->unit, 'optional' => (bool) $s->optional,
                'suggestion' => $m ? ['id' => $m['id'], 'name' => $m['name']] : null];
        })->all();
    }

    public static function assertNoSlots(string $cid, string $recipeId): void
    {
        $n = DB::table('recipe_template_slots')->where('company_id', $cid)->where('recipe_id', $recipeId)->where('optional', false)->count();
        if ($n > 0) {
            throw AppError::badRequest('template_slots_open', $n === 1
                ? 'Resta 1 voce del modello da sostituire con un tuo prodotto: finché c’è, la ricetta resta in bozza (il costo non sarebbe completo).'
                : "Restano {$n} voci del modello da sostituire con i tuoi prodotti: finché ci sono, la ricetta resta in bozza (il costo non sarebbe completo).");
        }
    }

    /** Sostituisce la voce con un prodotto del locale (nuova revisione) e ricorda l'abbinamento; con $ingredientId null la toglie. */
    public static function resolve(AuthContext $ctx, string $slotId, ?string $ingredientId): array
    {
        $cid = $ctx->companyId();

        return DB::transaction(function () use ($ctx, $cid, $slotId, $ingredientId) {
            $s = DB::table('recipe_template_slots')->where('id', $slotId)->where('company_id', $cid)->lockForUpdate()->first() ?? throw AppError::notFound('Voce');
            $r = DB::table('recipes')->where('id', $s->recipe_id)->where('company_id', $cid)->lockForUpdate()->first() ?? throw AppError::notFound('Ricetta');
            if ($ingredientId !== null) {
                $ing = DB::table('ingredients')->where('id', $ingredientId)->where('company_id', $cid)->whereNull('archived_at')->first(['id', 'name']) ?? throw AppError::notFound('Prodotto');
                $form = $r->current_revision_id ? Recipes::loadRevisionForm($cid, $r->current_revision_id) : null;
                $body = $form ? Recipes::formToBody($form) : ['instructions' => null, 'finalQuantity' => null, 'finalUnit' => null, 'finalWeightKg' => null, 'portions' => null,
                    'declaredDurationMinutes' => null, 'yieldNotes' => null, 'phases' => [], 'components' => [], 'equipmentUses' => [], 'labor' => []];
                $body['components'][] = ['kind' => 'ingredient', 'ingredientId' => $ing->id, 'recipeId' => null, 'quantity' => $s->quantity, 'unit' => $s->unit, 'note' => null];
                Recipes::validateRevision($cid, $r->id, $body);
                Recipes::insertRevision($cid, $ctx->userId(), $r->id, $body);
                DB::table('recipe_template_maps')->updateOrInsert(['company_id' => $cid, 'item_key' => $s->item_key], ['ingredient_id' => $ing->id, 'updated_at' => Clock::now()]);
            }
            DB::table('recipe_template_slots')->where('id', $s->id)->delete();
            DB::table('recipes')->where('id', $r->id)->update(['lock_version' => $r->lock_version + 1, 'updated_at' => Clock::now()]);
            Audit::log($cid, $ctx->userId(), 'recipe', $r->id, $ingredientId ? 'template_slot_resolved' : 'template_slot_removed', ['item' => $s->name]);
            $left = DB::table('recipe_template_slots')->where('recipe_id', $r->id)->where('optional', false)->count();

            return ['recipeId' => $r->id, 'left' => $left];
        });
    }

    /* ------------------------------------------------------------------ proposte dei clienti */

    /** La ricetta del locale diventa un modello «in attesa»: solo nomi, quantità, fasi e ruoli (mai prezzi, fornitori, persone). */
    public static function propose(AuthContext $ctx, string $recipeId, ?string $note, ?string $videoUrl): array
    {
        $cid = $ctx->companyId();
        $r = DB::table('recipes')->where('id', $recipeId)->where('company_id', $cid)->first() ?? throw AppError::notFound('Ricetta');
        if (! $r->current_revision_id) {
            throw AppError::badRequest('empty_recipe', 'La ricetta è vuota: aggiungi ingredienti e fasi prima di proporla.');
        }
        if (DB::table('recipe_templates')->where('source_recipe_id', $recipeId)->where('status', 'pending')->exists()) {
            throw AppError::conflict('already_proposed', 'Questa ricetta è già stata proposta ed è in attesa di approvazione.');
        }
        $form = Recipes::loadRevisionForm($cid, $r->current_revision_id);
        $cats = DB::table('ingredients')->where('company_id', $cid)->whereIn('id', array_filter(array_column($form['components'], 'ingredientId')))->pluck('category', 'id');
        $items = array_map(fn ($c) => ['key' => self::key($c['ref']['name']), 'name' => $c['ref']['name'], 'quantity' => (string) ($c['quantity'] ?? '0'), 'unit' => $c['unit'],
            'category' => $c['ingredientId'] ? ($cats[$c['ingredientId']] ?? null) : 'Semilavorati', 'optional' => false, 'keywords' => []], $form['components']);
        if (! $items) {
            throw AppError::badRequest('empty_recipe', 'La ricetta non ha ingredienti.');
        }
        $phases = array_map(function ($p) use ($form) {
            $eq = array_values(array_filter($form['equipmentUses'], fn ($u) => $u['phaseKey'] === $p['key']));
            $lab = array_values(array_filter($form['labor'], fn ($a) => $a['phaseKey'] === $p['key']));

            return ['name' => $p['name'], 'minutes' => (string) ($p['durationMinutes'] ?? '0'), 'waiting' => (bool) $p['waiting'], 'description' => $p['description'],
                'role' => $lab ? (mb_strtolower((string) ($lab[0]['ref']['jobTitle'] ?? '')) ?: 'cuoco') : null, 'roleMinutes' => $lab[0]['activeMinutes'] ?? null,
                'equipment' => $eq ? mb_strtolower($eq[0]['ref']['name']) : null, 'equipmentMinutes' => $eq[0]['minutes'] ?? null];
        }, $form['phases']);
        $id = (string) Str::uuid();
        DB::table('recipe_templates')->insert([
            'id' => $id, 'title' => $r->title, 'course' => in_array($r->category, self::COURSES, true) ? $r->category : 'Altro', 'segment' => 'ristorante',
            'description' => $r->description, 'portions' => $form['portions'] ?: 1, 'video_url' => $videoUrl, 'status' => 'pending',
            'body' => json_encode(['items' => $items, 'phases' => $phases], JSON_UNESCAPED_UNICODE),
            'source_company_id' => $cid, 'source_recipe_id' => $r->id, 'proposed_by' => $ctx->userId(), 'proposal_note' => $note,
            'created_at' => Clock::now(), 'updated_at' => Clock::now(),
        ]);
        if ($r->photo_path && is_file(storage_path('app/'.$r->photo_path))) {
            $copy = DishPhotos::store((string) file_get_contents(storage_path('app/'.$r->photo_path)), 'tpl');
            DB::table('recipe_templates')->where('id', $id)->update(['photo_path' => $copy, 'photo_source' => 'locale', 'photo_at' => Clock::now()]);
        }
        Audit::log($cid, $ctx->userId(), 'recipe', $r->id, 'proposed_to_catalog', ['template' => $id]);
        try {
            $company = DB::table('companies')->where('id', $cid)->value('name');
            $link = config('foodcost.app_url').'/piattaforma/modelli';
            foreach (DB::table('users')->where('is_platform_admin', true)->pluck('email') as $to) {
                Mailer::send($to, 'Ricetta proposta al catalogo: '.$r->title, "{$company} ha proposto la ricetta «{$r->title}» per il catalogo delle ricette modello.\n".($note ? "Nota: {$note}\n" : '')."\nApprova o rifiuta: {$link}\n");
            }
        } catch (\Throwable) {
            // la proposta resta comunque in console
        }

        return ['id' => $id, 'status' => 'pending'];
    }
}
