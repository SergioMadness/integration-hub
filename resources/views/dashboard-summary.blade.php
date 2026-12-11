<div data-dashboard-content data-timezone="{{ $zone }}" class="space-y-6">
    <header class="flex flex-wrap items-center justify-between gap-3">
        <div>
            <h1 class="text-2xl font-semibold tracking-tight text-slate-950 sm:text-3xl">Обзор процессов</h1>
            @if($flows->isNotEmpty())
                <p class="mt-1 text-sm text-slate-600">Обновлено <time datetime="{{ $now->toIso8601String() }}">{{ $now->format('d.m.Y H:i:s') }}</time> · {{ $zone }}</p>
            @endif
        </div>
        @if($flows->isNotEmpty())
            <a class="wf-primary" href="{{ route('flows.create') }}">Создать процесс</a>
        @endif
    </header>
    @if($flows->isEmpty())
        <section class="rounded-xl border border-slate-200 bg-white px-5 py-10 sm:px-8">
            <h2 class="text-xl font-semibold">Создайте первый процесс</h2>
            <p class="mt-2 text-sm text-slate-600">Можно начать с пустой схемы или открыть пример, где маршрут заказа зависит от его суммы.</p>
            <div class="mt-5 flex flex-wrap items-center gap-3">
                <a class="wf-primary" href="{{ route('flows.create') }}">Создать процесс</a>
                <a class="wf-secondary" href="{{ route('flows.create', ['template' => 'orders']) }}">Открыть пример с условием</a>
            </div>
        </section>
    @else
        <dl class="grid grid-cols-2 gap-3 lg:grid-cols-5">
            @foreach(['active' => 'Выполняются сейчас', 'started' => 'Запущено сегодня', 'failed' => 'С ошибкой сегодня', 'total' => 'Запусков за всё время', 'failed_total' => 'С ошибкой за всё время'] as $key => $label)
                <div class="flex flex-col justify-between rounded-xl border border-slate-200 bg-white p-4 sm:p-5">
                    <dt class="text-sm text-slate-600">{{ $label }}</dt>
                    <dd @class(['mt-2 text-3xl leading-none font-semibold tabular-nums sm:text-4xl',
                        'text-rose-700' => in_array($key, ['failed', 'failed_total']) && $totals->$key > 0,
                        'text-indigo-700' => $key === 'active' && $totals->active > 0])>{{ number_format($totals->$key, 0, ',', ' ') }}</dd>
                </div>
            @endforeach
        </dl>
        <div class="grid items-start gap-4 xl:grid-cols-2">
            <section class="min-w-0 rounded-xl border border-slate-200 bg-white">
                <h2 class="border-b border-slate-100 px-5 py-4 font-semibold text-slate-950">Последние ошибки</h2>
                @if($recentErrors->isEmpty())
                    <p class="px-5 py-6 text-sm text-slate-600">Запусков с ошибкой пока нет.</p>
                @else
                    <p class="px-5 pt-3 text-xs text-slate-600">Одинаковые ошибки сгруппированы по последним 100 запускам с ошибкой.</p>
                    <ul data-scroll-region="errors" class="max-h-80 divide-y divide-slate-100 overflow-auto px-5">
                        @foreach($recentErrors as $error)
                            <li class="space-y-1 py-3 text-sm">
                                <div class="flex flex-wrap items-baseline justify-between gap-x-3">
                                    <a class="font-semibold wrap-anywhere text-indigo-700 hover:underline" href="{{ route('flows.edit', ['flow' => $error['flow_id'], 'node' => $error['node']]) }}">{{ $error['name'] }}@if($error['node']) · {{ $error['node'] }}@endif</a>
                                    <time class="text-xs whitespace-nowrap text-slate-600" datetime="{{ $error['last_at']->toIso8601String() }}">{{ $error['last_at']->copy()->setTimezone($zone)->format('d.m H:i') }}</time>
                                </div>
                                <p class="wrap-anywhere text-slate-800">{{ $error['message'] }}</p>
                                @if($error['count'] > 1)<p class="text-xs font-medium text-rose-700">Случаев · {{ $error['count'] }}</p>@endif
                            </li>
                        @endforeach
                    </ul>
                @endif
            </section>
            <section class="min-w-0 rounded-xl border border-slate-200 bg-white">
                <h2 class="border-b border-slate-100 px-5 py-4 font-semibold text-slate-950">Узлы в работе</h2>
                @if($busyNodes->isEmpty())
                    <p class="px-5 py-6 text-sm text-slate-600">Сейчас ни один узел не выполняется.</p>
                @else
                    <ul data-scroll-region="busy" class="max-h-80 divide-y divide-slate-100 overflow-auto px-5">
                        @foreach($busyNodes as $node)
                            <li class="flex items-start justify-between gap-3 py-3 text-sm">
                                <div class="min-w-0">
                                    <a href="{{ route('flows.edit', ['flow' => $node->flow_id, 'node' => $node->node_id]) }}" class="font-semibold wrap-anywhere text-indigo-700 hover:underline">{{ $node->name }} · {{ $node->node_id }}</a>
                                    <p class="mt-1 text-xs text-slate-600">Дольше всего в работе · {{ \Illuminate\Support\Carbon::parse($node->oldest)->locale('ru')->shortAbsoluteDiffForHumans($now, 2) }}</p>
                                </div>
                                <span class="shrink-0 tabular-nums">В работе · <b>{{ $node->active }}</b></span>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </section>
        </div>
        <section class="overflow-hidden rounded-xl border border-slate-200 bg-white">
            <div class="flex items-baseline justify-between gap-2 px-5 py-4">
                <h2 class="font-semibold text-slate-950">Мои процессы</h2>
                <a href="{{ route('flows.index') }}" class="text-sm font-medium text-indigo-700 hover:underline">Все процессы →</a>
            </div>
            <div data-scroll-region="flows" class="overflow-x-auto">
                <table class="w-full min-w-[42rem] text-left text-sm">
                    <thead class="border-y border-slate-200 bg-slate-50 text-xs text-slate-600">
                        <tr><th scope="col" class="px-5 py-2.5">Процесс</th><th scope="col" class="px-3 py-2.5">Состояние</th><th scope="col" class="px-3 py-2.5">Запусков сегодня</th><th scope="col" class="px-3 py-2.5">Ошибок за всё время</th><th scope="col" class="px-5 py-2.5">Последний запуск</th></tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @foreach($flows as $flow)
                            <tr>
                                <th scope="row" class="px-5 py-3 font-semibold"><a href="{{ route('flows.edit', $flow->id) }}" class="wrap-anywhere text-indigo-700 hover:underline">{{ $flow->name }}</a></th>
                                <td class="px-3 py-3">{{ $flow->is_active ? 'Включён' : 'Выключен' }}</td>
                                <td class="px-3 py-3 tabular-nums">{{ $flow->started_today }}</td>
                                <td @class(['px-3 py-3 tabular-nums', 'text-rose-700' => $flow->failed_total > 0])>{{ number_format($flow->failed_total, 0, ',', ' ') }}</td>
                                <td class="px-5 py-3">
                                    @if($flow->last_started_at)
                                        <span @class(['font-medium', 'text-rose-700' => $flow->last_status === 'failed', 'text-emerald-700' => $flow->last_status === 'success'])>{{ ['running' => 'Выполняется', 'failed' => 'Ошибка', 'success' => 'Завершён'][$flow->last_status] ?? $flow->last_status }}</span>
                                        <time class="block text-xs whitespace-nowrap text-slate-600" datetime="{{ $flow->last_started_at->toIso8601String() }}">{{ $flow->last_started_at->copy()->setTimezone($zone)->format('d.m.Y H:i') }}</time>
                                    @else
                                        <span class="text-slate-600">Ещё не запускался</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    @endif
</div>
