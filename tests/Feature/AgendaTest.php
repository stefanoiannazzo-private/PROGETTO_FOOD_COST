<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\ApiClient;
use Tests\TestCase;

/** NUOVO (D43) — Agenda: clienti, prenotazioni, posti per servizio, email e cancellazione dei dati. */
class AgendaTest extends TestCase
{
    private ApiClient $a;

    private string $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->createCompany('Trattoria Agenda');
        $this->addMember($this->company, $this->createUser('admin@ag.test', 'Admin'), 'admin');
        $this->addMember($this->company, $this->createUser('cam@ag.test', 'Cam'), 'waiter');
        $this->addMember($this->company, $this->createUser('cuoco@ag.test', 'Cuoco'), 'kitchen');
        $this->a = $this->loginAs('admin@ag.test');
        // 3 tavoli attivi da 4 = 12 posti per servizio
        foreach (['1', '2', '3', '9'] as $i => $label) {
            DB::table('dining_tables')->insert(['id' => (string) \Illuminate\Support\Str::uuid(), 'company_id' => $this->company, 'label' => $label, 'seats' => 4,
                'sort' => $i, 'is_active' => $label !== '9', 'qr_token' => bin2hex(random_bytes(8))]);
        }
    }

    private function mailTo(string $to): string
    {
        $files = glob(storage_path('app/outbox').'/*'.$to.'.eml') ?: [];

        return $files ? (string) file_get_contents(end($files)) : '';
    }

    private function customer(array $over = []): array
    {
        return $this->ok($this->a->post('/api/customers', ['firstName' => 'Marco', 'lastName' => 'Rossi', 'phone' => '347 123 4567', 'email' => 'marco.rossi@esempio.test', ...$over]));
    }

    public function test_clienti_ricerca_e_doppioni(): void
    {
        $this->assertSame(422, $this->a->post('/api/customers', ['firstName' => 'Senza contatti'])->status);
        $c = $this->customer();
        $this->assertSame('verbal', $c['privacy']);
        $dup = $this->a->post('/api/customers', ['firstName' => 'Altro', 'phone' => '+39 347.123.4567']);
        $this->assertSame(409, $dup->status, 'stesso numero scritto in un altro modo');
        $this->assertSame($c['id'], $dup->body['error']['details']['id']);
        $this->customer(['firstName' => 'Laura', 'lastName' => 'Bianchi', 'phone' => '333 000 1111', 'email' => null]);
        $this->assertSame(['Rossi'], array_column($this->ok($this->a->get('/api/customers?q=ross'))['items'], 'lastName'));
        $this->assertSame(['Rossi'], array_column($this->ok($this->a->get('/api/customers?q=1234567'))['items'], 'lastName'), 'ricerca per numero');
        $this->assertSame(['Bianchi'], array_column($this->ok($this->a->get('/api/customers?q=laura%20bian'))['items'], 'lastName'));
    }

    public function test_prenotazioni_posti_servizi_ed_email(): void
    {
        $c = $this->customer();
        $base = ['customerId' => $c['id'], 'date' => '2026-12-12', 'people' => 4];
        $r = $this->ok($this->a->post('/api/agenda/reservations', [...$base, 'time' => '20:30', 'children' => 2, 'dog' => true,
            'allergies' => ['gluten', 'milk'], 'allergyNotes' => 'niente funghi', 'deposit' => true, 'depositAmount' => '20']));
        $this->assertSame(['dinner', false, 'outbox'], [$r['service'], $r['overCapacity'], $r['email']]);
        $mail = $this->mailTo('marco.rossi@esempio.test');
        $this->assertStringContainsString('sabato 12 dicembre 2026 alle 20:30', $mail);
        $this->assertStringContainsString('glutine, latte e lattosio, niente funghi', $mail);
        $this->assertStringContainsString('Cancella i miei dati', $mail);
        $this->assertStringContainsString('/dati-cliente?t=', $mail);
        $this->assertSame('lunch', $this->ok($this->a->post('/api/agenda/reservations', [...$base, 'time' => '13:00', 'people' => 2, 'sendEmail' => false]))['service']);
        $this->assertSame('lunch', $this->ok($this->a->post('/api/agenda/reservations', [...$base, 'time' => '16:30', 'people' => 1, 'sendEmail' => false]))['service'], 'più vicino al pranzo');

        // 12 posti a cena: 4 occupati, ne restano 8
        $day = $this->ok($this->a->get('/api/agenda/day?date=2026-12-12'));
        $this->assertSame([12, 4], [$day['services'][1]['seats'], $day['services'][1]['booked']]);
        $this->assertSame(['gluten', 'milk'], $day['reservations'][2]['allergies']);
        $over = $this->a->post('/api/agenda/reservations', [...$base, 'time' => '21:00', 'people' => 10, 'sendEmail' => false]);
        $this->assertSame(409, $over->status);
        $this->assertSame('over_capacity', $over->body['error']['code']);
        $this->assertSame(8, $over->body['error']['details']['free']);
        $forced = $this->ok($this->a->post('/api/agenda/reservations', [...$base, 'time' => '21:00', 'people' => 10, 'force' => true, 'sendEmail' => false]));
        $this->assertTrue($forced['overCapacity']);

        // annullata: libera i posti; riattivarla ricontrolla
        $this->ok($this->a->patch("/api/agenda/reservations/{$forced['id']}", ['status' => 'cancelled']));
        $this->assertSame(4, $this->ok($this->a->get('/api/agenda/day?date=2026-12-12'))['services'][1]['booked']);
        $this->assertSame(409, $this->a->patch("/api/agenda/reservations/{$forced['id']}", ['status' => 'confirmed'])->status);

        // le ultime allergie restano sul cliente; lo storico le conserva per prenotazione
        $cust = $this->ok($this->a->get("/api/customers/{$c['id']}"));
        $this->assertSame(['gluten', 'milk'], $cust['allergies']);
        $this->assertCount(4, $cust['history']);

        // impostazioni: posti fissati e lunedì sera chiuso (14/12/2026 è lunedì)
        $this->ok($this->a->put('/api/agenda/settings', ['lunchFrom' => '12:00', 'lunchTo' => '15:00', 'dinnerFrom' => '19:00', 'dinnerTo' => '23:00', 'dinnerSeats' => 30, 'closedServices' => ['1-dinner']]));
        $this->assertSame(30, $this->ok($this->a->get('/api/agenda/day?date=2026-12-12'))['services'][1]['seats']);
        $closed = $this->a->post('/api/agenda/reservations', [...$base, 'date' => '2026-12-14', 'time' => '20:00', 'sendEmail' => false]);
        $this->assertSame('service_closed', $closed->body['error']['code']);
        $range = $this->ok($this->a->get('/api/agenda/range?from=2026-12-07&to=2026-12-13'));
        $this->assertSame(['people' => 4, 'reservations' => 1], $range['days']['2026-12-12']['dinner']);
    }

    public function test_cancellazione_dei_dati_dal_link_email(): void
    {
        $c = $this->customer();
        $this->ok($this->a->post('/api/agenda/reservations', ['customerId' => $c['id'], 'date' => '2026-12-12', 'time' => '20:00', 'people' => 2, 'allergies' => ['nuts']]));
        preg_match('#/dati-cliente\?t=([A-Za-z0-9_-]+)#', $this->mailTo('marco.rossi@esempio.test'), $m);
        $token = $m[1];
        $pub = $this->client();
        $info = $this->ok($pub->get("/api/public/customer-data/{$token}"));
        $this->assertSame(['Trattoria Agenda', 'Marco', 1], [$info['restaurant'], $info['firstName'], $info['reservations']]);
        $this->assertSame(422, $pub->post("/api/public/customer-data/{$token}/erase", ['reason' => 'privacy'])->status, 'serve la conferma');
        $this->ok($pub->post("/api/public/customer-data/{$token}/erase", ['reason' => 'privacy', 'note' => 'grazie', 'confirm' => 'yes']));
        $this->assertSame(0, DB::table('customers')->where('company_id', $this->company)->count());
        $res = DB::table('reservations')->where('company_id', $this->company)->first();
        $this->assertNull($res->customer_id);
        $this->assertNull($res->allergies);
        $this->assertSame(2, (int) $res->people, 'i numeri restano per le statistiche');
        $this->assertSame('privacy', DB::table('customer_erasures')->where('company_id', $this->company)->value('reason'));
        $this->assertSame(404, $pub->get("/api/public/customer-data/{$token}")->status);
        $this->assertSame(404, $pub->get('/api/public/customer-data/inventato-xxxxxxxxxxxxxxxxxxxxxx')->status);
        $day = $this->ok($this->a->get('/api/agenda/day?date=2026-12-12'));
        $this->assertNull($day['reservations'][0]['customer']);
    }

    public function test_permessi_e_isolamento(): void
    {
        $c = $this->customer();
        $cam = $this->loginAs('cam@ag.test');
        $this->ok($cam->post('/api/agenda/reservations', ['customerId' => $c['id'], 'date' => '2026-12-12', 'time' => '20:00', 'people' => 2, 'sendEmail' => false]));
        $this->assertSame(403, $cam->put('/api/agenda/settings', ['lunchFrom' => '12:00', 'lunchTo' => '15:00', 'dinnerFrom' => '19:00', 'dinnerTo' => '23:00'])->status, 'orari e posti solo dal titolare');
        $this->assertSame(403, $this->loginAs('cuoco@ag.test')->get('/api/agenda/day')->status);
        $other = $this->createCompany('Altro locale');
        $this->addMember($other, $this->createUser('altro@ag.test', 'Altro'), 'admin');
        $o = $this->loginAs('altro@ag.test');
        $this->assertSame(404, $o->get("/api/customers/{$c['id']}")->status);
        $this->assertSame(404, $o->post('/api/agenda/reservations', ['customerId' => $c['id'], 'date' => '2026-12-12', 'time' => '20:00', 'people' => 2])->status);
    }
}
