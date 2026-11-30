<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\ApiClient;
use Tests\TestCase;

/** NUOVO — anagrafica del locale (D38): scheda azienda del superadmin e «Dati del locale» del titolare. */
class CompanyProfileTest extends TestCase
{
    private string $trattoria;

    protected function setUp(): void
    {
        parent::setUp();
        $this->trattoria = $this->createCompany('Trattoria');
        $this->createUser('super@example.test', 'Super Admin', true);
        $this->addMember($this->trattoria, $this->createUser('mario@example.test', 'Mario Rossi'), 'admin');
        $this->addMember($this->trattoria, $this->createUser('cuoco@example.test', 'Cuoco'), 'operator');
    }

    public function test_nuova_azienda_con_telefono_e_citta_e_scheda(): void
    {
        $s = $this->loginAs('super@example.test');
        $out = $this->ok($s->post('/api/platform/companies', ['name' => 'Bar Centrale', 'adminName' => 'Ugo Ughi', 'adminEmail' => 'ugo@bar.test', 'phone' => '011 123456', 'city' => 'Torino']));
        $c = $this->ok($s->get("/api/platform/companies/{$out['id']}"));
        $this->assertSame('011 123456', $c['profile']['phone']);
        $this->assertSame('Torino', $c['profile']['city']);
        $this->assertNull($c['origin']);
        $this->assertSame('ugo@bar.test', $c['pendingAdminInvitations'][0]['email']);
        $this->assertSame(422, $s->post('/api/platform/companies', ['name' => 'X Bar', 'adminName' => 'Ugo Ughi', 'adminEmail' => 'u2@bar.test', 'phone' => 'chiamami'])->status);

        $this->ok($s->patch("/api/platform/companies/{$out['id']}", ['address' => 'Via Roma 1', 'postalCode' => '10121', 'province' => 'to', 'phone' => '']));
        $c = $this->ok($s->get("/api/platform/companies/{$out['id']}"));
        $this->assertSame(['phone' => null, 'address' => 'Via Roma 1', 'city' => 'Torino', 'postalCode' => '10121', 'province' => 'TO'], $c['profile']);
        $this->assertNotNull($c['profileUpdatedAt']);
        $this->assertSame(403, $this->loginAs('mario@example.test')->get("/api/platform/companies/{$out['id']}")->status);
    }

    public function test_il_titolare_modifica_i_dati_del_locale(): void
    {
        $m = $this->loginAs('mario@example.test');
        $this->ok($m->patch('/api/companies/current', ['name' => 'Trattoria da Mario', 'phone' => '+39 333 1234567', 'city' => 'Asti', 'province' => 'at']));
        $c = $this->ok($m->get('/api/companies/current'));
        $this->assertSame('Trattoria da Mario', $c['name']);
        $this->assertSame(['phone' => '+39 333 1234567', 'address' => null, 'city' => 'Asti', 'postalCode' => null, 'province' => 'AT'], $c['profile']);
        $this->ok($m->patch('/api/companies/current', ['name' => 'Trattoria da Mario']));
        $this->assertSame('Asti', $this->ok($m->get('/api/companies/current'))['profile']['city'], 'solo il nome: il resto non cambia');
        $this->assertSame(403, $this->loginAs('cuoco@example.test')->patch('/api/companies/current', ['city' => 'X'])->status);
        $s = $this->loginAs('super@example.test');
        $this->assertSame('Asti', $this->ok($s->get("/api/platform/companies/{$this->trattoria}"))['profile']['city'], 'il superadmin vede i dati scritti dal titolare');
    }

    public function test_dati_della_richiesta_approvata_passano_all_azienda(): void
    {
        $guest = new ApiClient($this);
        $this->ok($guest->post('/api/public/signup-requests', ['businessName' => 'Pizzeria Luigi', 'contactName' => 'Luigi Bianchi', 'email' => 'luigi@example.test', 'phone' => '333 9998887', 'city' => 'Alba', 'message' => 'Chiamatemi di sera']));
        $s = $this->loginAs('super@example.test');
        $req = $this->ok($s->get('/api/platform/signup-requests'))['data'][0];
        $co = $this->ok($s->post("/api/platform/signup-requests/{$req['id']}/approve", ['sendEmail' => false]));
        $c = $this->ok($s->get("/api/platform/companies/{$co['id']}"));
        $this->assertSame(['333 9998887', 'Alba'], [$c['profile']['phone'], $c['profile']['city']]);
        $this->assertSame('request', $c['origin']['kind']);
        $this->assertSame('Chiamatemi di sera', $c['origin']['message']);
        $this->assertSame('Luigi Bianchi', $c['origin']['contactName']);
    }

    public function test_recupero_dalle_richieste_gia_approvate(): void
    {
        // simula un'azienda approvata prima della migrazione (senza anagrafica)
        DB::table('signup_requests')->insert(['id' => (string) \Illuminate\Support\Str::uuid(), 'business_name' => 'Trattoria', 'contact_name' => 'Mario', 'email' => 'm@x.test', 'phone' => '0141 22', 'city' => 'Asti', 'status' => 'approved', 'company_id' => $this->trattoria, 'created_at' => now()]);
        DB::table('companies')->where('id', $this->trattoria)->update(['phone' => null, 'city' => 'Già scritta']);
        $this->assertSame(1, \App\Support\CompanyProfile::backfillFromRequests());
        $row = DB::table('companies')->where('id', $this->trattoria)->first();
        $this->assertSame(['0141 22', 'Già scritta'], [$row->phone, $row->city], 'non sovrascrive');
    }
}
