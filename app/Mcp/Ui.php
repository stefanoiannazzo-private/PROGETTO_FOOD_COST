<?php

declare(strict_types=1);

namespace App\Mcp;

/**
 * NUOVO (D41) — schede interattive (MCP Apps): pagine HTML autonome compilate dal frontend in public/app/mcp/*.html,
 * servite come risorse ui://ricettaquadra/<nome>.html.
 */
final class Ui
{
    public const PREFIX = 'ui://ricettaquadra/';

    /** @var array<string, array{title:string, description:string}> */
    public const PAGES = [
        'ricetta.html' => ['title' => 'Costo della ricetta', 'description' => 'Scheda con il costo della ricetta e il dettaglio'],
        'prodotti.html' => ['title' => 'Prodotti', 'description' => 'Elenco di prodotti con prezzi e confronto'],
        'prodotto.html' => ['title' => 'Scheda prodotto', 'description' => 'Prezzo attuale e storico dei prezzi'],
        'simulazione.html' => ['title' => 'Simulazione prezzo', 'description' => 'Effetto di una variazione di prezzo sulle ricette'],
        'pareggio.html' => ['title' => 'Pareggio', 'description' => 'Costi fissi e piatti da vendere per andare in pari'],
        'fattura.html' => ['title' => 'Fattura del fornitore', 'description' => 'Caricamento e conferma di una fattura XML'],
        'anteprima.html' => ['title' => 'Anteprima modifica', 'description' => 'Riepilogo di una modifica da confermare'],
    ];

    private static function file(string $name): string
    {
        return public_path('app/mcp/'.$name);
    }

    public static function exists(string $uri): bool
    {
        $name = str_starts_with($uri, self::PREFIX) ? substr($uri, strlen(self::PREFIX)) : '';

        return isset(self::PAGES[$name]) && is_file(self::file($name));
    }

    public static function list(): array
    {
        $out = [];
        foreach (self::PAGES as $name => $m) {
            if (is_file(self::file($name))) {
                $out[] = ['uri' => self::PREFIX.$name, 'name' => $m['title'], 'title' => $m['title'], 'description' => $m['description'], 'mimeType' => Server::UI_MIME];
            }
        }

        return $out;
    }

    public static function read(string $uri): ?array
    {
        if (! str_starts_with($uri, self::PREFIX)) {
            return null;
        }
        $name = substr($uri, strlen(self::PREFIX));
        if (! isset(self::PAGES[$name]) || ! is_file(self::file($name))) {
            return null;
        }

        return [
            'uri' => $uri, 'mimeType' => Server::UI_MIME, 'text' => (string) file_get_contents(self::file($name)),
            '_meta' => ['ui' => ['prefersBorder' => true, 'csp' => ['connectDomains' => [], 'resourceDomains' => []]]],
        ];
    }
}
