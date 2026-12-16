@extends('layouts.app')

@section('title', $flow->name.' — Версии процесса')

@section('content')
<div class="mx-auto w-full max-w-3xl space-y-5 p-4 sm:p-6">
    <a class="text-sm text-indigo-700 hover:underline" href="{{ route('flows.edit', $flow->id) }}">← В редактор</a>
    <div class="space-y-2">
        <h1 class="wrap-anywhere text-2xl font-semibold">Версии процесса «{{ $flow->name }}»</h1>
        <p class="text-sm text-slate-600">Хранятся последние {{ $limit }} версий, включая черновик.</p>
        @if($versions->count() > 1)
            <p class="text-sm text-slate-600">При повторной публикации выбранная версия получит новый номер. Восстановятся схема, расписание и настройки запуска. Черновик сохранится.</p>
        @endif
    </div>
    @if($errors->any())<p role="alert" class="text-rose-800">{{ $errors->first() }}</p>@endif
    <ul class="divide-y divide-slate-200 rounded-lg border border-slate-200 bg-white">
        @if($flow->draft_definition !== null)
            <li class="flex flex-wrap items-center justify-between gap-3 p-4">
                <div>
                    <strong class="text-amber-800">Черновик</strong>
                    <p class="text-sm text-slate-600">Изменения ещё не опубликованы</p>
                </div>
                <a class="wf-secondary" href="{{ route('flows.edit', $flow->id) }}">Открыть черновик</a>
            </li>
        @endif
        @forelse($versions as $version)
            <li class="flex flex-wrap items-center justify-between gap-3 p-4">
                <div>
                    <strong>Версия {{ $version->version }}</strong>
                    @if($version->version == $flow->published_version)<span class="text-sm text-emerald-700">· опубликована</span>@endif
                    @if($version->published_at)<p class="text-sm text-slate-600">{{ \Illuminate\Support\Carbon::parse($version->published_at)->format('d.m.Y H:i') }}</p>@endif
                    @if($version->restored_from)<p class="text-sm text-slate-600">Восстановлена из версии {{ $version->restored_from }}</p>@endif
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <a class="wf-secondary" aria-label="Открыть версию {{ $version->version }}"
                       href="{{ route('flows.edit', [$flow->id, 'version' => $version->version]) }}">Открыть</a>
                    @if($version->version < $flow->published_version)
                        <form method="POST" action="{{ route('flows.versions.restore', [$flow->id, $version->version]) }}">
                            @csrf
                            <input type="hidden" name="editor_revision" value="{{ $flow->editor_revision }}">
                            <button type="submit" class="wf-primary" aria-label="Опубликовать версию {{ $version->version }}">Опубликовать</button>
                        </form>
                    @endif
                </div>
            </li>
        @empty
            <li class="p-4 text-sm text-slate-600">Публикаций пока нет.</li>
        @endforelse
    </ul>
</div>
@endsection
