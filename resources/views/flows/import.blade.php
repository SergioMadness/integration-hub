@extends('layouts.app')

@section('title', 'Импорт процесса')

@section('content')
<div class="mx-auto max-w-xl p-6">
    <a class="text-sm text-blue-700" href="{{ route('flows.index') }}">← Процессы</a>
    <h1 class="my-5 text-xl font-semibold">Импортировать процесс</h1>
    @if($errors->any())
        <ul role="alert" class="mb-4 text-sm text-rose-700">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
    @endif
    <form method="POST" enctype="multipart/form-data" action="{{ route('flows.import.store') }}" class="space-y-4 rounded-xl border border-slate-200 bg-white p-5">
        @csrf
        <label class="block text-sm">Файл процесса
            <input type="file" name="file" accept=".yml,.yaml,.json" required aria-describedby="import-formats" class="wf-input mt-1">
        </label>
        <p id="import-formats" class="text-sm text-slate-600">Выберите DSL-файл Dify (.yml, .yaml) или экспорт одного процесса n8n (.json) размером до 1 МиБ.</p>
        <p class="text-sm text-slate-600">Процесс откроется в редакторе как новый черновик. Блоки, которым нужно подобрать операцию или подключение, будут отмечены на схеме.</p>
        <button type="submit" class="wf-primary">Импортировать в черновик</button>
    </form>
</div>
@endsection
