@extends('layouts.app')

@section('title', $tariff->exists ? $tariff->name.' — Настройки тарифа' : 'Новый тариф')

@section('content')
<div class="mx-auto max-w-2xl space-y-5 px-4 py-6 sm:px-8 sm:py-9">
    <a class="text-sm font-medium text-indigo-700 hover:underline" href="{{ route('tariffs.index') }}">← Управление тарифами</a>
    <h1 class="text-2xl font-semibold tracking-tight">{{ $tariff->exists ? 'Настройки тарифа' : 'Новый тариф' }}</h1>

    <form class="divide-y divide-slate-200 rounded-xl border border-slate-200 bg-white shadow-sm" method="POST"
          action="{{ $tariff->exists ? route('tariffs.update', $tariff) : route('tariffs.store') }}">
        @csrf
        @if($tariff->exists)
            @method('PUT')
        @endif
        <div class="grid gap-4 p-5 sm:grid-cols-2">
            <div class="sm:col-span-2">
                <label class="text-sm font-medium" for="name">Название тарифа</label>
                <input id="name" name="name" required maxlength="255" class="wf-input mt-1" value="{{ old('name', $tariff->name) }}"
                       @error('name') aria-invalid="true" aria-describedby="name-error" @enderror>
                @error('name') <p id="name-error" role="alert" class="mt-1 text-sm text-rose-700">{{ $message }}</p> @enderror
            </div>
            <div>
                <label class="text-sm font-medium" for="price">Цена за период, ₽</label>
                <input id="price" name="price" required inputmode="decimal" class="wf-input mt-1" @readonly($tariff->isTrial())
                       value="{{ old('price', $tariff->exists ? \App\Billing\Rubles::format($tariff->price_minor) : '') }}"
                       @error('price') aria-invalid="true" aria-describedby="price-error" @enderror>
                @error('price') <p id="price-error" role="alert" class="mt-1 text-sm text-rose-700">{{ $message }}</p> @enderror
            </div>
            <div>
                <label class="text-sm font-medium" for="days">Срок, дней</label>
                <input id="days" name="days" required type="number" min="1" max="3660" class="wf-input mt-1" value="{{ old('days', $tariff->days) }}"
                       @error('days') aria-invalid="true" aria-describedby="days-error" @enderror>
                @error('days') <p id="days-error" role="alert" class="mt-1 text-sm text-rose-700">{{ $message }}</p> @enderror
            </div>
        </div>
        <div class="p-5">
            <fieldset>
                <legend class="mb-3 font-semibold">Лимиты за период</legend>
                <div class="grid gap-4 sm:grid-cols-2">
                    @foreach(['run_limit' => 'Запуски', 'step_limit' => 'Шаги'] as $key => $label)
                        <div>
                            <label class="text-sm font-medium" for="{{ $key }}">{{ $label }}</label>
                            <input id="{{ $key }}" name="{{ $key }}" required type="number" min="1" max="1000000000" class="wf-input mt-1" value="{{ old($key, $tariff->$key) }}"
                                   @error($key) aria-invalid="true" aria-describedby="{{ $key }}-error" @enderror>
                            @error($key) <p id="{{ $key }}-error" role="alert" class="mt-1 text-sm text-rose-700">{{ $message }}</p> @enderror
                        </div>
                    @endforeach
                </div>
            </fieldset>
        </div>
        <div class="p-5">
            <input type="hidden" name="published" value="{{ $tariff->isTrial() ? 1 : 0 }}">
            <label class="flex items-center gap-2 text-sm font-medium">
                <input type="checkbox" name="published" value="1" @checked(old('published', $tariff->published)) @disabled($tariff->isTrial()) class="size-4 accent-indigo-700">
                {{ $tariff->isTrial() ? 'Всегда доступен для пробного подключения' : 'Доступен для покупки' }}
            </label>
            @error('published') <p role="alert" class="mt-1 text-sm text-rose-700">{{ $message }}</p> @enderror
            @if($tariff->exists)
                <p class="mt-2 text-sm text-slate-600">Новые условия применяются к будущим заказам. В оформленных счетах сохраняются прежние цена, срок и лимиты.</p>
            @endif
        </div>
        <div class="flex flex-wrap items-center justify-end gap-3 p-5">
            <a class="wf-secondary" href="{{ route('tariffs.index') }}">Отмена</a>
            <button class="wf-primary" type="submit">Сохранить тариф</button>
        </div>
    </form>
</div>
@endsection
