<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** NUOVO (D44) — registro delle email e «Invia di nuovo» sugli inviti. */
class MailLogTest extends TestCase
{
    public function test_inviti_registrati_e_reinviati(): void
    {
        $co = $this->createCompany('La Vecchia Prova');
        $this->addMember($co, $this->createUser('tit@ml.test', 'Titolare'), 'admin');
        $a = $this->loginAs('tit@ml.test');
        $r = $this->ok($a->post('/api/users/invitations', ['email' => 'cosimo@ml.test', 'name' => 'Cosimo', 'role' => 'operator', 'extraPermissions' => []]));
        $this->assertSame('outbox', $r['mail']);
        $inv = $this->ok($a->get('/api/users'))['invitations'][0];
        $this->assertSame(['outbox', true], [$inv['mail_status'], $inv['mail_at'] !== null]);
        $this->assertSame(1, DB::table('mail_log')->where('to_email', 'cosimo@ml.test')->count());

        $old = DB::table('invitations')->where('id', $r['id'])->value('token_hash');
        $re = $this->ok($a->post("/api/users/invitations/{$r['id']}/resend"));
        $this->assertStringContainsString('/invito?token=', $re['inviteLink']);
        $this->assertNotSame($old, DB::table('invitations')->where('id', $r['id'])->value('token_hash'), 'il vecchio link smette di valere');
        $this->assertSame(2, DB::table('mail_log')->where('to_email', 'cosimo@ml.test')->count());
        $files = glob(storage_path('app/outbox').'/*cosimo@ml.test.eml') ?: [];
        $this->assertStringContainsString('Accetta l’invito', (string) file_get_contents(end($files)));

        // un altro locale non può reinviare
        $other = $this->createCompany('Altro');
        $this->addMember($other, $this->createUser('x@ml.test', 'X'), 'admin');
        $this->assertSame(404, $this->loginAs('x@ml.test')->post("/api/users/invitations/{$r['id']}/resend")->status);

        // registro per il superadmin
        $this->createUser('root@ml.test', 'Root', true);
        $log = $this->ok($this->loginAs('root@ml.test')->get('/api/platform/mail-log?q=cosimo'));
        $this->assertCount(2, $log['items']);
        $this->assertSame('outbox', $log['items'][0]['status']);
        $this->assertSame(403, $a->get('/api/platform/mail-log')->status);
    }
}
