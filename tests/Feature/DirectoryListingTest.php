<?php

namespace Tests\Feature;

use Tests\TestCase;

/** NUOVO (D42) — requisiti per la pubblicazione nelle directory di Claude e ChatGPT. */
class DirectoryListingTest extends TestCase
{
    public function test_token_openai_e_contatti_assistenza(): void
    {
        $this->assertSame(404, $this->get('/.well-known/openai-apps-challenge')->getStatusCode(), 'senza token: 404');

        $this->createUser('root@dir.test', 'Root', true);
        $s = $this->loginAs('root@dir.test');
        $this->assertSame(422, $s->put('/api/platform/site-settings', ['supportEmail' => 'non-una-mail'])->status);
        $this->assertSame(422, $s->put('/api/platform/site-settings', ['openaiChallenge' => 'con spazi dentro'])->status);
        $this->ok($s->put('/api/platform/site-settings', ['supportEmail' => 'assistenza@esempio.test', 'openaiChallenge' => 'tok_ABC-123.xyz']));

        $set = $this->ok($s->get('/api/platform/site-settings'));
        $this->assertSame('assistenza@esempio.test', $set['supportEmail']);
        $this->assertSame('tok_ABC-123.xyz', $set['openaiChallenge']);

        $r = $this->get('/.well-known/openai-apps-challenge');
        $r->assertOk();
        $this->assertSame('tok_ABC-123.xyz', $r->getContent());
        $this->assertStringStartsWith('text/plain', $r->headers->get('Content-Type'));

        $pub = $this->ok($this->client()->get('/api/public/site'));
        $this->assertSame('assistenza@esempio.test', $pub['supportEmail']);
        $this->assertArrayNotHasKey('openaiChallenge', $pub, 'il token non serve al sito pubblico');

        // svuotando il campo il percorso torna 404
        $this->ok($s->put('/api/platform/site-settings', ['openaiChallenge' => '']));
        $this->assertSame(404, $this->get('/.well-known/openai-apps-challenge')->getStatusCode());
    }

    public function test_strumenti_di_scrittura_dichiarati_come_modifiche(): void
    {
        foreach ([...\App\Mcp\ReadTools::all(), ...\App\Mcp\WriteTools::all()] as $tool) {
            $d = $tool->definition(false);
            $a = $d['annotations'];
            $this->assertNotEmpty($d['title'], $tool->name.' senza titolo');
            if ($a['readOnlyHint']) {
                $this->assertFalse($a['destructiveHint'], $tool->name);
            } else {
                $this->assertTrue($a['destructiveHint'], $tool->name.' modifica dati: deve essere destructiveHint');
            }
        }
    }

    public function test_dati_di_esempio_solo_in_azienda_vuota(): void
    {
        $this->createUser('root@dir.test', 'Root', true);
        $s = $this->loginAs('root@dir.test');
        $co = $this->createCompany('Locale per revisori');
        $r = $this->ok($s->post("/api/platform/companies/{$co}/demo-data"));
        $this->assertSame(24, $r['products']);
        $this->assertSame([], $r['skipped']);
        $this->assertSame(7, \Illuminate\Support\Facades\DB::table('recipes')->where('company_id', $co)->count());
        $this->assertSame(2, \Illuminate\Support\Facades\DB::table('ingredient_prices')->join('ingredients as i', 'i.id', '=', 'ingredient_prices.ingredient_id')
            ->where('i.company_id', $co)->where('i.code', 'SAL-GUA')->count());
        $this->assertSame(409, $s->post("/api/platform/companies/{$co}/demo-data")->status, 'una seconda volta no');

        // chi non è superadmin non può
        $u = $this->createUser('tit@dir.test', 'Titolare');
        $other = $this->createCompany('Altro');
        $this->addMember($other, $u, 'admin');
        $this->assertSame(403, $this->loginAs('tit@dir.test')->post("/api/platform/companies/{$other}/demo-data")->status);
    }
}
