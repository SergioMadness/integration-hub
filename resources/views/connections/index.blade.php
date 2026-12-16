@extends('layouts.app')

@section('title', 'Подключения')

@section('content')
<div class="mx-auto max-w-4xl p-6">
    <header class="mb-6 flex flex-wrap items-center gap-3">
        <h1 class="flex-1 text-xl font-semibold">Подключения</h1>
        @if(Route::has('mcp-tokens.index'))
            <a class="wf-secondary" href="{{ route('mcp-tokens.index') }}">MCP-сервер</a>
        @endif
        <a class="wf-primary" href="{{ route('connections.create') }}">Добавить подключение</a>
    </header>
    <div class="divide-y divide-slate-200 rounded-xl border border-slate-200 bg-white">
        @forelse($connections as $connection)
            <div class="flex flex-wrap items-center gap-3 p-4">
                <div class="min-w-0 flex-1">
                    <a class="font-medium text-blue-700 hover:underline" href="{{ route('connections.edit', $connection) }}">{{ $connection->name }}</a>
                    <p class="break-all text-sm text-slate-600">{{ match ($connection->kind) { 'google-docs' => 'Google Документы', 'yandex-metrika' => 'Яндекс.Метрика', default => strtoupper($connection->kind) } }} · {{ $connection->endpoint }}</p>
                    @if($connection->authMode() === 'oauth2')
                        <p class="text-xs text-slate-500">{{ $connection->hasOAuthGrant() ? 'OAuth · Доступ предоставлен' : 'OAuth · Требуется авторизация' }}</p>
                    @endif
                </div>
                <form method="POST" action="{{ route('connections.destroy', $connection) }}" onsubmit="return confirm('Удалить подключение? Блокам с этим подключением потребуется выбрать другое.')">
                    @csrf @method('DELETE')
                    <button class="text-sm text-rose-700" type="submit">Удалить</button>
                </form>
            </div>
        @empty
            <p class="p-5 text-sm text-slate-600">Подключений пока нет. Добавьте подключение для использования в процессах.</p>
        @endforelse
    </div>
    <a class="mt-5 inline-block text-sm text-blue-700" href="{{ route('flows.index') }}">← К процессам</a>
</div>
@endsection
