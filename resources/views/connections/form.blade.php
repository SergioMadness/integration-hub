@extends('layouts.app')

@section('content')
<div class="mx-auto max-w-xl p-6">
    <a class="text-sm text-blue-700" href="{{ route('connections.index') }}">← Подключения</a>
    <h1 class="my-5 text-xl font-semibold">{{ $connection->exists ? 'Настройки подключения' : 'Новое подключение' }}</h1>
    @if($errors->any())
        <ul role="alert" class="mb-4 text-sm text-rose-700">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
    @endif
    <form method="POST" action="{{ $connection->exists ? route('connections.update', $connection) : route('connections.store') }}"
          x-data="{ auth: @js(old('auth_mode', $connection->authMode())), clientAuth: @js(old('client_auth', $connection->oauth_settings['client_auth'] ?? 'client_secret_basic')) }"
          class="space-y-4 rounded-xl border border-slate-200 bg-white p-5">
        @csrf
        @if($connection->exists) @method('PUT') @endif
        <label class="block text-sm">Название
            <input class="wf-input mt-1" name="name" required maxlength="255" value="{{ old('name', $connection->name) }}" placeholder="CRM отдела продаж">
        </label>
        <label class="block text-sm">Тип подключения
            @if($connection->exists)
                <input class="wf-input mt-1" readonly value="{{ strtoupper($connection->kind) }}">
                <input type="hidden" name="kind" value="{{ $connection->kind }}">
            @else
                <select class="wf-input mt-1" name="kind">
                    <option value="http" @selected(old('kind') === 'http')>HTTP API</option>
                    <option value="mcp" @selected(old('kind') === 'mcp')>MCP · Streamable HTTP</option>
                </select>
            @endif
        </label>
        <label class="block text-sm">Адрес API или MCP-сервера
            <input class="wf-input mt-1" type="url" name="endpoint" required maxlength="2048" value="{{ old('endpoint', $connection->endpoint) }}" placeholder="https://crm.example.com/api">
            @cannot('use-private-connection-endpoints')<span class="text-xs text-slate-500">Укажите публичный HTTPS-адрес. Для внутренней сети требуется допуск администратора.</span>@endcannot
        </label>
        <label class="block text-sm">Авторизация
            <select class="wf-input mt-1" name="auth_mode" x-model="auth">
                <option value="none">Без авторизации</option>
                <option value="bearer">Bearer-токен</option>
                <option value="oauth2">OAuth 2.0</option>
            </select>
        </label>
        <label x-show="auth === 'bearer'" class="block text-sm">Bearer-токен
            <input class="wf-input mt-1" type="password" name="password" autocomplete="new-password" :disabled="auth !== 'bearer'">
            @if($connection->getRawOriginal('token'))<span class="text-xs text-slate-500">Оставьте поле пустым, чтобы сохранить текущий токен для этого адреса.</span>@endif
        </label>
        <fieldset x-show="auth === 'oauth2'" x-cloak :disabled="auth !== 'oauth2'" class="space-y-4">
            @if($connection->exists)
                <label class="block text-sm">Адрес возврата (Redirect URI)
                    <input class="wf-input mt-1" readonly value="{{ route('connections.oauth.callback', $connection) }}">
                    <span class="text-xs text-slate-500">Укажите этот адрес в настройках приложения у провайдера.</span>
                </label>
            @else
                <p class="text-sm text-slate-600">Адрес возврата появится после сохранения подключения. Если провайдер запрашивает его при регистрации приложения, Client ID и секрет можно заполнить позже.</p>
            @endif
            <label class="block text-sm">URL авторизации
                <input class="wf-input mt-1" type="url" name="authorize_url" :required="auth === 'oauth2'" maxlength="2048" value="{{ old('authorize_url', $connection->oauth_settings['authorize_url'] ?? '') }}">
            </label>
            <label class="block text-sm">URL получения токена
                <input class="wf-input mt-1" type="url" name="token_url" :required="auth === 'oauth2'" maxlength="2048" value="{{ old('token_url', $connection->oauth_settings['token_url'] ?? '') }}">
            </label>
            <label class="block text-sm">Client ID
                <input class="wf-input mt-1" name="client_id" maxlength="1024" value="{{ old('client_id', $connection->oauth_settings['client_id'] ?? '') }}">
            </label>
            <label class="block text-sm">Способ аутентификации клиента
                <select class="wf-input mt-1" name="client_auth" x-model="clientAuth">
                    <option value="client_secret_basic">Секрет в заголовке (HTTP Basic)</option>
                    <option value="client_secret_post">Секрет в теле запроса</option>
                    <option value="none">Публичный клиент (без секрета)</option>
                </select>
            </label>
            <label x-show="clientAuth !== 'none'" class="block text-sm">Client Secret
                <input class="wf-input mt-1" type="password" name="client_secret" autocomplete="new-password" :disabled="clientAuth === 'none'">
                @if($connection->oauth_settings['client_secret'] ?? null)<span class="text-xs text-slate-500">Оставьте пустым, чтобы сохранить секрет этого клиента.</span>@endif
            </label>
            <label class="block text-sm">Права доступа (scope)
                <input class="wf-input mt-1" name="scope" maxlength="2048" value="{{ old('scope', $connection->oauth_settings['scope'] ?? '') }}" placeholder="orders.read orders.write">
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
