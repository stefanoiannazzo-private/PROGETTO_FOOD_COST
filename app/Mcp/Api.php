<?php

declare(strict_types=1);

namespace App\Mcp;

use App\Auth\AuthContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * NUOVO (D41) — gli strumenti MCP usano le stesse API dell'app: stessa validazione, stessi permessi,
 * stessa licenza (servizi inclusi e scadenza), stessi avvisi e audit. Nessuna logica duplicata.
 * La rotta si esegue direttamente (senza i middleware di sessione e CSRF del browser) con il contesto del token.
 */
final class Api
{
    public function __construct(private readonly AuthContext $auth, private readonly string $ip = '127.0.0.1')
    {
    }

    public function auth(): AuthContext
    {
        return $this->auth;
    }

    public function get(string $path, array $query = []): array
    {
        return $this->call('GET', $path, $query, null);
    }

    public function post(string $path, array $body = []): array
    {
        return $this->call('POST', $path, [], $body);
    }

    public function put(string $path, array $body = []): array
    {
        return $this->call('PUT', $path, [], $body);
    }

    public function patch(string $path, array $body = []): array
    {
        return $this->call('PATCH', $path, [], $body);
    }

    /** Invio di file (multipart) per importazioni e fatture. @param array<string, \Illuminate\Http\UploadedFile> $files */
    public function upload(string $path, array $files, array $fields = []): array
    {
        return $this->call('POST', $path, [], null, $files, $fields);
    }

    private function call(string $method, string $path, array $query, ?array $body, array $files = [], array $fields = []): array
    {
        $query = array_filter($query, fn ($v) => $v !== null && $v !== '');
        $server = ['REMOTE_ADDR' => $this->ip, 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_REQUESTED_WITH' => 'foodcost'];
        if ($body !== null) {
            $server['CONTENT_TYPE'] = 'application/json';
        }
        $sub = Request::create('/api'.$path, $method, $method === 'GET' ? $query : $fields, [], $files, $server, $body !== null ? json_encode($body, JSON_UNESCAPED_UNICODE) : null);
        $sub->attributes->set('auth', $this->auth);
        $router = app('router');
        $route = $router->getRoutes()->match($sub);
        $route->setContainer(app());
        $sub->setRouteResolver(fn () => $route);
        $prev = app('request');
        app()->instance('request', $sub);
        try {
            $res = $route->run();
        } finally {
            app()->instance('request', $prev);
        }
        if (is_array($res)) {
            return $res;
        }
        if ($res instanceof JsonResponse) {
            return (array) $res->getData(true);
        }
        if ($res instanceof Response) {
            $j = json_decode((string) $res->getContent(), true);

            return is_array($j) ? $j : ['content' => (string) $res->getContent()];
        }
        if (is_object($res) && method_exists($res, 'toArray')) {
            return $res->toArray();
        }

        return (array) $res;
    }
}
