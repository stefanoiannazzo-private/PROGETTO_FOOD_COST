<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\Costing\Dec;
use App\Domain\Costing\Units;
use App\Http\Controllers\Controller;
use App\Services\Audit;
use App\Services\Codes;
use App\Services\ChangeAlerts;
use App\Services\Costing;
use App\Services\Invoices\FatturaPA;
use App\Support\AppError;
use App\Support\Clock;
use App\Support\Validation\S;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * NUOVO — Fatture elettroniche dei fornitori caricate a mano nella pagina Importazioni.
 *
 * 1. upload: legge XML/P7M/ZIP e crea una bozza per ogni fattura (le fatture già importate vengono saltate);
 * 2. show: righe della fattura con il suggerimento ricordato per quel fornitore;
 * 3. confirm: per ogni riga "nuovo prodotto" (categoria e modalità obbligatorie), "prodotto esistente" o "ignora";
 *    i prezzi vengono registrati alla data della fattura, al netto di IVA e sconti di riga.
 */
final class SupplierInvoiceController extends Controller
{
    private const PERMS = ['imports.manage', 'ingredients.manage', 'costs.read'];

    private const MAX_FILES = 30;

    public function index(Request $req): array
    {
        $ctx = $this->requireCompany($req, ...self::PERMS);
        $rows = DB::table('supplier_invoices as s')->leftJoin('users as u', 'u.id', '=', 's.created_by')
            ->where('s.company_id', $ctx->companyId())
            ->orderByRaw("s.status = 'partial' DESC")->orderByRaw("s.status = 'draft' DESC")->orderByDesc('s.created_at')->limit(200)
            ->get(['s.id', 's.status', 's.supplier_name', 's.number', 's.invoice_date', 's.total_amount', 's.original_name', 's.source', 's.summary', 's.held_lines', 's.lines', 's.created_at', 's.applied_at', 'u.name as created_by']);

        return ['data' => $rows->map(fn ($r) => [
            'id' => $r->id,
            'status' => $r->status,
            'supplier' => $r->supplier_name,
            'number' => $r->number,
            'date' => $r->invoice_date,
            'total' => $r->total_amount,
            'fileName' => $r->original_name,
            'source' => $r->source, // NUOVO (D47): provider da cui è arrivata (null = caricata a mano)
            'lineCount' => count(json_decode((string) $r->lines, true) ?: []),
            'summary' => $r->summary ? json_decode((string) $r->summary, true) : null,
            'held' => $r->held_lines ? count(json_decode((string) $r->held_lines, true) ?: []) : 0,
            'createdAt' => Clock::iso($r->created_at),
            'appliedAt' => $r->applied_at ? Clock::iso($r->applied_at) : null,
            'createdBy' => $r->created_by,
        ])->all()];
    }

    public function upload(Request $req): array
    {
        $ctx = $this->requireCompany($req, ...self::PERMS);
        $cid = $ctx->companyId();
        $files = [];
        foreach ($req->allFiles() as $f) {
            array_push($files, ...(is_array($f) ? $f : [$f]));
        }
        if ($files === []) {
            throw AppError::badRequest('file_missing', 'Seleziona almeno un file .xml, .p7m o .zip.');
        }
        if (count($files) > self::MAX_FILES) {
            throw AppError::badRequest('too_many_files', 'Puoi caricare al massimo '.self::MAX_FILES.' file alla volta (oppure un unico .zip).');
        }
        $max = (int) config('foodcost.bill_max_bytes');
        $created = [];
        $duplicates = [];
        $errors = [];
        foreach ($files as $file) {
            $name = mb_substr($file->getClientOriginalName() ?: 'fattura.xml', 0, 200);
            if (! $file->isValid() || $file->getSize() > $max) {
                $errors[] = ['file' => $name, 'message' => 'File troppo grande (massimo '.round($max / 1048576).' MB).'];

                continue;
            }
            $r = \App\Services\Invoices\Ingest::file($cid, $ctx->userId(), $name, (string) file_get_contents($file->getRealPath()));
            array_push($created, ...$r['created']);
            array_push($duplicates, ...$r['duplicates']);
            array_push($errors, ...$r['errors']);
        }
        if ($created !== []) {
            Audit::log($cid, $ctx->userId(), 'supplier_invoice', $created[0], 'uploaded', ['count' => count($created)]);
        }
        $created = array_values(array_unique($created));
        // NUOVO (D48): quarta modalità «importazione automatica» — si registra tutto subito, senza conferme
        $auto = $req->input('mode') === 'auto' && $created !== [] ? self::autoImport($cid, $ctx->userId(), $created) : null;

        return ['created' => $created, 'duplicates' => $duplicates, 'errors' => $errors, 'auto' => $auto];
    }

    public function show(Request $req, string $id): array
    {
        $ctx = $this->requireCompany($req, ...self::PERMS);
        $id = $this->uuid($id);
        $cid = $ctx->companyId();
        $inv = $this->find($cid, $id);
        $lines = json_decode((string) $inv->lines, true) ?: [];
        $maps = DB::table('invoice_line_maps')->where('company_id', $cid)->where('supplier_vat', $inv->supplier_vat)->get()->keyBy('match_key');
        $products = DB::table('ingredients')->where('company_id', $cid)->whereNull('archived_at')->orderBy('name')
            ->get(['id', 'code', 'name', 'category', 'supplier', 'purchase_unit', 'package_content', 'package_unit']);
        $byName = [];
        foreach ($products as $p) {
            $byName[mb_strtolower(trim($p->name))] ??= $p->id;
        }
        // chiavi delle righe pagate di questa fattura: un omaggio dello stesso articolo non serve registrarlo
        $paidKeys = [];
        foreach ($lines as $l) {
            if (! self::isFree($l) && ! $l['skip']) {
                $paidKeys[self::key($l)] = true;
            }
        }
        $out = [];
        foreach ($lines as $l) {
            $m = $maps[self::key($l)] ?? null;
            $suggest = null;
            if (self::isFree($l)) {
                // NUOVO (R28) — omaggio (importo zero o dicitura «omaggio», «sconto merce»…): mai un prezzo a zero.
                // Se il prodotto c'è già (in anagrafica, abbinato o pagato in un'altra riga) si ignora; altrimenti si crea senza prezzo.
                $known = ($m && $m->action !== 'ignore' && $m->ingredient_id) ? $m->ingredient_id : ($byName[mb_strtolower(self::cleanName($l['description']))] ?? null);
                $suggest = $known || isset($paidKeys[self::key($l)])
                    ? ['action' => 'ignore', 'free' => true, 'ingredientId' => $known, 'remembered' => false,
                        'reason' => $known ? 'Omaggio: il prodotto è già in anagrafica, non si registra nessun prezzo.' : 'Omaggio: lo stesso articolo è pagato in un’altra riga di questa fattura.']
                    : ['action' => 'new', 'free' => true, 'remembered' => false,
                        'reason' => 'Omaggio di un prodotto che non hai ancora: viene creato senza prezzo. Il prezzo vero arriverà con la prima fattura in cui lo paghi.'];
            } elseif ($m) {
                $suggest = $m->action === 'ignore'
                    ? ['action' => 'ignore', 'remembered' => true]
                    : ['action' => 'existing', 'ingredientId' => $m->ingredient_id, 'mode' => $m->mode, 'packageContent' => $m->package_content !== null ? Dec::of($m->package_content)->toFixed() : null, 'packageUnit' => $m->package_unit, 'purchaseUnit' => $m->purchase_unit, 'remembered' => true];
            } elseif ($l['skip']) {
                $suggest = ['action' => 'ignore', 'remembered' => false];
            } elseif (isset($byName[mb_strtolower(self::cleanName($l['description']))])) {
                $suggest = ['action' => 'existing', 'ingredientId' => $byName[mb_strtolower(self::cleanName($l['description']))], 'remembered' => false];
            }
            // NUOVO (D46): categoria proposta per i prodotti nuovi
            if (! $suggest || $suggest['action'] === 'new') {
                $g = ($cg ??= new \App\Support\CategoryGuess($cid))->guess(self::cleanName($l['description']), (string) $inv->supplier_name);
                $suggest = [...($suggest ?? ['action' => 'new', 'remembered' => false]), 'category' => $g['category'], 'categoryConfidence' => $g['confidence']];
            }
            $out[] = [...$l, 'suggestedName' => self::cleanName($l['description']), 'suggestion' => $suggest];
        }
        // NUOVO (D46): fattura dell'importazione rapida con righe in sospeso → si mostrano solo quelle, con il motivo
        $heldInfo = $inv->status === 'partial' ? (json_decode((string) $inv->held_lines, true) ?: []) : [];
        if ($inv->status === 'partial') {
            $byN = [];
            foreach ($heldInfo as $h) {
                $byN[$h['n']] = $h;
            }
            $out = array_values(array_filter(array_map(function ($x) use ($byN) {
                if (! isset($byN[$x['n']])) {
                    return null;
                }
                $x['heldReasons'] = $byN[$x['n']]['reasons'] ?? [];
                if (($x['suggestion']['action'] ?? null) === 'new' && ! empty($byN[$x['n']]['category'])) {
                    $x['suggestion']['category'] = $byN[$x['n']]['category'];
                }

                return $x;
            }, $out)));
        }

        return [
            'id' => $inv->id,
            'status' => $inv->status,
            'supplier' => $inv->supplier_name,
            'supplierVat' => $inv->supplier_vat,
            'docType' => $inv->doc_type,
            'number' => $inv->number,
            'date' => $inv->invoice_date,
            'total' => $inv->total_amount,
            'fileName' => $inv->original_name,
            'summary' => $inv->summary ? json_decode((string) $inv->summary, true) : null,
            'lines' => $out,
            'products' => $products->map(fn ($p) => [
                'id' => $p->id, 'code' => $p->code, 'name' => $p->name, 'category' => $p->category, 'supplier' => $p->supplier,
                'purchaseUnit' => $p->purchase_unit, 'packageContent' => Dec::of($p->package_content)->toFixed(), 'packageUnit' => $p->package_unit,
            ])->all(),
            'categories' => DB::table('ingredients')->where('company_id', $cid)->whereNotNull('category')->where('category', '<>', '')->distinct()->orderBy('category')->pluck('category')->all(),
            'standardCategories' => \App\Support\CategoryGuess::standard(),
            'nextDraft' => DB::table('supplier_invoices')->where('company_id', $cid)->whereIn('status', ['draft', 'partial'])->where('id', '<>', $id)->orderByRaw("status = 'partial' DESC")->orderBy('created_at')->value('id'),
            'totalLines' => count($lines),
        ];
    }

    public function confirm(Request $req, string $id): array
    {
        $ctx = $this->requireCompany($req, ...self::PERMS);
        $id = $this->uuid($id);
        $cid = $ctx->companyId();
        $body = $this->parseBody($req, S::object([
            'lines' => S::array(S::object([
                'n' => S::int(0),
                'action' => S::enum(['new', 'existing', 'ignore']),
                'ingredientId' => S::uuid()->nullable()->optional(),
                'name' => S::optText(160),
                'category' => S::optText(80),
                'mode' => S::enum(['kg', 'l', 'conf'])->nullable()->optional(),
                'packageContent' => S::decOpt(['gt' => 0, 'label' => 'Il contenuto della confezione'])->optional(),
                'packageUnit' => S::measureUnit()->nullable()->optional(),
                'purchaseUnit' => S::optText(40),
                // NUOVO: confezione «a pezzi» → quanto pesa o contiene un pezzo (g o ml)
                'pieceSize' => S::decOpt(['gt' => 0, 'label' => 'Il peso del pezzo'])->optional(),
                'pieceUnit' => S::enum(['g', 'ml'])->nullable()->optional(),
                'remember' => S::bool()->default(true),
            ]))->max(2000),
            'force' => S::bool()->default(false),
        ]));
        if (! $body['force']) {
            return $this->applyDecisions($ctx, $cid, $id, $body['lines'], 'full');
        }

        // NUOVO (D53) — «Importa prezzi» forzato: le righe scelte a mano valgono; quelle incomplete o non valide
        // si importano come nell'importazione automatica, con il prodotto «Da completare».
        try {
            return $this->applyDecisions($ctx, $cid, $id, $body['lines'], 'full');
        } catch (AppError $e) {
            if ($e->errorCode !== 'validation_failed') {
                throw $e;
            }
            $bad = [];
            foreach (array_keys((array) (($e->details['fields'] ?? null) ?: [])) as $k) {
                if (preg_match('/^line(\d+)\./', (string) $k, $m)) {
                    $bad[(int) $m[1]] = true;
                }
            }
        }
        $plan = $this->plans($cid, [$id], true)[0] ?? throw AppError::notFound('Fattura');
        $auto = [];
        foreach ($plan['lines'] as $l) {
            $auto[$l['decision']['n']] = self::autoDecision($l);
        }
        if ($plan['invoice']->status === 'partial') {
            // solo le righe ancora in sospeso: le altre sono già importate
            $auto = array_intersect_key($auto, array_flip(array_column(json_decode((string) $plan['invoice']->held_lines, true) ?: [], 'n')));
        }
        $merged = [];
        foreach ($body['lines'] as $d) {
            $merged[$d['n']] = ($bad === [] || isset($bad[$d['n']])) ? ($auto[$d['n']] ?? $d) : $d;
        }
        foreach ($auto as $n => $d) {
            $merged[$n] ??= $d;
        }

        return $this->applyDecisions($ctx, $cid, $id, array_values($merged), 'auto');
    }

    /**
     * Registra le scelte delle righe. $phase:
     *  - «full»: fattura in bozza, tutte le righe vanno decise (abbinamento manuale);
     *  - «quick»: importazione rapida, decise le righe sicure; le $held restano in sospeso (stato «partial»);
     *  - «held»: righe in sospeso di una fattura «partial», da decidere tutte.
     */
    private function applyDecisions($ctx, string $cid, string $id, array $decisionLines, string $phase, array $held = []): array
    {
        $body = ['lines' => $decisionLines];
        // NUOVO: prodotti già esistenti toccati dalla fattura, per gli avvisi di variazione
        $watchIds = array_values(array_filter(array_map(fn ($d) => $d['action'] === 'existing' ? ($d['ingredientId'] ?? null) : null, $body['lines'])));
        $names = array_values(array_filter(array_map(fn ($d) => $d['action'] === 'new' ? mb_strtolower(trim((string) ($d['name'] ?? ''))) : null, $body['lines'])));
        if ($names) {
            array_push($watchIds, ...DB::table('ingredients')->where('company_id', $cid)->whereIn(DB::raw('LOWER(name)'), $names)->pluck('id')->all());
        }
        $watch = ChangeAlerts::watch($cid, 'ingredients', $watchIds);
        $head = DB::table('supplier_invoices')->where('id', $id)->where('company_id', $cid)->first(['number', 'invoice_date', 'supplier_name']);

        $summary = DB::transaction(function () use ($ctx, $cid, $id, $body, $phase, $held) {
            $inv = DB::table('supplier_invoices')->where('id', $id)->where('company_id', $cid)->lockForUpdate()->first();
            if (! $inv) {
                throw AppError::notFound('Fattura');
            }
            $partial = $inv->status === 'partial';
            $auto = $phase === 'auto';
            $flagged = [];
            $stockIns = []; // NUOVO (D49): carichi di magazzino
            if (! ($inv->status === 'draft' && $phase !== 'held') && ! ($partial && $phase !== 'quick')) {
                throw AppError::conflict('already_applied', 'Questa fattura è già stata importata.');
            }
            $heldBefore = $partial ? array_column(json_decode((string) $inv->held_lines, true) ?: [], 'n') : null;
            $heldNow = array_column($held, 'n');
            $lines = [];
            foreach (json_decode((string) $inv->lines, true) ?: [] as $l) {
                // fattura «partial»: restano da decidere solo le righe in sospeso
                if ($heldBefore !== null && ! in_array($l['n'], $heldBefore, true)) {
                    continue;
                }
                if ($phase === 'quick' && in_array($l['n'], $heldNow, true)) {
                    continue;
                }
                $lines[$l['n']] = $l;
            }
            $decisions = [];
            foreach ($body['lines'] as $d) {
                $decisions[$d['n']] = $d;
            }
            // tutte le righe devono avere una scelta
            $fields = [];
            foreach ($lines as $n => $l) {
                if (! isset($decisions[$n])) {
                    $fields["line{$n}"] = 'Scegli cosa fare di questa riga.';
                }
            }
            $date = $inv->invoice_date ?? Clock::today();
            $source = mb_substr('Fattura '.$inv->number.' del '.date('d/m/Y', strtotime($date)), 0, 120);
            $created = 0;
            $prices = 0;
            $skipped = [];
            $ignored = 0;
            $touched = [];
            $newByName = [];
            $withoutPrice = [];
            $paidNow = [];
            foreach ($decisions as $n => $d) {
                $l = $lines[$n] ?? null;
                if (! $l) {
                    continue;
                }
                $key = self::key($l);
                $free = self::isFree($l);
                // un omaggio di un prodotto esistente non registra nulla (prima dava «questa riga non ha un prezzo»)
                if ($free && $d['action'] === 'existing') {
                    $d['action'] = 'ignore';
                }
                if ($d['action'] === 'ignore') {
                    $ignored++;
                    // un omaggio ha spesso lo stesso codice articolo della riga pagata: ricordare «ignora» la farebbe saltare la volta dopo
                    if ($d['remember'] && ! $free) {
                        self::remember($cid, $inv->supplier_vat, $key, ['action' => 'ignore']);
                    }

                    continue;
                }
                $mode = $d['mode'] ?? null;
                if (! $mode) {
                    $fields["line{$n}.mode"] = 'Scegli al kg, al litro o a confezione.';

                    continue;
                }
                [$content, $unit, $purchase] = match ($mode) {
                    'kg' => ['1', 'kg', 'kg'],
                    'l' => ['1', 'l', 'litro'],
                    default => [$d['packageContent'] ?? null, $d['packageUnit'] ?? null, $d['purchaseUnit'] ?? 'confezione'],
                };
                $purchase = \App\Services\Imports\Applier::purchaseUnitFor($content, $unit) ?? $purchase; // «1 kg» = al kg
                if ($mode === 'conf' && (! $content || ! $unit)) {
                    $fields["line{$n}.packageContent"] = 'Indica quanto contiene la confezione.';

                    continue;
                }
                // NUOVO: per il materiale non alimentare (categoria «Materiale di consumo», «Combustibili»…) il peso non serve
                if (! $auto && $d['action'] === 'new' && $mode === 'conf' && $unit === 'pz' && empty($d['pieceSize']) && ! \App\Support\NonFood::isCategory($cid, $d['category'] ?? null, $nfMap ??= \App\Support\NonFood::categoryMap($cid))
                    && ! \App\Support\Resale::isCategory($cid, $d['category'] ?? null, $rsMap ??= \App\Support\Resale::categoryMap($cid))) {
                    $fields["line{$n}.pieceSize"] = 'Indica quanto pesa o contiene un pezzo: senza, nelle ricette si potrà usare solo a pezzi.';

                    continue;
                }
                if (! $free && ($l['netUnitPrice'] === null || Dec::of($l['netUnitPrice'])->lte(Dec::zero()))) {
                    $fields["line{$n}"] = 'Questa riga non ha un prezzo: ignorala.';

                    continue;
                }
                if ($d['action'] === 'existing') {
                    $ing = ! empty($d['ingredientId']) ? DB::table('ingredients')->where('id', $d['ingredientId'])->where('company_id', $cid)->first() : null;
                    if (! $ing) {
                        $fields["line{$n}.ingredientId"] = 'Scegli il prodotto.';

                        continue;
                    }
                    if (Units::dimensionOf($ing->package_unit) !== Units::dimensionOf($unit)) {
                        $fields["line{$n}.mode"] = "«{$ing->name}» è registrato ".self::dimLabel($ing->package_unit).': scegli una modalità compatibile.';

                        continue;
                    }
                    $ingId = $ing->id;
                } else {
                    $name = trim((string) ($d['name'] ?? ''));
                    $category = trim((string) ($d['category'] ?? ''));
                    if ($name === '') {
                        $fields["line{$n}.name"] = 'Il nome è obbligatorio.';
                    }
                    if ($category === '') {
                        $fields["line{$n}.category"] = 'La categoria è obbligatoria.';
                    }
                    if ($name === '' || $category === '') {
                        continue;
                    }
                    $lk = mb_strtolower($name);
                    $nk = $lk.'|'.Units::dimensionOf($unit);
                    $ingId = $newByName[$nk] ?? (empty($d['forceNew']) ? DB::table('ingredients')->where('company_id', $cid)->whereRaw('LOWER(name) = ?', [$lk])->value('id') : null);
                    if ($ingId && $auto && ! isset($newByName[$nk])) {
                        $ex = DB::table('ingredients')->where('id', $ingId)->first(['package_unit', 'name']);
                        if (Units::dimensionOf($ex->package_unit) !== Units::dimensionOf($unit)) {
                            // NUOVO (D48): stesso nome, unità diversa → un altro prodotto, segnalato
                            $ingId = null;
                            $d['flags'][] = ['code' => 'unit', 'text' => '«'.$ex->name.'» esiste già registrato '.self::dimLabel($ex->package_unit).': questo è un secondo prodotto, controlla se unirli'];
                        }
                    }
                    if ($ingId) {
                        $ex = DB::table('ingredients')->where('id', $ingId)->first(['package_unit', 'name']);
                        if (Units::dimensionOf($ex->package_unit) !== Units::dimensionOf($unit)) {
                            $fields["line{$n}.name"] = "Esiste già «{$ex->name}», registrato ".self::dimLabel($ex->package_unit).': cambia nome o modalità.';

                            continue;
                        }
                    } else {
                        $ingId = (string) Str::uuid();
                        $code = Codes::next('ingredients', $cid, 'ING');
                        DB::table('ingredients')->insert([
                            'id' => $ingId,
                            'company_id' => $cid,
                            'code' => $code,
                            'name' => mb_substr($name, 0, 160),
                            'category' => mb_substr($category, 0, 80),
                            'supplier' => $inv->supplier_name,
                            'notes' => $l['code'] ? 'Codice fornitore: '.$l['code'] : null,
                            'purchase_unit' => $purchase,
                            'package_content' => $content,
                            'package_unit' => $unit,
                            'usage_unit' => match (Units::dimensionOf($unit)) { 'volume' => 'ml', 'count' => 'pz', default => 'g' },
                            'edible_yield' => '1',
                            // NUOVO: peso (o volume, con densità 1) di un pezzo per le confezioni a pezzi
                            'density_kg_per_l' => $unit === 'pz' && ! empty($d['pieceSize']) && ($d['pieceUnit'] ?? 'g') === 'ml' ? '1' : null,
                            'unit_weight_kg' => $unit === 'pz' && ! empty($d['pieceSize']) ? Dec::of($d['pieceSize'])->div(Dec::of('1000'))->toFixed() : null,
                            'created_at' => Clock::now(),
                            'updated_at' => Clock::now(),
                        ]);
                        Audit::log($cid, $ctx->userId(), 'ingredient', $ingId, 'created', ['code' => $code, 'name' => $name, 'from' => 'invoice']);
                        $created++;
                    }
                    $newByName[$nk] = $ingId;
                }
                if ($auto && ! empty($d['flags'])) {
                    foreach ($d['flags'] as $f) {
                        $flagged[$ingId][$f['code']] = $f['text'];
                    }
                }
                // NUOVO (D49): carico di magazzino (anche gli omaggi entrano in magazzino)
                $lq = Dec::of((string) ($l['quantity'] ?? '1'));
                if ($lq->gt(0) && $content) {
                    $stockIns[] = ['ingredientId' => $ingId, 'qty' => $lq->times(Dec::of((string) $content))->toFixed(), 'unit' => (string) $unit, 'n' => $n,
                        'price' => $free ? '0' : Dec::of($l['netUnitPrice'])->times($lq)->toFixed()];
                }
                if ($free) {
                    // creato (o già creato da un'altra riga) senza prezzo: lo segnala il riepilogo e il filtro «Senza prezzo»
                    if (! DB::table('ingredient_prices')->where('ingredient_id', $ingId)->exists() && ! in_array($ingId, $paidNow, true)) {
                        $withoutPrice[$ingId] = DB::table('ingredients')->where('id', $ingId)->value('name');
                    }
                    if ($d['remember'] && ! DB::table('invoice_line_maps')->where('company_id', $cid)->where('supplier_vat', $inv->supplier_vat)->where('match_key', $key)->exists()) {
                        self::remember($cid, $inv->supplier_vat, $key, ['action' => 'product', 'ingredient_id' => $ingId, 'mode' => $mode, 'package_content' => $content, 'package_unit' => $unit, 'purchase_unit' => $purchase]);
                    }

                    continue;
                }
                $paidNow[] = $ingId;
                unset($withoutPrice[$ingId]);
                if (DB::table('ingredient_prices')->where('ingredient_id', $ingId)->where('valid_from', $date)->exists()) {
                    $skipped[] = $l['description'];
                } else {
                    DB::table('ingredient_prices')->insert([
                        'id' => (string) Str::uuid(),
                        'company_id' => $cid,
                        'ingredient_id' => $ingId,
                        'package_price' => Dec::of($l['netUnitPrice'])->toFixed(6),
                        'package_content' => $content,
                        'package_unit' => $unit,
                        'valid_from' => $date,
                        'source' => $source,
                        'supplier' => $inv->supplier_name,
                        'agent_name' => null,
                        'notes' => null,
                        'created_by' => $ctx->userId(),
                        'created_at' => Clock::now(),
                        'supplier_invoice_id' => $inv->id,
                    ]);
                    $prices++;
                    $touched[] = $ingId;
                }
                if ($d['remember']) {
                    self::remember($cid, $inv->supplier_vat, $key, ['action' => 'product', 'ingredient_id' => $ingId, 'mode' => $mode, 'package_content' => $content, 'package_unit' => $unit, 'purchase_unit' => $purchase]);
                }
            }
            if ($fields) {
                throw AppError::badRequest('validation_failed', 'Controlla le righe segnate prima di importare.', ['fields' => $fields]);
            }
            foreach ($flagged as $fid => $codes) {
                self::addReviewNotes($fid, $codes, $source);
            }
            \App\Services\Stock::invoiceLoads($cid, $inv, $stockIns, $ctx->userId()); // NUOVO (D49)
            $summary = ['created' => $created, 'prices' => $prices, 'ignored' => $ignored, 'skipped' => count($skipped), 'skippedLines' => array_slice($skipped, 0, 20),
                'withoutPrice' => array_values(array_filter($withoutPrice))];
            // NUOVO (D46): le righe in sospeso confermate dopo si sommano al riepilogo dell'importazione rapida
            if ($partial && $inv->summary) {
                $prev = json_decode((string) $inv->summary, true) ?: [];
                foreach (['created', 'prices', 'ignored', 'skipped'] as $k) {
                    $summary[$k] += (int) ($prev[$k] ?? 0);
                }
                $summary['skippedLines'] = array_slice([...($prev['skippedLines'] ?? []), ...$summary['skippedLines']], 0, 20);
                $summary['withoutPrice'] = array_values(array_unique([...($prev['withoutPrice'] ?? []), ...$summary['withoutPrice']]));
            }
            $stillHeld = $phase === 'quick' && $held;
            if ($stillHeld) {
                $summary['held'] = count($held);
            }
            DB::table('supplier_invoices')->where('id', $id)->update(['status' => $stillHeld ? 'partial' : 'applied', 'summary' => json_encode($summary, JSON_UNESCAPED_UNICODE),
                'held_lines' => $stillHeld ? json_encode(array_values($held), JSON_UNESCAPED_UNICODE) : null, 'applied_by' => $ctx->userId(), 'applied_at' => Clock::now()]);
            Audit::log($cid, $ctx->userId(), 'supplier_invoice', $id, 'applied', $summary);
            $summary['touched'] = array_values(array_unique($touched));
            $summary['flagged'] = array_keys($flagged);
            $summary['products'] = array_values(array_unique([...$touched, ...array_values($newByName), ...array_keys($flagged)]));

            return $summary;
        });
        $affected = $summary['touched'] ? Costing::invalidate($cid, 'ingredients', $summary['touched']) : [];
        if ($head) {
            ChangeAlerts::commit($watch, $ctx->userId(), ['source' => 'Fattura '.$head->number.($head->invoice_date ? ' del '.date('d/m/Y', strtotime($head->invoice_date)) : '').' · '.$head->supplier_name]);
        }
        unset($summary['touched']);

        return [...$summary, 'affectedRecipes' => Costing::describeRecipes($cid, $affected)];
    }

    /** Scarta una bozza (le fatture già importate restano nello storico). */
    public function destroy(Request $req, string $id): array
    {
        $ctx = $this->requireCompany($req, ...self::PERMS);
        $id = $this->uuid($id);
        $inv = $this->find($ctx->companyId(), $id);
        if ($inv->status === 'partial') {
            return $this->discardPartial($ctx, $ctx->companyId(), $inv);
        }
        if ($inv->status !== 'draft') {
            throw AppError::conflict('already_applied', 'Una fattura già importata non si può scartare: elimina eventualmente i singoli prezzi dal prodotto.');
        }
        DB::table('supplier_invoices')->where('id', $id)->delete();

        return ['ok' => true];
    }

    /**
     * NUOVO (D53) — «Scarta tutta la fattura» per una fattura «Da controllare» (in parte già importata):
     * toglie i prezzi registrati da questa fattura e i carichi di magazzino; i prodotti creati da questa fattura
     * (nessun altro prezzo, mai usati in ricette o nel menu) vengono archiviati, non cancellati; poi la fattura sparisce.
     */
    private function discardPartial($ctx, string $cid, object $inv): array
    {
        $res = DB::transaction(function () use ($ctx, $cid, $inv) {
            $prices = DB::table('ingredient_prices')->where('company_id', $cid)->where('supplier_invoice_id', $inv->id)->get(['id', 'ingredient_id']);
            $touched = array_values(array_unique($prices->pluck('ingredient_id')->all()));
            DB::table('ingredient_prices')->whereIn('id', $prices->pluck('id')->all())->delete();
            // prodotti nati da questa fattura: creati dopo il suo caricamento, senza altri prezzi, mai usati
            $archived = [];
            foreach (DB::table('ingredients')->where('company_id', $cid)->whereIn('id', $touched)->whereNull('archived_at')->where('created_at', '>=', $inv->created_at)->get(['id']) as $ing) {
                $used = DB::table('ingredient_prices')->where('ingredient_id', $ing->id)->exists()
                    || DB::table('recipe_components')->where('ingredient_id', $ing->id)->exists()
                    || DB::table('menu_items')->where('ingredient_id', $ing->id)->exists()
                    || DB::table('stock_movements')->where('ingredient_id', $ing->id)->where(fn ($q) => $q->where('ref_type', '<>', 'supplier_invoice')->orWhere('ref_id', '<>', $inv->id))->exists();
                if (! $used) {
                    DB::table('ingredients')->where('id', $ing->id)->update(['archived_at' => Clock::now(), 'review_notes' => null, 'updated_at' => Clock::now()]);
                    DB::table('invoice_line_maps')->where('company_id', $cid)->where('ingredient_id', $ing->id)->delete();
                    $archived[] = $ing->id;
                }
            }
            $moves = DB::table('stock_movements')->where('company_id', $cid)->where('ref_type', 'supplier_invoice')->where('ref_id', $inv->id)->delete();
            DB::table('supplier_invoices')->where('id', $inv->id)->delete();
            Audit::log($cid, $ctx->userId(), 'supplier_invoice', $inv->id, 'discarded', ['number' => $inv->number, 'supplier' => $inv->supplier_name,
                'prices' => count($prices), 'archived' => count($archived), 'stock' => $moves]);

            return ['prices' => count($prices), 'archived' => count($archived), 'touched' => array_values(array_diff($touched, $archived))];
        });
        if ($res['touched']) {
            Costing::invalidate($cid, 'ingredients', $res['touched']);
        }

        return ['ok' => true, 'prices' => $res['prices'], 'archived' => $res['archived']];
    }

    /** XML originale, per archivio. */
    public function file(Request $req, string $id): \Illuminate\Http\Response
    {
        $ctx = $this->requireCompany($req, ...self::PERMS);
        $id = $this->uuid($id);
        $inv = $this->find($ctx->companyId(), $id);
        $name = preg_replace('/\.p7m$/i', '', preg_replace('/[^A-Za-z0-9._-]/', '_', $inv->original_name) ?? 'fattura.xml') ?? 'fattura.xml';

        return response($inv->xml, 200, ['Content-Type' => 'application/xml; charset=utf-8', 'Content-Disposition' => 'attachment; filename="'.$name.'"']);
    }

    /* ------------------------------------------------------------------
     * NUOVO (D46) — Importazione rapida: il sistema decide ogni riga, il ristoratore conferma una volta.
     * Le righe dubbie (categoria incerta, prezzo che cambia oltre il 30%, peso del pezzo mancante, unità diversa
     * dal prodotto) non vengono registrate: restano «in sospeso» nella fattura finché non le confermi.
     * ------------------------------------------------------------------ */

    private const QUICK_MAX = 200;

    /** Anteprima: cosa farebbe l'importazione rapida sulle fatture in bozza indicate (nessuna scrittura). */
    public function quickPlan(Request $req): array
    {
        $ctx = $this->requireCompany($req, ...self::PERMS);
        $cid = $ctx->companyId();
        $body = $this->parseBody($req, S::object(['ids' => S::array(S::uuid())->max(self::QUICK_MAX)->default([])]));
        $plans = $this->plans($cid, $body['ids']);
        $tot = ['invoices' => count($plans), 'prices' => 0, 'new' => 0, 'ignored' => 0, 'free' => 0, 'held' => 0];
        $held = [];
        foreach ($plans as $p) {
            foreach ($p['lines'] as $l) {
                if ($l['held']) {
                    $tot['held']++;
                    $held[] = ['invoiceId' => $p['invoice']->id, 'supplier' => $p['invoice']->supplier_name, 'number' => $p['invoice']->number, 'n' => $l['n'],
                        'description' => $l['description'], 'proposal' => $l['proposal'], 'category' => $l['category'], 'reasons' => $l['held']];

                    continue;
                }
                $tot[$l['kind']]++;
            }
        }

        return ['summary' => $tot, 'held' => $held, 'invoices' => array_map(fn ($p) => ['id' => $p['invoice']->id, 'supplier' => $p['invoice']->supplier_name, 'number' => $p['invoice']->number,
            'date' => $p['invoice']->invoice_date, 'lines' => count($p['lines']), 'held' => count(array_filter($p['lines'], fn ($l) => $l['held']))], $plans)];
    }

    /** Applica l'importazione rapida: righe sicure registrate, righe dubbie in sospeso nella fattura. */
    public function quickApply(Request $req): array
    {
        $ctx = $this->requireCompany($req, ...self::PERMS);
        $cid = $ctx->companyId();
        $body = $this->parseBody($req, S::object(['ids' => S::array(S::uuid())->max(self::QUICK_MAX)->default([])]));
        $out = ['invoices' => 0, 'created' => 0, 'prices' => 0, 'ignored' => 0, 'skipped' => 0, 'held' => 0, 'partial' => [], 'withoutPrice' => [], 'errors' => []];
        $affected = [];
        foreach ($this->plans($cid, $body['ids']) as $p) {
            $decisions = [];
            $held = [];
            foreach ($p['lines'] as $l) {
                if ($l['held']) {
                    $held[] = ['n' => $l['n'], 'reasons' => $l['held'], 'category' => $l['category']];
                } else {
                    $decisions[] = $l['decision'];
                }
            }
            try {
                $r = $this->applyDecisions($ctx, $cid, $p['invoice']->id, $decisions, 'quick', $held);
            } catch (AppError $e) {
                // una fattura che non passa resta in bozza da abbinare a mano; le altre proseguono
                $out['errors'][] = ['id' => $p['invoice']->id, 'supplier' => $p['invoice']->supplier_name, 'number' => $p['invoice']->number, 'message' => $e->getMessage()];

                continue;
            }
            $out['invoices']++;
            foreach (['created', 'prices', 'ignored', 'skipped'] as $k) {
                $out[$k] += (int) $r[$k];
            }
            array_push($out['withoutPrice'], ...$r['withoutPrice']);
            foreach ($r['affectedRecipes'] as $a) {
                $affected[$a['id'] ?? json_encode($a)] = $a;
            }
            if ($held) {
                $out['held'] += count($held);
                $out['partial'][] = ['id' => $p['invoice']->id, 'supplier' => $p['invoice']->supplier_name, 'number' => $p['invoice']->number, 'held' => count($held)];
            }
        }
        Audit::log($cid, $ctx->userId(), 'supplier_invoice', $body['ids'][0] ?? $cid, 'quick_import', ['invoices' => $out['invoices'], 'prices' => $out['prices'], 'held' => $out['held']]);

        return [...$out, 'affectedRecipes' => array_values($affected)];
    }

    /* ------------------------------------------------------------------
     * NUOVO (D48) — Importazione automatica: nessuna conferma. Ogni riga viene registrata; i dubbi non fermano
     * nulla ma lasciano il prodotto «Da completare» (categoria, peso del pezzo, prezzo molto diverso, unità diversa).
     * Usata dalla quarta modalità di caricamento e dalla ricezione automatica dai provider.
     * ------------------------------------------------------------------ */

    /**
     * @param  list<string>  $ids  fatture in bozza
     * @return array{invoices:int, products:int, created:int, prices:int, ignored:int, flagged:int, flaggedIds:list<string>, errors:list<array>, affectedRecipes:list<array>}
     */
    public static function autoImport(string $cid, ?string $userId, array $ids): array
    {
        $self = new self;
        $ctx = new class($userId) {
            public function __construct(private ?string $u) {}

            public function userId(): ?string
            {
                return $this->u;
            }
        };
        $out = ['invoices' => 0, 'products' => 0, 'created' => 0, 'prices' => 0, 'ignored' => 0, 'flagged' => 0, 'flaggedIds' => [], 'errors' => [], 'affectedRecipes' => []];
        $ids = array_values(array_unique(array_filter($ids)));
        if (! $ids) {
            return $out;
        }
        $products = [];
        $flagged = [];
        $affected = [];
        foreach ($self->plans($cid, $ids) as $p) {
            $decisions = [];
            foreach ($p['lines'] as $l) {
                $decisions[] = self::autoDecision($l);
            }
            try {
                $r = $self->applyDecisions($ctx, $cid, $p['invoice']->id, $decisions, 'auto');
            } catch (AppError $e) {
                // la fattura resta in bozza (da abbinare a mano): le altre proseguono
                $out['errors'][] = ['id' => $p['invoice']->id, 'supplier' => $p['invoice']->supplier_name, 'number' => $p['invoice']->number, 'message' => $e->getMessage()];

                continue;
            }
            $out['invoices']++;
            foreach (['created', 'prices', 'ignored'] as $k) {
                $out[$k] += (int) $r[$k];
            }
            foreach ($r['products'] as $id) {
                $products[$id] = true;
            }
            foreach ($r['flagged'] as $id) {
                $flagged[$id] = true;
            }
            foreach ($r['affectedRecipes'] as $a) {
                $affected[$a['id'] ?? json_encode($a)] = $a;
            }
        }
        $out['products'] = count($products);
        $out['flaggedIds'] = array_keys($flagged);
        $out['flagged'] = count($flagged);
        $out['affectedRecipes'] = array_values($affected);
        Audit::log($cid, $userId, 'supplier_invoice', $ids[0], 'auto_import', ['invoices' => $out['invoices'], 'products' => $out['products'], 'flagged' => $out['flagged']]);

        return $out;
    }

    /** Decisione dell'importazione automatica per una riga pianificata: i dubbi diventano motivi «Da completare». */
    private static function autoDecision(array $l): array
    {
        $d = $l['decision'];
        $flags = [];
        foreach ($l['codes'] as $i => $code) {
            $flags[] = ['code' => $code, 'text' => $l['held'][$i] ?? $code];
        }
        if (in_array('unit', $l['codes'], true) && isset($l['asNew'])) {
            // unità diversa da quella del prodotto: secondo prodotto con lo stesso nome, da rivedere tra i doppioni
            $d = [...$d, 'action' => 'new', 'name' => $l['asNew']['name'], 'category' => $l['asNew']['category'], 'forceNew' => true];
            unset($d['ingredientId']);
            $flags = array_map(fn ($f) => $f['code'] === 'unit' ? ['code' => 'unit', 'text' => $f['text'].': creato un secondo prodotto, controlla se unirli'] : $f, $flags);
        }
        // spese e servizi (trasporto, imballo, cauzioni…) non sono prodotti: in automatico si ignorano
        if ($d['action'] === 'new' && self::isServiceLine((string) $l['description'])) {
            $d = ['n' => $d['n'], 'action' => 'ignore', 'remember' => false];
            $flags = [];
        }
        if ($flags && $d['action'] !== 'ignore') {
            $d['flags'] = $flags;
        }

        return $d;
    }

    /** NUOVO (D48): righe di spese o servizi, non merce. */
    public static function isServiceLine(string $description): bool
    {
        return (bool) preg_match('/\b(spes[ae]|trasport\w*|spedizion\w*|consegn\w*|contribut\w*|imball\w*|cauzion\w*|vuoti?\s+a\s+rendere|noleggi\w*|commission\w*|bollo|interessi|arrotondament\w*|abbonament\w*|canone|servizio|diritt\w*\s+fiss\w*|fuel|carburante\s+surcharge|supplement\w*\s+carburante)\b/iu', $description);
    }

    /** Aggiunge (o aggiorna) i motivi «Da completare» di un prodotto. */
    private static function addReviewNotes(string $ingredientId, array $codes, string $source): void
    {
        $notes = [];
        foreach (json_decode((string) DB::table('ingredients')->where('id', $ingredientId)->value('review_notes'), true) ?: [] as $n) {
            $notes[$n['code']] = $n;
        }
        foreach ($codes as $code => $text) {
            $notes[$code] = ['code' => $code, 'text' => mb_substr($text, 0, 240), 'source' => $source, 'at' => Clock::today()];
        }
        DB::table('ingredients')->where('id', $ingredientId)->update(['review_notes' => json_encode(array_values($notes), JSON_UNESCAPED_UNICODE)]);
    }

    /** @return list<array{invoice: object, lines: list<array>}> piano riga per riga delle fatture in bozza */
    private function plans(string $cid, array $ids, bool $withPartial = false): array
    {
        $ids = array_values(array_unique($ids));
        if (! $ids) {
            throw AppError::badRequest('nothing_to_import', 'Nessuna fattura da importare.');
        }
        $invoices = DB::table('supplier_invoices')->where('company_id', $cid)->whereIn('id', $ids)->whereIn('status', $withPartial ? ['draft', 'partial'] : ['draft'])->orderBy('invoice_date')->orderBy('created_at')->get();
        $ctx = $this->planContext($cid);
        $out = [];
        foreach ($invoices as $inv) {
            $lines = json_decode((string) $inv->lines, true) ?: [];
            $paidKeys = [];
            foreach ($lines as $l) {
                if (! self::isFree($l) && ! $l['skip']) {
                    $paidKeys[self::key($l)] = true;
                }
            }
            $planned = [];
            foreach ($lines as $l) {
                $planned[] = $this->planLine($ctx, $inv, $l, $paidKeys);
            }
            $out[] = ['invoice' => $inv, 'lines' => $planned];
        }

        return $out;
    }

    private function planContext(string $cid): array
    {
        $products = DB::table('ingredients')->where('company_id', $cid)->whereNull('archived_at')
            ->get(['id', 'name', 'category', 'supplier', 'purchase_unit', 'package_content', 'package_unit', 'unit_weight_kg', 'density_kg_per_l', 'non_food']);
        $byName = [];
        $bySupplier = [];
        foreach ($products as $p) {
            $byName[mb_strtolower(trim($p->name))] ??= $p;
            $st = array_values(array_unique(\App\Services\Imports\PriceList::stems((string) $p->name)));
            sort($st);
            if ($st) {
                $bySupplier[\App\Services\Imports\PriceList::supplierKey((string) $p->supplier)][implode(' ', $st)] ??= $p;
            }
        }
        $last = [];
        foreach (DB::table('ingredient_prices as p')->where('p.company_id', $cid)
            ->whereRaw('p.valid_from = (SELECT MAX(p2.valid_from) FROM ingredient_prices p2 WHERE p2.ingredient_id = p.ingredient_id)')
            ->get(['p.ingredient_id', 'p.package_price', 'p.package_content', 'p.package_unit']) as $r) {
            $last[$r->ingredient_id] = $r;
        }

        return ['cid' => $cid, 'products' => $products->keyBy('id'), 'byName' => $byName, 'bySupplier' => $bySupplier, 'last' => $last,
            'maps' => [], 'cg' => new \App\Support\CategoryGuess($cid), 'nonFood' => \App\Support\NonFood::categoryMap($cid), 'resale' => \App\Support\Resale::categoryMap($cid)];
    }

    /** Decisione automatica di una riga: ['decision' => riga per applyDecisions, 'held' => motivi (vuoto = sicura), …]. */
    private function planLine(array &$c, object $inv, array $l, array $paidKeys): array
    {
        $vat = (string) $inv->supplier_vat;
        $c['maps'][$vat] ??= DB::table('invoice_line_maps')->where('company_id', $c['cid'])->where('supplier_vat', $vat)->get()->keyBy('match_key');
        $key = self::key($l);
        $m = $c['maps'][$vat][$key] ?? null;
        $name = self::cleanName($l['description']);
        $out = ['n' => $l['n'], 'description' => $l['description'], 'held' => [], 'codes' => [], 'category' => null, 'kind' => 'ignored', 'proposal' => 'Ignora'];
        $ignore = fn () => [...$out, 'decision' => ['n' => $l['n'], 'action' => 'ignore', 'remember' => false]];
        $free = self::isFree($l);

        // prodotto già noto: abbinamento ricordato per il fornitore, stesso nome o stesse parole dello stesso fornitore
        $known = null;
        if ($m && $m->action !== 'ignore' && $m->ingredient_id) {
            $known = $c['products'][$m->ingredient_id] ?? null;
        }
        if (! $known && ! ($m && $m->action === 'ignore')) {
            $known = $c['byName'][mb_strtolower($name)] ?? null;
            if (! $known) {
                $st = array_values(array_unique(\App\Services\Imports\PriceList::stems($l['description'])));
                sort($st);
                $known = $st ? ($c['bySupplier'][\App\Services\Imports\PriceList::supplierKey((string) $inv->supplier_name)][implode(' ', $st)] ?? null) : null;
            }
        }

        if ($free) {
            if ($known || isset($paidKeys[$key])) {
                return [...$ignore(), 'kind' => 'free', 'proposal' => 'Omaggio: nessun prezzo'];
            }
        } elseif ($m && $m->action === 'ignore') {
            return [...$ignore(), 'proposal' => 'Ignora (ricordato)'];
        } elseif ($l['skip']) {
            return $ignore();
        }

        // modalità: dall'abbinamento ricordato, altrimenti dalla riga (KG → al kg, LT → al litro, N/PZ/CT → confezione)
        if ($m && $m->mode) {
            [$mode, $content, $unit, $purchase] = [$m->mode, $m->package_content !== null ? Dec::of($m->package_content)->toFixed() : null, $m->package_unit, $m->purchase_unit];
        } else {
            [$mode, $content, $unit, $purchase] = [$l['mode'], $l['packageContent'], $l['packageUnit'], 'confezione'];
        }
        if ($mode === 'conf' && $known && (! $content || ! $unit)) {
            // confezione senza contenuto scritto: quella del prodotto
            [$content, $unit, $purchase] = [Dec::of($known->package_content)->toFixed(), $known->package_unit, $known->purchase_unit];
        }
        if ($mode === 'conf' && (! $content || ! $unit)) {
            [$content, $unit] = ['1', 'pz'];
        }
        $dimLine = $mode === 'kg' ? 'mass' : ($mode === 'l' ? 'volume' : Units::dimensionOf((string) $unit));
        $decision = ['n' => $l['n'], 'mode' => $mode, 'packageContent' => $mode === 'conf' ? $content : null, 'packageUnit' => $mode === 'conf' ? $unit : null,
            'purchaseUnit' => $mode === 'conf' ? ($purchase && ! in_array($purchase, ['kg', 'litro'], true) ? $purchase : 'confezione') : null, 'pieceSize' => null, 'pieceUnit' => 'g', 'remember' => true];

        if ($known) {
            $out = [...$out, 'kind' => $free ? 'free' : 'prices', 'proposal' => $known->name, 'category' => $known->category];
            if (Units::dimensionOf($known->package_unit) !== $dimLine) {
                $out['held'][] = '«'.$known->name.'» è registrato '.self::dimLabel($known->package_unit).', la fattura no';
                $out['codes'][] = 'unit';
            } elseif (! $free && ($p = $c['last'][$known->id] ?? null) && $l['netUnitPrice'] !== null) {
                $old = self::perBase((string) $p->package_price, (string) $p->package_content, (string) $p->package_unit);
                $new = self::perBase((string) $l['netUnitPrice'], $mode === 'conf' ? (string) $content : '1', $mode === 'kg' ? 'kg' : ($mode === 'l' ? 'l' : (string) $unit));
                if ($old && $new && $old->gt(0)) {
                    $pct = (float) $new->div($old)->minus(Dec::one())->times(100)->toFixed(1);
                    if (abs($pct) > 30) {
                        $out['held'][] = 'prezzo '.($pct > 0 ? '+' : '').number_format($pct, 0, ',', '.').'% rispetto all’ultimo';
                        $out['codes'][] = 'price';
                    }
                }
            }

            return [...$out, 'decision' => [...$decision, 'action' => 'existing', 'ingredientId' => $known->id],
                // NUOVO (D48): in automatico un'unità diversa crea un secondo prodotto con lo stesso nome (doppione da rivedere)
                'asNew' => ['name' => $known->name, 'category' => $known->category ?: \App\Support\CategoryGuess::UNCLASSIFIED]];
        }

        // prodotto nuovo, con la categoria proposta
        $g = $c['cg']->guess($name, (string) $inv->supplier_name);
        $out = [...$out, 'kind' => $free ? 'free' : 'new', 'category' => $g['category'], 'proposal' => 'Nuovo: '.$name];
        if ($g['confidence'] !== 'high') {
            $out['held'][] = $g['confidence'] === 'none' ? 'categoria non riconosciuta' : 'categoria incerta ('.$g['hint'].')';
            $out['codes'][] = 'category';
        }
        $nonFood = \App\Support\NonFood::isCategory($c['cid'], $g['category'], $c['nonFood'])
            || \App\Support\Resale::isCategory($c['cid'], $g['category'], $c['resale']); // rivendita: il peso non serve (R32)
        if ($mode === 'conf' && $unit === 'pz') {
            $size = $l['pieceWeight'] ?? \App\Support\PackSize::fromName($l['description']);
            $f = $size ? ['g' => [1, 'g'], 'kg' => [1000, 'g'], 'ml' => [1, 'ml'], 'cl' => [10, 'ml'], 'l' => [1000, 'ml']][$size['unit']] ?? null : null;
            if ($f && (float) $size['qty'] > 0) {
                $decision['pieceSize'] = Dec::of(str_replace(',', '.', (string) $size['qty']))->times($f[0])->toFixed();
                $decision['pieceUnit'] = $f[1];
            } elseif (! $nonFood) {
                $out['held'][] = 'manca il peso del pezzo';
                $out['codes'][] = 'weight';
            }
        }

        return [...$out, 'decision' => [...$decision, 'action' => 'new', 'name' => $name, 'category' => $g['category']]];
    }

    private static function perBase(string $price, string $content, string $unit): ?Dec
    {
        if ($content === '' || ! Dec::of($content)->gt(0) || ! Units::isMeasureUnit($unit)) {
            return null;
        }
        $base = Units::toBase(Dec::of($content), $unit);

        return $base->gt(0) ? Dec::of($price)->div($base) : null;
    }

    private function find(string $cid, string $id): object
    {
        $inv = DB::table('supplier_invoices')->where('id', $id)->where('company_id', $cid)->first();
        if (! $inv) {
            throw AppError::notFound('Fattura');
        }

        return $inv;
    }

    /** Chiave di abbinamento: il codice articolo del fornitore se c'è, altrimenti la descrizione normalizzata. */
    /**
     * NUOVO (R28) — riga in omaggio: merce (non uno sconto/abbuono a sé) con importo zero
     * o con una dicitura da omaggio nella descrizione.
     */
    public static function isFree(array $l): bool
    {
        if (($l['kind'] ?? null) !== null || trim((string) ($l['description'] ?? '')) === '') {
            return false;
        }
        $net = $l['netUnitPrice'] ?? null;
        if ($net === null || Dec::of($net)->lte(Dec::zero())) {
            return true;
        }

        return (bool) preg_match('/\b(omagg\w*|gratuit\w*|gratis|in\s+regalo|sconto\s+merce|merce\s+in\s+sconto|campionatura|campion[ei]\s+gratuit\w*)\b/iu', (string) $l['description']);
    }

    private static function key(array $l): string
    {
        if (! empty($l['code'])) {
            return 'c:'.mb_strtolower(trim($l['code']));
        }

        return 'd:'.mb_substr(mb_strtolower(preg_replace('/[^\p{L}\p{N}]+/u', ' ', $l['description']) ?? ''), 0, 180);
    }

    private static function remember(string $cid, string $vat, string $key, array $v): void
    {
        DB::table('invoice_line_maps')->updateOrInsert(
            ['company_id' => $cid, 'supplier_vat' => $vat, 'match_key' => $key],
            ['id' => DB::table('invoice_line_maps')->where('company_id', $cid)->where('supplier_vat', $vat)->where('match_key', $key)->value('id') ?? (string) Str::uuid(),
                'action' => $v['action'], 'ingredient_id' => $v['ingredient_id'] ?? null, 'mode' => $v['mode'] ?? null,
                'package_content' => $v['package_content'] ?? null, 'package_unit' => $v['package_unit'] ?? null, 'purchase_unit' => $v['purchase_unit'] ?? null,
                'updated_at' => Clock::now()],
        );
    }

    /** "MOZZ. FIORDILATTE   KG 1 - LOTTO 123" → "Mozz. Fiordilatte Kg 1" (solo un suggerimento: il nome lo decide il ristoratore). */
    private static function cleanName(string $d): string
    {
        $d = preg_replace('/\b(lotto|lot|scad|scadenza)\b.*$/iu', '', $d) ?? $d;
        $d = trim(preg_replace('/\s+/', ' ', $d) ?? $d, " -.;,");
        $d = mb_substr($d, 0, 80);

        return mb_convert_case(mb_strtolower($d), MB_CASE_TITLE);
    }

    private static function dimLabel(string $unit): string
    {
        return match (Units::dimensionOf($unit)) {
            'volume' => 'a volume (litri)',
            'count' => 'a pezzi',
            default => 'a peso (kg)',
        };
    }
}
