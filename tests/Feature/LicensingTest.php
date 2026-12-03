<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** NUOVO — servizi inclusi, scadenza con tolleranza e blocco totale. */
class LicensingTest extends TestCase
{
    private function setLicense(string $cid, array $modules, ?string $endsOn): void
    {
        DB::table('company_licenses')->where('company_id', $cid)->update(['modules' => json_encode($modules), 'ends_on' => $endsOn]);
    }

    public function test_servizi_e_scadenza(): void
    {
        $c = $this->createCompany('Trattoria');
        $this->addMember($c, $this->createUser('a@lic.test', 'A'), 'admin');
        $a = $this->loginAs('a@lic.test');
        $today = now('Europe/Rome');

        // solo Food cost: Redditività e Ordini rifiutati, ricette sì
        $this->setLicense($c, ['food_cost'], null);
        $this->assertSame(200, $a->get('/api/recipes')->status);
        $r = $a->get('/api/profitability');
        $this->assertSame(403, $r->status);
        $this->assertSame('module_not_included', $r->body['error']['code']);
        $this->assertSame(403, $a->get('/api/orders/floor')->status);
        $me = $this->ok($a->get('/api/auth/me'));
        $this->assertSame(['food_cost'], $me['license']['modules']);
        $this->assertSame('active', $me['license']['status']);

        // in scadenza tra 10 giorni
        $this->setLicense($c, ['food_cost'], $today->copy()->addDays(10)->format('Y-m-d'));
        $this->assertSame('expiring', $this->ok($a->get('/api/auth/me'))['license']['status']);

        // scaduta da 3 giorni con tolleranza 7: funziona ancora, con avviso
        $this->setLicense($c, ['food_cost'], $today->copy()->subDays(3)->format('Y-m-d'));
        $this->assertSame('grace', $this->ok($a->get('/api/auth/me'))['license']['status']);
        $this->assertSame(200, $a->get('/api/recipes')->status);

        // oltre la tolleranza: blocco totale, ma accesso e assistenza restano
        $this->setLicense($c, ['food_cost'], $today->copy()->subDays(8)->format('Y-m-d'));
        $r = $a->get('/api/recipes');
        $this->assertSame(402, $r->status);
        $this->assertSame('license_expired', $r->body['error']['code']);
        $this->assertSame(402, $a->get('/api/users')->status);
        $this->assertSame('blocked', $this->ok($a->get('/api/auth/me'))['license']['status']);
        $this->assertSame(200, $a->get('/api/support/tickets')->status);

        // tolleranza dell'azienda più lunga: di nuovo in funzione
        DB::table('companies')->where('id', $c)->update(['license_grace_days' => 30]);
        $this->assertSame(200, $a->get('/api/recipes')->status);
    }

    public function test_assisti_vede_tutto(): void
    {
        $c = $this->createCompany('Bar');
        $this->setLicense($c, ['food_cost'], now('Europe/Rome')->subDays(60)->format('Y-m-d'));
        $this->createUser('root@lic.test', 'Root', true);
        $s = $this->loginAs('root@lic.test');
        $this->ok($s->post("/api/auth/company", ["companyId" => $c]));
        $this->assertSame(200, $s->get('/api/recipes')->status);
        $this->assertSame(200, $s->get('/api/profitability')->status);
    }

    public function test_console_modelli_licenze_e_incassi(): void
    {
        $this->createUser('root@lic2.test', 'Root', true);
        $s = $this->loginAs('root@lic2.test');
        $plans = $this->ok($s->get('/api/platform/licenses/plans'));
        $this->assertCount(count(\App\Support\Modules::keys()), $plans['modules'], 'ogni servizio del catalogo compare nei modelli');
        $this->assertContains('trial', array_column($plans['data'], 'kind'));

        // modello annuale con solo Redditività: Food cost aggiunto da solo
        $pid = $this->ok($s->post('/api/platform/licenses/plans', ['name' => 'Redditività annuale', 'durationMonths' => 12, 'price' => '590', 'modules' => ['profitability']]))['id'];
        $plan = collect($this->ok($s->get('/api/platform/licenses/plans'))['data'])->firstWhere('id', $pid);
        $this->assertSame(['food_cost', 'profitability'], $plan['modules']);
        $this->assertSame(422, $s->post('/api/platform/licenses/plans', ['name' => 'Senza durata', 'price' => '10', 'modules' => ['orders']])->status);

        // nuova azienda: prova gratuita di 30 giorni
        $cid = $this->ok($s->post('/api/platform/companies', ['name' => 'Osteria Nuova', 'adminName' => 'Mario', 'adminEmail' => 'mario@osteria.test']))['id'];
        $l = $this->ok($s->get("/api/platform/companies/{$cid}/licenses"));
        $this->assertSame('trial', $l['periods'][0]['kind']);
        $this->assertSame(now('Europe/Rome')->addDays(29)->format('Y-m-d'), $l['periods'][0]['endsOn']);
        $this->assertNull($l['periods'][0]['paymentStatus']);

        // licenza a pagamento dal 1/12 con prezzo concordato: DA PAGARE, poi PAGATO, poi rinnovo → RINNOVATO e nuovo periodo
        $lid = $this->ok($s->post("/api/platform/companies/{$cid}/licenses", ['planId' => $pid, 'startsOn' => '2026-12-01', 'price' => '490']))['id'];
        $p = collect($this->ok($s->get("/api/platform/companies/{$cid}/licenses"))['periods'])->firstWhere('id', $lid);
        $this->assertSame(['2026-12-01', '2027-11-30', 'da_pagare', '597.80'], [$p['startsOn'], $p['endsOn'], $p['paymentStatus'], $p['total']]);
        $this->ok($s->put("/api/platform/licenses/{$lid}", ['paymentStatus' => 'pagato', 'paymentMethod' => 'Bonifico']));
        $r = $this->ok($s->post("/api/platform/licenses/{$lid}/renew"));
        $this->assertSame('2027-12-01', $r['startsOn']);
        $periods = collect($this->ok($s->get("/api/platform/companies/{$cid}/licenses"))['periods'])->keyBy('id');
        $this->assertSame('rinnovato', $periods[$lid]['paymentStatus']);
        $this->assertNotNull($periods[$lid]['paidOn']);
        $this->assertSame(['da_pagare', '490.00'], [$periods[$r['id']]['paymentStatus'], $periods[$r['id']]['price']]);

        $pay = $this->ok($s->get('/api/platform/licenses/payments'));
        $this->assertCount(2, $pay['data']);
        $this->assertSame(597.8, $pay['totals']['toCollect']);
        $this->assertStringContainsString('Osteria Nuova', (string) $s->get('/api/platform/licenses/payments?format=csv')->raw->getContent());

        // tolleranza generale e dell'azienda
        $this->ok($s->put('/api/platform/licenses/settings', ['graceDays' => 10]));
        $this->assertSame(10, $this->ok($s->get("/api/platform/companies/{$cid}/licenses"))['graceDays']);
        $this->ok($s->put("/api/platform/companies/{$cid}/license-grace", ['graceDays' => 3]));
        $this->assertSame(3, $this->ok($s->get("/api/platform/companies/{$cid}/licenses"))['graceDays']);

        // il titolare non può usare la console
        $c2 = $this->createCompany('Altro');
        $this->addMember($c2, $this->createUser('t@lic2.test', 'T'), 'admin');
        $t = $this->loginAs('t@lic2.test');
        $this->assertSame(403, $t->get('/api/platform/licenses/plans')->status);
        $this->assertSame('Fondatori', $this->ok($t->get('/api/license'))['state']['planName']);
    }
}
