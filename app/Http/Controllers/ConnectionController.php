<?php

namespace App\Http\Controllers;

use App\Workflows\WorkflowIntegrationAccess;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use professionalweb\IntegrationHub\Amocrm\Services\AmocrmClient;
use professionalweb\IntegrationHub\Connections\ExternalConnection;
use professionalweb\IntegrationHub\GoogleDocs\Services\GoogleApi;
use professionalweb\IntegrationHub\Mcp\McpTools;
use professionalweb\IntegrationHub\YandexMetrika\Services\MetrikaClient;

class ConnectionController extends Controller
{
    public function index(Request $request): View
    {
        $connections = ExternalConnection::where('owner_id', $request->user()->uuid)->orderBy('name')->get();

        return view('connections.index', compact('connections'));
    }

    public function create(): View
    {
        return view('connections.form', ['connection' => new ExternalConnection]);
    }

    public function edit(Request $request, string $connection): View
    {
        return view('connections.form', ['connection' => $this->owned($request, $connection)]);
    }

    public function store(Request $request): RedirectResponse
    {
        $connection = new ExternalConnection;
        $connection->owner_id = $request->user()->uuid;

        return $this->save($request, $connection);
    }

    public function update(Request $request, string $connection): RedirectResponse
    {
        return DB::transaction(fn () => $this->save($request, ExternalConnection::where('owner_id', $request->user()->uuid)
            ->lockForUpdate()->findOrFail($connection)));
    }

    public function destroy(Request $request, string $connection): RedirectResponse
    {
        $this->owned($request, $connection)->delete();

        return to_route('connections.index');
    }

    public function tools(Request $request, string $connection): JsonResponse
    {
        abort_unless(class_exists(McpTools::class), 404);
        $record = $this->owned($request, $connection);
        abort_unless($record->kind === 'mcp', 404);
        Gate::authorize('contact-connection', $record);
        try {
            return response()->json(app(McpTools::class)->catalog($record))->header('Cache-Control', 'no-store');
        } catch (DomainException $exception) {
            return response()->json(['message' => $exception->getMessage()], 502);
        }
    }

    private function owned(Request $request, string $id): ExternalConnection
    {
        return ExternalConnection::where('owner_id', $request->user()->uuid)->findOrFail($id);
    }

    public function pipelines(Request $request, string $connection): JsonResponse
    {
        abort_unless(class_exists(AmocrmClient::class), 404);
        $record = $this->owned($request, $connection);
        abort_unless($record->kind === 'amocrm', 404);
        Gate::authorize('contact-connection', $record);
        try {
            return response()->json((new AmocrmClient($record))->pipelines())->header('Cache-Control', 'no-store');
        } catch (DomainException $exception) {
            return response()->json(['message' => $exception->getMessage()], 502);
        }
    }

    private function save(Request $request, ExternalConnection $connection): RedirectResponse
    {
        if ($request->input('kind') === 'google-docs') {
            if (! class_exists(GoogleApi::class)) {
                throw ValidationException::withMessages(['kind' => 'Модуль Google Документов недоступен.']);
            }
            $request->validate(['auth_mode' => ['required', 'in:bearer,oauth2']]);
            $request->merge(['endpoint' => GoogleApi::DOCS]);
            if ($request->input('auth_mode') === 'oauth2') {
                $prefix = 'https://www.googleapis.com/auth/';
                $request->validate(['google_scope' => ['sometimes', 'in:drive.file,drive.readonly,drive']]);
                $request->merge([
                    'authorize_url' => 'https://accounts.google.com/o/oauth2/v2/auth?access_type=offline&prompt=consent',
                    'token_url' => 'https://oauth2.googleapis.com/token',
                    'client_auth' => 'client_secret_post',
                    'scope' => $prefix.$request->input('google_scope', 'drive.file'),
                ]);
            }
        }
        if ($request->input('kind') === 'yandex-metrika') {
            if (! class_exists(MetrikaClient::class)) {
                throw ValidationException::withMessages(['kind' => 'Модуль Яндекс.Метрики недоступен.']);
            }
            $request->merge(['endpoint' => MetrikaClient::ENDPOINT]);
        }
        if ($request->input('kind') === 'slack') {
            if (! WorkflowIntegrationAccess::isSlackOperation('slack-send-message')) {
                throw ValidationException::withMessages(['kind' => 'Модуль Slack недоступен.']);
            }
            $request->merge(['endpoint' => 'https://slack.com/api']);
        }
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'kind' => ['required', 'in:http,mcp,amocrm,yandex-metrika,slack,google-docs,jira'],
            'endpoint' => ['required', 'string', 'max:2048', 'url:http,https'],
            'auth_mode' => ['required', 'in:none,bearer,oauth2,basic'],
            'jira_email' => ['exclude_unless:kind,jira', 'required', 'email', 'max:254', 'not_regex:/:/'],
            'password' => ['nullable', 'string', 'max:8192', 'regex:/^[\x21-\x7e]+$/D'],
            'authorize_url' => ['exclude_unless:auth_mode,oauth2', 'required', 'string', 'max:2048', 'url:https'],
            'token_url' => ['exclude_unless:auth_mode,oauth2', 'required', 'string', 'max:2048', 'url:https'],
            'client_id' => ['exclude_unless:auth_mode,oauth2', 'nullable', 'string', 'max:1024'],
            'client_auth' => ['exclude_unless:auth_mode,oauth2', 'required', 'in:none,client_secret_basic,client_secret_post'],
            'client_secret' => ['exclude_unless:auth_mode,oauth2', 'nullable', 'string', 'max:8192'],
            'scope' => ['exclude_unless:auth_mode,oauth2', 'nullable', 'string', 'max:2048'],
        ]);
        if ($data['kind'] === 'yandex-metrika' && $data['auth_mode'] !== 'bearer') {
            throw ValidationException::withMessages(['auth_mode' => 'Для Яндекс.Метрики укажите OAuth-токен Яндекса.']);
        }
        if ($data['kind'] === 'slack' && $data['auth_mode'] !== 'bearer') {
            throw ValidationException::withMessages(['auth_mode' => 'Для Slack укажите Bot User OAuth Token.']);
        }
        if ($data['kind'] === 'amocrm') {
            if (! preg_match('~^https://[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.amocrm\.ru/?$~iD', $data['endpoint'])) {
                throw ValidationException::withMessages(['endpoint' => 'Укажите адрес аккаунта в формате https://account.amocrm.ru.']);
            }
            if ($data['auth_mode'] !== 'bearer') {
                throw ValidationException::withMessages(['auth_mode' => 'Для amoCRM выберите долгосрочный Bearer-токен интеграции.']);
            }
        }
        if (($data['kind'] === 'jira') !== ($data['auth_mode'] === 'basic')) {
            throw ValidationException::withMessages(['auth_mode' => 'Для Jira выберите Basic Auth.']);
        }
        $parts = parse_url($data['endpoint']);
        if (! $parts || empty($parts['host']) || isset($parts['user']) || isset($parts['fragment'])
            || (in_array($data['kind'], ['http', 'jira'], true) && isset($parts['query'])) || ($data['kind'] === 'jira' && ($parts['scheme'] ?? null) !== 'https') || str_contains($data['endpoint'], '\\')) {
            throw ValidationException::withMessages(['endpoint' => 'Укажите адрес сервера без логина и фрагмента. Базовый HTTP URL должен быть без строки запроса.']);
        }
        if ($connection->exists && $connection->kind !== $data['kind']) {
            throw ValidationException::withMessages(['kind' => 'Для другого типа создайте отдельное подключение.']);
        }
        if ($data['auth_mode'] === 'oauth2') {
            $this->configureOAuth($connection, $data);
        } else {
            $this->configureStaticToken($connection, $data);
        }
        $connection->fill(['name' => $data['name'], 'endpoint' => $data['endpoint'], 'kind' => $data['kind']])->save();

        if ($data['auth_mode'] === 'oauth2') {
            return to_route('connections.edit', $connection)->with('success', 'Подключение сохранено.');
        }

        return to_route('connections.index')->with('success', 'Подключение сохранено.');
    }

    private function configureStaticToken(ExternalConnection $connection, array $data): void
    {
        if ($data['kind'] === 'jira') {
            if (isset($data['password'])) {
                $connection->token = $data['jira_email'].':'.$data['password'];
            } elseif ($connection->endpoint !== $data['endpoint'] || ! str_starts_with((string) $connection->token, $data['jira_email'].':')) {
                throw ValidationException::withMessages(['password' => 'Введите API-токен Jira для указанного адреса и email.']);
            }
        } elseif ($data['auth_mode'] === 'none') {
            $connection->token = null;
        } elseif (isset($data['password'])) {
            $connection->token = $data['password'];
        } elseif ($connection->token === null || $connection->endpoint !== $data['endpoint']) {
            throw ValidationException::withMessages(['password' => $data['kind'] === 'yandex-metrika'
                ? 'Введите OAuth-токен Яндекса.'
                : 'Введите Bearer-токен для указанного адреса.']);
        }
        $connection->oauth_settings = null;
        $connection->oauth_tokens = null;
    }

    private function configureOAuth(ExternalConnection $connection, array $data): void
    {
        foreach (['endpoint', 'authorize_url', 'token_url'] as $field) {
            $url = $data[$field];
            $parts = parse_url($url);
            if (strtolower($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])
                || isset($parts['user']) || isset($parts['fragment']) || preg_match('/[\x00-\x20\x7f\\\\]/', $url)) {
                throw ValidationException::withMessages([$field => 'Для OAuth укажите HTTPS-адрес без логина и фрагмента.']);
            }
        }
        $previous = $connection->oauth_settings;
        $settings = [
            'authorize_url' => $data['authorize_url'],
            'token_url' => $data['token_url'],
            'client_id' => $data['client_id'] ?? null,
            'client_auth' => $data['client_auth'],
            'client_secret' => null,
            'scope' => $data['scope'] ?? null,
        ];
        if ($settings['client_auth'] !== 'none' && $settings['client_id'] !== null) {
            $sameClient = $previous && $previous['token_url'] === $settings['token_url']
                && $previous['authorize_url'] === $settings['authorize_url'] && $previous['client_id'] === $settings['client_id'];
            $settings['client_secret'] = $data['client_secret'] ?? ($sameClient ? $previous['client_secret'] : null);
            if ($settings['client_secret'] === null) {
                throw ValidationException::withMessages(['client_secret' => 'Введите секрет клиента для указанного OAuth-сервера.']);
            }
        }
        if ($settings !== $previous || $connection->endpoint !== $data['endpoint']) {
            $connection->oauth_settings = $settings;
            $connection->oauth_tokens = null;
        }
        $connection->token = null;
    }
}
