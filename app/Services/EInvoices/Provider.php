<?php

declare(strict_types=1);

namespace App\Services\EInvoices;

/**
 * NUOVO (D47) — un provider di fatturazione elettronica da cui leggere le fatture RICEVUTE (solo lettura:
 * nessuno stato viene cambiato sul provider). `$state` è lo stato persistente cifrato del collegamento
 * (token, scadenze…): i metodi possono aggiornarlo.
 */
interface Provider
{
    /** Verifica le credenziali e restituisce il nome dell'account da mostrare. */
    public function test(array $cred, array &$state): string;

    /**
     * Fatture ricevute dalla data indicata.
     *
     * @return list<array{id: string, name: string, supplier?: string}>
     */
    public function list(array $cred, array &$state, \DateTimeImmutable $since): array;

    /** @return array{name: string, content: string} */
    public function download(array $cred, array &$state, array $item): array;
}
