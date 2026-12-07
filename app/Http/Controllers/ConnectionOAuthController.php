<?php

namespace App\Http\Controllers;

use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Support\Uri;
use professionalweb\IntegrationHub\Connections\ExternalConnection;
use professionalweb\IntegrationHub\Connections\OAuthTokens;

class ConnectionOAuthController extends Controller
{
    public function authorizeConnection(Request $request, string $connection): RedirectResponse
    {
        $record = ExternalConnection::where('owner_id', $request->user()->uuid)->findOrFail($connection);
        $settings = $record->oauth_settings;
        abort_if($settings === null, 404);
        if ($settings['client_id'] === null) {
            return to_route('connections.edit', $record)->withErrors(['client_id' => 'Введите Client ID из настроек приложения у провайдера.']);
        }

        Gate::authorize('contact-connection', $record);
        $state = Str::random(64);
        $verifier = Str::random(64);
        $redirectUri = route('connections.oauth.callback', $record);
        $request->session()->put('connection_oauth.'.$connection, [
            'state' => $state,
            'verifier' => $verifier,
            'owner' => $record->owner_id,
            'settings' => $record->oauthSettingsFingerprint(),
            'redirect_uri' => $redirectUri,
            'expires_at' => now()->addMinutes(10)->timestamp,
        ]);
        $url = Uri::of($settings['authorize_url'])->withQuery([
            'response_type' => 'code',
            'client_id' => $settings['client_id'],
            'redirect_uri' => $redirectUri,
            'scope' => $settings['scope'],
            'state' => $state,
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
            'resource' => $record->kind === 'mcp' ? $record->endpoint : null,
        ]);

        return redirect()->away((string) $url, 302, ['Cache-Control' => 'no-store']);
    }

    public function callback(Request $request, string $connection, OAuthTokens $tokens): RedirectResponse
    {
        $owner = $request->user()->uuid;
        $key = 'connection_oauth.'.$connection;
        $pending = $request->session()->get($key);
        $state = $request->query('state');
        $redirect = to_route('connections.edit', $connection, 302, ['Referrer-Policy' => 'no-referrer', 'Cache-Control' => 'no-store']);
        if (! $pending || $pending['owner'] !== $owner || ! is_string($state) || ! hash_equals($pending['state'], $state)) {
            return $redirect->withErrors(['oauth' => 'Не удалось подтвердить запрос. Начните авторизацию заново.']);
        }
        $request->session()->forget($key);
        if ($pending['expires_at'] <= now()->timestamp) {
            return $redirect->withErrors(['oauth' => 'Время ожидания истекло. Начните авторизацию заново.']);
        }
        $code = $request->query('code');
        if ($request->query->has('error') || ! is_string($code) || $code === '') {
            return $redirect->withErrors(['oauth' => 'Провайдер не подтвердил доступ к подключению.']);
        }

        try {
            DB::transaction(function () use ($connection, $owner, $pending, $code, $tokens): void {
                $record = ExternalConnection::where('owner_id', $owner)->lockForUpdate()->findOrFail($connection);
                if ($record->oauthSettingsFingerprint() !== $pending['settings']) {
                    throw new DomainException('Настройки подключения изменились. Начните авторизацию заново.');
                }
                Gate::authorize('contact-connection', $record);
                $tokens->exchangeCode($record, $code, $pending['verifier'], $pending['redirect_uri']);
            });
        } catch (DomainException $exception) {
            return $redirect->withErrors(['oauth' => $exception->getMessage()]);
        }

        return $redirect->with('success', 'OAuth-авторизация завершена.');
    }
}
