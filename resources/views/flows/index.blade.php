@extends('layouts.app')

@section('title', 'Процессы')

@section('content')
<div class="p-6">
    <div class="mb-6 flex items-center justify-between">
        <h1 class="text-xl font-semibold text-gray-900">Процессы</h1>
        <div class="flex flex-wrap items-center gap-3">
        @if(in_array(auth()->user()->uuid, config('workflows.integration_operators'), true) && class_exists(\professionalweb\IntegrationHub\Jira\JiraOperation::class))
            <form method="POST" action="{{ route('flows.escalation') }}">@csrf
                <button type="submit" class="text-sm text-blue-700 hover:underline">Эскалация в Jira</button>
            </form>
        @endif
        <a href="{{ route('connections.index') }}" class="text-sm text-blue-700 hover:underline">Подключения</a>
        <a href="{{ route('flows.create', ['template' => 'orders']) }}" class="text-sm text-blue-700 hover:underline">Пример с условием</a>
        <a href="{{ route('flows.import') }}" class="wf-secondary">Импортировать процесс</a>
        <a href="{{ route('flows.create') }}"
           class="cursor-pointer rounded-lg bg-blue-600 px-4 py-2 text-sm font-medium text-white transition hover:bg-blue-700">
            + Создать процесс
        </a>
        </div>
    </div>

    <div class="rounded-xl bg-white shadow-sm ring-1 ring-gray-200">
        @if($flows->isEmpty())
            <div class="flex flex-col items-center justify-center py-16 text-gray-400">
                <svg class="mb-3 h-10 w-10" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5"
                          d="M9 17V7m0 10a2 2 0 01-2 2H5a2 2 0 01-2-2v-2a2 2 0 012-2h2a2 2 0 012 2m0 0V9a2 2 0 012-2h2a2 2 0 012 2v2"/>
                </svg>
                <p class="text-sm">Нет процессов. <a href="{{ route('flows.create') }}" class="text-blue-600 hover:underline">Создать первый</a></p>
            </div>
        @else
            <table class="w-full text-sm">
                <thead>
                    <tr class="border-b border-gray-200 text-left text-xs font-medium uppercase tracking-wide text-gray-500">
                        <th class="px-5 py-3">Название</th>
                        <th class="px-5 py-3">Узлов</th>
                        <th class="px-5 py-3">Активен</th>
                        <th class="px-5 py-3">По умолчанию</th>
                        <th class="px-5 py-3">Создан</th>
                        <th class="px-5 py-3"></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    @foreach($flows as $flow)
                        <tr class="hover:bg-gray-50">
                            <td class="px-5 py-3 font-medium text-gray-900">
                                {{ $flow->name }}
                                @if($flow->published_version)
                                    <a href="{{ route('flows.versions', $flow->id) }}" class="mt-1 block text-xs font-normal text-indigo-700 hover:underline">
                                        Версия {{ $flow->published_version }}@if($flow->draft_definition !== null) · Есть черновик@endif
                                    </a>
                                @endif
                                @if($flow->schedule_cron)
                                    <p class="mt-1 text-xs font-normal text-gray-500">
                                        <span data-schedule-label title="{{ $flow->schedule_cron }}">{{ $flow->schedule_cron }}</span> · {{ $flow->schedule_timezone }}
                                    </p>
                                @endif
                            </td>
                            <td class="px-5 py-3 text-gray-500">{{ $flow->published_version ? count($flow->data ?? []) : '—' }}</td>
                            <td class="px-5 py-3">
                                @if(! $flow->published_version)
                                    <span class="text-gray-500">Черновик</span>
                                @elseif($flow->is_active)
                                    <span class="inline-flex rounded-full bg-green-100 px-2 py-0.5 text-xs font-medium text-green-700">Да</span>
                                @else
                                    <span class="inline-flex rounded-full bg-gray-100 px-2 py-0.5 text-xs font-medium text-gray-500">Нет</span>
                                @endif
                            </td>
                            <td class="px-5 py-3">
                                @if($flow->is_default)
                                    <span class="inline-flex rounded-full bg-blue-100 px-2 py-0.5 text-xs font-medium text-blue-700">Да</span>
                                @else
                                    <span class="text-gray-400">—</span>
                                @endif
                            </td>
                            <td class="px-5 py-3 text-gray-400">
                                {{ $flow->created_at?->format('d.m.Y H:i') ?? '—' }}
                            </td>
                            <td class="px-5 py-3">
                                <div class="flex items-center gap-3">
                                    <a href="{{ route('flows.edit', $flow->id) }}"
                                       class="cursor-pointer text-blue-600 hover:underline">Редактировать</a>
                                    <form method="POST" action="{{ route('flows.destroy', $flow->id) }}"
                                          onsubmit="return confirm('Удалить процесс?')">
                                        @csrf
                                        @method('DELETE')
                                        <button type="submit"
                                                class="cursor-pointer text-red-500 hover:underline">Удалить</button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
            @if($flows->hasPages())
                <div class="border-t border-gray-200 px-5 py-3">
                    {{ $flows->links() }}
                </div>
            @endif
        @endif
    </div>
</div>
@endsection
