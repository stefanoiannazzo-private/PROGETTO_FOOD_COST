<?php

use App\Http\Controllers\McpController;
use App\Http\Controllers\OAuthController;
use Illuminate\Support\Facades\Route;

/*
 * NUOVO (D41) — Assistente AI: server MCP e server di autorizzazione OAuth 2.1.
 * Senza sessione né CSRF del browser: si entra solo con un token OAuth (Bearer) ottenuto dopo il consenso in /autorizza.
 */
Route::get('/.well-known/oauth-protected-resource', [OAuthController::class, 'protectedResource']);
Route::get('/.well-known/oauth-protected-resource/mcp', [OAuthController::class, 'protectedResource']);
Route::get('/.well-known/oauth-authorization-server', [OAuthController::class, 'authorizationServer']);
Route::get('/.well-known/oauth-authorization-server/mcp', [OAuthController::class, 'authorizationServer']);
Route::get('/.well-known/openid-configuration', [OAuthController::class, 'authorizationServer']);
Route::get('/mcp/.well-known/oauth-protected-resource', [OAuthController::class, 'protectedResource']);
Route::get('/.well-known/openai-apps-challenge', fn () => \App\Http\Controllers\Api\PublicSiteController::openaiChallenge()); // NUOVO (D42)
Route::options('/.well-known/{any}', [OAuthController::class, 'preflight'])->where('any', '.*');

Route::get('/oauth/authorize', [OAuthController::class, 'authorize']);
Route::post('/oauth/token', [OAuthController::class, 'token']);
Route::post('/oauth/register', [OAuthController::class, 'register']);
Route::post('/oauth/revoke', [OAuthController::class, 'revoke']);
Route::options('/oauth/{any}', [OAuthController::class, 'preflight'])->where('any', '.*');

Route::match(['GET', 'POST', 'DELETE', 'OPTIONS'], '/mcp', [McpController::class, 'handle']);
