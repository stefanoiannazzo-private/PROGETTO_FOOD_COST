<?php

namespace Tests\Feature;

use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\ApiClient;
use Tests\TestCase;

/** NUOVO (D47) — ricezione automatica delle fatture da Namirial, Aruba e Fatture in Cloud (chiamate simulate). */
class EInvoiceConnectionsTest extends TestCase
{
    private ApiClient $a;

    private string $company;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->company = $this->createCompany('Trattoria Provider');
        $this->addMember($this->company, $this->createUser('admin@prov.test', 'Admin'), 'admin');
        $this->addMember($this->company, $this->createUser('man@prov.test', 'Man'), 'manager', ['imports.manage']);
        $this->a = $this->loginAs('admin@prov.test');
    }

    private static function xml(string $number): string
    {
        $x = (string) file_get_contents(base_path('tests/fixtures/invoices/IT01234567890_00001.xml'));

        return str_replace('<Numero>FT/1234</Numero>', "<Numero>{$number}</Numero>", $x);
    }

    private static function soap(string $inner): string
    {
        return '<s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/"><s:Body>'.$inner.'</s:Body></s:Envelope>';
    }

    private function fakeNamirial(bool $badPassword = false): void
    {
        Http::fake(function (HttpRequest $r) use ($badPassword) {
            if (! str_contains($r->url(), 'fppa.solutiondocondemand.com')) {
                return Http::response('', 404);
            }
            $action = $r->header('SOAPAction')[0] ?? '';
            if ($badPassword) {
                return Http::response(self::soap('<s:Fault><faultcode>s:Client</faultcode><faultstring>Password non valida</faultstring></s:Fault>'), 500);
            }
            if (str_contains($action, 'GetElectronicInvoices')) {
                $d = fn ($id) => "<a:DatiFattura><a:IdSdi>{$id}</a:IdSdi><a:MittenteFattura>Caseificio</a:MittenteFattura><a:NomeFile>IT01234567890_{$id}.xml.p7m</a:NomeFile></a:DatiFattura>";

                return Http::response(self::soap('<GetElectronicInvoicesResponse xmlns="http://www.2csolution.it/FatturaPassivaPA/V1.0"><GetElectronicInvoicesResult xmlns:a="http://2csolution.it/FatturaPassivaPA/DTO/V1.0">'.$d(111).$d(222).'</GetElectronicInvoicesResult></GetElectronicInvoicesResponse>'));
            }
            if (str_contains($action, 'GetFatturaDisinbustata')) {
                preg_match('/<ns:idSdi>(\d+)</', $r->body(), $m);

                return Http::response(self::soap('<GetFatturaDisinbustataResponse xmlns="http://www.2csolution.it/FatturaPassivaPA/V1.0"><GetFatturaDisinbustataResult xmlns:a="http://2csolution.it/FatturaPassivaPA/DTO/V1.0"><a:FileFattura>'.base64_encode(self::xml('NAM-'.$m[1])).'</a:FileFattura></GetFatturaDisinbustataResult></GetFatturaDisinbustataResponse>'));
            }

            return Http::response('', 400);
        });
    }

    public function test_namirial_collega_scarica_e_non_riscarica(): void
    {
        $this->fakeNamirial();
        // solo l'amministratore collega
        $m = $this->loginAs('man@prov.test');
        $this->assertSame(403, $m->put('/api/supplier-invoices/connections/namirial', ['customerCode' => 'C1', 'password' => 'segreta1', 'officeCode' => 'T04ZHR3'])->status);

        $res = $this->ok($this->a->put('/api/supplier-invoices/connections/namirial', [
            'customerCode' => 'C1', 'password' => 'segreta1', 'officeCode' => 't04zhr3', 'syncFrom' => date('Y-m-d', strtotime('-10 days')),
        ]));
        $this->assertTrue($res['connection']['connected']);
        $this->assertSame('Codice cliente C1', $res['connection']['account']);
        $this->assertArrayNotHasKey('password', $res['connection']['hints']);
        // credenziali cifrate nel database
        $row = DB::table('einvoice_connections')->where('company_id', $this->company)->first();
        $this->assertStringNotContainsString('segreta1', (string) $row->credentials);
        // la password viaggia in base64 nel corpo SOAP
        Http::assertSent(fn ($r) => str_contains($r->body(), '<w:Password>'.base64_encode('segreta1').'</w:Password>') && str_contains($r->body(), 'T04ZHR3'));

        // la prima lettura parte subito dall'interfaccia
        $first = $this->ok($this->a->post('/api/supplier-invoices/connections/namirial/sync'));
        $this->assertSame(2, $first['result']['created']);
        // NUOVO (D48): arrivate dal provider = importate subito, senza conferme
        $this->assertSame(2, $first['result']['auto']['invoices']);
        $this->assertSame(['applied'], DB::table('supplier_invoices')->where('company_id', $this->company)->distinct()->pluck('status')->all());
        $list = $this->ok($this->a->get('/api/supplier-invoices'))['data'];
        $this->assertCount(2, $list);
        $this->assertSame(['namirial', 'namirial'], array_column($list, 'source'));
        $this->assertEqualsCanonicalizing(['NAM-111', 'NAM-222'], array_column($list, 'number'));

        // «Leggi ora» subito dopo: troppo presto
        $this->assertSame(422, $m->post('/api/supplier-invoices/connections/namirial/sync')->status);
        DB::table('einvoice_connections')->update(['last_sync_at' => '2020-01-01 00:00:00.000']);
        $r = $this->ok($m->post('/api/supplier-invoices/connections/namirial/sync'));
        $this->assertSame(0, $r['result']['created']); // già viste: non si riscaricano
        $this->assertSame(2, $r['connection']['totalCount']);
        $this->assertCount(2, DB::table('supplier_invoices')->where('company_id', $this->company)->get());

        // scollega: le fatture restano
        $this->ok($this->a->del('/api/supplier-invoices/connections/namirial'));
        $this->assertSame(0, DB::table('einvoice_connections')->count());
        $this->assertSame(2, DB::table('supplier_invoices')->where('company_id', $this->company)->count());
    }

    public function test_namirial_credenziali_errate(): void
    {
        $this->fakeNamirial(true);
        $r = $this->a->put('/api/supplier-invoices/connections/namirial', ['customerCode' => 'C1', 'password' => 'xx', 'officeCode' => 'T04ZHR3']);
        $this->assertSame(422, $r->status);
        $this->assertStringContainsString('Credenziali Namirial non valide', $r->body['error']['message'] ?? json_encode($r->body));
        $this->assertSame(0, DB::table('einvoice_connections')->count());
    }

    public function test_aruba_token_riusato_e_limite_di_accesso(): void
    {
        $signins = 0;
        Http::fake(function (HttpRequest $r) use (&$signins) {
            if (str_contains($r->url(), '/auth/signin')) {
                $signins++;

                return Http::response(['access_token' => 'tok', 'refresh_token' => 'ref', 'expires_in' => 1800]);
            }
            if (str_contains($r->url(), 'findByUsername')) {
                return Http::response(['errorCode' => '', 'content' => [['filename' => 'IT01234567890_ab1.xml', 'sender' => ['description' => 'Caseificio']]], 'last' => true, 'totalPages' => 1]);
            }
            if (str_contains($r->url(), 'getByFilename')) {
                return Http::response(['file' => base64_encode(self::xml('ARU-1')), 'filename' => 'IT01234567890_ab1.xml']);
            }

            return Http::response([], 404);
        });
        $this->assertSame(422, $this->a->put('/api/supplier-invoices/connections/aruba', ['username' => 'u', 'password' => 'p', 'vat' => '123'])->status);
        $this->ok($this->a->put('/api/supplier-invoices/connections/aruba', ['username' => 'utente', 'password' => 'pw', 'vat' => 'IT 01234567890']));
        Http::assertSent(fn ($r) => str_contains($r->url(), 'vatcodeReceiver=01234567890') && $r->hasHeader('Authorization', 'Bearer tok'));
        $this->ok($this->a->post('/api/supplier-invoices/connections/aruba/sync'));
        $this->assertSame(1, $signins); // il token della prova viene riusato
        $inv = DB::table('supplier_invoices')->where('company_id', $this->company)->first();
        $this->assertSame(['ARU-1', 'aruba'], [$inv->number, $inv->source]);

        // token scaduto e un altro accesso appena fatto (un accesso al minuto per IP): si riprova dopo, senza errore di credenziali
        $c = DB::table('einvoice_connections')->first();
        $state = \App\Services\EInvoices\Connections::decrypt($c->state);
        $state['accessExpires'] = time() - 10;
        DB::table('einvoice_connections')->update(['state' => \App\Services\EInvoices\Connections::encrypt($state)]);
        Cache::put('einvoice:aruba:signin', 1, 61);
        $res = \App\Services\EInvoices\Connections::sync($c->id);
        $this->assertStringContainsString('un accesso al minuto', (string) $res['error']);
        $this->assertSame('active', DB::table('einvoice_connections')->value('status'));
    }

    public function test_fatture_in_cloud_oauth_e_lettura(): void
    {
        config(['foodcost.einvoice.fic_client_id' => 'cid', 'foodcost.einvoice.fic_client_secret' => 'sec']);
        Http::fake([
            'api-v2.fattureincloud.it/oauth/token' => Http::response(['access_token' => 'a/1', 'refresh_token' => 'r/1', 'expires_in' => 86400]),
            'api-v2.fattureincloud.it/user/companies' => Http::response(['data' => ['companies' => [['id' => 77, 'name' => 'Trattoria SRL']]]]),
            'api-v2.fattureincloud.it/c/77/received_documents/pending*' => Http::response(['data' => [], 'last_page' => 1]),
            'api-v2.fattureincloud.it/c/77/received_documents/5?*' => Http::response(['data' => ['id' => 5, 'attachment_url' => 'https://files.fattureincloud.it/x/5']]),
            'api-v2.fattureincloud.it/c/77/received_documents?*' => Http::response(['data' => [
                ['id' => 5, 'e_invoice' => true, 'entity' => ['name' => 'Caseificio']],
                ['id' => 6, 'e_invoice' => false],
            ], 'last_page' => 1]),
            'files.fattureincloud.it/*' => Http::response(self::xml('FIC-5'), 200, ['Content-Disposition' => 'attachment; filename="IT01234567890_f5.xml"']),
        ]);
        $list = $this->ok($this->a->get('/api/supplier-invoices/connections'));
        $this->assertTrue($list['canManage']);
        $url = $this->ok($this->a->post('/api/supplier-invoices/connections/fic/authorize', []))['url'];
        $this->assertStringStartsWith('https://api-v2.fattureincloud.it/oauth/authorize?', $url);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
        $this->assertSame('received_documents:r', $q['scope']);

        // state sbagliato
        $bad = $this->get('/api/public/einvoice/fic/callback?code=c/1&state='.explode('.', $q['state'])[0].'.altro');
        $this->assertStringContainsString('esito=scaduto', (string) $bad->headers->get('Location'));

        $ok = $this->get('/api/public/einvoice/fic/callback?code=c/1&state='.urlencode($q['state']));
        $this->assertStringContainsString('esito=ok', (string) $ok->headers->get('Location'));
        $view = $this->ok($this->a->get('/api/supplier-invoices/connections'))['data'];
        $fic = array_values(array_filter($view, fn ($v) => $v['provider'] === 'fic'))[0];
        $this->assertSame(['active', 'Trattoria SRL'], [$fic['status'], $fic['account']]);

        $this->ok($this->a->post('/api/supplier-invoices/connections/fic/sync'));
        $inv = DB::table('supplier_invoices')->where('company_id', $this->company)->get();
        $this->assertCount(1, $inv); // il documento non elettronico è saltato
        $this->assertSame(['FIC-5', 'fic'], [$inv[0]->number, $inv[0]->source]);
        Http::assertSent(fn ($r) => str_contains($r->url(), 'oauth/token') && $r['client_secret'] === 'sec' && $r['grant_type'] === 'authorization_code');
    }

    public function test_il_cron_accoda_le_letture(): void
    {
        $this->fakeNamirial();
        $this->ok($this->a->put('/api/supplier-invoices/connections/namirial', ['customerCode' => 'C1', 'password' => 'segreta1', 'officeCode' => 'T04ZHR3']));
        DB::table('jobs')->delete();
        config(['foodcost.cron_key' => 'k1']);
        $this->ok($this->client()->get('/api/cron?k=k1'));
        $this->assertSame(2, DB::table('supplier_invoices')->where('company_id', $this->company)->count());
        // un'ora non è passata: il cron successivo non accoda nulla
        $this->ok($this->client()->get('/api/cron?k=k1'));
        $this->assertSame(0, DB::table('jobs')->where('type', 'einvoice.sync')->where('status', 'queued')->count());
    }

    public function test_aruba_errore_deleghe_riprova_senza_filtro(): void
    {
        Http::fake(function (HttpRequest $r) {
            if (str_contains($r->url(), '/auth/signin')) {
                return Http::response(['access_token' => 'tok', 'refresh_token' => 'ref', 'expires_in' => 1800]);
            }
            if (str_contains($r->url(), 'findByUsername')) {
                return str_contains($r->url(), 'vatcodeReceiver')
                    ? Http::response(['errorCode' => '0093', 'errorDescription' => 'Errore deleghe utente'])
                    : Http::response(['errorCode' => '', 'content' => [], 'last' => true, 'totalPages' => 1]);
            }

            return Http::response([], 404);
        });
        $this->ok($this->a->put('/api/supplier-invoices/connections/aruba', ['username' => 'utente', 'password' => 'pw', 'vat' => '01234567890']));
        $state = \App\Services\EInvoices\Connections::decrypt(DB::table('einvoice_connections')->value('state'));
        $this->assertTrue($state['noReceiverFilter']);
    }
}
