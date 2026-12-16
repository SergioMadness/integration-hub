@extends('layouts.app')

@section('title', 'Мониторинг')

@section('content')
<div id="workflow-dashboard" data-url="{{ request()->fullUrl() }}" data-monitoring
     class="mx-auto w-full max-w-[1500px] space-y-5 px-4 py-6 sm:px-7 lg:py-8">
    <header class="flex flex-wrap items-center justify-between gap-3">
        <h1 class="text-2xl font-semibold tracking-tight text-slate-950 sm:text-3xl">Мониторинг</h1>
        <div class="grid w-full grid-cols-4 gap-1 rounded-lg border border-slate-200 bg-white p-1 text-center text-xs sm:flex sm:w-auto sm:text-sm">
            @foreach(['today' => 'Сегодня', '24h' => '24 часа', '7d' => '7 дней', '30d' => '30 дней'] as $key => $label)
                <a href="{{ route('metrics.index', ['period' => $key] + Arr::except($filters, ['from', 'to'])) }}"
                   @class(['rounded-md py-1.5 font-medium sm:px-3', 'bg-indigo-600 text-white' => $key === $period, 'text-slate-600 hover:bg-slate-100' => $key !== $period])>{{ $label }}</a>
            @endforeach
        </div>
    </header>
    @if($errors->any())
        <p role="alert" class="rounded-lg bg-rose-50 p-3 text-rose-800">{{ $errors->first() }}</p>
    @endif
    @unless(config('metrics.enabled'))
        <p class="bg-amber-50 p-3 text-sm text-amber-900">Сбор метрик отключён. Показана сохранённая история и запуски редактора.</p>
    @endunless
    <form x-data="{}" class="monitor-filters" method="get" action="{{ route('metrics.index') }}">
        <input type="hidden" name="tab" value="{{ $tab }}">
        <input type="hidden" name="period" value="{{ $period }}">
        @foreach(['owner_id' => ['Клиент', $clients], 'flow_id' => ['Процесс', $flows],
                  'source' => ['Источник', ['webhook' => 'Вебхук', 'events' => 'API событий', 'mcp' => 'MCP', 'operator' => 'Оператор', 'manual' => 'Вручную', 'schedule' => 'Расписание', 'workflow' => 'Дочерний процесс']],
                  'module' => ['Модуль', array_replace(array_combine(array_keys($modules), array_keys($modules)), array_intersect_key($moduleLabels, $modules))],
                  'operation' => ['Операция', array_replace(array_combine(array_keys($operations), array_keys($operations)), array_intersect_key($operationLabels, $operations))]] as $key => [$label, $options])
            <label>{{ $label }}
                <select name="{{ $key }}" @if(in_array($key, ['owner_id', 'module'])) @change="$el.form.elements.{{ $key === 'owner_id' ? 'flow_id' : 'operation' }}.value = ''" @endif>
                    <option value="">Все</option>
                    @foreach($options as $id => $name)
                        <option value="{{ $id }}" @selected(($filters[$key] ?? null) === $id)>{{ $name }}@if($key === 'owner_id') · {{ substr($id, 0, 8) }}@endif</option>
                    @endforeach
                    @if(isset($filters[$key]) && !isset($options[$filters[$key]]))
                        <option selected value="{{ $filters[$key] }}">{{ $filters[$key] }}</option>
                    @endif
                </select>
            </label>
        @endforeach
        <button class="wf-primary" type="submit">Применить</button>
        <a class="py-2 text-sm text-slate-600 hover:text-indigo-700" href="{{ route('metrics.index') }}">Сбросить</a>
    </form>
    <div class="flex flex-wrap items-center justify-between gap-2 text-sm text-slate-600">
        <details class="relative" @if($period === 'custom') open @endif>
            <summary class="cursor-pointer font-medium text-indigo-700">Свой период</summary>
            <form action="{{ route('metrics.index') }}" class="monitor-filters mt-2">
                @foreach(Arr::except($filters, ['period','from','to']) as $key => $value)
                    <input type="hidden" name="{{ $key }}" value="{{ $value }}">
                @endforeach
                <input type="hidden" name="period" value="custom">
                <label>С<input name="from" required type="date" value="{{ $from->toDateString() }}" max="{{ $now->toDateString() }}"></label>
                <label>По<input name="to" required type="date" value="{{ $until->subSecond()->toDateString() }}" max="{{ $now->toDateString() }}"></label>
                <button class="wf-primary" type="submit">Показать</button>
            </form>
        </details>
        @if(isset($filters['module']) || isset($filters['operation']) || isset($filters['error_code']))
            <span>Фильтры модуля и операции действуют на задания. {{ $filters['error_code'] ?? '' }}</span>
        @endif
    </div>
    <p id="dashboard-refresh-error" hidden role="status" class="text-sm text-amber-800">Данные не обновились. Показана последняя сводка.</p>
    @include('metrics-summary')
</div>
@endsection
