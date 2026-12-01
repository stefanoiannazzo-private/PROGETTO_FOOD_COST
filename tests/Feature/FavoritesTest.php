<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** NUOVO — prodotti preferiti (D39): stellina, filtro e ordine nella ricerca in ricetta. */
class FavoritesTest extends TestCase
{
    public function test_preferiti_in_cima_poi_ultimi_acquisti(): void
    {
        $c = $this->createCompany('Trattoria');
        $this->addMember($c, $this->createUser('a@fav.test', 'A'), 'admin');
        $this->addMember($c, $this->createUser('o@fav.test', 'O'), 'operator');
        $a = $this->loginAs('a@fav.test');
        $mk = fn (string $name, string $sup, ?string $date, string $price = '9.90') => $this->ok($a->post('/api/ingredients', array_filter([
            'name' => $name, 'category' => 'Formaggi', 'supplier' => $sup, 'purchaseUnit' => 'kg', 'packageContent' => '1', 'packageUnit' => 'kg', 'usageUnit' => 'g',
            'initialPrice' => $date ? ['packagePrice' => $price, 'validFrom' => $date] : null,
        ])))['id'];
        $vecchio = $mk('Gorgonzola dolce vaschetta', 'Caseificio Rossi', '2026-10-02');
        $nuovo = $mk('Gorgonzola piccante', 'Marr', '2026-11-20');
        $senza = $mk('Gorgonzola alto', 'Marr', null);
        $pref = $mk('Gorgonzola dolce DOP', 'Marr', '2026-09-01');
        $mk('Grana Padano', 'Marr', '2026-11-25');

        $v0 = DB::table('ingredients')->where('id', $pref)->value('lock_version');
        $this->assertTrue($this->ok($a->put("/api/ingredients/{$pref}/favorite", ['favorite' => true]))['favorite']);
        $this->assertSame($v0, DB::table('ingredients')->where('id', $pref)->value('lock_version'), 'la stellina non crea conflitti di modifica');

        $list = $this->ok($a->get('/api/ingredients?q=gorg&sort=picker'))['data'];
        $this->assertSame([$pref, $nuovo, $vecchio, $senza], array_column($list, 'id'));
        $this->assertTrue($list[0]['favorite']);
        $this->assertSame('2026-11-20', $list[1]['lastPurchaseAt']);
        $this->assertSame('Marr', $list[1]['supplier']);
        $this->assertNull($list[3]['lastPurchaseAt']);

        $only = $this->ok($a->get('/api/ingredients?favorite=1'))['data'];
        $this->assertSame([$pref], array_column($only, 'id'));
        $this->assertTrue($this->ok($a->get("/api/ingredients/{$pref}"))['favorite']);

        $o = $this->loginAs('o@fav.test');
        $this->assertSame(403, $o->put("/api/ingredients/{$nuovo}/favorite", ['favorite' => true])->status);
        $this->ok($a->put("/api/ingredients/{$pref}/favorite", ['favorite' => false]));
        $this->assertSame([], $this->ok($a->get('/api/ingredients?favorite=1'))['data']);
    }

    public function test_unione_dei_doppioni_conserva_la_stellina(): void
    {
        $c = $this->createCompany('Momy');
        $this->addMember($c, $this->createUser('m@fav.test', 'M'), 'admin');
        $a = $this->loginAs('m@fav.test');
        $mk = fn (string $name) => $this->ok($a->post('/api/ingredients', ['name' => $name, 'category' => 'Carne', 'supplier' => 'Marr', 'purchaseUnit' => 'kg', 'packageContent' => '1', 'packageUnit' => 'kg', 'usageUnit' => 'g']))['id'];
        $keep = $mk('ALI DI POLLO SV');
        $dup = $mk('ali di pollo');
        $this->ok($a->put("/api/ingredients/{$dup}/favorite", ['favorite' => true]));
        $this->ok($a->post('/api/ingredients/merge', ['groups' => [['keepId' => $keep, 'mergeIds' => [$dup]]]]));
        $this->assertSame(1, (int) DB::table('ingredients')->where('id', $keep)->value('favorite'));
    }
}
