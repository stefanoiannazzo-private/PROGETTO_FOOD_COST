<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\Costing\Dec;
use App\Http\Controllers\Controller;
use App\Services\Audit;
use App\Services\Mailer;
use App\Services\Pdf\PurchaseOrderPdf;
use App\Services\Purchasing;
use App\Support\AppError;
use App\Support\Clock;
use App\Support\Validation\S;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * NUOVO (D57) — Ordini ai fornitori: prodotti ordinabili per fornitore, anagrafica dei fornitori,
 * invio (email dalla piattaforma o PDF da condividere), storico.
 * Le righe arrivano dal carrello del browser; il server le smista per fornitore e le fotografa nell'ordine.
 */
final class PurchaseOrderController extends Controller
{
    private const PERM = 'purchases.manage';

    /* ------------------------------------------------------------------ catalogo */

    public function catalog(Request $req): array
    {
        $ctx = $this->requireCompany($req, self::PERM);
        $q = $this->parseQuery($req, S::object(['months' => S::coerceInt(0, 36)->default(3)]));
        $cid = $ctx->companyId();
        $all = Purchasing::products($cid);
        $since = $q['months'] > 0 ? date('Y-m-d', strtotime(Clock::today().' -'.$q['months'].' months')) : null;
        $costs = $ctx->can('costs.read');
        $products = [];
        $counts = [];
        foreach ($all as $p) {
            $k = $p['supplier'] ? mb_strtolower($p['supplier']) : '';
            $counts[$k]['all'] = ($counts[$k]['all'] ?? 0) + 1;
            if ($since !== null && $p['lastPurchase'] < $since) {
                continue;
            }
            $counts[$k]['recent'] = ($counts[$k]['recent'] ?? 0) + 1;
            if (! $costs) {
                $p['packPrice'] = null;
                $p['unitPrice'] = null;
                $p['unitPriceUnit'] = null;
            }
            $products[] = $p;
        }
        usort($products, fn ($a, $b) => strcmp($b['lastPurchase'], $a['lastPurchase']) ?: strcasecmp($a['name'], $b['name']));
        $suppliers = [];
        foreach (Purchasing::suppliers($cid, $all) as $k => $s) {
            $suppliers[] = [...$s, 'products' => $counts[$k]['recent'] ?? 0, 'productsAll' => $counts[$k]['all'] ?? 0];
        }
        if (isset($counts[''])) {
            $suppliers[] = ['name' => null, 'vat' => null, 'agentName' => null, 'suggestedAgent' => null, 'email' => null, 'phone' => null, 'notes' => null,
                'products' => $counts['']['recent'] ?? 0, 'productsAll' => $counts['']['all']];
        }

        return ['since' => $since, 'showCosts' => $costs, 'suppliers' => $suppliers, 'products' => $products];
    }

    /* ------------------------------------------------------------------ anagrafica fornitori */

    public function suppliers(Request $req): array
    {
        $ctx = $this->requireCompany($req, self::PERM);
        $cid = $ctx->companyId();

        return ['data' => array_values(Purchasing::suppliers($cid, Purchasing::products($cid)))];
    }

    public function saveSupplier(Request $req): array
    {
        $ctx = $this->requireCompany($req, self::PERM);
        $b = $this->parseBody($req, S::object([
            'name' => S::reqText('Il fornitore', 255),
            'agentName' => S::optText(120),
            'email' => S::email()->nullable()->optional(),
            'phone' => S::optText(40),
            'notes' => S::optText(500),
        ]));
        $cid = $ctx->companyId();
        // il nome non si crea né si modifica qui: deve essere quello di prodotti, prezzi o fatture
        $name = Purchasing::knownSupplier($cid, $b['name']);
        if ($name === null) {
            throw AppError::notFound('Fornitore');
        }
        $vals = [
            'agent_name' => ($b['agentName'] ?? null) ?: null,
            'email' => ($b['email'] ?? null) ? mb_strtolower((string) $b['email']) : null,
            'phone' => ($b['phone'] ?? null) ?: null,
            'notes' => ($b['notes'] ?? null) ?: null,
            'updated_by' => $ctx->userId(),
            'updated_at' => Clock::now(),
        ];
        $id = DB::table('suppliers')->where('company_id', $cid)->where('name', $name)->value('id');
        if ($id) {
            DB::table('suppliers')->where('id', $id)->update($vals);
        } else {
            $id = (string) Str::uuid();
            DB::table('suppliers')->insert(['id' => $id, 'company_id' => $cid, 'name' => $name, ...$vals]);
        }
        Audit::log($cid, $ctx->userId(), 'supplier', $id, 'update', ['name' => $name]);

        return ['ok' => true, 'name' => $name];
    }

    /* ------------------------------------------------------------------ invio */

    public function send(Request $req): array
    {
        $ctx = $this->requireCompany($req, self::PERM);
        $b = $this->parseBody($req, S::object([
            'action' => S::enum(['email', 'pdf']),
            'deliveryDate' => S::isoDate()->nullable()->optional(),
            'notes' => S::optText(1000),
            'lines' => S::array(S::object([
                'ingredientId' => S::uuid(),
                'qty' => S::dec(['gt' => 0, 'max' => 100000, 'label' => 'La quantità']),
            ]))->min(1, 'Il carrello è vuoto.')->max(500),
            // facoltativo: solo questi fornitori (null = prodotti senza fornitore)
            'suppliers' => S::array(S::string()->nullable())->optional(),
        ]));
        $cid = $ctx->companyId();
        $qty = [];
        foreach ($b['lines'] as $l) {
            $qty[$l['ingredientId']] = Dec::of($qty[$l['ingredientId']] ?? '0')->plus($l['qty']);
        }
        $products = Purchasing::products($cid, array_keys($qty));
        if (count($products) < count($qty)) {
            throw AppError::badRequest('not_orderable', 'Alcuni prodotti non sono più ordinabili (archiviati o senza prezzo): aggiorna la pagina.');
        }
        $only = array_key_exists('suppliers', $b) && $b['suppliers'] !== null
            ? array_map(fn ($s) => $s === null || $s === '' ? '' : mb_strtolower(trim($s)), $b['suppliers']) : null;
        $groups = [];
        foreach ($products as $id => $p) {
            $k = $p['supplier'] ? mb_strtolower($p['supplier']) : '';
            if ($only !== null && ! in_array($k, $only, true)) {
                continue;
            }
            $groups[$k]['name'] = $p['supplier'];
            $groups[$k]['lines'][] = [
                'ingredientId' => $id,
                'name' => $p['name'],
                'qty' => $qty[$id]->toFixed(3),
                'packLabel' => $p['packLabel'],
                'packContent' => $p['packContent'],
                'packUnit' => $p['packUnit'],
                'supplierCode' => $p['supplierCode'],
                'packPrice' => $p['packPrice'],
                'total' => $p['packPrice'] !== null ? $qty[$id]->times($p['packPrice'])->toFixed(2) : null,
            ];
        }
        if (! $groups) {
            throw AppError::badRequest('nothing_to_order', 'Nessun prodotto da ordinare per i fornitori scelti.');
        }
        $cards = Purchasing::suppliers($cid, $products);
        $user = DB::table('users')->where('id', $ctx->userId())->first(['name', 'email']);
        $company = (string) DB::table('companies')->where('id', $cid)->value('name');
        $results = [];
        foreach ($groups as $k => $g) {
            $card = $k !== '' ? ($cards[$k] ?? null) : null;
            $email = $card['email'] ?? null;
            if ($b['action'] === 'email' && ! $email) {
                $results[] = ['supplier' => $g['name'], 'status' => 'no_email', 'orderId' => null, 'number' => null];

                continue;
            }
            usort($g['lines'], fn ($x, $y) => strcasecmp($x['name'], $y['name']));
            $order = $this->create($ctx, $g['name'], $b, $g['lines'], $b['action'] === 'email' ? $email : null);
            if ($b['action'] === 'pdf') {
                $results[] = ['supplier' => $g['name'], 'status' => 'shared', 'orderId' => $order->id, 'number' => $order->number];

                continue;
            }
            try {
                $how = Mailer::send($email, "Ordine n. {$order->number} – {$company}", $this->mailBody($order, $card, $company, $user),
                    [
                        'attachments' => [['name' => PurchaseOrderPdf::filename($order), 'data' => PurchaseOrderPdf::render($cid, $order), 'mime' => 'application/pdf']],
                        'reply_to' => $user?->email ? ['email' => $user->email, 'name' => $user->name.' – '.$company] : null,
                        'cc' => $user?->email,
                    ]);
                $results[] = ['supplier' => $g['name'], 'status' => 'sent', 'orderId' => $order->id, 'number' => $order->number, 'to' => $email, 'outbox' => $how === 'outbox'];
            } catch (\Throwable $e) {
                DB::table('purchase_orders')->where('id', $order->id)->update(['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 500)]);
                $results[] = ['supplier' => $g['name'], 'status' => 'failed', 'orderId' => $order->id, 'number' => $order->number, 'to' => $email];
            }
        }

        return ['data' => $results];
    }

    private function create($ctx, ?string $supplier, array $b, array $lines, ?string $to): object
    {
        $cid = $ctx->companyId();
        $total = Dec::zero();
        $priced = true;
        foreach ($lines as $l) {
            if ($l['total'] === null) {
                $priced = false;
            } else {
                $total = $total->plus($l['total']);
            }
        }
        $id = (string) Str::uuid();
        DB::transaction(function () use ($cid, $id, $supplier, $b, $lines, $to, $ctx, $priced, $total) {
            $n = (int) DB::table('purchase_orders')->where('company_id', $cid)->lockForUpdate()->max('number') + 1;
            DB::table('purchase_orders')->insert([
                'id' => $id, 'company_id' => $cid, 'number' => $n, 'supplier_name' => $supplier,
                'channel' => $to ? 'email' : 'pdf', 'status' => $to ? 'sent' : 'shared', 'sent_to' => $to,
                'delivery_date' => $b['deliveryDate'] ?? null, 'notes' => ($b['notes'] ?? null) ?: null,
                'lines' => json_encode($lines, JSON_UNESCAPED_UNICODE), 'total' => $priced ? $total->toFixed(2) : null,
                'created_by' => $ctx->userId(), 'created_at' => Clock::now(),
            ]);
        });
        Audit::log($cid, $ctx->userId(), 'purchase_order', $id, $to ? 'email' : 'pdf', ['supplier' => $supplier, 'lines' => count($lines)]);

        return DB::table('purchase_orders')->where('id', $id)->first();
    }

    private function mailBody(object $order, ?array $card, string $company, ?object $user): string
    {
        $who = ($card['agentName'] ?? null) ?: ($order->supplier_name ?: '');
        $rows = array_map(function ($l) {
            $code = ! empty($l['supplierCode']) ? ' (cod. '.$l['supplierCode'].')' : '';

            return '- '.Purchasing::num($l['qty']).' × '.$l['packLabel'].' – '.$l['name'].$code;
        }, json_decode((string) $order->lines, true) ?: []);
        $when = $order->delivery_date ? ', con consegna richiesta per il '.PurchaseOrderPdf::date((string) $order->delivery_date) : '';

        return implode("\n", array_filter([
            'Buongiorno'.($who !== '' ? ' '.$who : '').',',
            '',
            "{$company} vi invia l'ordine n. {$order->number}{$when}:",
            '',
            ...$rows,
            '',
            $order->notes ? "Note: {$order->notes}\n" : null,
            'In allegato trovate il PDF dell\'ordine.'.($user?->email ? ' Per conferme o domande rispondete pure a questa email: arriverà a '.$user->email.'.' : ''),
            '',
            'Grazie,',
            $user?->name ? $user->name.' – '.$company : $company,
        ], fn ($l) => $l !== null));
    }

    /* ------------------------------------------------------------------ storico */

    public function index(Request $req): array
    {
        $ctx = $this->requireCompany($req, self::PERM);
        $q = $this->parseQuery($req, S::object([
            'page' => S::coerceInt(1, 10000)->default(1),
            'supplier' => S::string()->max(255)->optional(),
        ]));
        $base = DB::table('purchase_orders as o')->leftJoin('users as u', 'u.id', '=', 'o.created_by')->where('o.company_id', $ctx->companyId())
            ->when(isset($q['supplier']) && $q['supplier'] !== '', fn ($w) => $w->where('o.supplier_name', $q['supplier']));
        $total = (clone $base)->count();
        $rows = $base->orderByDesc('o.created_at')->orderByDesc('o.number')->offset(($q['page'] - 1) * 30)->limit(30)
            ->get(['o.*', 'u.name as by_name']);
        $costs = $ctx->can('costs.read');

        return ['data' => $rows->map(fn ($o) => $this->present($o, $costs, false))->all(), 'meta' => ['total' => $total, 'page' => $q['page'], 'pageSize' => 30]];
    }

    public function show(Request $req, string $id): array
    {
        $ctx = $this->requireCompany($req, self::PERM);
        $o = DB::table('purchase_orders as o')->leftJoin('users as u', 'u.id', '=', 'o.created_by')
            ->where('o.company_id', $ctx->companyId())->where('o.id', $this->uuid($id))->first(['o.*', 'u.name as by_name']);
        if (! $o) {
            throw AppError::notFound('Ordine');
        }

        return $this->present($o, $ctx->can('costs.read'), true);
    }

    public function pdf(Request $req, string $id)
    {
        $ctx = $this->requireCompany($req, self::PERM);
        $o = DB::table('purchase_orders')->where('company_id', $ctx->companyId())->where('id', $this->uuid($id))->first();
        if (! $o) {
            throw AppError::notFound('Ordine');
        }

        return response(PurchaseOrderPdf::render($ctx->companyId(), $o), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => ($req->query('download') ? 'attachment' : 'inline').'; filename="'.PurchaseOrderPdf::filename($o).'"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private function present(object $o, bool $costs, bool $withLines): array
    {
        $lines = json_decode((string) $o->lines, true) ?: [];
        if (! $costs) {
            $lines = array_map(fn ($l) => [...$l, 'packPrice' => null, 'total' => null], $lines);
        }

        return [
            'id' => $o->id, 'number' => (int) $o->number, 'supplier' => $o->supplier_name, 'channel' => $o->channel, 'status' => $o->status,
            'sentTo' => $o->sent_to, 'error' => $o->error, 'deliveryDate' => $o->delivery_date, 'notes' => $o->notes,
            'total' => $costs ? $o->total : null, 'lineCount' => count($lines), 'createdAt' => Clock::iso((string) $o->created_at),
            'createdBy' => $o->by_name ?? null, 'lines' => $withLines ? $lines : null,
        ];
    }
}
