@php
    $num = static fn ($n, $digits = 0) => number_format($n, $digits, ',', ' ');
    $rate = static fn ($n, $total) => $total ? $num(100 * $n / $total, 1).'%' : '—';
    $link = static fn ($params) => route('metrics.index', array_filter($params + $filters));
    $titles = ['modules' => 'Модули', 'clients' => 'Клиенты', 'flows' => 'Процессы', 'errors' => 'Ошибки', 'services' => 'Сервисы', 'history' => 'Журнал заданий'];
    $labels = ['events' => 'API событий', 'webhook' => 'Вебхуки', 'mcp' => 'MCP', 'operator' => 'Оператор', 'schedule' => 'По расписанию', 'workflow' => 'Дочерние', 'manual' => 'Вручную'];
    $complete = $current['success'] + $current['failed'];
@endphp
<div data-dashboard-content class="space-y-5 tabular-nums">
    <div class="flex flex-wrap justify-between gap-2 text-xs text-slate-500">
        <span>{{ $from->format('d.m.Y H:i') }} — {{ min($until->subSecond(), $now)->format('d.m.Y H:i') }} UTC · по времени поступления</span>
        <span>Обновлено {{ $now->format('H:i:s') }} UTC · каждые 30 с</span>
    </div>
    <dl class="grid grid-cols-2 gap-3 xl:grid-cols-4">
        @foreach(['call' => 'Входящие вызовы', 'external' => 'Запуски от вызовов', 'done' => 'Выполнено заданий', 'success' => 'Успешность процессов'] as $key => $title)
            <div class="rounded-xl border border-slate-200 bg-white p-4 sm:p-5">
                <dt class="text-sm font-medium text-slate-600">{{ $title }}</dt>
                <dd class="my-2 flex flex-wrap items-baseline gap-2">
                    <span class="text-2xl font-semibold tracking-tight sm:text-3xl">{{ $key === 'success' ? $rate($current['success'], $complete) : $num($current[$key]) }}</span>
                    @if($key !== 'success' && $previous[$key])
                        <span class="text-xs font-medium text-slate-500" title="К предыдущему периоду той же длины">{{ $current[$key] > $previous[$key] ? '+' : '' }}{{ $num(($current[$key] / $previous[$key] - 1) * 100, 1) }}%</span>
                    @endif
                </dd>
                <dd class="text-xs text-slate-500">
                    @switch($key)
                        @case('call') Повторов {{ $num($current['duplicate']) }} · Отклонено {{ $num($current['rejected']) }} @break
                        @case('external') Всего запусков {{ $num($current['process']) }} @break
                        @case('done') Ошибок {{ $num($current['errors']) }} · Повторов {{ $num($current['retries']) }}@if($current['unstarted']) · Не начато {{ $num($current['unstarted']) }}@endif @break
                        @default Завершено {{ $num($complete) }} · С ошибкой {{ $num($current['failed']) }}
                    @endswitch
                </dd>
            </div>
        @endforeach
    </dl>
    <div class="flex flex-wrap items-center gap-x-6 gap-y-2 text-sm text-slate-600">
        <b class="flex items-center gap-2 text-slate-900"><span class="size-2 rounded-full bg-teal-500"></span>Сейчас</b>
        <span>Процессов в работе <b class="text-slate-950">{{ $active['active'] }}</b></span>
        <span>Дольше {{ config('metrics.stuck_seconds') % 60 === 0 ? config('metrics.stuck_seconds') / 60 .' мин' : config('metrics.stuck_seconds').' с' }} <b @class(['text-rose-700' => $active['stuck']])>{{ $active['stuck'] }}</b></span>
        <a class="text-indigo-700 hover:underline" href="{{ $link(['tab' => 'services']) }}">Вся система · {{ $services->sum('waiting') }} в очереди · {{ $services->sum('running') }} в работе →</a>
    </div>

    <div class="grid gap-4 xl:grid-cols-[minmax(0,2fr)_minmax(320px,1fr)]">
        <section class="min-w-0 rounded-xl border border-slate-200 bg-white p-5" x-data="{ chart: sessionStorage.getItem('metrics.chart') || 'calls' }">
            <div class="mb-4 flex flex-wrap items-center justify-between gap-2">
                <h2 class="font-semibold">{{ $hourly ? 'По часам' : 'По дням' }}</h2>
                <div class="flex flex-wrap gap-1 text-xs font-medium">
                    @foreach(['calls' => 'Вызовы', 'tasks' => 'Задания', 'time' => 'Время', 'queue' => 'Очередь системы'] as $mode => $label)
                        <button class="cursor-pointer rounded-md px-2 py-1.5 hover:bg-indigo-50" type="button"
                                :class="chart === '{{ $mode }}' ? 'bg-indigo-50 text-indigo-700' : 'text-slate-600'"
                                :aria-pressed="chart === '{{ $mode }}'" @click="chart = '{{ $mode }}'; sessionStorage.setItem('metrics.chart', chart)">{{ $label }}</button>
                    @endforeach
                </div>
            </div>
            @include('metrics-chart', ['mode' => 'calls', 'first' => 'Входящие вызовы', 'second' => 'Запуски от вызовов'])
            @include('metrics-chart', ['mode' => 'tasks', 'first' => 'Завершено заданий', 'second' => 'Из них с ошибкой'])
            @include('metrics-chart', ['mode' => 'time', 'first' => 'Процесс, мс в среднем', 'second' => 'Задание, мс в среднем'])
            @include('metrics-chart', ['mode' => 'queue', 'first' => 'Пик очереди, шт.', 'second' => 'Макс. ожидание, с'])
        </section>
        <section class="rounded-xl border border-slate-200 bg-white p-5">
            <h2 class="mb-4 font-semibold">Источники запусков</h2>
            <div class="grid grid-cols-[1fr_auto_auto] items-center gap-x-4 gap-y-3 text-right text-sm">
                <span></span><span class="text-xs text-slate-500">Вызовы</span><span class="text-xs text-slate-500">Запуски</span>
                @forelse($sources as $key => $row)
                    <a class="text-left font-medium text-indigo-700 hover:underline" href="{{ $link(['source' => $key]) }}">{{ $labels[$key] ?? $key }}</a>
                    <span>{{ $num($row['call']) }}</span><b>{{ $num($row['process']) }}</b>
                @empty
                    <p class="col-span-3 text-left text-slate-500">За этот период нет запусков.</p>
                @endforelse
            </div>
            @if(isset($filters['source']))
                <a class="mt-4 inline-block text-xs text-indigo-700" href="{{ $link(['source' => null]) }}">Все источники</a>
            @endif
        </section>
    </div>

    <section id="breakdown" class="overflow-hidden rounded-xl border border-slate-200 bg-white">
        <nav aria-label="Разбивка статистики" class="flex flex-wrap gap-x-4 border-b border-slate-200 px-4 text-sm font-medium sm:gap-x-6">
            @foreach($titles as $key => $title)
                <a @if($tab === $key) aria-current="page" @endif href="{{ $link(['tab' => $key, 'error_code' => null]) }}#breakdown"
                   @class(['border-b-2 py-3.5', 'border-indigo-600 text-indigo-700' => $tab === $key, 'border-transparent text-slate-600 hover:text-indigo-600' => $tab !== $key])>{{ $title }}</a>
            @endforeach
        </nav>
        <div class="max-h-[34rem] overflow-auto" data-scroll-region="breakdown">
        <table class="monitor-table">
        @if($tab === 'modules')
            @php($expanded = isset($filters['module']) || isset($filters['operation']))
            <thead><tr><th>{{ $expanded ? 'Операция' : 'Модуль' }}</th><th>Завершено</th><th>В работе</th><th>Очередь</th><th>Ошибки</th><th>Повторы</th><th>Не начато</th><th>Ожидание</th><th>Среднее</th><th>P95 ≈</th><th>HTTP</th></tr></thead>
            <tbody>
            @forelse($groups[$expanded ? 'operations' : 'modules'] as $key => $row)
                <tr>
                    <td><a title="{{ $key }}" href="{{ $link($expanded ? ['tab' => 'flows', 'operation' => $key] : ['module' => $key]) }}#breakdown">{{ ($expanded ? $operationLabels : $moduleLabels)[$key] ?? $key }} →</a></td>
                    <td><span class="mr-2 inline-block h-1.5 w-14 rounded bg-slate-100"><span class="block h-full rounded bg-indigo-500" style="width:{{ 100*$row['module']/max(1,$current['module']) }}%"></span></span>{{ $num($row['done']) }}</td>
                    <td>{{ $row['running'] }}</td><td>{{ $row['queued'] }}</td>
                    <td @class(['text-rose-700' => $row['errors']])>{{ $row['errors'] }} · {{ $rate($row['errors'], $row['done']) }}</td>
                    <td>{{ $row['retries'] }}</td><td>{{ $row['unstarted'] }}</td>
                    @foreach(['wait', 'duration'] as $key)
                        <td>{{ $row['done'] ? $num($row[$key]/$row['done'], 1).' мс' : '—' }}</td>
                    @endforeach
                    <td>{{ isset($row['p95']) ? $num($row['p95']).' мс' : '—' }}</td><td>{{ $num($row['api']) }}</td>
                </tr>
            @empty
                <tr><td colspan="11">За этот период заданий нет.</td></tr>
            @endforelse
            </tbody>
        @elseif(in_array($tab, ['clients','flows']))
            <thead><tr><th>{{ $tab === 'clients' ? 'Клиент' : 'Процесс' }}</th><th>Запуски</th><th>Задания</th><th>Доля заданий</th><th>Ошибки заданий</th><th>HTTP</th><th>Токены</th><th>Оценка ИИ</th>@if($tab === 'clients')<th>Тариф сейчас · запуски / шаги</th>@endif</tr></thead>
            <tbody>
            @forelse($groups[$tab] as $id => $row)
                <tr>
                    <td><a title="{{ $id }}" href="{{ $link($tab === 'clients' ? ['tab' => 'flows', 'owner_id' => $id] : ['tab' => 'history', 'flow_id' => $id]) }}#breakdown">{{ ($tab === 'clients' ? $clients : $flows)->get($id, substr($id, 0, 8)) }} →</a>
                    <span class="block text-xs text-slate-500">{{ $tab === 'clients' ? substr($id, 0, 8) : $clients->get($row['owner_id']) }}</span></td>
                    <td>{{ $num($row['process']) }}</td><td>{{ $num($row['done']) }}</td><td>{{ $rate($row['done'], $current['done']) }}</td><td>{{ $num($row['errors']) }}</td>
                    <td>{{ $num($row['api']) }}</td><td>{{ $num($row['tokens']) }}</td><td>{{ isset($row['cost']) ? $num($row['cost']/1000000, 4).' ₽' : '—' }}</td>
                    @if($tab === 'clients')
                        <td>@if($plan = $plans->get($id)){{ $plan->name }} · {{ $rate($plan->runs_used, $plan->run_limit) }} / {{ $rate($plan->steps_used, $plan->step_limit) }}@else — @endif</td>
                    @endif
                </tr>
            @empty
                <tr><td colspan="9">Нет данных за период.</td></tr>
            @endforelse
            </tbody>
        @elseif($tab === 'errors')
            <thead><tr><th>Причина</th><th>Уровень</th><th>Операция или источник</th><th>Случаев</th><th>Клиентов</th></tr></thead>
            <tbody>
            @forelse($incidents as $incident)
                <tr><td>
                    @if($incident['operation'])
                        <a href="{{ $link(['tab' => 'history', 'operation' => $incident['operation'], 'error_code' => $incident['code']]) }}#breakdown">{{ $incident['code'] }} →</a>
                    @else
                        {{ $incident['code'] }}
                    @endif
                </td><td>{{ ['module' => 'Задание', 'process' => 'Процесс', 'call' => 'Входящий вызов'][$incident['kind']] }}</td>
                <td>{{ $operationLabels[$incident['operation']] ?? $incident['operation'] ?? $labels[$incident['source']] ?? $incident['source'] }}</td><td>{{ $num($incident['qty']) }}</td><td>{{ count($incident['owners']) }}</td></tr>
            @empty
                <tr><td colspan="5">Ошибок за период нет.</td></tr>
            @endforelse
            </tbody>
        @elseif($tab === 'services')
            <thead><tr><th>Сервис</th><th>Состояние очереди</th><th>Воркеры</th><th>Задания в очереди</th><th>В работе</th><th>Самое долгое ожидание</th><th>За минуту</th></tr></thead>
            <tbody>
            @foreach($services as $name => $row)
                <tr><td>{{ $name }}</td><td @class(['text-amber-700' => !$row['workers'] || $row['oldest'] > 60, 'text-teal-700' => $row['workers'] && $row['oldest'] <= 60])>
                    {{ !$row['workers'] ? 'Нет сигнала' : ($row['oldest'] > 60 ? 'Задержка' : 'Работает') }}
                </td><td>{{ $row['workers'] }}</td><td>{{ $row['waiting'] }}</td><td>{{ $row['running'] }}</td><td>{{ $row['oldest'] }} с</td><td>{{ $row['throughput'] }}</td></tr>
            @endforeach
            </tbody>
        @else
            <thead><tr><th>Поступило · UTC</th><th>Процесс</th><th>Операция</th><th>Сервис</th><th>Результат</th><th>Попытка</th><th>Ожидание</th><th>Выполнение</th><th>ID запуска / события</th></tr></thead>
            <tbody>
            @forelse($history as $record)
                <tr><td>{{ $record->occurred_at }}</td><td>{{ $flows->get($record->flow_id) }}</td>
                    <td title="{{ $record->operation }}">{{ $operationLabels[$record->operation] ?? $record->operation }}</td><td>{{ $record->service }}</td><td>{{ $record->error_code ?? (['success' => 'Готово', 'failed' => 'Ошибка', 'running' => 'В работе', 'queued' => 'В очереди'][$record->status] ?? $record->status) }}</td>
                    <td>{{ $record->attempt }}</td><td>{{ $record->wait_ms }} мс</td><td>{{ $record->duration_ms }} мс</td>
                    <td>{{ $record->run_id ?? $record->request_id }}</td></tr>
            @empty
                <tr><td colspan="9">Нет записей за выбранный период.</td></tr>
            @endforelse
            </tbody>
        @endif
        </table>
        </div>
        <div class="border-t border-slate-100 px-4 py-3 text-xs leading-5 text-slate-500">
            @if($tab === 'services')
                @if(config('metrics.grafana_url'))
                    <a class="mr-4 font-semibold text-indigo-700" href="{{ config('metrics.grafana_url') }}" rel="noopener noreferrer" target="_blank">Открыть Grafana ↗</a>
                @endif
                Текущее состояние всех исполнителей. Сигнал воркера действителен 220 секунд.
            @elseif($tab === 'history')
                {{ $history->links() }} Детализация хранится {{ config('metrics.detail_days') }} дн. Тела запросов и ответов в журнал не попадают.
            @elseif($tab === 'modules')
                @if($expanded)<a class="mr-4 font-semibold text-indigo-700" href="{{ $link(['module' => null, 'operation' => null]) }}#breakdown">← Все модули</a>@endif
                P95 — верхняя оценка времени выполнения 95% заданий. Ожидание указано отдельно. Пробные запуски исключены.
            @elseif($tab === 'errors')
                Ошибка задания учитывается, даже когда процесс продолжился по ветке обработки ошибок.
            @else
                HTTP — ответы, зафиксированные клиентом Laravel. Стоимость рассчитана по заданным ценам только для ответов с данными о токенах.
            @endif
        </div>
    </section>
</div>
