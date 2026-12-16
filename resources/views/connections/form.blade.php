@extends('layouts.app')

@section('title', $connection->exists ? $connection->name.' — Настройки подключения' : 'Новое подключение')

@section('content')
<div class="mx-auto max-w-xl p-6">
    <a class="text-sm text-blue-700" href="{{ route('connections.index') }}">← Подключения</a>
    <h1 class="my-5 text-xl font-semibold">{{ $connection->exists ? 'Настройки подключения' : 'Новое подключение' }}</h1>
    @if($errors->any())
        <ul role="alert" class="mb-4 text-sm text-rose-700">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
    @endif
    <form method="POST" action="{{ $connection->exists ? route('connections.update', $connection) : route('connections.store') }}"
          x-data="{ kind: @js(old('kind', $connection->kind ?? 'http')), auth: @js(old('auth_mode', $connection->authMode())), clientAuth: @js(old('client_auth', $connection->oauth_settings['client_auth'] ?? 'client_secret_basic')) }"
          class="space-y-4 rounded-xl border border-slate-200 bg-white p-5">
        @csrf
        @if($connection->exists) @method('PUT') @endif
        <label class="block text-sm">Название
            <input class="wf-input mt-1" name="name" required maxlength="255" value="{{ old('name', $connection->name) }}" placeholder="CRM отдела продаж">
        </label>
        <label class="block text-sm">Тип подключения
            @if($connection->exists)
                <input class="wf-input mt-1" readonly value="{{ match ($connection->kind) { 'google-docs' => 'Google Документы', 'yandex-metrika' => 'Яндекс.Метрика', default => strtoupper($connection->kind) } }}">
                <input type="hidden" name="kind" value="{{ $connection->kind }}">
            @else
                <select class="wf-input mt-1" name="kind" x-model="kind" @change="if ($event.target.value === 'jira') auth = 'basic'; else if ($event.target.value === 'google-docs') auth = 'oauth2'; else if (['amocrm', 'yandex-metrika', 'slack'].includes($event.target.value)) auth = 'bearer'; else if (auth === 'basic') auth = 'none'">
                    <option value="jira" @selected(old('kind') === 'jira')>Jira</option>
                    <option value="http" @selected(old('kind') === 'http')>HTTP API</option>
                    <option value="mcp" @selected(old('kind') === 'mcp')>MCP · Streamable HTTP</option>
                    <option value="amocrm" @selected(old('kind') === 'amocrm')>amoCRM</option>
                    @if(class_exists(\professionalweb\IntegrationHub\GoogleDocs\Services\GoogleApi::class))
                        <option value="google-docs" @selected(old('kind') === 'google-docs')>Google Документы</option>
                    @endif
                    @if(\App\Workflows\WorkflowIntegrationAccess::isSlackOperation('slack-send-message'))
                        <option value="slack" @selected(old('kind') === 'slack')>Slack</option>
                    @endif
                    @if(class_exists(\professionalweb\IntegrationHub\YandexMetrika\Services\MetrikaClient::class))
                        <option value="yandex-metrika" @selected(old('kind') === 'yandex-metrika')>Яндекс.Метрика</option>
                    @endif
                </select>
            @endif
        </label>
        <label x-show="!['slack', 'yandex-metrika', 'google-docs'].includes(kind)" class="block text-sm">Адрес API или MCP-сервера
            <input class="wf-input mt-1" type="url" name="endpoint" required :disabled="['slack', 'yandex-metrika', 'google-docs'].includes(kind)" maxlength="2048" value="{{ old('endpoint', $connection->endpoint) }}" placeholder="https://crm.example.com/api">
            <span x-show="kind === 'amocrm'" class="text-xs text-slate-500">Введите адрес вашего аккаунта в формате https://account.amocrm.ru и долгосрочный токен приватной интеграции.</span>
            @cannot('use-private-connection-endpoints')<span class="text-xs text-slate-500">Укажите публичный HTTPS-адрес. Для внутренней сети требуется допуск администратора.</span>@endcannot
        </label>
        <label class="block text-sm">Авторизация
            <select class="wf-input mt-1" name="auth_mode" x-model="auth">
                <option value="basic" x-show="kind === 'jira'" :disabled="kind !== 'jira'">Basic Auth Jira</option>
                <option value="none" :disabled="['amocrm', 'yandex-metrika', 'slack', 'google-docs', 'jira'].includes(kind)">Без авторизации</option>
                <option value="bearer" :disabled="kind === 'jira'" x-text="kind === 'yandex-metrika' ? 'OAuth-токен Яндекса' : 'Bearer-токен'">Bearer-токен</option>
                <option value="oauth2" :disabled="['amocrm', 'yandex-metrika', 'slack', 'jira'].includes(kind)">OAuth 2.0</option>
            </select>
        </label>
        <label x-show="kind === 'jira'" class="block text-sm">Email пользователя Jira
            <input class="wf-input mt-1" type="email" name="jira_email" :disabled="kind !== 'jira'" value="{{ old('jira_email', $connection->kind === 'jira' ? explode(':', (string) $connection->token, 2)[0] : '') }}">
        </label>
        <label x-show="['basic','bearer'].includes(auth)" class="block text-sm"><span x-text="kind === 'jira' ? 'API-токен Jira' : kind === 'yandex-metrika' ? 'OAuth-токен Яндекса' : 'Bearer-токен'">Bearer-токен</span>
            <input class="wf-input mt-1" type="password" name="password" autocomplete="new-password" :disabled="!['basic','bearer'].includes(auth)">
            <span x-show="kind === 'slack'" class="text-xs text-slate-500">Укажите Bot User OAuth Token из Slack App и пригласите бота в канал. Для сообщений требуется chat:write, для загрузки файлов — files:write, для реакций — reactions:write, для открытия личного или группового диалога — im:write или mpim:write.</span>
            <span x-show="kind === 'yandex-metrika'" class="text-xs text-slate-500">Для отчётов укажите право metrika:read, для загрузки офлайн-конверсий — metrika:offline_data. <a class="text-blue-700 underline" href="https://yandex.ru/dev/metrika/ru/intro/authorization" target="_blank" rel="noopener">Как получить токен</a></span>
            @if($connection->getRawOriginal('token'))<span class="text-xs text-slate-500">Оставьте поле пустым, чтобы сохранить текущий токен для этого адреса.</span>@endif
        </label>
        <fieldset x-show="auth === 'oauth2'" x-cloak :disabled="auth !== 'oauth2'" class="space-y-4">
            <p x-show="kind === 'google-docs'" class="text-sm text-slate-600">В Google Cloud включите Google Docs API и Google Drive API, затем создайте клиент OAuth типа «Веб-приложение».</p>
            @if($connection->exists)
                <label class="block text-sm">Адрес возврата (Redirect URI)
                    <input class="wf-input mt-1" readonly value="{{ route('connections.oauth.callback', $connection) }}">
                    <span class="text-xs text-slate-500">Укажите этот адрес в настройках приложения у провайдера.</span>
                </label>
            @else
                <p class="text-sm text-slate-600">Адрес возврата появится после сохранения подключения. Если провайдер запрашивает его при регистрации приложения, Client ID и секрет можно заполнить позже.</p>
            @endif
            <label x-show="kind !== 'google-docs'" class="block text-sm">URL авторизации
                <input class="wf-input mt-1" type="url" name="authorize_url" :disabled="kind === 'google-docs'" :required="auth === 'oauth2' && kind !== 'google-docs'" maxlength="2048" value="{{ old('authorize_url', $connection->oauth_settings['authorize_url'] ?? '') }}">
            </label>
            <label x-show="kind !== 'google-docs'" class="block text-sm">URL получения токена
                <input class="wf-input mt-1" type="url" name="token_url" :disabled="kind === 'google-docs'" :required="auth === 'oauth2' && kind !== 'google-docs'" maxlength="2048" value="{{ old('token_url', $connection->oauth_settings['token_url'] ?? '') }}">
            </label>
            <label class="block text-sm">Client ID
                <input class="wf-input mt-1" name="client_id" maxlength="1024" value="{{ old('client_id', $connection->oauth_settings['client_id'] ?? '') }}">
            </label>
            <label x-show="kind !== 'google-docs'" class="block text-sm">Способ аутентификации клиента
                <select class="wf-input mt-1" name="client_auth" :disabled="kind === 'google-docs'" x-model="clientAuth">
                    <option value="client_secret_basic">Секрет в заголовке (HTTP Basic)</option>
                    <option value="client_secret_post">Секрет в теле запроса</option>
                    <option value="basic" x-show="kind === 'jira'" :disabled="kind !== 'jira'">Basic Auth Jira</option>
                <option value="none">Публичный клиент (без секрета)</option>
                </select>
            </label>
            <label x-show="kind === 'google-docs' || clientAuth !== 'none'" class="block text-sm">Client Secret
                <input class="wf-input mt-1" type="password" name="client_secret" autocomplete="new-password" :disabled="kind !== 'google-docs' && clientAuth === 'none'">
                @if($connection->oauth_settings['client_secret'] ?? null)<span class="text-xs text-slate-500">Оставьте пустым, чтобы сохранить секрет этого клиента.</span>@endif
            </label>
            <label x-show="kind === 'google-docs'" class="block text-sm">Доступ к Google Диску
                <select class="wf-input mt-1" name="google_scope" :disabled="kind !== 'google-docs'">
                    @foreach(['drive.file' => 'Файлы, созданные или открытые этим приложением', 'drive.readonly' => 'Чтение доступных файлов Диска', 'drive' => 'Чтение и изменение доступных файлов Диска'] as $scope => $label)
                        <option value="{{ $scope }}" @selected(old('google_scope', basename($connection->oauth_settings['scope'] ?? 'drive.file')) === $scope)>{{ $label }}</option>
                    @endforeach
                </select>
            </label>
            <label x-show="kind !== 'google-docs'" class="block text-sm">Права доступа (scope)
                <input class="wf-input mt-1" name="scope" :disabled="kind === 'google-docs'" maxlength="2048" value="{{ old('scope', $connection->oauth_settings['scope'] ?? '') }}" placeholder="orders.read orders.write">
                <span class="text-xs text-slate-500">Укажите права через пробел, если их требует провайдер.</span>
            </label>
        </fieldset>
        <button type="submit" class="wf-primary">Сохранить подключение</button>
    </form>
    @if($connection->authMode() === 'oauth2')
        <form method="POST" action="{{ route('connections.oauth.authorize', $connection) }}" class="mt-4 space-y-3 rounded-xl border border-slate-200 bg-white p-5">
            @csrf
            <p class="text-sm" role="status">{{ $connection->hasOAuthGrant() ? 'Доступ через OAuth предоставлен.' : 'Требуется авторизация у провайдера.' }}</p>
            @if($connection->oauth_settings['client_id'] !== null)
                <button type="submit" class="wf-primary">{{ $connection->hasOAuthGrant() ? 'Авторизовать повторно' : 'Авторизовать подключение' }}</button>
            @else
                <p class="text-sm text-slate-600">Для авторизации сохраните Client ID, полученный у провайдера.</p>
            @endif
        </form>
    @endif
</div>
@endsection
