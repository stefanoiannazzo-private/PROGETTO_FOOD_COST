<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\ApiClient;
use Tests\TestCase;

/** NUOVO (D40) — richiesta di attivazione con password: all'approvazione l'account è già attivo. */
class RequestWithPasswordTest extends TestCase
{
    private function lastMail(string $to): string
    {
        $files = glob(storage_path('app/outbox').'/*'.$to.'.eml') ?: [];
        sort($files);

        return $files ? (string) file_get_contents(end($files)) : '';
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->createUser('super@example.test', 'Super Admin', true);
    }

    public function test_approvata_si_entra_subito_con_la_password_scelta(): void
    {
        $guest = new ApiClient($this);
        $bad = $guest->post('/api/public/signup-requests', ['businessName' => 'Cipolla', 'contactName' => 'Carlo Farina', 'email' => 'carlo@example.test', 'password' => 'Cipolla-2026!', 'passwordConfirm' => 'Cipolla-2026?']);
        $this->assertSame(422, $bad->status);
        $this->assertSame(422, $guest->post('/api/public/signup-requests', ['businessName' => 'Cipolla', 'contactName' => 'Carlo Farina', 'email' => 'carlo@example.test', 'password' => 'corta', 'passwordConfirm' => 'corta'])->status);
        $this->ok($guest->post('/api/public/signup-requests', ['businessName' => 'La cipolla caramellata', 'contactName' => 'Carlo Farina', 'email' => 'Carlo@Example.test', 'phone' => '333 1', 'password' => 'Cipolla-2026!', 'passwordConfirm' => 'Cipolla-2026!']));
        $stored = DB::table('signup_requests')->where('email', 'carlo@example.test')->value('password_hash');
        $this->assertNotEmpty($stored);
        $this->assertStringNotContainsString('Cipolla-2026', $stored, 'mai in chiaro');

        // prima dell'approvazione non si entra
        $this->assertSame(401, (new ApiClient($this))->post('/api/auth/login', ['email' => 'carlo@example.test', 'password' => 'Cipolla-2026!'])->status);

        $s = $this->loginAs('super@example.test');
        $req = $this->ok($s->get('/api/platform/signup-requests'))['data'][0];
        $out = $this->ok($s->post("/api/platform/signup-requests/{$req['id']}/approve", ['sendEmail' => true]));
        $this->assertNull($out['invitation']);
        $this->assertSame('carlo@example.test', $out['activated']['email']);
        $this->assertNull(DB::table('signup_requests')->where('id', $req['id'])->value('password_hash'), 'la password non resta nella richiesta');
        $this->assertSame(0, DB::table('invitations')->where('email', 'carlo@example.test')->count());

        $mail = $this->lastMail('carlo@example.test');
        $this->assertStringContainsString('Il tuo account Ricetta Quadra è attivo', $mail);
        $this->assertStringContainsString('/accedi', $mail);
        $this->assertStringContainsString('Accedi a Ricetta Quadra', $mail);

        $c = new ApiClient($this);
        $this->ok($c->post('/api/auth/login', ['email' => 'carlo@example.test', 'password' => 'Cipolla-2026!']));
        $me = $this->ok($c->get('/api/auth/me'));
        $this->assertSame('La cipolla caramellata', $me['company']['name']);
        $this->assertSame('admin', $me['role'] ?? $me['company']['role'] ?? 'admin');
        $card = $this->ok($s->get("/api/platform/companies/{$out['id']}"));
        $this->assertSame('carlo@example.test', $card['admins'][0]['email']);
    }

    public function test_senza_password_resta_l_invito(): void
    {
        $guest = new ApiClient($this);
        $this->ok($guest->post('/api/public/signup-requests', ['businessName' => 'Vecchia', 'contactName' => 'Ugo Ughi', 'email' => 'ugo@example.test']));
        $s = $this->loginAs('super@example.test');
        $req = $this->ok($s->get('/api/platform/signup-requests'))['data'][0];
        $out = $this->ok($s->post("/api/platform/signup-requests/{$req['id']}/approve", ['sendEmail' => false]));
        $this->assertNotNull($out['invitation']['inviteLink']);
        $this->assertArrayNotHasKey('activated', $out);
    }

    public function test_email_gia_registrata_usa_l_invito(): void
    {
        $this->createUser('gia@example.test', 'Già Registrato');
        $guest = new ApiClient($this);
        $this->ok($guest->post('/api/public/signup-requests', ['businessName' => 'Secondo locale', 'contactName' => 'Già Registrato', 'email' => 'gia@example.test', 'password' => 'AltraPassword-1', 'passwordConfirm' => 'AltraPassword-1']));
        $s = $this->loginAs('super@example.test');
        $req = $this->ok($s->get('/api/platform/signup-requests'))['data'][0];
        $out = $this->ok($s->post("/api/platform/signup-requests/{$req['id']}/approve", ['sendEmail' => false]));
        $this->assertNotNull($out['invitation'], 'non si sovrascrive la password di un utente esistente');
    }
}
