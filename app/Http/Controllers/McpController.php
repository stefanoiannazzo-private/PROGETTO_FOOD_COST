<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Mcp\Api;
use App\Mcp\Server;
use App\Services\OAuth;
use App\Support\RateLimit;
use App\Support\AppError;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * NUOVO (D41) — endpoint MCP https://…/mcp (Streamable HTTP, risposte JSON, senza sessione lato server).
 * Ogni richiesta porta il token OAuth dell'utente: senza token → 401 con l'indirizzo dei metadati (RFC 9728).
 */
final class McpController
{
    private function unauthorized(string $why = ''): Response
    {
        $meta = OAuth::issuer().'/.well-known/oauth-protected-resource/mcp';
        $h = 'Bearer realm="Ricetta Quadra", resource_metadata="'.$meta.'", scope="'.OAuth::SCOPE.'"'.($why ? ', error="invalid_token", error_description="'.$why.'"' : '');

        return response()->json(['error' => 'unauthorized', 'error_description' => $why ?: 'Serve l’accesso con Ricetta Quadra.'], 401, [...OAuthController::cors(), 'WWW-Authenticate' => $h]);
    }

    public function handle(Request $req): Response
    {
        if ($req->getMethod() === 'OPTIONS') {
            return response('', 204, OAuthController::cors());
        }
        if ($req->getMethod() !== 'POST') {
            return response('', 405, [...OAuthController::cors(), 'Allow' => 'POST, OPTIONS']);
        }
        $hdr = (string) $req->header('Authorization');
        if (! preg_match('/^Bearer\s+(\S+)$/i', $hdr, $m)) {
            return $this->unauthorized();
        }
        $ctx = OAuth::contextForAccessToken($m[1]);
        if (! $ctx) {
            return $this->unauthorized('Token scaduto o revocato');
        }
        try {
            RateLimit::hit('mcp', $ctx['tokenId'], 240, 60);
        } catch (AppError) {
            return response()->json(Server::err(null, -32000, 'Troppe richieste: riprova tra un minuto.'), 429, OAuthController::cors());
        }
        $pv = $req->header('Mcp-Protocol-Version');
        if (is_string($pv) && $pv !== '' && ! in_array($pv, Server::VERSIONS, true)) {
            return response()->json(Server::err(null, -32600, 'Versione del protocollo non supportata: '.$pv), 400, OAuthController::cors());
        }
        $payload = json_decode((string) $req->getContent(), true);
        if ($payload === null && json_last_error() !== JSON_ERROR_NONE) {
            return response()->json(Server::err(null, -32700, 'JSON non valido.'), 400, OAuthController::cors());
        }
        $server = new Server(new Api($ctx['auth'], (string) $req->ip()));
        if (is_array($payload) && array_is_list($payload)) {
            $out = array_values(array_filter(array_map(fn ($msg) => $server->handle($msg), $payload)));
        } else {
            $out = $server->handle($payload);
        }
        if ($out === null || $out === []) {
            return response('', 202, OAuthController::cors());
        }

        return response()->json($out, 200, [...OAuthController::cors(), 'Cache-Control' => 'no-store'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
