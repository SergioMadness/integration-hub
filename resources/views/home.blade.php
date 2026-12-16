@extends('layouts.app')

@section('title', 'Обзор процессов')

@section('content')
<div id="workflow-dashboard" data-url="{{ route('home') }}" class="mx-auto w-full max-w-7xl space-y-3 px-4 py-6 sm:px-8 lg:py-9">
    @include('dashboard-summary')
    <p id="dashboard-refresh-error" role="status" hidden class="text-sm text-amber-800">Не удалось обновить сводку. Показаны последние полученные данные.</p>
</div>
@endsection
