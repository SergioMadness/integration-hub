@extends('layouts.app')

@section('title', 'Шаблоны процессов')

@section('content')
<div class="mx-auto max-w-4xl px-4 py-6 sm:px-8">
    <h1 class="text-2xl font-semibold text-slate-900">Шаблоны процессов</h1>
    <p class="mt-2 text-sm text-slate-600">Изменения шаблона применяются к процессам, которые создадут после сохранения.</p>
    <ul class="mt-6 divide-y divide-slate-200 rounded-xl border border-slate-200 bg-white">
        @foreach($templates as $template)
            <li class="flex flex-wrap items-center justify-between gap-4 p-5">
                <div class="min-w-0 max-w-xl">
                    <h2 class="font-semibold">{{ $template->name }}</h2>
                    <p class="mt-1 text-sm text-slate-600">{{ $template->description }}</p>
                </div>
                <a href="{{ route('templates.edit', $template) }}" class="wf-secondary">Редактировать<span class="sr-only"> шаблон «{{ $template->name }}»</span></a>
            </li>
        @endforeach
    </ul>
</div>
@endsection
