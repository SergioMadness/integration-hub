@extends('layouts.app')

@section('content')
<main class="mx-auto max-w-3xl space-y-5 p-6">
    <a class="text-sm text-indigo-700 hover:underline" href="{{ route('flows.edit', $flow->id) }}">← В редактор</a>
    <h1 class="text-2xl font-semibold">Версии процесса «{{ $flow->name }}»</h1>
    @if(session('success'))<p role="status" class="text-emerald-800">{{ session('success') }}</p>@endif
    @if($versions->total() > 0)
        <p class="text-sm text-slate-600">Восстановление публикует выбранную схему вместе с её настройками активности и назначения по умолчанию. Сохранённый черновик останется в редакторе.</p>
        <ul class="divide-y divide-slate-200 rounded-lg border border-slate-200">
            @foreach($versions as $version)
                <li class="flex flex-wrap items-center justify-between gap-3 p-4">
                    <div>
                        <strong>Версия {{ $version->version }}</strong>
                        @if($version->version == $flow->published_version)<span class="text-sm text-emerald-700">· текущая</span>@endif
                        @if($version->published_at)<p class="text-sm text-slate-600">{{ \Illuminate\Support\Carbon::parse($version->published_at)->format('d.m.Y H:i') }}</p>@endif
                        @if($version->restored_from)<p class="text-sm text-slate-600">Восстановлена из версии {{ $version->restored_from }}</p>@endif
                    </div>
                    @if($version->version < $flow->published_version)
                        <form method="POST" action="{{ route('flows.versions.restore', [$flow->id, $version->version]) }}">
                            @csrf
                            <input type="hidden" name="editor_revision" value="{{ $flow->editor_revision }}">
                            <button type="submit" class="wf-secondary" aria-label="Восстановить версию {{ $version->version }}">Восстановить</button>
                        </form>
                    @endif
                </li>
            @endforeach
        </ul>
        {{ $versions->links() }}
    @elseif($flow->published_version)
        <p>Версия {{ $flow->published_version }} · текущая</p>
    @else
        <p>Публикаций пока нет.</p>
    @endif
</main>
@endsection
