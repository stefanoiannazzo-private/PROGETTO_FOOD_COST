<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Smalot\PdfParser\Parser;
use Tests\ApiClient;
use Tests\TestCase;

/** NUOVO (D45) — Menu degustazione: costo a persona, prezzi, PDF con logo, scelta nella prenotazione con PDF allegato. */
class TastingMenusTest extends TestCase
{
    private ApiClient $a;

    private string $company;

    private string $pizza;

    private string $vino;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->createCompany('Trattoria Menu');
        DB::table('companies')->where('id', $this->company)->update(['address' => 'Via Roma 1', 'city' => 'Torino', 'phone' => '011 123456']);
        $this->addMember($this->company, $this->createUser('admin@mn.test', 'Admin'), 'admin');
        $this->addMember($this->company, $this->createUser('op@mn.test', 'Op'), 'operator');
        $this->addMember($this->company, $this->createUser('cam@mn.test', 'Cam'), 'waiter');
        $this->a = $this->loginAs('admin@mn.test');
        // pizza: 2 kg di farina a 5 €/kg per 10 porzioni = 1 € a porzione
        $far = $this->ok($this->a->post('/api/ingredients', ['code' => 'FAR', 'name' => 'Farina', 'packageContent' => '1', 'packageUnit' => 'kg', 'usageUnit' => 'g', 'initialPrice' => ['packagePrice' => '5', 'validFrom' => '2026-01-01']]))['id'];
        $this->pizza = $this->ok($this->a->post('/api/recipes', ['code' => 'MARG', 'title' => 'Pizza margherita', 'status' => 'active', 'revision' => [
            'portions' => '10', 'components' => [['kind' => 'ingredient', 'ingredientId' => $far, 'quantity' => '2', 'unit' => 'kg']],
        ]]))['id'];
        // vino: bottiglia da 0,75 l a 6 € = 8 €/l
        $this->vino = $this->ok($this->a->post('/api/ingredients', ['code' => 'VIN', 'name' => 'Dolcetto d’Alba', 'packageContent' => '0.75', 'packageUnit' => 'l', 'usageUnit' => 'ml', 'initialPrice' => ['packagePrice' => '6', 'validFrom' => '2026-01-01']]))['id'];
    }

    private function menuBody(array $over = []): array
    {
        return [
            'name' => 'Menu di Natale', 'kind' => 'restaurant', 'description' => 'Il pranzo delle feste, come a casa.',
            'pricePerPerson' => '30', 'vatPercent' => '10', 'minGuests' => 10, 'defaultGuests' => 20,
            'validFrom' => '2026-12-24', 'validTo' => '2026-12-26', 'pdfNotes' => 'Acqua e caffè inclusi.',
            'items' => [
                ['course' => 'Antipasti', 'kind' => 'recipe', 'recipeId' => $this->pizza, 'label' => 'Pizzetta di benvenuto', 'quantity' => '0.5', 'note' => 'con pomodoro San Marzano'],
                ['course' => 'Primi', 'kind' => 'recipe', 'recipeId' => $this->pizza, 'quantity' => '1'],
                ['course' => 'Bevande', 'kind' => 'ingredient', 'ingredientId' => $this->vino, 'quantity' => '0.25', 'unit' => 'l'],
                ['course' => 'Costi extra', 'kind' => 'extra', 'label' => 'Allestimento', 'amount' => '100', 'per' => 'event'],
                ['course' => 'Costi extra', 'kind' => 'extra', 'label' => 'Tovagliato', 'amount' => '1.5', 'per' => 'person'],
            ],
            ...$over,
        ];
    }

    private function pdfText(string $pdf): string
    {
        return (new Parser)->parseContent($pdf)->getText();
    }

    public function test_costo_a_persona_prezzo_e_margine(): void
    {
        $id = $this->ok($this->a->post('/api/menus', $this->menuBody()))['id'];
        $m = $this->ok($this->a->get("/api/menus/{$id}"));
        $this->assertSame(['Menu di Natale', 'restaurant', '30.00', 10, 20], [$m['name'], $m['kind'], $m['pricePerPerson'], $m['minGuests'], $m['defaultGuests']]);
        $this->assertCount(5, $m['items']);
        $this->assertSame('Pizza margherita', $m['items'][0]['ref']['name']);
        $c = $m['costs'];
        // 0,5 + 1 (pizza) + 2 (vino) = 3,5 di ingredienti; extra 100/20 + 1,5 = 6,5 → 10 € a persona
        $this->assertSame(20, $c['guests']);
        $this->assertSame(['3.5', '6.5', '10'], [$c['perPerson']['ingredients'], $c['perPerson']['extras'], $c['perPerson']['total']]);
        $this->assertSame(['0.5', '1', '2', '5', '1.5'], array_column($c['lines'], 'cost'));
        $this->assertTrue($c['complete']);
        // 30 / 1,10 = 27,27 netti → margine 17,27, costo 36,7%, food cost 12,8%
        $this->assertSame(['27.2727', '17.2727', '36.7', '12.8'], [$c['price']['net'], $c['price']['margin'], $c['price']['costPercent'], $c['price']['foodCostPercent']]);
        $this->assertSame(['200', '600'], [$c['totalForGuests']['cost'], $c['totalForGuests']['revenue']]);
        // con 50 persone l'allestimento pesa 2 € a testa
        $this->assertSame('7', $this->ok($this->a->get("/api/menus/{$id}?guests=50"))['costs']['perPerson']['total']);

        // anteprima dell'editor (non salvata) e elenco
        $p = $this->ok($this->a->post('/api/menus/preview', [...$this->menuBody(['pricePerPerson' => null]), 'guests' => 10]));
        $this->assertSame(['15', null], [$p['perPerson']['total'], $p['price']], 'allestimento diviso per 10');
        $list = $this->ok($this->a->get('/api/menus'))['data'];
        $this->assertSame(['10', '36.7', 3, 3], [$list[0]['cost']['perPerson'], $list[0]['cost']['costPercent'], $list[0]['courses'], $list[0]['dishes']], 'portate e righe senza i costi extra');
    }

    public function test_righe_incomplete_e_riferimenti(): void
    {
        $vuota = $this->ok($this->a->post('/api/recipes', ['code' => 'VUO', 'title' => 'Senza porzioni', 'status' => 'active', 'revision' => ['components' => []]]))['id'];
        $id = $this->ok($this->a->post('/api/menus', $this->menuBody(['items' => [['course' => 'Primi', 'kind' => 'recipe', 'recipeId' => $vuota, 'quantity' => '1']]])))['id'];
        $c = $this->ok($this->a->get("/api/menus/{$id}"))['costs'];
        $this->assertFalse($c['complete']);
        $this->assertStringContainsString('quante porzioni', $c['issues'][0]);

        $this->assertSame(422, $this->a->post('/api/menus', $this->menuBody(['items' => [['course' => 'Bevande', 'kind' => 'ingredient', 'ingredientId' => $this->vino]]]))->status, 'manca l’unità');
        $this->assertSame(422, $this->a->post('/api/menus', $this->menuBody(['validFrom' => '2026-12-26', 'validTo' => '2026-12-24']))->status);
        $other = $this->createCompany('Altra');
        $this->addMember($other, $this->createUser('altro@mn.test', 'Altro'), 'admin');
        $b = $this->loginAs('altro@mn.test');
        $this->assertSame('invalid_reference', $b->post('/api/menus', $this->menuBody())->body['error']['code'], 'ricette di un’altra azienda');
        $this->assertSame(404, $b->get("/api/menus/{$id}")->status);

        // ricetta e prodotto usati in un menu non si eliminano
        $this->assertSame(409, $this->a->del("/api/recipes/{$vuota}")->status);
        $this->ok($this->a->post('/api/menus', $this->menuBody()));
        $this->assertSame(409, $this->a->del("/api/ingredients/{$this->vino}")->status);
    }

    public function test_permessi(): void
    {
        $id = $this->ok($this->a->post('/api/menus', $this->menuBody()))['id'];
        $op = $this->loginAs('op@mn.test');
        $m = $this->ok($op->get("/api/menus/{$id}"));
        $this->assertArrayNotHasKey('costs', $m, 'senza costs.read niente costi');
        $this->assertArrayNotHasKey('cost', $this->ok($op->get('/api/menus'))['data'][0]);
        $this->assertSame(403, $op->post('/api/menus', $this->menuBody())->status);
        $this->assertSame(403, $op->post('/api/menus/preview', $this->menuBody())->status);
        $cam = $this->loginAs('cam@mn.test');
        $this->assertSame(403, $cam->get('/api/menus')->status);
        $opts = $this->ok($cam->get('/api/menus/options'))['data'];
        $this->assertSame([['Menu di Natale', '30.00']], array_map(fn ($o) => [$o['name'], $o['pricePerPerson']], $opts));
        $this->assertArrayNotHasKey('cost', $opts[0]);
        $this->assertSame(200, $cam->get("/api/menus/{$id}/pdf")->raw->getStatusCode());
    }

    public function test_pdf_con_logo(): void
    {
        $id = $this->ok($this->a->post('/api/menus', $this->menuBody()))['id'];
        $res = $this->a->get("/api/menus/{$id}/pdf")->raw;
        $this->assertSame('application/pdf', $res->headers->get('Content-Type'));
        $pdf = $res->getContent();
        $this->assertStringStartsWith('%PDF-1.4', $pdf);
        $text = $this->pdfText($pdf);
        foreach (['Trattoria Menu', 'Menu di Natale', 'ANTIPASTI', 'Pizzetta di benvenuto', 'con pomodoro San Marzano', 'Pizza margherita', 'Dolcetto d’Alba', '30,00 € a persona', 'Acqua e caffè inclusi.', 'Via Roma 1 Torino'] as $s) {
            $this->assertStringContainsString($s, $text, $s);
        }
        $this->assertStringNotContainsString('Allestimento', $text, 'i costi extra non vanno nel PDF');
        $this->assertStringNotContainsString('/DCTDecode', $pdf);

        // logo PNG con trasparenza → JPEG su fondo bianco
        $img = imagecreatetruecolor(300, 120);
        imagesavealpha($img, true);
        imagefill($img, 0, 0, imagecolorallocatealpha($img, 0, 0, 0, 127));
        imagefilledrectangle($img, 20, 20, 280, 100, imagecolorallocate($img, 180, 70, 30));
        ob_start();
        imagepng($img);
        $png = ob_get_clean();
        $this->assertSame(422, $this->a->put('/api/menus/branding', ['logo' => 'data:image/png;base64,'.base64_encode('non è un’immagine')])->status);
        $logo = $this->ok($this->a->put('/api/menus/branding', ['logo' => 'data:image/png;base64,'.base64_encode($png)]))['logo'];
        $this->assertStringStartsWith('data:image/jpeg;base64,', $logo);
        $this->assertSame($logo, $this->ok($this->a->get('/api/menus/branding'))['logo']);
        $this->assertStringContainsString('/DCTDecode', $this->a->get("/api/menus/{$id}/pdf")->raw->getContent());
        $this->assertSame(403, $this->loginAs('op@mn.test')->put('/api/menus/branding', ['logo' => null])->status);
        $this->assertNull($this->ok($this->a->put('/api/menus/branding', ['logo' => null]))['logo']);
    }

    public function test_prenotazione_con_menu_e_pdf_allegato(): void
    {
        $id = $this->ok($this->a->post('/api/menus', $this->menuBody()))['id'];
        $cam = $this->loginAs('cam@mn.test');
        $c = $this->ok($cam->post('/api/customers', ['firstName' => 'Lucia', 'lastName' => 'Verdi', 'email' => 'lucia.verdi@esempio.test']));
        @array_map('unlink', glob(storage_path('app/outbox').'/*lucia.verdi*') ?: []);
        $r = $this->ok($cam->post('/api/agenda/reservations', ['customerId' => $c['id'], 'date' => '2026-12-25', 'time' => '13:00', 'people' => 12, 'menuId' => $id]));
        $this->assertSame('outbox', $r['email']);
        $eml = glob(storage_path('app/outbox').'/*lucia.verdi@esempio.test.eml') ?: [];
        $this->assertCount(1, $eml);
        $mail = file_get_contents($eml[0]);
        $this->assertStringContainsString('Menu: Menu di Natale (30,00 € a persona)', $mail);
        $this->assertStringContainsString('menu-menu-di-natale.pdf', $mail);
        $att = glob(substr($eml[0], 0, -4).'-1-*.pdf') ?: [];
        $this->assertCount(1, $att);
        $text = $this->pdfText(file_get_contents($att[0]));
        $this->assertStringContainsString('Lucia Verdi', $text);
        $this->assertStringContainsString('venerdì 25 dicembre 2026 alle 13:00', $text);
        $this->assertStringContainsString('360,00 €', $text);

        $day = $this->ok($cam->get('/api/agenda/day?date=2026-12-25'));
        $this->assertSame(['Menu di Natale', '30.00'], [$day['reservations'][0]['menu']['name'], $day['reservations'][0]['menu']['pricePerPerson']]);

        // il prezzo concordato resta anche se il menu cambia
        $this->ok($this->a->put("/api/menus/{$id}", $this->menuBody(['name' => 'Menu di Natale 2027', 'pricePerPerson' => '35'])));
        $this->ok($cam->patch("/api/agenda/reservations/{$r['id']}", ['customerId' => $c['id'], 'date' => '2026-12-25', 'time' => '13:00', 'people' => 12, 'menuId' => $id]));
        $again = $this->ok($cam->get('/api/agenda/day?date=2026-12-25'))['reservations'][0]['menu'];
        $this->assertSame(['Menu di Natale', '30.00'], [$again['name'], $again['pricePerPerson']]);
        $this->assertStringContainsString('Menu di Natale', $this->pdfText($cam->get("/api/agenda/reservations/{$r['id']}/menu.pdf")->raw->getContent()));

        // senza allegato su richiesta, e menu tolto
        $this->ok($cam->post("/api/agenda/reservations/{$r['id']}/email", ['attachMenu' => false]));
        $this->assertCount(1, glob(storage_path('app/outbox').'/*lucia.verdi*.pdf') ?: []);
        $this->assertSame(409, $this->a->del("/api/menus/{$id}")->status, 'usato in una prenotazione');
        $this->ok($cam->patch("/api/agenda/reservations/{$r['id']}", ['customerId' => $c['id'], 'date' => '2026-12-25', 'time' => '13:00', 'people' => 12, 'menuId' => null]));
        $this->assertNull($this->ok($cam->get('/api/agenda/day?date=2026-12-25'))['reservations'][0]['menu']);

        // menu archiviato: non si può più scegliere, ma si può eliminare quando nessuno lo usa
        $this->ok($this->a->post("/api/menus/{$id}/archive"));
        $this->assertSame(422, $cam->patch("/api/agenda/reservations/{$r['id']}", ['customerId' => $c['id'], 'date' => '2026-12-25', 'time' => '13:00', 'people' => 12, 'menuId' => $id])->status);
        $this->assertSame([], $this->ok($cam->get('/api/menus/options'))['data']);
        $this->ok($this->a->del("/api/menus/{$id}"));
    }

    public function test_duplica(): void
    {
        $id = $this->ok($this->a->post('/api/menus', $this->menuBody()))['id'];
        $copy = $this->ok($this->a->post("/api/menus/{$id}/duplicate"))['id'];
        $m = $this->ok($this->a->get("/api/menus/{$copy}"));
        $this->assertSame(['Menu di Natale (copia)', 5, '10'], [$m['name'], count($m['items']), $m['costs']['perPerson']['total']]);
    }

    public function test_ricette_di_prova_per_i_menu(): void
    {
        $this->createUser('sa@mn.test', 'Super', true);
        $sa = $this->loginAs('sa@mn.test');
        $this->assertSame(403, $this->a->post("/api/platform/companies/{$this->company}/demo-menu-recipes")->status);
        $r = $this->ok($sa->post("/api/platform/companies/{$this->company}/demo-menu-recipes"));
        $this->assertSame([16, []], [$r['recipes'], $r['skipped']]);
        $this->assertSame(55, $r['products'] + $r['reused']);
        $this->assertSame(1, \Illuminate\Support\Facades\DB::table('ingredients')->where('company_id', $this->company)->where('name', 'Farina 00')->count());
        $list = $this->ok($this->a->get('/api/recipes?pageSize=100&status=active'))['data'];
        $demo = array_filter($list, fn ($x) => in_array($x['category'], ['Antipasti', 'Primi', 'Secondi', 'Dessert'], true));
        $this->assertCount(16, $demo);
        foreach ($demo as $x) {
            $this->assertTrue($x['cost']['complete'], $x['title']);
            $this->assertNotNull($x['cost']['costPerPortion'], $x['title']);
        }
        // seconda volta: niente doppioni
        $again = $this->ok($sa->post("/api/platform/companies/{$this->company}/demo-menu-recipes"));
        $this->assertSame([0, 0, 16], [$again['recipes'], $again['products'], count($again['skipped'])]);

        // NUOVO (D55) — «Elimina le ricette di prova»: via solo quelle rimaste come create
        $DB = \Illuminate\Support\Facades\DB::class;
        $tira = $DB::table('recipes')->where('company_id', $this->company)->where('title', 'Tiramisù')->first();
        $cur = $this->ok($this->a->get("/api/recipes/{$tira->id}"));
        $rev = $cur['revision'];
        $rev['components'][0]['quantity'] = '600'; // il cliente ha cambiato il mascarpone: ora è sua
        $this->ok($this->a->put("/api/recipes/{$tira->id}", ['lockVersion' => $cur['lockVersion'], 'code' => $cur['code'], 'description' => $cur['description'] ?? null, 'title' => 'Tiramisù', 'category' => 'Dessert', 'status' => 'active', 'revision' => $rev]));
        $mine = $this->ok($this->a->post('/api/recipes', ['title' => 'Carbonara di casa', 'category' => 'Primi', 'status' => 'draft', 'revision' => ['portions' => '1', 'components' => []]]))['id'];
        $this->assertSame(403, $this->a->request('DELETE', "/api/platform/companies/{$this->company}/demo-menu-recipes")->status);
        $d = $this->ok($sa->request('DELETE', "/api/platform/companies/{$this->company}/demo-menu-recipes"));
        $this->assertSame([15, 0, ['Tiramisù']], [$d['deleted'], $d['archived'], $d['kept']]);
        $this->assertGreaterThan(0, $d['products']);
        $this->assertNotNull($DB::table('recipes')->where('id', $tira->id)->first());
        $this->assertNotNull($DB::table('recipes')->where('id', $mine)->first());
        $this->assertSame(0, $DB::table('recipes')->where('company_id', $this->company)->where('title', 'Brasato al Barolo')->count());
        // i prodotti del tiramisù restano (usati), quelli solo delle ricette eliminate no
        $this->assertSame(1, $DB::table('ingredients')->where('company_id', $this->company)->where('name', 'Mascarpone')->count());
        $this->assertSame(0, $DB::table('ingredients')->where('company_id', $this->company)->where('name', 'Cappello del prete di manzo')->count());
    }
}
