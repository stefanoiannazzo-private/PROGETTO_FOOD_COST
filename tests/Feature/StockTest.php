<?php

namespace Tests\Feature;

use App\Services\Stock;
use App\Support\Clock;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\ApiClient;
use Tests\TestCase;

/** NUOVO (D49) — Magazzino: primo inventario, carichi da fattura, scarichi da comande e vendite, sprechi, differenze. */
class StockTest extends TestCase
{
    private ApiClient $a;

    private string $c;

    private string $moz;

    private string $far;

    private string $pizza;

    protected function setUp(): void
    {
        parent::setUp();
        $this->c = $this->createCompany('Pizzeria Magazzino');
        $this->addMember($this->c, $this->createUser('a@stk.test', 'A'), 'admin');
        $this->a = $this->loginAs('a@stk.test');
        // mozzarella 8 €/kg; farina 1 €/kg (sacco da 25 kg)
        $this->moz = $this->ok($this->a->post('/api/ingredients', ['code' => 'MOZ', 'name' => 'Mozzarella', 'category' => 'Latticini', 'packageContent' => '1', 'packageUnit' => 'kg', 'usageUnit' => 'g',
            'initialPrice' => ['packagePrice' => '8', 'validFrom' => '2026-01-01']]))['id'];
        $this->far = $this->ok($this->a->post('/api/ingredients', ['code' => 'FAR', 'name' => 'Farina', 'category' => 'Farine', 'packageContent' => '25', 'packageUnit' => 'kg', 'usageUnit' => 'g',
            'initialPrice' => ['packagePrice' => '25', 'validFrom' => '2026-01-01']]))['id'];
        // 10 pizze: 1 kg mozzarella, 2 kg farina → per pizza 100 g + 200 g
        $this->pizza = $this->ok($this->a->post('/api/recipes', ['code' => 'MARG', 'title' => 'Margherita', 'status' => 'active', 'revision' => [
            'portions' => '10', 'components' => [
                ['kind' => 'ingredient', 'ingredientId' => $this->moz, 'quantity' => '1', 'unit' => 'kg'],
                ['kind' => 'ingredient', 'ingredientId' => $this->far, 'quantity' => '2', 'unit' => 'kg'],
            ],
        ]]))['id'];
    }

    private function level(string $id): string
    {
        return collect($this->ok($this->a->get('/api/stock/summary?pageSize=100'))['data'])->firstWhere('id', $id)['qty'];
    }

    private function startWith(array $counts): void
    {
        $id = $this->ok($this->a->post('/api/stock/counts', []))['id'];
        foreach ($counts as $ing => $qty) {
            $this->ok($this->a->put("/api/stock/counts/{$id}/lines", ['ingredientId' => $ing, 'counted' => $qty]));
        }
        $this->ok($this->a->post("/api/stock/counts/{$id}/close", []));
        $list = $this->ok($this->a->get('/api/stock/counts'))['data'];
        $this->assertSame(count($counts), collect($list)->firstWhere('id', $id)['lines']);
        $this->assertTrue(collect($list)->firstWhere('id', $id)['initial']);
    }

    public function test_primo_inventario_vendite_sprechi_e_differenze(): void
    {
        // prima del primo inventario non si registra nulla
        $this->assertNull($this->ok($this->a->get('/api/stock/summary'))['started']);
        $this->assertSame(409, $this->a->post('/api/stock/movements', ['ingredientId' => $this->moz, 'kind' => 'waste', 'qty' => '1', 'unit' => 'kg'])->status);

        $this->startWith([$this->moz => '5', $this->far => '50']);
        $s = $this->ok($this->a->get('/api/stock/summary'));
        $this->assertNotNull($s['started']);
        $this->assertSame('5', $this->level($this->moz));
        $this->assertSame('90.00', $s['meta']['value']); // 5 × 8 + 50 × 1

        // vendite registrate a mano: 12 margherite = 1,2 kg mozzarella e 2,4 kg farina
        $this->ok($this->a->post('/api/stock/sales', ['soldOn' => Clock::today(), 'lines' => [['type' => 'recipe', 'id' => $this->pizza, 'qty' => '12']]]));
        $this->assertSame('3.8', $this->level($this->moz));
        $this->assertSame('47.6', $this->level($this->far));

        // spreco e carico a mano (in un'altra unità)
        $this->ok($this->a->post('/api/stock/movements', ['ingredientId' => $this->moz, 'kind' => 'waste', 'qty' => '300', 'unit' => 'g', 'note' => 'scaduta']));
        $this->ok($this->a->post('/api/stock/movements', ['ingredientId' => $this->moz, 'kind' => 'manual_in', 'qty' => '2', 'unit' => 'kg']));
        $this->assertSame('5.5', $this->level($this->moz));

        // scorta minima
        $this->ok($this->a->put("/api/stock/min/{$this->moz}", ['minStock' => '6']));
        $low = $this->ok($this->a->get('/api/stock/summary?filter=low'));
        $this->assertSame([$this->moz], array_column($low['data'], 'id'));

        // inventario: contati 5 kg → ammanco di 0,5 kg (4 €)
        $id = $this->ok($this->a->post('/api/stock/counts', []))['id'];
        $show = $this->ok($this->a->get("/api/stock/counts/{$id}"));
        $this->assertFalse($show['initial']);
        $this->assertSame('5.5', collect($show['products'])->firstWhere('id', $this->moz)['theoretical']);
        $this->ok($this->a->put("/api/stock/counts/{$id}/lines", ['ingredientId' => $this->moz, 'counted' => '5']));
        $r = $this->ok($this->a->post("/api/stock/counts/{$id}/close", []));
        $this->assertSame('-4.00', $r['diffValue']);
        $this->assertSame('5', $this->level($this->moz));
        $this->assertSame('47.6', $this->level($this->far)); // non contata: non cambia

        $d = collect($this->ok($this->a->get('/api/stock/differences'))['data'])->keyBy('id');
        $this->assertSame('-0.5', $d[$this->moz]['inventory']);
        $this->assertSame('-0.3', $d[$this->moz]['waste']);
        $this->assertSame('-6.40', $d[$this->moz]['value']);

        // i movimenti automatici non si cancellano a mano
        $sale = DB::table('stock_movements')->where('kind', 'manual_sale')->value('id');
        $this->assertSame(422, $this->a->del("/api/stock/movements/{$sale}")->status);
    }

    public function test_comande_inviate_e_annullate(): void
    {
        $this->startWith([$this->moz => '5']);
        $sid = (string) Str::uuid();
        DB::table('table_sessions')->insert(['id' => $sid, 'company_id' => $this->c, 'label' => '7', 'opened_at' => Clock::now()]);
        $item = fn (string $status, ?string $sent) => tap((string) Str::uuid(), fn ($id) => DB::table('order_items')->insert([
            'id' => $id, 'company_id' => $this->c, 'session_id' => $sid, 'batch_id' => (string) Str::uuid(), 'recipe_id' => $this->pizza, 'name' => 'Margherita',
            'qty' => 3, 'unit_price' => 8, 'vat_percent' => 10, 'status' => $status, 'created_at' => Clock::now(), 'sent_at' => $sent]));
        $held = $item('held', null);
        $sent = $item('sent', Clock::now());
        Stock::syncOrders($this->c);
        Stock::syncOrders($this->c); // idempotente
        $this->assertSame('4.7', $this->level($this->moz)); // solo la comanda inviata: 3 × 100 g
        // annullata dopo l'invio: torna in magazzino
        DB::table('order_items')->where('id', $sent)->update(['status' => 'cancelled', 'cancelled_at' => Clock::now()]);
        Stock::syncOrders($this->c);
        $this->assertSame('5', $this->level($this->moz));
        $this->assertNotNull($held);
    }

    public function test_carico_da_fattura_e_vendite_da_csv(): void
    {
        $this->startWith([$this->moz => '1']);
        // fattura XML importata in automatico: la mozzarella del fornitore entra in magazzino
        $xml = (string) file_get_contents(base_path('tests/fixtures/invoices/IT01234567890_00001.xml'));
        $xml = str_replace('<Data>2026-11-10</Data>', '<Data>'.Clock::today().'</Data>', $xml);
        $tmp = tempnam(sys_get_temp_dir(), 'f');
        file_put_contents($tmp, $xml);
        $this->ok($this->a->request('POST', '/api/supplier-invoices', null, true, null, ['files' => [new UploadedFile($tmp, 'f.xml', 'application/octet-stream', null, true)]], ['mode' => 'auto']));
        $loads = DB::table('stock_movements')->where('company_id', $this->c)->where('kind', 'invoice')->count();
        $this->assertGreaterThan(0, $loads);

        // CSV della cassa: anteprima, poi conferma
        $csv = "data;piatto o prodotto;quantita\n".date('d/m/Y').";Margherita;5\n".date('d/m/Y').";Pizza inventata;2\n";
        $f = tempnam(sys_get_temp_dir(), 'v');
        file_put_contents($f, $csv);
        $up = fn (array $extra) => $this->ok($this->a->request('POST', '/api/stock/sales/import', null, true, null, ['file' => new UploadedFile($f, 'v.csv', 'text/csv', null, true)], $extra));
        $p = $up([]);
        $this->assertTrue($p['preview']);
        $this->assertSame(1, $p['okCount']);
        $this->assertSame(1, $p['errorCount']);
        $this->assertSame(0, DB::table('stock_sales')->count());
        $r = $up(['confirm' => '1']);
        $this->assertSame(1, $r['sales']);
        $this->assertSame(2, $r['movements']);
        $this->assertSame(2, DB::table('stock_movements')->where('kind', 'manual_sale')->count());
    }
}
