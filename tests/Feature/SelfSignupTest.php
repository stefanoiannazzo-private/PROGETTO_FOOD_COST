<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\ApiClient;
use Tests\TestCase;

/** NUOVO — landing pubblica e registrazione automatica alla prova gratuita. */
class SelfSignupTest extends TestCase
{
    /** nei test le email finiscono nella cartella outbox */
    private function lastMailBody(string $to): string
    {
        $files = glob(storage_path('app/outbox').'/*'.str_replace('@', '@', $to).'.eml') ?: [];
        sort($files);

        return $files ? (string) file_get_contents(end($files)) : '';
    }

    private function open(): void
    {
        $this->createUser('root@site.test', 'Root', true);
        $s = $this->loginAs('root@site.test');
        $this->assertSame(422, $s->put('/api/platform/site-settings', ['signupOpen' => true])->status, 'senza testi legali non si apre');
        $this->ok($s->put('/api/platform/site-settings', ['privacy' => 'Informativa…', 'terms' => 'Condizioni…', 'footer' => 'Ricetta Quadra srl · P.IVA 0123']));
        $this->ok($s->put('/api/platform/site-settings', ['signupOpen' => true]));
    }

    private array $form = ['businessName' => 'Pizzeria da Luigi', 'contactName' => 'Luigi Bianchi', 'city' => 'Bari', 'email' => 'luigi@pizzeria.test',
        'phone' => '+39 333 123 4567', 'password' => 'Password-luigi-1', 'privacy' => true];

    public function test_landing_e_registrazione(): void
    {
        $guest = new ApiClient($this);
        $site = $this->ok($guest->get('/api/public/site'));
        $this->assertFalse($site['signupOpen']);
        $this->assertSame(30, $site['trialDays']);
        $this->assertSame(409, $guest->post('/api/public/signup', $this->form)->status, 'chiusa');

        $this->open();
        $guest = new ApiClient($this);
        $site = $this->ok($guest->get('/api/public/site'));
        $this->assertTrue($site['signupOpen']);
        $this->assertSame('Ricetta Quadra srl · P.IVA 0123', $site['footer']);
        $this->assertSame('Condizioni…', $this->ok($guest->get('/api/public/legal/condizioni'))['text']);

        $this->assertSame(422, $guest->post('/api/public/signup', [...$this->form, 'privacy' => false])->status);
        $this->ok($guest->post('/api/public/signup', $this->form));
        $this->assertSame(0, DB::table('companies')->where('name', 'Pizzeria da Luigi')->count(), 'nulla prima della conferma');
        preg_match('/conferma\?t=(\S+)/', $this->lastMailBody('luigi@pizzeria.test'), $m);
        $this->assertNotEmpty($m[1] ?? null);

        $me = $this->ok($guest->post('/api/public/signup/confirm', ['token' => $m[1]]));
        $this->assertSame('Pizzeria da Luigi', $me['company']['name']);
        $this->assertSame('admin', $me['role']);
        $this->assertSame('trial', $me['license']['kind']);
        $this->assertSame(200, $guest->get('/api/recipes')->status, 'già dentro, con la sessione');
        $again = $guest->post('/api/public/signup/confirm', ['token' => $m[1]]); $this->assertSame(422, $again->status, json_encode($again->body));

        // stessa email o stesso telefono: niente seconda prova
        $other = new ApiClient($this);
        $this->assertSame(409, $other->post('/api/public/signup', $this->form)->status);
        $r = $other->post('/api/public/signup', [...$this->form, 'email' => 'altra@pizzeria.test', 'phone' => '333 1234567']);
        $this->assertSame('trial_used', $r->body['error']['code']);
        // il bot che compila la trappola non crea niente
        $this->ok($other->post('/api/public/signup', [...$this->form, 'email' => 'bot@x.test', 'phone' => '3999999999', 'website' => 'http://spam']));
        $this->assertSame(0, DB::table('signup_requests')->where('email', 'bot@x.test')->count());
    }

    public function test_approvazione_con_licenza_scelta(): void
    {
        $this->createUser('root@site2.test', 'Root', true);
        $guest = new ApiClient($this);
        $this->ok($guest->post('/api/public/signup-requests', ['businessName' => 'Bar Sport', 'contactName' => 'Gino', 'email' => 'gino@bar.test', 'phone' => '3331112222', 'privacy' => true]));
        $s = $this->loginAs('root@site2.test');
        $req = $this->ok($s->get('/api/platform/signup-requests'))['data'][0];
        $pid = $this->ok($s->post('/api/platform/licenses/plans', ['name' => 'Annuale', 'durationMonths' => 12, 'price' => '500', 'modules' => ['food_cost']]))['id'];
        $out = $this->ok($s->post("/api/platform/signup-requests/{$req['id']}/approve", ['sendEmail' => false, 'planId' => $pid]));
        $l = $this->ok($s->get("/api/platform/companies/{$out['id']}/licenses"));
        $this->assertSame(['Annuale', 'da_pagare'], [$l['periods'][0]['planName'], $l['periods'][0]['paymentStatus']]);
    }
}
