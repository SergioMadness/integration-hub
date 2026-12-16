@extends('layouts.app')

@section('title', 'Управление тарифами')

@section('content')
<div class="mx-auto max-w-6xl space-y-6 px-4 py-6 sm:px-8 sm:py-9">
    <header class="flex flex-wrap items-center justify-between gap-4">
        <h1 class="text-2xl font-semibold tracking-tight text-slate-900">Управление тарифами</h1>
        <a class="wf-primary inline-flex items-center gap-2" href="{{ route('tariffs.create') }}">
            <span aria-hidden="true">+</span> Создать тариф
        </a>
    </header>
    @if($errors->any())<p role="alert" class="text-rose-700">{{ $errors->first() }}</p>@endif

    <section aria-label="Каталог тарифов" class="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm">
        <nav aria-label="Статус тарифа" class="flex flex-wrap gap-1 border-b border-slate-200 p-3">
            @foreach(['all' => 'Все тарифы', 'published' => 'Опубликованные', 'hidden' => 'Скрытые'] as $key => $label)
                <a href="{{ route('tariffs.index', $key === 'all' ? [] : ['status' => $key]) }}"
                   @if($status === $key) aria-current="page" @endif
                   @class(['rounded-md px-3 py-2 text-sm font-medium', 'bg-indigo-50 text-indigo-800' => $status === $key, 'text-slate-600 hover:bg-slate-50' => $status !== $key])>
                    {{ $label }}
                </a>
            @endforeach
        </nav>
        @if($tariffs->isNotEmpty())
            <div aria-hidden="true" class="hidden grid-cols-[minmax(0,1.3fr)_1fr_1fr_auto] gap-4 border-b border-slate-200 bg-slate-50 px-5 py-2.5 text-xs font-semibold text-slate-600 lg:grid">
                <span>Тариф</span><span>Цена и срок</span><span>Лимиты за период</span><span class="w-36 text-right">Действия</span>
            </div>
        @endif
        <ul class="divide-y divide-slate-100">
            @forelse($tariffs as $tariff)
                <li class="grid gap-4 px-5 py-4 sm:grid-cols-2 lg:grid-cols-[minmax(0,1.3fr)_1fr_1fr_auto] lg:items-center">
                    <div class="min-w-0">
                        <a class="block font-semibold wrap-anywhere text-slate-900 hover:text-indigo-700 hover:underline" href="{{ route('tariffs.edit', $tariff) }}">{{ $tariff->name }}</a>
                        <span @class(['mt-1 inline-flex rounded-full px-2 py-0.5 text-xs font-medium', 'bg-emerald-50 text-emerald-800' => $tariff->published, 'bg-slate-100 text-slate-600' => ! $tariff->published])>
                            {{ $tariff->published ? 'Опубликован' : 'Скрыт' }}
                        </span>
                    </div>
                    <p class="text-sm tabular-nums">
                        <strong class="font-semibold text-slate-900">{{ \App\Billing\Rubles::format($tariff->price_minor) }} ₽</strong>
                        <span class="block text-slate-600">за {{ $tariff->days }} дн.</span>
                    </p>
                    <dl class="text-sm text-slate-600">
                        <div class="flex gap-2"><dt>Запуски</dt><dd class="font-medium tabular-nums text-slate-900">{{ number_format($tariff->run_limit, 0, ',', ' ') }}</dd></div>
                        <div class="flex gap-2"><dt>Шаги</dt><dd class="font-medium tabular-nums text-slate-900">{{ number_format($tariff->step_limit, 0, ',', ' ') }}</dd></div>
                    </dl>
                    <div class="flex flex-wrap items-center gap-3 sm:flex-col sm:items-start sm:gap-1 lg:w-36 lg:items-end">
                        <a class="text-sm font-semibold text-indigo-700 hover:underline" href="{{ route('tariffs.edit', $tariff) }}">Редактировать<span class="sr-only"> тариф «{{ $tariff->name }}»</span></a>
                        @unless($tariff->isTrial())
                        <form action="{{ route('tariffs.publication', $tariff) }}" method="POST">
                            @csrf
                            @method('PATCH')
                            <input type="hidden" name="published" value="{{ $tariff->published ? 0 : 1 }}">
                            <button type="submit" class="cursor-pointer text-sm text-slate-600 hover:text-indigo-700 hover:underline">
                                {{ $tariff->published ? 'Снять с продажи' : 'Опубликовать' }}<span class="sr-only"> тариф «{{ $tariff->name }}»</span>
                            </button>
                        </form>
                        @endunless
                    </div>
                </li>
            @empty
                <li class="px-5 py-10 text-center text-sm text-slate-600">
                    {{ match ($status) { 'published' => 'Опубликованных тарифов пока нет.', 'hidden' => 'Скрытых тарифов пока нет.', default => 'Тарифов пока нет. Создайте первый тариф.' } }}
                </li>
            @endforelse
        </ul>
        @if($tariffs->hasPages())
            <div class="border-t border-slate-200 p-4">{{ $tariffs->links() }}</div>
        @endif
    </section>

    <details id="billing-report" class="rounded-xl border border-slate-200 bg-white" @if($orders->currentPage() > 1 || request()->has('page')) open @endif>
        <summary class="cursor-pointer px-5 py-4 font-semibold text-slate-800">Платежи и использование</summary>
        <div class="space-y-6 border-t border-slate-200 p-5">
            <p class="text-sm text-slate-600">Сумма оплаченных счетов <strong class="text-slate-900">{{ \App\Billing\Rubles::format((int) $received) }} ₽</strong></p>
            @include('billing.usage')
            @include('billing.orders')
            <p class="text-sm text-slate-600">Адрес уведомлений PayCloud <code class="break-all">{{ route('billing.callback') }}</code></p>
        </div>
    </details>
</div>
@endsection
