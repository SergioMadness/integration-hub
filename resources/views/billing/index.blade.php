@extends('layouts.app')

@section('title', 'Тариф и использование')

@section('content')
<div class="mx-auto max-w-5xl space-y-6 p-6">
    <header class="flex flex-wrap items-center justify-between gap-3">
        <h1 class="text-xl font-semibold">Тариф и использование</h1>
        @can('manage-integration-access')<a href="{{ route('integration-access.index') }}" class="wf-secondary">Доступ к внутренней сети</a>@endcan
        @can('manage-tariffs')<a href="{{ route('tariffs.index') }}" class="wf-secondary">Управление тарифами</a>@endcan
    </header>
    @if($errors->any())<p role="alert" class="text-rose-700">{{ $errors->first() }}</p>@endif
    <section class="space-y-2 rounded-xl border border-slate-200 bg-white p-5">
        <h2 class="font-semibold">Действующий тариф</h2>
        @if($active)
            <p>{{ $active->name }} · до {{ $active->ends_at->format('d.m.Y H:i') }}</p>
            <p>Запуски: {{ $active->runs_used }} / {{ $active->run_limit }} · Шаги: {{ $active->steps_used }} / {{ $active->step_limit }}</p>
        @else
            <p class="text-slate-600">Действующего тарифа сейчас нет.</p>
        @endif
    </section>
    @include('billing.usage')
    <section>
        <h2 class="mb-3 font-semibold">Доступные тарифы</h2>
        @if(in_array(auth()->user()->uuid, config('workflows.integration_operators'), true))
            <p class="mb-3 text-sm">Внешние интеграции установки доступны.</p>
        @elseif(auth()->user()->can('use-private-connection-endpoints'))
            <p class="mb-3 text-sm">Ваши подключения HTTP и MCP могут обращаться к публичным и внутренним адресам. Общие ключи установки доступны операторам.</p>
        @else
            <p class="mb-3 text-sm">Ваши подключения HTTP и MCP доступны для публичных HTTPS-адресов. Для внутренней сети нужен допуск администратора, для общих ключей установки — права оператора.</p>
        @endif
        <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
            @forelse($tariffs as $tariff)
                <form @if($tariff->isTrial()) id="trial" @endif method="POST" action="{{ route('billing.purchase', $tariff) }}" class="space-y-3 rounded-xl border border-slate-200 bg-white p-4">
                    @csrf
                    <input type="hidden" name="purchase_key" value="{{ Str::uuid() }}">
                    @foreach(['price_minor', 'days', 'run_limit', 'step_limit'] as $field)
                        <input type="hidden" name="{{ $field }}" value="{{ $tariff->$field }}">
                    @endforeach
                    <h3 class="font-semibold">{{ $tariff->name }}</h3>
                    <p>{{ \App\Billing\Rubles::format($tariff->price_minor) }} ₽ · {{ $tariff->days }} дн.</p>
                    <p class="text-sm text-slate-600">{{ $tariff->run_limit }} запусков · {{ $tariff->step_limit }} шагов</p>
                    @if($tariff->isTrial())
                        @if($trialClaimed)
                            <p class="text-sm text-slate-600">Вы уже подключали пробный тариф.</p>
                        @else
                            <p class="text-sm text-slate-600">Один раз на аккаунт. Карта не нужна.</p>
                            <button type="submit" class="wf-primary">Активировать бесплатно</button>
                        @endif
                    @else
                        <button type="submit" class="wf-primary">Оплатить через PayCloud</button>
                    @endif
                </form>
            @empty
                <p class="text-sm text-slate-600">Опубликованных тарифов пока нет.</p>
            @endforelse
        </div>
        @if($tariffs->isNotEmpty())<p class="mt-2 text-sm text-slate-600">При продлении следующий период начнётся после окончания предыдущего.</p>@endif
    </section>
    @include('billing.orders')
</div>
@endsection
