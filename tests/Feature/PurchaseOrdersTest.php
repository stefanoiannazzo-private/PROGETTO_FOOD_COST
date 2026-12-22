<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\ApiClient;
use Tests\TestCase;

/** NUOVO (D57) — Ordini ai fornitori: catalogo per fornitore, anagrafica, invio email e PDF, storico, permessi. */
class PurchaseOrdersTest extends TestCase
{
    private ApiClient $a;

    private string $c;

    private string $moz;

    private string $pass;

    private string $far;

    private string $old;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(new \DateTimeImmutable('2026-12-22 10:00:00'));
        $this->c = $this->createCompany('Trattoria Ordini');
        $this->addMember($this->c, $this->createUser('chef@ord.test', 'Chef Mario'), 'admin');
        $this->a = $this->loginAs('chef@ord.test');
        $add = fn (array $v) => $this->ok($this->a->post('/api/ingredients', [...$v, 'usageUnit' => 'g']))['id'];
        $this->moz = $add(['code' => 'MOZ', 'name' => 'Mozzarella fiordilatte', 'supplier' => 'MAAR', 'purchaseUnit' => 'cartone', 'packageContent' => '6', 'packageUnit' => 'kg',
            'initialPrice' => ['packagePrice' => '56.40', 'validFrom' => '2026-12-02']]);
        $this->pass = $this->ok($this->a->post('/api/ingredients', ['code' => 'PAS', 'name' => 'Passata di pomodoro', 'supplier' => 'MAAR', 'purchaseUnit' => 'confezione', 'packageContent' => '12', 'packageUnit' => 'pz', 'usageUnit' => 'pz',
            'initialPrice' => ['packagePrice' => '13.20', 'validFrom' => '2026-11-28']]))['id'];
        $this->far = $add(['code' => 'FAR', 'name' => 'Farina 00', 'supplier' => 'DAC', 'purchaseUnit' => 'sacco', 'packageContent' => '25', 'packageUnit' => 'kg',
            'initialPrice' => ['packagePrice' => '20', 'validFrom' => '2026-12-10']]);
        // acquistato più di 3 mesi fa
        $this->old = $add(['code' => 'ZAF', 'name' => 'Zafferano', 'supplier' => 'DAC', 'packageContent' => '1', 'packageUnit' => 'g',
            'initialPrice' => ['packagePrice' => '3', 'validFrom' => '2026-06-01']]);
        // mai acquistato: non ordinabile
        $add(['code' => 'NEW', 'name' => 'Prodotto senza prezzo', 'supplier' => 'MAAR', 'packageContent' => '1', 'packageUnit' => 'kg']);
    }

    public function test_catalogo_per_fornitore_con_confezioni_e_ultimi_tre_mesi(): void
    {
        $cat = $this->ok($this->a->get('/api/purchase-orders/catalog'));
        $this->assertSame('2026-09-22', $cat['since']);
        $names = array_column($cat['products'], 'name');
        $this->assertSame(['Farina 00', 'Mozzarella fiordilatte', 'Passata di pomodoro'], $names); // ultimo acquisto più recente prima
        $moz = collect($cat['products'])->firstWhere('id', $this->moz);
        $this->assertSame('cartone 6 kg', $moz['packLabel']);
        $this->assertSame('56.40', $moz['packPrice']);
        $this->assertSame(['9.40', 'kg'], [$moz['unitPrice'], $moz['unitPriceUnit']]);
        $this->assertSame('confezione 12 pz', collect($cat['products'])->firstWhere('id', $this->pass)['packLabel']);
        $maar = collect($cat['suppliers'])->firstWhere('name', 'MAAR');
        $this->assertSame(2, $maar['products']);
        $dac = collect($cat['suppliers'])->firstWhere('name', 'DAC');
        $this->assertSame([1, 2], [$dac['products'], $dac['productsAll']]);
        // tutti
        $allp = $this->ok($this->a->get('/api/purchase-orders/catalog?months=0'))['products'];
        $this->assertCount(4, $allp);
        $zaf = collect($allp)->firstWhere('id', $this->old);
        $this->assertSame(['3000.00', 'kg'], [$zaf['unitPrice'], $zaf['unitPriceUnit']]); // 3 € al grammo
    }

    public function test_anagrafica_fornitore_nome_non_modificabile(): void
    {
        $this->ok($this->a->put('/api/suppliers', ['name' => 'maar', 'agentName' => 'Marco Rossi', 'email' => 'Rossi@Maar.it', 'phone' => '333 1234567']));
        $s = collect($this->ok($this->a->get('/api/suppliers'))['data'])->firstWhere('name', 'MAAR');
        $this->assertSame(['Marco Rossi', 'rossi@maar.it', '333 1234567'], [$s['agentName'], $s['email'], $s['phone']]);
        // un nome che non viene da prodotti o fatture non si crea
        $this->assertSame(404, $this->a->put('/api/suppliers', ['name' => 'Fornitore inventato', 'email' => 'x@y.it'])->status);
        $this->assertSame(422, $this->a->put('/api/suppliers', ['name' => 'MAAR', 'email' => 'non-una-email'])->status);
    }

    public function test_invio_email_smistato_per_fornitore_e_pdf(): void
    {
        $this->ok($this->a->put('/api/suppliers', ['name' => 'MAAR', 'agentName' => 'Marco Rossi', 'email' => 'rossi@maar.it']));
        $lines = [['ingredientId' => $this->moz, 'qty' => '2'], ['ingredientId' => $this->pass, 'qty' => '1'], ['ingredientId' => $this->far, 'qty' => '3']];
        $r = $this->ok($this->a->post('/api/purchase-orders/send', ['action' => 'email', 'deliveryDate' => '2026-12-23', 'notes' => 'Entro le 10', 'lines' => $lines]))['data'];
        $maar = collect($r)->firstWhere('supplier', 'MAAR');
        $this->assertSame(['sent', 'rossi@maar.it', 1], [$maar['status'], $maar['to'], $maar['number']]);
        // DAC non ha l'email: nessun ordine creato
        $this->assertSame('no_email', collect($r)->firstWhere('supplier', 'DAC')['status']);
        $this->assertSame(1, DB::table('purchase_orders')->where('company_id', $this->c)->count());
        $log = DB::table('mail_log')->where('to_email', 'rossi@maar.it')->first();
        $this->assertSame('Ordine n. 1 – Trattoria Ordini', $log->subject);
        // email con risposta all'utente e copia
        $eml = collect(glob(storage_path('app/outbox/*rossi@maar.it.eml')))->sort()->last();
        $text = file_get_contents($eml);
        $this->assertStringContainsString('Reply-To: chef@ord.test', $text);
        $this->assertStringContainsString('Cc: chef@ord.test', $text);
        $this->assertStringContainsString('- 2 × cartone 6 kg – Mozzarella fiordilatte', $text);
        $this->assertStringContainsString('consegna richiesta per il 23/12/2026', $text);

        // il resto (DAC) con il PDF, solo per quel fornitore
        $p = $this->ok($this->a->post('/api/purchase-orders/send', ['action' => 'pdf', 'lines' => $lines, 'suppliers' => ['DAC']]))['data'];
        $this->assertCount(1, $p);
        $this->assertSame(['DAC', 'shared', 2], [$p[0]['supplier'], $p[0]['status'], $p[0]['number']]);
        $pdf = $this->a->get("/api/purchase-orders/{$p[0]['orderId']}/pdf");
        $this->assertSame(200, $pdf->status);
        $this->assertStringStartsWith('%PDF', (string) $pdf->raw->getContent());

        // storico
        $list = $this->ok($this->a->get('/api/purchase-orders'));
        $this->assertSame(2, $list['meta']['total']);
        $this->assertSame([2, 1], array_column($list['data'], 'number'));
        $one = $this->ok($this->a->get("/api/purchase-orders/{$maar['orderId']}"));
        $this->assertSame('126.00', $one['total']); // 2 × 56,40 + 13,20
        $this->assertSame(['Mozzarella fiordilatte', 'Passata di pomodoro'], array_column($one['lines'], 'name'));
        $this->assertSame('2026-12-23', $one['deliveryDate']);
    }

    public function test_permessi_e_prezzi_nascosti(): void
    {
        $this->addMember($this->c, $this->createUser('cuoco@ord.test', 'Cuoco'), 'kitchen');
        $k = $this->loginAs('cuoco@ord.test');
        $this->assertSame(403, $k->get('/api/purchase-orders/catalog')->status);
        DB::table('memberships')->where('company_id', $this->c)->where('role', 'kitchen')->update(['extra_permissions' => json_encode(['purchases.manage'])]);
        $k = $this->loginAs('cuoco@ord.test');
        $cat = $this->ok($k->get('/api/purchase-orders/catalog'));
        $this->assertFalse($cat['showCosts']);
        $this->assertNull($cat['products'][0]['packPrice']);
        // altra azienda: l'ordine non si vede
        $id = $this->ok($this->a->post('/api/purchase-orders/send', ['action' => 'pdf', 'lines' => [['ingredientId' => $this->moz, 'qty' => '1']]]))['data'][0]['orderId'];
        $other = $this->createCompany('Altra');
        $this->addMember($other, $this->createUser('x@ord.test', 'X'), 'admin');
        $x = $this->loginAs('x@ord.test');
        $this->assertSame(404, $x->get("/api/purchase-orders/{$id}")->status);
        $bad = $x->post('/api/purchase-orders/send', ['action' => 'pdf', 'lines' => [['ingredientId' => $this->moz, 'qty' => '1']]]);
        $this->assertSame(422, $bad->status, json_encode($bad->body));
    }
}
