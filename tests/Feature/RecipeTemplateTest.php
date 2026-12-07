<?php

namespace Tests\Feature;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\ApiClient;
use Tests\TestCase;

/** NUOVO (D50) — Catalogo di ricette modello: copertura, «Usa questo modello», voci da sostituire, blocco attivazione, proposte. */
class RecipeTemplateTest extends TestCase
{
    private ApiClient $a;

    private string $c;

    protected function setUp(): void
    {
        parent::setUp();
        $this->c = $this->createCompany('Trattoria Modelli');
        $this->addMember($this->c, $this->createUser('a@tpl.test', 'A'), 'admin');
        $this->a = $this->loginAs('a@tpl.test');
    }

    private function product(string $name, string $cat, string $unit = 'kg', array $extra = []): string
    {
        return $this->ok($this->a->post('/api/ingredients', ['name' => $name, 'category' => $cat, 'supplier' => 'Fornitore', 'packageContent' => '1', 'packageUnit' => $unit, 'usageUnit' => $unit === 'pz' ? 'pz' : 'g', ...$extra,
            'initialPrice' => ['packagePrice' => '10', 'validFrom' => '2026-01-01']]))['id'];
    }

    private function carbonara(): array
    {
        return collect($this->ok($this->a->get('/api/recipe-templates?sort=name'))['data'])->firstWhere('title', 'Spaghetti alla carbonara');
    }

    public function test_catalogo_copertura_e_uso_del_modello(): void
    {
        $this->assertGreaterThanOrEqual(45, DB::table('recipe_templates')->where('status', 'published')->count());
        $this->assertSame(0, $this->carbonara()['have']);

        // nomi da fattura con abbreviazioni
        $spa = $this->product('SPAGHETTI N.5 KG 5', 'Pasta');
        $gua = $this->product('GUANC.STAG. 1,2KG', 'Salumi');
        $pec = $this->product('Pecorino Romano DOP', 'Latticini');
        $this->product('Detersivo piatti', 'Pulizia');
        $c = $this->carbonara();
        $this->assertSame(3, $c['have']);
        $this->assertSame(5, $c['needed']); // sale grosso è facoltativo

        $d = $this->ok($this->a->get("/api/recipe-templates/{$c['id']}?portions=8"));
        $items = collect($d['items'])->keyBy('name');
        $this->assertSame('800', $items['Spaghetti']['quantity']);
        $this->assertSame($spa, $items['Spaghetti']['match']['id']);
        $this->assertSame($gua, $items['Guanciale']['match']['id']);
        $this->assertNull($items['Tuorli d’uovo']['match']);

        $r = $this->ok($this->a->post("/api/recipe-templates/{$c['id']}/use", ['portions' => '8']));
        $this->assertSame(3, $r['matched']);
        $this->assertSame(3, $r['slots']); // tuorli, pepe, sale grosso
        $rec = $this->ok($this->a->get("/api/recipes/{$r['id']}"));
        $this->assertSame('draft', $rec['status']);
        $this->assertCount(3, $rec['revision']['components']);
        $this->assertCount(3, $rec['templateSlots']);
        $this->assertCount(3, $rec['revision']['phases']);

        // non si attiva finché restano voci
        $res = $this->a->post("/api/recipes/{$r['id']}/activate", []);
        $this->assertSame(422, $res->status);
        $this->assertSame('template_slots_open', $res->body['error']['code'] ?? $res->body['code'] ?? null);

        // sostituzione con un prodotto e abbinamento ricordato
        $uova = $this->product('Uova fresche cat. A', 'Uova', 'pz', ['unitWeightKg' => '0.06']);
        $slots = collect($this->ok($this->a->get("/api/recipes/{$r['id']}"))['templateSlots'])->keyBy('name');
        $this->assertSame($uova, $slots['Tuorli d’uovo']['suggestion']['id']);
        $this->ok($this->a->post("/api/recipe-templates/slots/{$slots['Tuorli d’uovo']['id']}", ['ingredientId' => $uova]));
        $this->assertSame($uova, DB::table('recipe_template_maps')->where('company_id', $this->c)->where('item_key', 'tuorli d uovo')->value('ingredient_id'));
        $pepe = $this->product('Pepe nero macinato', 'Spezie');
        $this->ok($this->a->post("/api/recipe-templates/slots/{$slots['Pepe nero']['id']}", ['ingredientId' => $pepe]));
        $left = $this->ok($this->a->post("/api/recipe-templates/slots/{$slots['Sale grosso (acqua di cottura)']['id']}", ['ingredientId' => null]));
        $this->assertSame(0, $left['left']);
        $rec = $this->ok($this->a->get("/api/recipes/{$r['id']}"));
        $this->assertCount(5, $rec['revision']['components']);
        $this->ok($this->a->post("/api/recipes/{$r['id']}/activate", []));

        // il modello successivo usa l'abbinamento ricordato per i tuorli
        $this->assertSame(5, $this->carbonara()['have']);
        $this->assertNotNull($pec);
    }

    public function test_proposta_del_cliente_e_approvazione(): void
    {
        $moz = $this->product('Mozzarella fior di latte', 'Latticini');
        $rid = $this->ok($this->a->post('/api/recipes', ['title' => 'Pizza della casa', 'category' => 'Pizze', 'status' => 'active', 'revision' => [
            'portions' => '1', 'components' => [['kind' => 'ingredient', 'ingredientId' => $moz, 'quantity' => '120', 'unit' => 'g']],
            'phases' => [['key' => 'a', 'name' => 'Farcitura', 'durationMinutes' => '2']],
        ]]))['id'];
        $bad = $this->a->post('/api/recipe-templates/propose', ['recipeId' => $rid, 'videoUrl' => 'https://example.com/video']);
        $this->assertSame(422, $bad->status);
        $p = $this->ok($this->a->post('/api/recipe-templates/propose', ['recipeId' => $rid, 'note' => 'La nostra specialità', 'videoUrl' => 'https://www.youtube.com/watch?v=abc']));
        $this->assertSame('pending', $p['status']);
        $this->assertSame(409, $this->a->post('/api/recipe-templates/propose', ['recipeId' => $rid])->status);
        // non è nel catalogo finché non viene approvata
        $this->assertNull(collect($this->ok($this->a->get('/api/recipe-templates'))['data'])->firstWhere('title', 'Pizza della casa'));
        $t = DB::table('recipe_templates')->where('id', $p['id'])->first();
        $this->assertStringNotContainsString('Fornitore', $t->body);

        // il cliente non può usare la console
        $this->assertSame(403, $this->a->get('/api/platform/recipe-templates')->status);

        $this->createUser('super@tpl.test', 'Super', true);
        $s = $this->loginAs('super@tpl.test');
        $list = $this->ok($s->get('/api/platform/recipe-templates?status=pending'));
        $this->assertSame('Trattoria Modelli', $list['data'][0]['company']);
        $this->ok($s->put("/api/platform/recipe-templates/{$p['id']}", ['title' => 'Pizza della casa', 'course' => 'Pizze', 'segment' => 'pizzeria', 'status' => 'published',
            'videoUrl' => 'https://www.youtube.com/watch?v=abc', 'items' => [['name' => 'Fior di latte', 'quantity' => '120', 'unit' => 'g', 'category' => 'Latticini', 'keywords' => ['mozzarella']]]]));
        $c = collect($this->ok($this->a->get('/api/recipe-templates'))['data'])->firstWhere('title', 'Pizza della casa');
        $this->assertSame(1, $c['have']);
        $this->assertSame('youtube', $c['videoKind']);
        $this->assertTrue($c['community']);
        $this->assertSame('published', $this->ok($this->a->get('/api/recipe-templates/proposals'))['data'][0]['status']);
    }

    private static function jpeg(int $w, int $h): UploadedFile
    {
        $im = imagecreatetruecolor($w, $h);
        imagefill($im, 0, 0, imagecolorallocate($im, 200, 120, 40));
        ob_start();
        imagejpeg($im);
        $bytes = (string) ob_get_clean();
        $path = tempnam(sys_get_temp_dir(), 'ph').'.jpg';
        file_put_contents($path, $bytes);

        return new UploadedFile($path, 'piatto.jpg', 'image/jpeg', null, true);
    }

    public function test_foto_dei_modelli_e_delle_ricette(): void
    {
        config(['foodcost.dish_ai.key' => '']);
        $tpl = $this->carbonara();
        $this->assertNull($tpl['photoAt']);
        $this->assertSame(404, $this->a->get("/api/recipe-templates/{$tpl['id']}/photo")->status);

        $this->createUser('super@ph.test', 'Super', true);
        $s = $this->loginAs('super@ph.test');
        $this->assertFalse($this->ok($s->get('/api/platform/recipe-templates'))['aiPhotos']);
        // senza conferma dei diritti non si carica
        $this->assertSame(422, $s->request('POST', "/api/platform/recipe-templates/{$tpl['id']}/photo", null, true, null, ['file' => self::jpeg(1600, 900)])->status);
        $this->ok($s->request('POST', "/api/platform/recipe-templates/{$tpl['id']}/photo", null, true, null, ['file' => self::jpeg(1600, 900)], ['rights' => '1']));
        $r = $this->a->get("/api/recipe-templates/{$tpl['id']}/photo");
        $this->assertSame(200, $r->status);
        $path = DB::table('recipe_templates')->where('id', $tpl['id'])->value('photo_path');
        [$w, $h] = getimagesize(storage_path('app/'.$path));
        $this->assertSame([1200, 900], [$w, $h]); // tagliata 4:3 e ridotta
        $this->assertNotNull($this->carbonara()['photoAt']);
        // l'AI senza chiave non parte
        $this->assertSame(422, $s->post("/api/platform/recipe-templates/{$tpl['id']}/photo/generate", [])->status);

        // con la chiave: foto generata in attesa, poi «Usa questa»
        config(['foodcost.dish_ai.key' => 'sk-test']);
        $im = imagecreatetruecolor(1536, 1024);
        ob_start();
        imagejpeg($im);
        Http::fake(['api.openai.com/*' => Http::response(['data' => [['b64_json' => base64_encode((string) ob_get_clean())]]])]);
        $this->ok($s->post("/api/platform/recipe-templates/{$tpl['id']}/photo/generate", []));
        Http::assertSent(fn ($req) => str_contains($req['prompt'], 'Spaghetti alla carbonara') && str_contains($req['prompt'], 'Guanciale'));

        $this->assertTrue($this->ok($s->get("/api/platform/recipe-templates/{$tpl['id']}"))['candidate']);
        $this->ok($s->post("/api/platform/recipe-templates/{$tpl['id']}/photo/accept", []));
        $d = $this->ok($s->get("/api/platform/recipe-templates/{$tpl['id']}"));
        $this->assertSame('ai', $d['photoSource']);
        $this->assertFalse($d['candidate']);
        $this->assertFileDoesNotExist(storage_path('app/'.$path)); // la vecchia foto è stata eliminata

        // foto facoltativa della ricetta del locale, copiata nella proposta
        $moz = $this->product('Mozzarella', 'Latticini');
        $rid = $this->ok($this->a->post('/api/recipes', ['title' => 'Pizza bianca', 'category' => 'Pizze', 'status' => 'active', 'revision' => [
            'portions' => '1', 'components' => [['kind' => 'ingredient', 'ingredientId' => $moz, 'quantity' => '100', 'unit' => 'g']]]]))['id'];
        $this->assertNull($this->ok($this->a->get("/api/recipes/{$rid}"))['photoAt']);
        $this->ok($this->a->request('POST', "/api/recipes/{$rid}/photo", null, true, null, ['file' => self::jpeg(800, 800)]));
        $this->assertSame(200, $this->a->get("/api/recipes/{$rid}/photo")->status);
        $this->assertNotNull($this->ok($this->a->get("/api/recipes/{$rid}"))['photoAt']);
        $this->assertSame(422, $this->a->request('POST', "/api/recipes/{$rid}/photo", null, true, null, ['file' => self::jpeg(200, 150)])->status); // troppo piccola
        $p = $this->ok($this->a->post('/api/recipe-templates/propose', ['recipeId' => $rid]));
        $this->assertSame('locale', DB::table('recipe_templates')->where('id', $p['id'])->value('photo_source'));
        $this->ok($this->a->del("/api/recipes/{$rid}/photo"));
        $this->assertSame(404, $this->a->get("/api/recipes/{$rid}/photo")->status);
        // un altro locale non vede la foto
        $other = $this->createCompany('Altro');
        $this->addMember($other, $this->createUser('b@tpl.test', 'B'), 'admin');
        $this->assertSame(404, $this->loginAs('b@tpl.test')->get("/api/recipes/{$rid}/photo")->status);
    }

    public function test_ricettario_del_titolare(): void
    {
        // le 100 schede del ricettario sono caricate; i nostri modelli con lo stesso titolo sono nascosti
        $this->assertSame(100, DB::table('recipe_templates')->where('slug', 'like', 'rq-%')->where('status', 'published')->count());
        $lasagne = DB::table('recipe_templates')->where('title', 'Lasagne alla bolognese')->pluck('status', 'slug')->all();
        $this->assertSame('hidden', $lasagne['lasagne-bolognese']);
        $this->assertSame('published', $lasagne['rq-lasagne-alla-bolognese']);
        $titles = collect($this->ok($this->a->get('/api/recipe-templates?sort=name'))['data'])->pluck('title');
        $this->assertSame(1, $titles->filter(fn ($t) => $t === 'Lasagne alla bolognese')->count());

        // una fase con due strumenti: entrambi abbinati agli strumenti del locale
        $multi = DB::table('recipe_templates')->where('slug', 'like', 'rq-%')->get()->first(fn ($t) => collect(json_decode($t->body, true)['phases'])->contains(fn ($p) => count($p['equipments'] ?? []) > 1));
        $this->assertNotNull($multi);
        $phase = collect(json_decode($multi->body, true)['phases'])->first(fn ($p) => count($p['equipments']) > 1);
        foreach ($phase['equipments'] as [$type]) {
            $this->ok($this->a->post('/api/equipment', ['name' => ucfirst($type), 'powerType' => 'electric', 'electricPowerKw' => '2']));
        }
        $r = $this->ok($this->a->post("/api/recipe-templates/{$multi->id}/use", []));
        $rec = $this->ok($this->a->get("/api/recipes/{$r['id']}"));
        $this->assertGreaterThanOrEqual(count($phase['equipments']), count($rec['revision']['equipmentUses']));
    }
}
