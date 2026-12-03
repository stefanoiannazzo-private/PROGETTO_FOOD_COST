<?php

namespace Tests\Feature;

use App\Services\OAuth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** NUOVO (D41, fase 2) — strumenti che modificano i dati: anteprima senza conferma, salvataggio con conferma=true. */
class McpWriteTest extends TestCase
{
    private string $company;

    private string $token;

    private string $opToken;

    private string $farina;

    private string $pomodoro;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->createCompany('Trattoria Chat');
        $admin = $this->createUser('a@chat.test', 'Anna');
        $op = $this->createUser('o@chat.test', 'Olga');
        $this->addMember($this->company, $admin, 'admin');
        $this->addMember($this->company, $op, 'operator');
        DB::table('oauth_clients')->insert(['id' => (string) Str::uuid(), 'client_id' => 'c1', 'name' => 'Claude', 'redirect_uris' => '["https://claude.ai/cb"]', 'auth_method' => 'none', 'created_at' => now()]);
        $this->token = OAuth::issueTokens('c1', $admin, $this->company, null)['access_token'];
        $this->opToken = OAuth::issueTokens('c1', $op, $this->company, null)['access_token'];
        $a = $this->loginAs('a@chat.test');
        $this->farina = $this->ok($a->post('/api/ingredients', ['code' => 'FAR', 'name' => 'Farina 00', 'supplier' => 'Molino', 'category' => 'Farine', 'packageContent' => '1', 'packageUnit' => 'kg', 'usageUnit' => 'g', 'initialPrice' => ['packagePrice' => '1', 'validFrom' => '2026-01-01']]))['id'];
        $this->pomodoro = $this->ok($a->post('/api/ingredients', ['code' => 'POM', 'name' => 'Pomodoro pelato', 'supplier' => 'Marr', 'category' => 'Conserve', 'purchaseUnit' => 'confezione', 'packageContent' => '2.5', 'packageUnit' => 'kg', 'usageUnit' => 'g', 'initialPrice' => ['packagePrice' => '5', 'validFrom' => '2026-01-01']]))['id'];
    }

    private function tool(string $name, array $args, ?string $token = null): array
    {
        $r = $this->call('POST', '/mcp', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer '.($token ?? $this->token)],
            json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $name, 'arguments' => $args]]));
        $this->assertSame(200, $r->getStatusCode(), (string) $r->getContent());
        $j = $r->json();
        $this->assertArrayHasKey('result', $j, (string) $r->getContent());

        return $j['result'];
    }

    public function test_prezzo_anteprima_poi_conferma(): void
    {
        $p = $this->tool('registra_prezzo', ['prodotto_id' => $this->pomodoro, 'prezzo' => 6, 'data' => '2026-11-01']);
        $this->assertFalse($p['isError']);
        $this->assertTrue($p['structuredContent']['anteprima']);
        $this->assertEquals(2.4, $p['structuredContent']['prezzo']['unitario']);
        $this->assertEquals(20.0, $p['structuredContent']['variazione_percento']);
        $this->assertStringContainsString('ANTEPRIMA', $p['content'][0]['text']);
        $this->assertSame(1, DB::table('ingredient_prices')->where('ingredient_id', $this->pomodoro)->count(), 'senza conferma non si salva');
        $ok = $this->tool('registra_prezzo', ['prodotto_id' => $this->pomodoro, 'prezzo' => 6, 'data' => '2026-11-01', 'conferma' => true]);
        $this->assertTrue($ok['structuredContent']['salvato']);
        $this->assertSame('6.000000', DB::table('ingredient_prices')->where('ingredient_id', $this->pomodoro)->where('valid_from', '2026-11-01')->value('package_price'));
        $dup = $this->tool('registra_prezzo', ['prodotto_id' => $this->pomodoro, 'prezzo' => 7, 'data' => '2026-11-01', 'conferma' => true]);
        $this->assertTrue($dup['isError']);
        $this->assertStringContainsString('Esiste già un prezzo', $dup['content'][0]['text']);
        // chi non può gestire i prodotti non ha nemmeno lo strumento
        $r = $this->call('POST', '/mcp', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer '.$this->opToken], '{"jsonrpc":"2.0","id":1,"method":"tools/list"}');
        $this->assertNotContains('registra_prezzo', array_column($r->json('result.tools'), 'name'));
    }

    public function test_crea_prodotto_e_preferito(): void
    {
        $pre = $this->tool('crea_prodotto', ['nome' => 'Mozzarella fior di latte', 'categoria' => 'Latticini', 'fornitore' => 'Caseificio', 'come_si_paga' => 'confezione', 'contenuto_confezione' => 8, 'unita_confezione' => 'pz', 'peso_pezzo_g' => 125, 'prezzo' => 10]);
        $this->assertTrue($pre['structuredContent']['anteprima']);
        $this->assertEquals(1.25, $pre['structuredContent']['prodotto']['prezzo_unitario'], '10 € / 8 pezzi');
        $ok = $this->tool('crea_prodotto', ['nome' => 'Mozzarella fior di latte', 'categoria' => 'Latticini', 'fornitore' => 'Caseificio', 'come_si_paga' => 'confezione', 'contenuto_confezione' => 8, 'unita_confezione' => 'pz', 'peso_pezzo_g' => 125, 'prezzo' => 10, 'conferma' => true]);
        $id = $ok['structuredContent']['id'];
        $row = DB::table('ingredients')->where('id', $id)->first();
        $this->assertSame('0.125000', $row->unit_weight_kg);
        $this->assertSame('g', $row->usage_unit);
        $this->tool('segna_preferito', ['prodotto_id' => $id, 'preferito' => true]);
        $this->assertSame(1, (int) DB::table('ingredients')->where('id', $id)->value('favorite'));
        $err = $this->tool('crea_prodotto', ['nome' => 'Pane', 'categoria' => 'Forno', 'fornitore' => 'X', 'come_si_paga' => 'pezzo']);
        $this->assertTrue($err['isError']);
    }

    public function test_crea_e_modifica_ricetta(): void
    {
        $args = ['titolo' => 'Pizza rossa', 'categoria' => 'Pizze', 'porzioni' => 4, 'componenti' => [
            ['prodotto_id' => $this->farina, 'quantita' => 1, 'unita' => 'kg'], ['prodotto_id' => $this->pomodoro, 'quantita' => 500, 'unita' => 'g'],
        ], 'prezzo_menu' => 8.8, 'iva_percento' => 10];
        $pre = $this->tool('crea_ricetta', $args);
        $this->assertEquals(2.0, $pre['structuredContent']['costo']['totale'], '1 € farina + 0,5 kg × 2 €/kg');
        $this->assertEquals(0.5, $pre['structuredContent']['costo']['porzione']);
        $this->assertEquals(6.3, $pre['structuredContent']['prezzo_menu']['food_cost_percento'], '0,50 / 8,00');
        $this->assertSame(0, DB::table('recipes')->count());
        $ok = $this->tool('crea_ricetta', [...$args, 'conferma' => true]);
        $rid = $ok['structuredContent']['id'];
        $this->assertSame('draft', DB::table('recipes')->where('id', $rid)->value('status'));
        $this->assertStringContainsString('/ricette/'.$rid, $ok['content'][0]['text']);

        $m = $this->tool('modifica_ricetta', ['ricetta_id' => $rid, 'cambia' => [['prodotto_id' => $this->pomodoro, 'quantita' => 1, 'unita' => 'kg']], 'porzioni' => 5]);
        $this->assertEquals(2.0, $m['structuredContent']['costo_prima']['totale']);
        $this->assertEquals(3.0, $m['structuredContent']['costo_dopo']['totale']);
        $this->assertEquals(0.6, $m['structuredContent']['costo_dopo']['porzione']);
        $this->tool('modifica_ricetta', ['ricetta_id' => $rid, 'cambia' => [['prodotto_id' => $this->pomodoro, 'quantita' => 1, 'unita' => 'kg']], 'porzioni' => 5, 'conferma' => true]);
        $c = $this->tool('costo_ricetta', ['ricetta_id' => $rid]);
        $this->assertEquals(3.0, $c['structuredContent']['costo']['totale']);
        $this->assertSame(2, (int) DB::table('recipe_revisions')->where('recipe_id', $rid)->count());
        $t = $this->tool('modifica_ricetta', ['ricetta_id' => $rid, 'togli' => [$this->farina], 'conferma' => true]);
        $this->assertTrue($t['structuredContent']['salvato']);
        $this->assertEquals(2.0, $this->tool('costo_ricetta', ['ricetta_id' => $rid])['structuredContent']['costo']['totale']);
        $bad = $this->tool('modifica_ricetta', ['ricetta_id' => $rid, 'togli' => [$this->farina]]);
        $this->assertTrue($bad['isError']);

        $pm = $this->tool('imposta_prezzo_menu', ['ricetta_id' => $rid, 'prezzo_con_iva' => 11, 'conferma' => true]);
        $this->assertEquals(4.0, $pm['structuredContent']['dopo']['food_cost_percento'], '0,40 / 10,00');
        $this->assertTrue($this->tool('imposta_prezzo_menu', ['ricetta_id' => $rid, 'prezzo_con_iva' => 11], $this->opToken)['isError']);
    }

    public function test_fattura_xml(): void
    {
        $xml = (string) file_get_contents(base_path('tests/fixtures/invoices/IT01234567890_00001.xml'));
        $up = $this->tool('carica_fattura', ['contenuto_xml' => $xml, 'nome_file' => 'IT01234567890_00001.xml']);
        $this->assertFalse($up['isError'], $up['content'][0]['text']);
        $f = $up['structuredContent']['caricate'][0];
        $this->assertGreaterThan(0, $f['conteggio']['nuovo']);
        $this->assertGreaterThan(0, $f['da_completare'], 'i nuovi prodotti chiedono la categoria');
        $sum = $this->tool('conferma_fattura', ['fattura_id' => $f['id'], 'conferma' => true]);
        $this->assertTrue($sum['structuredContent']['anteprima'], 'con dati mancanti non registra nemmeno con conferma');
        // le spese di trasporto non sono un prodotto: la persona dice di ignorarle
        $righe = array_map(fn ($l) => str_contains($l['descrizione'], 'TRASPORTO') ? ['n' => $l['n'], 'azione' => 'ignora'] : ['n' => $l['n'], 'azione' => 'nuovo', 'categoria' => 'Varie'], array_filter($f['righe'], fn ($l) => $l['azione'] === 'nuovo'));
        $pre = $this->tool('conferma_fattura', ['fattura_id' => $f['id'], 'righe' => array_values($righe)]);
        $this->assertSame(0, $pre['structuredContent']['fattura']['da_completare'], json_encode($pre['structuredContent']['fattura']['righe']));
        $before = DB::table('ingredients')->where('company_id', $this->company)->count();
        $ok = $this->tool('conferma_fattura', ['fattura_id' => $f['id'], 'righe' => array_values($righe), 'conferma' => true]);
        $this->assertTrue($ok['structuredContent']['salvato'], $ok['content'][0]['text']);
        $this->assertGreaterThan($before, DB::table('ingredients')->where('company_id', $this->company)->count());
        $this->assertSame('applied', DB::table('supplier_invoices')->where('id', $f['id'])->value('status'));
        $again = $this->tool('carica_fattura', ['file_base64' => base64_encode($xml), 'nome_file' => 'IT01234567890_00001.xml']);
        $this->assertStringContainsString('già stata importata', $again['content'][0]['text']);
    }
}
