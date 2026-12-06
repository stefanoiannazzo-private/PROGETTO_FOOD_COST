<?php

namespace Tests\Feature;

use App\Services\Duplicates;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\ApiClient;
use Tests\ApiResponse;
use Tests\TestCase;

/** NUOVO (D48) — importazione automatica: tutto registrato subito, i dubbi diventano «Da completare». */
class AutoInvoiceImportTest extends TestCase
{
    private ApiClient $a;

    private string $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->createCompany('Trattoria Auto');
        $this->addMember($this->company, $this->createUser('admin@auto.test', 'Admin'), 'admin');
        $this->a = $this->loginAs('admin@auto.test');
    }

    private static function xml(string $number, array $replace = []): string
    {
        $x = (string) file_get_contents(base_path('tests/fixtures/invoices/IT01234567890_00001.xml'));

        return str_replace(['<Numero>FT/1234</Numero>', ...array_keys($replace)], ["<Numero>{$number}</Numero>", ...array_values($replace)], $x);
    }

    private function upload(string $xml, string $name = 'f.xml'): ApiResponse
    {
        $tmp = tempnam(sys_get_temp_dir(), 'fat');
        file_put_contents($tmp, $xml);

        return $this->a->request('POST', '/api/supplier-invoices', null, true, null, ['files' => [new UploadedFile($tmp, $name, 'application/octet-stream', null, true)]], ['mode' => 'auto']);
    }

    private function product(string $like): object
    {
        return DB::table('ingredients')->where('company_id', $this->company)->where('name', 'like', $like)->orderBy('created_at')->first();
    }

    public function test_registra_tutto_e_segnala_i_dubbi(): void
    {
        // un articolo sconosciuto venduto a pezzi senza peso: categoria e peso mancanti, ma viene registrato lo stesso
        $r = $this->ok($this->upload(self::xml('A-1', ['PASSATA DI POMODORO 700G' => 'ZZQX ARTICOLO MISTERIOSO'])));
        $auto = $r['auto'];
        $this->assertSame(1, $auto['invoices']);
        $this->assertSame([], $auto['errors']);
        $this->assertGreaterThanOrEqual(4, $auto['products']);
        $this->assertSame('applied', DB::table('supplier_invoices')->where('company_id', $this->company)->value('status'));
        $this->assertFalse(DB::table('ingredients')->where('company_id', $this->company)->where('name', 'like', '%TRASPORTO%')->exists()); // spese: ignorate

        $myst = $this->product('%MISTERIOSO%');
        $this->assertSame('Da classificare', $myst->category);
        $codes = array_column(json_decode($myst->review_notes, true), 'code');
        $this->assertEqualsCanonicalizing(['category', 'weight'], $codes);
        $this->assertContains($myst->id, $auto['flaggedIds']);
        $this->assertTrue(DB::table('ingredient_prices')->where('ingredient_id', $myst->id)->exists());

        // filtro «Da completare» negli ingredienti
        $list = $this->ok($this->a->get('/api/ingredients?review=1'));
        $this->assertSame($auto['flagged'], $list['meta']['toReview']);
        $this->assertContains($myst->id, array_column($list['data'], 'id'));
        $this->assertNotNull(array_values(array_filter($list['data'], fn ($x) => $x['id'] === $myst->id))[0]['review']);

        // completi / manca qualcosa: si dividono tutto l'elenco
        $all = $this->ok($this->a->get('/api/ingredients?pageSize=100'))['meta']['total'];
        $ok = $this->ok($this->a->get('/api/ingredients?state=ok&pageSize=100'));
        $inc = $this->ok($this->a->get('/api/ingredients?state=incomplete&pageSize=100'));
        $this->assertSame($all, $ok['meta']['total'] + $inc['meta']['total']);
        $this->assertContains($myst->id, array_column($inc['data'], 'id'));
        $this->assertNotContains($myst->id, array_column($ok['data'], 'id'));

        // categoria assegnata a blocchi: resta solo il peso
        $this->ok($this->a->post('/api/ingredients/bulk', ['ids' => [$myst->id], 'category' => 'Dispensa']));
        $this->assertSame(['weight'], array_column(json_decode(DB::table('ingredients')->where('id', $myst->id)->value('review_notes'), true), 'code'));
        // «Va bene così»
        $this->ok($this->a->post("/api/ingredients/{$myst->id}/reviewed"));
        $this->assertNull(DB::table('ingredients')->where('id', $myst->id)->value('review_notes'));
    }

    public function test_prezzo_molto_diverso_e_unita_diversa(): void
    {
        $this->ok($this->upload(self::xml('B-1')));
        $olio = $this->product('OLIO EVO');
        $moz = $this->product('%FIORDILATTE%');
        // ultimo prezzo dell'olio molto più basso: la nuova fattura (+90%) viene registrata e segnalata
        DB::table('ingredient_prices')->where('ingredient_id', $olio->id)->update(['package_price' => '5.000000', 'valid_from' => '2026-01-01']);
        // la mozzarella risulta registrata a pezzi: la fattura al kg crea un secondo prodotto con lo stesso nome
        DB::table('ingredients')->where('id', $moz->id)->update(['package_unit' => 'pz', 'package_content' => '1', 'purchase_unit' => 'confezione']);

        $auto = $this->ok($this->upload(self::xml('B-2'), 'g.xml'))['auto'];
        $this->assertSame(1, $auto['invoices']);
        $this->assertSame([], $auto['errors']);

        $this->assertSame(['price'], array_column(json_decode(DB::table('ingredients')->where('id', $olio->id)->value('review_notes'), true), 'code'));
        $this->assertSame(2, DB::table('ingredient_prices')->where('ingredient_id', $olio->id)->count());

        $mozz = DB::table('ingredients')->where('company_id', $this->company)->where('name', $moz->name)->orderBy('created_at')->get();
        $this->assertCount(2, $mozz);
        $dup = $mozz->firstWhere('id', '!=', $moz->id);
        $this->assertSame('kg', $dup->package_unit);
        $this->assertSame(['unit'], array_column(json_decode($dup->review_notes, true), 'code'));
        // tra i doppioni da verificare, non proposto da unire in automatico
        $group = array_values(array_filter(Duplicates::find($this->company), fn ($g) => in_array($dup->id, array_column($g['items'], 'id'), true)));
        $this->assertCount(1, $group);
        $this->assertFalse($group[0]['sure']);

        // salvando il prezzo a mano l'avviso sul prezzo sparisce
        $this->ok($this->a->post("/api/ingredients/{$olio->id}/prices", ['packagePrice' => '9.50', 'validFrom' => '2026-12-01']));
        $this->assertNull(DB::table('ingredients')->where('id', $olio->id)->value('review_notes'));
    }

    public function test_senza_modalita_automatica_resta_in_bozza(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'fat');
        file_put_contents($tmp, self::xml('C-1'));
        $r = $this->ok($this->a->request('POST', '/api/supplier-invoices', null, true, null, ['files' => [new UploadedFile($tmp, 'c.xml', 'application/octet-stream', null, true)]]));
        $this->assertNull($r['auto']);
        $this->assertSame('draft', DB::table('supplier_invoices')->where('company_id', $this->company)->value('status'));
    }
}
