<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** NUOVO (R31) — «Formati da controllare»: pezzi scritti nel nome ma registrati in un altro modo. */
class FormatCheckTest extends TestCase
{
    public function test_propone_e_corregge_il_formato(): void
    {
        $c = $this->createCompany('Bar Momy');
        $this->addMember($c, $this->createUser('a@fmt.test', 'A'), 'admin');
        $a = $this->loginAs('a@fmt.test');
        $mk = fn (string $name, string $content, string $unit, string $purchase, string $price) => $this->ok($a->post('/api/ingredients', [
            'code' => substr(md5($name), 0, 8), 'name' => $name, 'category' => 'Pasticceria', 'supplier' => 'Nuova Cogea', 'purchaseUnit' => $purchase,
            'packageContent' => $content, 'packageUnit' => $unit, 'usageUnit' => $unit === 'pz' ? 'pz' : 'g',
            'initialPrice' => ['packagePrice' => $price, 'validFrom' => '2026-11-01'],
        ]))['id'];
        $rdb = $mk('Rdb Sup.alb.melange Gr90 P48', '90', 'g', 'confezione', '34.69');   // letto come 90 g: 385 €/kg
        $croiss = $mk('Dlf Croiss.integr.top G80 P56', '1', 'pz', 'confezione', '45.42'); // 1 pezzo senza peso
        $ok = $mk('Passata di pomodoro 700G', '700', 'g', 'confezione', '1.20');          // giusto
        $kg = $mk('Salsiccia PZ 10', '1', 'kg', 'kg', '9.00');                             // venduta a peso: si ignora
        DB::table('invoice_line_maps')->insert(['id' => (string) \Illuminate\Support\Str::uuid(), 'company_id' => $c, 'supplier_vat' => 'IT1', 'match_key' => 'k1',
            'action' => 'product', 'ingredient_id' => $rdb, 'mode' => 'conf', 'package_content' => '90', 'package_unit' => 'g', 'purchase_unit' => 'confezione']);

        $list = collect($this->ok($a->get('/api/ingredients/format-check'))['data'])->keyBy('id');
        $this->assertEqualsCanonicalizing([$rdb, $croiss], $list->keys()->all());
        $this->assertSame('single_piece', $list[$rdb]['proposed']['reason']);
        $this->assertSame(48, $list[$rdb]['proposed']['count']);
        $this->assertSame('385.4444', $list[$rdb]['price']['now']['value']);   // €/kg di oggi
        $this->assertSame('0.7227', $list[$rdb]['price']['perPiece']);
        $this->assertSame('8.0301', $list[$rdb]['price']['perKg']);
        $this->assertSame('pieces', $list[$croiss]['proposed']['reason']);

        $r = $this->ok($a->post('/api/ingredients/format-fix', ['ids' => [$rdb, $croiss, $ok, $kg]]));
        $this->assertSame(2, $r['fixed']);
        $i = DB::table('ingredients')->where('id', $rdb)->first();
        $this->assertSame(['48', 'pz', '0.09'], [Str($i->package_content), $i->package_unit, Str($i->unit_weight_kg)]);
        $p = DB::table('ingredient_prices')->where('ingredient_id', $rdb)->first();
        $this->assertSame(['34.69', '48', 'pz'], [Str($p->package_price), Str($p->package_content), $p->package_unit]); // stesso importo
        $this->assertSame(['48', 'pz'], [Str(DB::table('invoice_line_maps')->where('ingredient_id', $rdb)->value('package_content')), DB::table('invoice_line_maps')->where('ingredient_id', $rdb)->value('package_unit')]);
        $this->assertSame('0.08', Str(DB::table('ingredients')->where('id', $croiss)->value('unit_weight_kg')));
        $this->assertSame('700', Str(DB::table('ingredients')->where('id', $ok)->value('package_content')));
        $this->assertSame([], $this->ok($a->get('/api/ingredients/format-check'))['data']);
    }
}

function Str($v): string
{
    return rtrim(rtrim((string) $v, '0'), '.');
}
