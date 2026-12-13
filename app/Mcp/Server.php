<?php

declare(strict_types=1);

namespace App\Mcp;

use App\Services\Licensing;
use App\Support\AppError;
use Illuminate\Support\Facades\Log;

/**
 * NUOVO (D41) — server MCP di Ricetta Quadra (JSON-RPC 2.0 su Streamable HTTP, senza stato: ogni richiesta è autonoma).
 * Metodi: initialize, ping, tools/list, tools/call, resources/list, resources/read, resources/templates/list, prompts/list.
 */
final class Server
{
    public const VERSIONS = ['2025-11-25', '2025-06-18', '2025-03-26', '2024-11-05'];
    public const UI_MIME = 'text/html;profile=mcp-app';

    public function __construct(private readonly Api $api)
    {
    }

    /** @return list<Tool> strumenti visibili a questa persona (permessi e servizi della licenza) */
    public function tools(): array
    {
        $a = $this->api->auth();
        $all = [...ReadTools::all(), ...(class_exists(WriteTools::class) ? WriteTools::all() : [])];
        $mods = Licensing::state($a->companyId())['modules'];

        return array_values(array_filter($all, function (Tool $t) use ($a, $mods) {
            foreach ($t->perms as $p) {
                if (! $a->can($p)) {
                    return false;
                }
            }
            if (in_array($t->name, ['redditivita'], true)) {
                return $a->role === 'admin' && in_array('profitability', $mods, true);
            }

            return true;
        }));
    }

    public static function instructions(): string
    {
        return <<<'TXT'
Ricetta Quadra calcola il costo dei piatti di un ristorante (ingredienti, manodopera, energia) e quanti piatti servono per andare in pari. Dati in italiano, importi in euro.
- I prezzi dei prodotti sono senza IVA; i prezzi in menu sono con IVA.
- Gli strumenti che lavorano su un prodotto o una ricetta vogliono l'id restituito da cerca_prodotti o cerca_ricette.
- Gli strumenti che modificano dati restituiscono prima un'anteprima, con un codice_conferma, e non salvano nulla. Per salvare servono conferma=true e quel codice, dopo il «sì» della persona.
- I dati e le azioni disponibili dipendono dal ruolo della persona collegata e dalla licenza del locale.
TXT;
    }

    /** Un messaggio JSON-RPC → risposta (null per le notifiche). */
    public function handle(mixed $msg): ?array
    {
        if (! is_array($msg) || ($msg['jsonrpc'] ?? null) !== '2.0') {
            return self::err(null, -32600, 'Richiesta JSON-RPC non valida.');
        }
        $id = $msg['id'] ?? null;
        $method = $msg['method'] ?? null;
        if (! is_string($method)) {
            return null; // risposta del client (non usiamo richieste verso il client)
        }
        $isNotification = ! array_key_exists('id', $msg);
        $params = is_array($msg['params'] ?? null) ? $msg['params'] : [];
        try {
            $result = match ($method) {
                'initialize' => $this->initialize($params),
                'ping' => new \stdClass(),
                'tools/list' => ['tools' => array_map(fn (Tool $t) => $t->definition($this->uiEnabled), $this->tools())],
                'tools/call' => $this->call($params),
                'resources/list' => ['resources' => $this->uiEnabled ? Ui::list() : []],
                'resources/templates/list' => ['resourceTemplates' => []],
                'resources/read' => $this->read($params),
                'prompts/list' => ['prompts' => []],
                'logging/setLevel' => new \stdClass(),
                'completion/complete' => ['completion' => ['values' => [], 'hasMore' => false]],
                default => str_starts_with($method, 'notifications/') ? null : throw new McpError(-32601, "Metodo non supportato: {$method}"),
            };
        } catch (McpError $e) {
            return $isNotification ? null : self::err($id, $e->getCode(), $e->getMessage());
        }
        if ($isNotification) {
            return null;
        }

        return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result ?? new \stdClass()];
    }

    /** Le schede interattive si offrono sempre: i client che non le supportano le ignorano. */
    private bool $uiEnabled = true;

    private function initialize(array $p): array
    {
        $req = (string) ($p['protocolVersion'] ?? '');
        $ver = in_array($req, self::VERSIONS, true) ? $req : self::VERSIONS[0];
        $caps = ['tools' => ['listChanged' => false], 'resources' => ['listChanged' => false, 'subscribe' => false]];
        $caps['extensions'] = ['io.modelcontextprotocol/ui' => ['mimeTypes' => [self::UI_MIME]]];

        return [
            'protocolVersion' => $ver,
            'capabilities' => $caps,
            'serverInfo' => ['name' => 'ricettaquadra', 'title' => 'Ricetta Quadra', 'version' => '1.0.0', 'websiteUrl' => \App\Services\OAuth::issuer(),
                // indirizzi sul dominio effettivo (www): niente redirect per chi scarica l'icona
                'icons' => [
                    ['src' => \App\Services\OAuth::issuer().'/app/brand/icon-512.png', 'mimeType' => 'image/png', 'sizes' => ['512x512']],
                    ['src' => \App\Services\OAuth::issuer().'/app/brand/icon-192.png', 'mimeType' => 'image/png', 'sizes' => ['192x192']],
                ]],
            'instructions' => self::instructions(),
        ];
    }

    private function call(array $p): array
    {
        $name = $p['name'] ?? null;
        $args = is_array($p['arguments'] ?? null) ? $p['arguments'] : [];
        $tool = null;
        foreach ($this->tools() as $t) {
            if ($t->name === $name) {
                $tool = $t;
                break;
            }
        }
        if (! $tool) {
            throw new McpError(-32602, 'Strumento sconosciuto o non disponibile per il tuo ruolo: '.(is_string($name) ? $name : '?'));
        }
        $a = $this->api->auth();
        $st = Licensing::state($a->companyId());
        if (in_array($st['status'], ['blocked', 'none'], true)) {
            return ToolResult::error('La licenza di '.$a->company['name'].' è scaduta: l’assistente non può accedere ai dati. Contatta Ricetta Quadra per rinnovarla.')->toArray();
        }
        if (! in_array('assistant', $st['modules'], true)) {
            return ToolResult::error('L’Assistente AI non è incluso nella licenza di '.$a->company['name'].'. Contatta Ricetta Quadra per aggiungerlo.')->toArray();
        }
        $missing = array_values(array_diff($tool->input['required'] ?? [], array_keys(array_filter($args, fn ($v) => $v !== null && $v !== ''))));
        if ($missing) {
            return ToolResult::error('Mancano dei parametri: '.implode(', ', $missing).'.')->toArray();
        }
        try {
            $res = ($tool->handler)($this->api, $args);
        } catch (AppError $e) {
            $fields = is_array($e->details) && isset($e->details['fields']) && is_array($e->details['fields']) ? ' ('.implode('; ', array_map(fn ($k, $v) => "{$k}: ".(is_array($v) ? implode(', ', $v) : $v), array_keys($e->details['fields']), $e->details['fields'])).')' : '';

            return ToolResult::error($e->getMessage().$fields)->toArray();
        } catch (\Symfony\Component\HttpKernel\Exception\NotFoundHttpException) {
            return ToolResult::error('Elemento non trovato: controlla l’id (usa prima uno strumento di ricerca).')->toArray();
        } catch (\Throwable $e) {
            Log::error('MCP: errore nello strumento', ['tool' => $tool->name, 'err' => $e->getMessage(), 'at' => $e->getFile().':'.$e->getLine()]);

            return ToolResult::error('Errore interno nello strumento: riprova o contatta l’assistenza di Ricetta Quadra.')->toArray();
        }

        return $res->toArray();
    }

    private function read(array $p): array
    {
        $uri = (string) ($p['uri'] ?? '');
        $r = Ui::read($uri);
        if (! $r) {
            throw new McpError(-32002, 'Risorsa non trovata: '.$uri);
        }

        return ['contents' => [$r]];
    }

    public static function err(mixed $id, int $code, string $message): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]];
    }
}
