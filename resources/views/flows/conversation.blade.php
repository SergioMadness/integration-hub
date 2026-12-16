@extends('layouts.app')

@section('title', $flow->name.' — Диалог оператора')

@section('content')
<main class="mx-auto max-w-3xl space-y-5 p-6" x-data="operatorConversation">
    <a class="text-sm text-indigo-700" href="{{ route('flows.edit', $flow->id) }}">Вернуться к процессу</a>
    <h1 class="text-2xl font-semibold">{{ $flow->name }}</h1>
    <form class="space-y-4" action="{{ route('flows.message', $flow->id) }}" @submit.prevent="send($el)">
        @csrf
        <fieldset :disabled="busy || !!pending" class="grid gap-4 sm:grid-cols-2">
            @foreach(['chat_id' => 'ID диалога', 'player_id' => 'ID игрока', 'wl_slug' => 'Бренд', 'operator_email' => 'Email оператора'] as $field => $label)
                <label class="text-sm">{{ $label }}
                    <input class="wf-input mt-1" required :readonly="started" name="{{ $field }}" type="{{ $field === 'operator_email' ? 'email' : 'text' }}" value="{{ $field === 'operator_email' ? auth()->user()->email : '' }}">
                </label>
            @endforeach
            <label class="text-sm sm:col-span-2">Переписка с игроком
                <textarea class="wf-input mt-1" name="transcript" :readonly="started" rows="3"></textarea>
            </label>
            <details class="sm:col-span-2">
                <summary class="cursor-pointer text-sm">Дополнительные данные обращения</summary>
                <div class="mt-3 grid gap-3 sm:grid-cols-2">
                    @foreach(['operator_name' => 'Имя оператора', 'chat_group' => 'Группа чата', 'channel' => 'Канал', 'chat_link' => 'Ссылка на чат', 'token' => 'Токен обращения'] as $field => $label)
                        <label class="text-sm">{{ $label }}<input class="wf-input mt-1" :readonly="started" name="{{ $field }}" maxlength="1024" type="{{ $field === 'token' ? 'password' : 'text' }}"></label>
                    @endforeach
                </div>
            </details>
        </fieldset>
        <div aria-live="polite" class="space-y-3">
            <template x-for="(turn, index) in turns" :key="index">
                <div class="space-y-1 rounded border p-3"><p class="text-sm text-slate-600" x-text="turn.query"></p><p class="whitespace-pre-wrap" x-text="turn.reply"></p></div>
            </template>
        </div>
        <label class="block text-sm">Сообщение
            <textarea class="wf-input mt-1" required maxlength="32000" rows="2" x-model="query" :readonly="busy || !!pending"></textarea>
        </label>
        <p role="alert" class="text-sm text-rose-700" x-show="error" x-text="error"></p>
        <button class="wf-primary" :disabled="busy" x-text="busy ? 'Обработка…' : pending ? 'Проверить отправку' : 'Отправить'"></button>
    </form>
</main>
@endsection
