<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\Agenda;
use App\Support\AppError;
use App\Support\RateLimit;
use App\Support\Validation\S;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * NUOVO (D43) — pagina pubblica «Cancella i miei dati», aperta dal pulsante nell'email di conferma della prenotazione.
 * Il cliente vede di quale locale si tratta, indica il motivo e conferma: i suoi dati vengono cancellati subito.
 */
class PublicCustomerDataController extends Controller
{
    public const REASONS = [
        'no_longer_customer' => 'Non frequento più il locale',
        'never_agreed' => 'Non ho dato il consenso',
        'too_many_messages' => 'Non voglio ricevere messaggi',
        'privacy' => 'Preferisco non lasciare i miei dati',
        'other' => 'Altro',
    ];

    public function show(Request $req, string $token): array
    {
        RateLimit::hit('customer-data', (string) $req->ip(), 30, 15 * 60);
        $c = Agenda::customerByToken($token);
        if (! $c) {
            throw AppError::notFound('Dati del cliente (forse sono già stati cancellati)');
        }
        $co = DB::table('companies')->where('id', $c->company_id)->first(['name', 'city']);

        return [
            'restaurant' => $co->name, 'city' => $co->city,
            'firstName' => $c->first_name,
            'reservations' => DB::table('reservations')->where('customer_id', $c->id)->count(),
            'reasons' => array_map(fn ($k, $v) => ['value' => $k, 'label' => $v], array_keys(self::REASONS), self::REASONS),
        ];
    }

    public function erase(Request $req, string $token): array
    {
        RateLimit::hit('customer-data-erase', (string) $req->ip(), 10, 15 * 60);
        $b = $this->parseBody($req, S::object([
            'reason' => S::enum(array_keys(self::REASONS)),
            'note' => S::optText(300),
            'confirm' => S::literal('yes', 'Conferma la cancellazione.'),
        ]));
        $c = Agenda::customerByToken($token);
        if (! $c) {
            throw AppError::notFound('Dati del cliente (forse sono già stati cancellati)');
        }
        $restaurant = DB::table('companies')->where('id', $c->company_id)->value('name');
        Agenda::erase($c, $b['reason'], $b['note'] ?? null);
        \App\Services\Audit::log($c->company_id, null, 'customer', $c->id, 'erased_by_customer', ['reason' => $b['reason']]);

        return ['ok' => true, 'restaurant' => $restaurant];
    }
}
