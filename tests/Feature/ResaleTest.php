<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** NUOVO (R32) — prodotti di rivendita: regola per categoria, eccezione sul prodotto, filtro e modifica a blocchi. */
class ResaleTest extends TestCase
{
    public function test_rivendita_per_categoria_e_prodotto(): void
    {
        $c = $this->createCompany('Bar');
        $this->addMember($c, $this->createUser('a@rs.test', 'A'), 'admin');
        $a = $this->loginAs('a@rs.test');
        $mk = fn (string $code, string $cat) => $this->ok($a->post('/api/ingredients', [
            'code' => $code, 'name' => $code, 'category' => $cat, 'supplier' => 'X', 'purchaseUnit' => 'confezione',
            'packageContent' => '24', 'packageUnit' => 'pz', 'usageUnit' => 'pz',
        ]))['id'];
        $maxi = $mk('MAXIBON', 'Gelati e dolci');
        $cornetto = $mk('CORNETTO', 'Pasticceria');
        $uova = $mk('UOVA', 'Uova');
        $list = fn (string $q = '') => collect($this->ok($a->get('/api/ingredients?pageSize=50'.$q))['data'])->keyBy('code');

        $this->assertTrue($list()['MAXIBON']['needsWeight']);
        // regola per categoria
        $this->ok($a->put('/api/ingredients/category-settings', ['name' => 'Gelati e dolci', 'resale' => true]));
        $cats = collect($this->ok($a->get('/api/ingredients/category-settings'))['data'])->keyBy('name');
        $this->assertTrue($cats['Gelati e dolci']['resale']);
        $this->assertFalse($cats['Gelati e dolci']['nonFood']); // l'altra impostazione non cambia
        $this->assertTrue($list()['MAXIBON']['resale']);
        $this->assertFalse($list()['MAXIBON']['needsWeight']);
        $this->assertSame(2, $this->ok($a->get('/api/ingredients'))['meta']['missingWeight']); // cornetto e uova

        // a blocchi sul prodotto
        $this->ok($a->post('/api/ingredients/bulk', ['ids' => [$cornetto], 'resale' => true]));
        $this->assertEqualsCanonicalizing(['MAXIBON', 'CORNETTO'], $list('&kind=resale')->keys()->all());
        $this->assertSame(['UOVA'], $list('&kind=ingredients')->keys()->all());
        // eccezione: un prodotto della categoria che non è rivendita
        $this->ok($a->post('/api/ingredients/bulk', ['ids' => [$maxi], 'resale' => false]));
        $this->assertFalse($list()['MAXIBON']['resale']);
        $this->assertFalse($this->ok($a->get("/api/ingredients/{$maxi}"))['resaleOverride']);
        $this->assertTrue($this->ok($a->get("/api/ingredients/{$maxi}"))['categoryResale']);
        $this->assertSame(1, (int) DB::table('ingredients')->where('id', $cornetto)->value('resale'));
        $this->assertNotNull($uova);
    }
}
