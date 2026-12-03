<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Auth\Permissions;
use App\Http\Controllers\Controller;
use App\Services\Audit;
use App\Services\Licensing;
use App\Services\OAuth;
use App\Support\AppError;
use App\Support\Clock;
use App\Support\Validation\S;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * NUOVO (D41) — consenso all'Assistente AI (pagina /autorizza) e «App collegate» in Impostazioni.
 * Usa la normale sessione di Ricetta Quadra: l'app esterna non vede mai la password.
 */
final class OAuthConsentController extends Controller
{
    private function pending(string $id): object
    {
        $r = DB::table('oauth_auth_requests as r')->join('oauth_clients as c', 'c.client_id', '=', 'r.client_id')
            ->where('r.id', $id)->first(['r.*', 'c.name as client_name', 'c.client_uri', 'c.logo_uri']);
        if (! $r) {
            throw AppError::notFound('Richiesta di collegamento');
        }
        if (Clock::isPast($r->expires_at)) {
            throw new AppError(410, 'expired', 'La richiesta è scaduta: torna nell’app e ricomincia il collegamento.');
        }

        return $r;
    }

    /** Aziende della persona, con l'indicazione se la licenza include l'Assistente AI. */
    private function companies(string $userId): array
    {
        $rows = DB::table('memberships as m')->join('companies as c', 'c.id', '=', 'm.company_id')
            ->where('m.user_id', $userId)->where('m.is_active', 1)->whereNull('c.archived_at')->orderBy('c.name')->get(['c.id', 'c.name', 'm.role']);

        return $rows->map(function ($c) {
            $st = Licensing::state($c->id);
            $ok = in_array('assistant', $st['modules'], true) && ! in_array($st['status'], ['blocked', 'none'], true);

            return ['id' => $c->id, 'name' => $c->name, 'role' => $c->role, 'roleLabel' => Permissions::ROLE_LABELS[$c->role] ?? $c->role, 'available' => $ok,
                'reason' => $ok ? null : (in_array($st['status'], ['blocked', 'none'], true) ? 'Licenza scaduta' : 'Assistente AI non incluso nella licenza')];
        })->all();
    }

    private function requirePerson(Request $req): \App\Auth\AuthContext
    {
        $auth = $this->requireAuth($req);
        if ($auth->serviceDevice) {
            throw new AppError(403, 'service_device', 'Dal tablet di servizio non si possono collegare app: accedi con il tuo account.');
        }

        return $auth;
    }

    public function show(Request $req, string $id): array
    {
        $auth = $this->requirePerson($req);
        $r = $this->pending($this->uuid($id));
        $host = parse_url($r->redirect_uri, PHP_URL_HOST) ?: $r->redirect_uri;

        return [
            'id' => $r->id,
            'client' => ['name' => $r->client_name, 'uri' => $r->client_uri, 'redirectHost' => $host],
            'user' => ['name' => $auth->user['name'], 'email' => $auth->user['email']],
            'companies' => $this->companies($auth->userId()),
            'activeCompanyId' => $auth->company['id'] ?? null,
        ];
    }

    public function approve(Request $req, string $id): array
    {
        $auth = $this->requirePerson($req);
        $r = $this->pending($this->uuid($id));
        $body = $this->parseBody($req, S::object(['companyId' => S::uuid()]));
        $company = collect($this->companies($auth->userId()))->firstWhere('id', $body['companyId']);
        if (! $company) {
            throw AppError::forbidden('Non fai parte di questa azienda.');
        }
        if (! $company['available']) {
            throw new AppError(403, 'module_not_included', $company['reason'] === 'Licenza scaduta'
                ? 'La licenza di questa azienda è scaduta: non si possono collegare app.'
                : 'L’Assistente AI non è incluso nella licenza di questa azienda. Contatta Ricetta Quadra per aggiungerlo.');
        }
        $deleted = DB::table('oauth_auth_requests')->where('id', $r->id)->delete();
        if (! $deleted) {
            throw AppError::notFound('Richiesta di collegamento');
        }
        $code = OAuth::issueCode($r, $auth->userId(), $company['id']);
        Audit::log($company['id'], $auth->userId(), 'oauth', $r->client_id, 'authorized', ['client' => $r->client_name]);
        $sep = str_contains($r->redirect_uri, '?') ? '&' : '?';

        return ['redirect' => $r->redirect_uri.$sep.http_build_query(array_filter(['code' => $code, 'state' => $r->state, 'iss' => OAuth::issuer()], fn ($v) => $v !== null))];
    }

    public function deny(Request $req, string $id): array
    {
        $this->requirePerson($req);
        $r = $this->pending($this->uuid($id));
        DB::table('oauth_auth_requests')->where('id', $r->id)->delete();
        $sep = str_contains($r->redirect_uri, '?') ? '&' : '?';

        return ['redirect' => $r->redirect_uri.$sep.http_build_query(array_filter(['error' => 'access_denied', 'error_description' => 'Accesso negato', 'state' => $r->state, 'iss' => OAuth::issuer()], fn ($v) => $v !== null))];
    }

    /** App collegate: le proprie; chi gestisce gli utenti vede anche quelle dei colleghi della stessa azienda. */
    public function connections(Request $req): array
    {
        $auth = $this->requirePerson($req);
        $all = $auth->company && $auth->can('users.manage') && ! $auth->assist;
        $q = DB::table('oauth_tokens as t')->join('oauth_clients as c', 'c.client_id', '=', 't.client_id')
            ->join('users as u', 'u.id', '=', 't.user_id')->join('companies as co', 'co.id', '=', 't.company_id')
            ->whereNull('t.revoked_at')->where('t.refresh_expires_at', '>', Clock::now());
        if ($all) {
            $q->where(fn ($w) => $w->where('t.company_id', $auth->companyId())->orWhere('t.user_id', $auth->userId()));
        } else {
            $q->where('t.user_id', $auth->userId());
        }
        $rows = $q->orderByDesc('t.created_at')->get(['t.grant_id', 't.created_at', 't.last_used_at', 't.user_id', 'c.name as client_name', 'u.name as user_name', 'co.name as company_name']);
        $first = DB::table('oauth_tokens')->whereIn('grant_id', $rows->pluck('grant_id')->unique()->all())->groupBy('grant_id')->selectRaw('grant_id, MIN(created_at) as since')->pluck('since', 'grant_id');
        $out = [];
        foreach ($rows as $r) {
            if (isset($out[$r->grant_id])) {
                continue;
            }
            $out[$r->grant_id] = [
                'id' => $r->grant_id, 'client' => $r->client_name, 'company' => $r->company_name, 'user' => $r->user_name, 'mine' => $r->user_id === $auth->userId(),
                'since' => Clock::iso($first[$r->grant_id] ?? $r->created_at), 'lastUsedAt' => Clock::iso($r->last_used_at),
            ];
        }

        return ['data' => array_values($out), 'mcpUrl' => OAuth::resource()];
    }

    public function disconnect(Request $req, string $grantId): array
    {
        $auth = $this->requirePerson($req);
        $grantId = $this->uuid($grantId);
        $row = DB::table('oauth_tokens')->where('grant_id', $grantId)->first(['user_id', 'company_id']);
        if (! $row) {
            throw AppError::notFound('Collegamento');
        }
        $own = $row->user_id === $auth->userId();
        $admin = $auth->company && $auth->companyId() === $row->company_id && $auth->can('users.manage') && ! $auth->assist;
        if (! $own && ! $admin) {
            throw AppError::forbidden();
        }
        OAuth::revokeGrant($grantId);
        Audit::log($row->company_id, $auth->userId(), 'oauth', $grantId, 'disconnected', []);

        return ['ok' => true];
    }
}
