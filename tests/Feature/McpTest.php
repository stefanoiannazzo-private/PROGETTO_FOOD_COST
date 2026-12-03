<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\ApiClient;
use Tests\TestCase;

/** NUOVO (D41) — Assistente AI: OAuth 2.1 (DCR + PKCE + consenso) e server MCP con gli strumenti in lettura. */
class McpTest extends TestCase
{
    private string $company;

    private ApiClient $admin;

    private string $sugo;

    private string $pizza;

    private string $guanciale;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->createCompany('Pizzeria Assistente');
        $this->addMember($this->company, $this->createUser('admin@mcp.test', 'Anna Admin'), 'admin');
        $this->addMember($this->company, $this->createUser('op@mcp.test', 'Olga Operatrice'), 'operator');
        $this->admin = $this->loginAs('admin@mcp.test');
        $this->guanciale = $this->ok($this->admin->post('/api/ingredients', ['code' => 'GUA', 'name' => 'Guanciale', 'supplier' => 'Marr', 'packageContent' => '1', 'packageUnit' => 'kg', 'usageUnit' => 'g', 'initialPrice' => ['packagePrice' => '10', 'validFrom' => '2026-01-01']]))['id'];
        $far = $this->ok($this->admin->post('/api/ingredients', ['code' => 'FAR', 'name' => 'Farina', 'supplier' => 'Molino', 'packageContent' => '1', 'packageUnit' => 'kg', 'usageUnit' => 'g', 'initialPrice' => ['packagePrice' => '2', 'validFrom' => '2026-01-01']]))['id'];
        $this->ok($this->admin->post('/api/ingredients', ['code' => 'GUA2', 'name' => 'Guanciale stagionato', 'supplier' => 'Salumificio', 'packageContent' => '1', 'packageUnit' => 'kg', 'usageUnit' => 'g', 'initialPrice' => ['packagePrice' => '15', 'validFrom' => '2026-02-01']]));
        // sugo: 1 kg di guanciale → 2 kg di sugo; pizza: 1 kg di farina + 1 kg di sugo, 10 porzioni
        $this->sugo = $this->ok($this->admin->post('/api/recipes', ['code' => 'SUGO', 'title' => 'Sugo all’amatriciana', 'status' => 'active', 'revision' => [
            'finalWeightKg' => '2', 'components' => [['kind' => 'ingredient', 'ingredientId' => $this->guanciale, 'quantity' => '1', 'unit' => 'kg']],
        ]]))['id'];
        $this->pizza = $this->ok($this->admin->post('/api/recipes', ['code' => 'PAMA', 'title' => 'Pizza amatriciana', 'status' => 'active', 'revision' => [
            'portions' => '10', 'finalWeightKg' => '2',
            'components' => [['kind' => 'ingredient', 'ingredientId' => $far, 'quantity' => '1', 'unit' => 'kg'], ['kind' => 'recipe', 'recipeId' => $this->sugo, 'quantity' => '1', 'unit' => 'kg']],
        ]]))['id'];
        $this->ok($this->admin->put("/api/profitability/prices/{$this->pizza}", ['menuPrice' => '11', 'vatPercent' => '10']));
    }

    /** Collega un client OAuth come farebbe Claude e restituisce i token. */
    private function connect(string $email = 'admin@mcp.test', ?string $companyId = null): array
    {
        $reg = $this->call('POST', '/oauth/register', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode([
            'client_name' => 'Claude', 'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback'], 'token_endpoint_auth_method' => 'none',
            'grant_types' => ['authorization_code', 'refresh_token'], 'response_types' => ['code'],
        ]));
        $this->assertSame(201, $reg->getStatusCode(), (string) $reg->getContent());
        $clientId = $reg->json('client_id');
        $verifier = str_repeat('v', 20).bin2hex(random_bytes(16));
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
        $auth = $this->call('GET', '/oauth/authorize?'.http_build_query([
            'response_type' => 'code', 'client_id' => $clientId, 'redirect_uri' => 'https://claude.ai/api/mcp/auth_callback', 'state' => 'xyz',
            'code_challenge' => $challenge, 'code_challenge_method' => 'S256', 'resource' => config('foodcost.app_url').'/mcp', 'scope' => 'ricettaquadra',
        ]));
        $this->assertSame(302, $auth->getStatusCode());
        $this->assertMatchesRegularExpression('#/autorizza\?r=([0-9a-f-]{36})$#', $auth->headers->get('Location'));
        preg_match('#r=([0-9a-f-]{36})#', $auth->headers->get('Location'), $m);
        $user = $this->loginAs($email);
        $info = $this->ok($user->get("/api/oauth/requests/{$m[1]}"));
        $this->assertSame('Claude', $info['client']['name']);
        $this->assertSame('claude.ai', $info['client']['redirectHost']);
        $ok = $this->ok($user->post("/api/oauth/requests/{$m[1]}/approve", ['companyId' => $companyId ?? $this->company]));
        $this->assertStringStartsWith('https://claude.ai/api/mcp/auth_callback?code=', $ok['redirect']);
        parse_str((string) parse_url($ok['redirect'], PHP_URL_QUERY), $q);
        $this->assertSame('xyz', $q['state']);
        $tok = $this->call('POST', '/oauth/token', [], [], [], ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'], http_build_query([
            'grant_type' => 'authorization_code', 'code' => $q['code'], 'redirect_uri' => 'https://claude.ai/api/mcp/auth_callback', 'client_id' => $clientId, 'code_verifier' => $verifier,
            'resource' => config('foodcost.app_url').'/mcp',
        ]));
        $this->assertSame(200, $tok->getStatusCode(), (string) $tok->getContent());

        return ['client_id' => $clientId, 'code' => $q['code'], 'verifier' => $verifier, ...$tok->json()];
    }

    private function mcp(string $token, string $method, array $params = [], int $id = 1): array
    {
        $r = $this->call('POST', '/mcp', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer '.$token, 'HTTP_ACCEPT' => 'application/json, text/event-stream'],
            json_encode(['jsonrpc' => '2.0', 'id' => $id, 'method' => $method, 'params' => $params ?: new \stdClass()]));
        $this->assertSame(200, $r->getStatusCode(), (string) $r->getContent());

        return $r->json();
    }

    private function tool(string $token, string $name, array $args = []): array
    {
        $r = $this->mcp($token, 'tools/call', ['name' => $name, 'arguments' => $args]);
        $this->assertArrayHasKey('result', $r, json_encode($r));

        return $r['result'];
    }

    public function test_metadati_e_401_senza_token(): void
    {
        $as = $this->get('/.well-known/oauth-authorization-server');
        $as->assertOk();
        $this->assertSame(['S256'], $as->json('code_challenge_methods_supported'));
        $this->assertStringEndsWith('/oauth/register', $as->json('registration_endpoint'));
        $pr = $this->get('/.well-known/oauth-protected-resource/mcp');
        $this->assertStringEndsWith('/mcp', $pr->json('resource'));
        $r = $this->call('POST', '/mcp', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{}}');
        $this->assertSame(401, $r->getStatusCode());
        $this->assertStringContainsString('resource_metadata="', (string) $r->headers->get('WWW-Authenticate'));
        $this->assertSame(401, $this->call('POST', '/mcp', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer rqa_falso'], '{}')->getStatusCode());
        // redirect non registrato: pagina d'errore, nessun reindirizzamento
        $reg = $this->call('POST', '/oauth/register', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode(['client_name' => 'X', 'redirect_uris' => ['https://buono.example/cb']]));
        $bad = $this->call('GET', '/oauth/authorize?'.http_build_query(['response_type' => 'code', 'client_id' => $reg->json('client_id'), 'redirect_uri' => 'https://cattivo.example/cb', 'code_challenge' => str_repeat('a', 43), 'code_challenge_method' => 'S256']));
        $this->assertSame(400, $bad->getStatusCode());
        $this->assertNull($bad->headers->get('Location'));
        // senza PKCE: si torna all'app con l'errore
        $noPkce = $this->call('GET', '/oauth/authorize?'.http_build_query(['response_type' => 'code', 'client_id' => $reg->json('client_id'), 'redirect_uri' => 'https://buono.example/cb', 'state' => 's']));
        $this->assertStringContainsString('error=invalid_request', (string) $noPkce->headers->get('Location'));
        $this->assertSame(400, $this->call('POST', '/oauth/register', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode(['redirect_uris' => ['javascript:alert(1)']]))->getStatusCode());
    }

    public function test_metadati_con_il_nome_usato_dal_client(): void
    {
        $base = parse_url((string) config('foodcost.app_url'));
        $www = 'www.'.preg_replace('/^www\./', '', $base['host']);
        $port = isset($base['port']) ? ':'.$base['port'] : '';
        $r = $this->call('GET', "http://{$www}{$port}/.well-known/oauth-authorization-server");
        $this->assertStringContainsString('://'.$www, $r->json('issuer'));
        $this->assertStringContainsString('://'.$www, $this->call('GET', "http://{$www}{$port}/.well-known/oauth-protected-resource/mcp")->json('resource'));
        // un dominio diverso non viene mai usato
        $this->assertStringNotContainsString('evil.example', $this->call('GET', 'http://evil.example/.well-known/oauth-authorization-server')->json('issuer'));
    }

    public function test_collegamento_completo_e_strumenti(): void
    {
        $t = $this->connect();
        $this->assertStringStartsWith('rqa_', $t['access_token']);
        $init = $this->mcp($t['access_token'], 'initialize', ['protocolVersion' => '2025-06-18', 'capabilities' => new \stdClass(), 'clientInfo' => ['name' => 'test', 'version' => '1']]);
        $this->assertSame('2025-06-18', $init['result']['protocolVersion']);
        $this->assertSame('Ricetta Quadra', $init['result']['serverInfo']['title']);
        $names = array_column($this->mcp($t['access_token'], 'tools/list')['result']['tools'], 'name');
        foreach (['info_locale', 'cerca_prodotti', 'dettaglio_prodotto', 'confronta_prezzi', 'cerca_ricette', 'costo_ricetta', 'simula_variazione_prezzo', 'redditivita', 'variazioni_recenti'] as $n) {
            $this->assertContains($n, $names);
        }

        $info = $this->tool($t['access_token'], 'info_locale');
        $this->assertSame('Pizzeria Assistente', $info['structuredContent']['locale']);
        $this->assertTrue($info['structuredContent']['vede_costi']);

        $p = $this->tool($t['access_token'], 'cerca_prodotti', ['testo' => 'guanc']);
        $this->assertSame(2, $p['structuredContent']['totale']);
        $this->assertSame('Guanciale stagionato', $p['structuredContent']['prodotti'][0]['nome'], 'il comprato più di recente prima');
        $this->assertEquals(15.0, $p['structuredContent']['prodotti'][0]['prezzo']['unitario']);

        $cmp = $this->tool($t['access_token'], 'confronta_prezzi', ['testo' => 'guanciale']);
        $this->assertSame('Guanciale', $cmp['structuredContent']['gruppi'][0]['prodotti'][0]['nome']);
        $this->assertEquals(50.0, $cmp['structuredContent']['gruppi'][0]['prodotti'][1]['differenza_percento']);

        $cost = $this->tool($t['access_token'], 'costo_ricetta', ['ricetta_id' => $this->pizza]);
        $s = $cost['structuredContent'];
        $this->assertEquals(7.0, $s['costo']['totale'], '2 € farina + metà del sugo (10 € / 2)');
        $this->assertEquals(0.7, $s['costo']['porzione']);
        $this->assertEquals(10.0, $s['prezzo_menu']['netto']);
        $this->assertEquals(7.0, $s['prezzo_menu']['food_cost_percento']);
        $this->assertStringContainsString('food cost 7,0%', $cost['content'][0]['text']);

        $sim = $this->tool($t['access_token'], 'simula_variazione_prezzo', ['prodotto_id' => $this->guanciale, 'variazione_percentuale' => 20]);
        $byTitle = collect($sim['structuredContent']['ricette'])->keyBy('titolo');
        $this->assertEquals(12.0, $byTitle['Sugo all’amatriciana']['costo_dopo']);
        $this->assertEquals(8.0, $byTitle['Pizza amatriciana']['costo_dopo'], '+1 € (metà dei 2 € in più del sugo)');
        $this->assertEquals(8.0, $byTitle['Pizza amatriciana']['food_cost_dopo']);
        $this->assertSame(10.0, (float) DB::table('ingredient_prices')->where('ingredient_id', $this->guanciale)->value('package_price'), 'la simulazione non cambia nulla');

        $r = $this->tool($t['access_token'], 'cerca_ricette', ['testo' => 'amatriciana']);
        $this->assertSame(2, $r['structuredContent']['totale']);
        $this->assertNotEmpty($this->tool($t['access_token'], 'redditivita')['structuredContent']['costi_fissi']);
        $err = $this->tool($t['access_token'], 'dettaglio_prodotto', ['prodotto_id' => '00000000-0000-4000-8000-000000000000']);
        $this->assertTrue($err['isError']);
        $miss = $this->tool($t['access_token'], 'costo_ricetta', []);
        $this->assertTrue($miss['isError']);

        // rinnovo con rotazione; il vecchio refresh token riusato chiude tutto
        $ref = $this->call('POST', '/oauth/token', [], [], [], ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'], http_build_query(['grant_type' => 'refresh_token', 'refresh_token' => $t['refresh_token'], 'client_id' => $t['client_id']]));
        $this->assertSame(200, $ref->getStatusCode());
        $new = $ref->json('access_token');
        $this->mcp($new, 'ping');
        $reuse = $this->call('POST', '/oauth/token', [], [], [], ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'], http_build_query(['grant_type' => 'refresh_token', 'refresh_token' => $t['refresh_token'], 'client_id' => $t['client_id']]));
        $this->assertSame(400, $reuse->getStatusCode());
        $this->assertSame(401, $this->call('POST', '/mcp', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer '.$new], '{"jsonrpc":"2.0","id":1,"method":"ping"}')->getStatusCode());
        // il codice non si può riusare
        $again = $this->call('POST', '/oauth/token', [], [], [], ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'], http_build_query(['grant_type' => 'authorization_code', 'code' => $t['code'], 'client_id' => $t['client_id'], 'code_verifier' => $t['verifier']]));
        $this->assertSame(400, $again->getStatusCode());
    }

    public function test_permessi_licenza_e_app_collegate(): void
    {
        $op = $this->connect('op@mcp.test');
        $names = array_column($this->mcp($op['access_token'], 'tools/list')['result']['tools'], 'name');
        $this->assertNotContains('redditivita', $names, 'solo l’amministratore');
        $c = $this->tool($op['access_token'], 'costo_ricetta', ['ricetta_id' => $this->pizza]);
        $this->assertNull($c['structuredContent']['costo'], 'chi non vede i costi non li vede nemmeno dall’assistente');
        $this->assertNull($this->tool($op['access_token'], 'cerca_prodotti', ['testo' => 'guanc'])['structuredContent']['prodotti'][0]['prezzo']);

        // app collegate: l'amministratore vede anche quella della collega e può scollegarla
        $list = $this->ok($this->admin->get('/api/oauth/connections'))['data'];
        $this->assertCount(1, $list);
        $this->assertSame('Olga Operatrice', $list[0]['user']);
        $this->ok($this->admin->request('DELETE', '/api/oauth/connections/'.$list[0]['id']));
        $this->assertSame(401, $this->call('POST', '/mcp', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer '.$op['access_token']], '{"jsonrpc":"2.0","id":1,"method":"ping"}')->getStatusCode());

        // licenza senza Assistente AI: niente consenso e strumenti bloccati
        $t = $this->connect();
        DB::table('company_licenses')->where('company_id', $this->company)->update(['modules' => json_encode(['food_cost'])]);
        $r = $this->tool($t['access_token'], 'cerca_prodotti', ['testo' => 'x']);
        $this->assertTrue($r['isError']);
        $this->assertStringContainsString('non è incluso', $r['content'][0]['text']);
        // utente tolto dall'azienda: il token non vale più
        DB::table('company_licenses')->where('company_id', $this->company)->update(['modules' => json_encode(\App\Support\Modules::keys())]);
        DB::table('memberships')->where('company_id', $this->company)->update(['is_active' => 0]);
        $this->assertSame(401, $this->call('POST', '/mcp', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer '.$t['access_token']], '{"jsonrpc":"2.0","id":1,"method":"ping"}')->getStatusCode());
    }
}
