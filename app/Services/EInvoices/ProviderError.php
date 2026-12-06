<?php

declare(strict_types=1);

namespace App\Services\EInvoices;

/**
 * NUOVO (D47) — errore di un provider, con un messaggio leggibile dal ristoratore.
 * `auth` = credenziali non valide o autorizzazione revocata (il collegamento va ricollegato);
 * `retry` = limite di chiamate o servizio momentaneamente non raggiungibile (si riprova al giro successivo).
 */
final class ProviderError extends \RuntimeException
{
    public function __construct(string $message, public readonly bool $auth = false, public readonly bool $retry = false)
    {
        parent::__construct($message);
    }
}
