<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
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
}
