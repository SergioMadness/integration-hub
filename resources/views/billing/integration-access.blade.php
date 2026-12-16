@extends('layouts.app')

@section('title', 'Доступ к внутренней сети')

@section('content')
<div class="mx-auto max-w-4xl space-y-5 p-6">
    <a class="text-indigo-700" href="{{ route('billing.index') }}">← Тариф и использование</a>
    <h1 class="text-2xl font-semibold">Доступ к внутренней сети</h1>
    <p>Собственные подключения к публичным HTTPS-сервисам доступны всем пользователям. Выдавайте доступ к внутренним адресам только тем, кому разрешено обращаться к ресурсам сети сервера.</p>
    <form method="GET" class="flex items-end gap-3">
        <label>Адрес электронной почты<input class="wf-input" type="email" name="email" value="{{ request('email') }}"></label>
        <button class="wf-secondary">Найти</button>
    </form>
    <ul class="divide-y divide-slate-200">
        @forelse($users as $user)
            <li class="flex items-center justify-between gap-3 py-3">
                <div><strong>{{ $user->name }}</strong><p>{{ $user->email }}</p></div>
                @if(in_array($user->uuid, config('workflows.integration_operators'), true))
                    <span>Оператор установки · доступ задан в конфигурации</span>
                @else
                    <form action="{{ route('integration-access.update', $user->uuid) }}" method="POST">
                        @csrf
                        @method('PATCH')
                        <input type="hidden" name="allowed" value="{{ $user->can_use_own_connections ? 0 : 1 }}">
                        <button class="wf-secondary">{{ $user->can_use_own_connections ? 'Отозвать допуск' : 'Разрешить внутренние адреса' }}</button>
                    </form>
                @endif
            </li>
        @empty
            <li>Пользователь не найден.</li>
        @endforelse
    </ul>
    {{ $users->links() }}
</div>
@endsection
