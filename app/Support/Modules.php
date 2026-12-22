<?php

declare(strict_types=1);

namespace App\Support;

/**
 * NUOVO — catalogo dei servizi (macro moduli) vendibili con le licenze.
 *
 * REGOLA: ogni nuova funzione deve appartenere a un servizio. Le rotte API si attribuiscono con il prefisso
 * (`api` = primo segmento dopo /api); le pagine con il percorso (`pages`, uguale in resources/frontend/lib/modules.ts).
 * Un nuovo servizio aggiunto qui compare da solo come casella nei modelli di licenza.
 * Il test ModulesTest fallisce se una rotta API non appartiene a nessun servizio né alla base.
 */
final class Modules
{
    /** @var array<string, array{label:string, description:string, requires:list<string>, api:list<string>, pages:list<string>}> */
    public const ALL = [
        'food_cost' => [
            'label' => 'Food cost',
            'description' => 'Ricette, prodotti e prezzi, strumenti, utenze, dipendenti, importazioni, fatture XML e listini: il costo vero di ogni piatto.',
            'requires' => [],
            'api' => ['recipes', 'recipe-templates', 'ingredients', 'equipment', 'tariffs', 'employees', 'imports', 'supplier-invoices', 'snapshots', 'alerts', 'dashboard'],
            'pages' => ['/ricette', '/ingredienti', '/strumenti', '/utenze', '/dipendenti', '/importazioni'],
        ],
        'profitability' => [
            'label' => 'Redditività',
            'description' => 'Quanti piatti vendere per andare in pari, prezzi di vendita, costi fissi e margini.',
            'requires' => ['food_cost'],
            'api' => ['profitability'],
            'pages' => ['/redditivita'],
        ],
        'orders' => [
            'label' => 'Ordini e tavoli',
            'description' => 'Sala, comande a cucina e bancone con allarme, menu e tavoli, QR e menu digitale per i clienti, tablet con PIN.',
            'requires' => [],
            'api' => ['orders'],
            'pages' => ['/sala', '/cucina', '/ordini'],
        ],
        'sales' => [
            'label' => 'Statistiche vendite',
            'description' => 'Incassi, coperti, piatti più venduti, ore di punta e tempi di servizio dalle comande.',
            'requires' => ['orders'],
            'api' => ['sales'],
            'pages' => ['/statistiche'],
        ],
        // NUOVO (D43): prenotazioni e anagrafica clienti, con i posti di Sala e tavoli
        'agenda' => [
            'label' => 'Agenda',
            'description' => 'Prenotazioni per pranzo e cena con i posti disponibili, anagrafica clienti con allergie ed esigenze, email di conferma.',
            'requires' => [],
            'api' => ['agenda', 'customers'],
            'pages' => ['/agenda', '/clienti'],
        ],
        // NUOVO (D45): menu degustazione per festività, tavolate, catering e gastronomie, con PDF e scelta in prenotazione
        'menus' => [
            'label' => 'Menu degustazione',
            'description' => 'Menu composti dalle ricette per festività, tavolate, catering e gastronomie: costo a persona, margine, PDF con il logo e menu allegato alla prenotazione.',
            'requires' => ['food_cost'],
            'api' => ['menus'],
            'pages' => ['/menu-degustazione'],
        ],
        // NUOVO (D49): magazzino con carichi dalle fatture, scarichi dalle vendite e inventari
        'stock' => [
            'label' => 'Magazzino',
            'description' => 'Giacenze e valore del magazzino: carichi dalle fatture, scarichi dalle comande o dalle vendite (a mano o dal file della cassa), sprechi, inventari dal telefono e differenze.',
            'requires' => ['food_cost'],
            'api' => ['stock'],
            'pages' => ['/magazzino'],
        ],
        // NUOVO (D57): ordini ai fornitori via email o PDF, con l'anagrafica dei fornitori
        'purchasing' => [
            'label' => 'Ordini fornitori',
            'description' => 'Ordini ai fornitori dai prodotti già acquistati: quantità a confezioni, riepilogo diviso per fornitore, invio via email o PDF da condividere, storico degli ordini.',
            'requires' => ['food_cost'],
            'api' => ['purchase-orders', 'suppliers'],
            'pages' => ['/ordini-fornitori'],
        ],
        // NUOVO (D41): Ricetta Quadra dentro Claude, ChatGPT e le altre app compatibili MCP
        'assistant' => [
            'label' => 'Assistente AI',
            'description' => 'Ricetta Quadra dentro Claude e ChatGPT: chiedi costi, prezzi e margini, crea ricette e carica fatture scrivendo in chat.',
            'requires' => ['food_cost'],
            'api' => ['oauth'],
            'pages' => [],
        ],
    ];

    /** Parti sempre incluse (account, utenti, assistenza…) o che non riguardano un'azienda. */
    public const BASE_API = ['auth', 'companies', 'users', 'support', 'referral', 'reminders', 'license', 'health', 'cron', 'system', 'platform', 'public'];

    /** @return list<string> */
    public static function keys(): array
    {
        return array_keys(self::ALL);
    }

    /** Servizi validi più quelli da cui dipendono, nell'ordine del catalogo. @return list<string> */
    public static function normalize(array $modules): array
    {
        $set = array_flip(array_intersect($modules, self::keys()));
        do {
            $added = false;
            foreach (array_keys($set) as $m) {
                foreach (self::ALL[$m]['requires'] as $r) {
                    if (! isset($set[$r])) {
                        $set[$r] = true;
                        $added = true;
                    }
                }
            }
        } while ($added);

        return array_values(array_filter(self::keys(), fn ($k) => isset($set[$k])));
    }

    /** Servizio di una richiesta API (null = base, sempre consentita; false = sconosciuta). */
    public static function forApiPath(string $path): string|null|false
    {
        $seg = explode('/', trim(preg_replace('#^/?api/#', '', $path) ?? '', '/'))[0] ?? '';
        if (in_array($seg, self::BASE_API, true)) {
            return null;
        }
        foreach (self::ALL as $k => $m) {
            if (in_array($seg, $m['api'], true)) {
                return $k;
            }
        }

        return false;
    }

    /** @return list<array{key:string,label:string,description:string,requires:list<string>}> */
    public static function catalog(): array
    {
        return array_map(fn ($k) => ['key' => $k, 'label' => self::ALL[$k]['label'], 'description' => self::ALL[$k]['description'], 'requires' => self::ALL[$k]['requires']], self::keys());
    }
}
