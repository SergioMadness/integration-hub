@php($counterId = config('services.yandex_metrika.id'))
@if(is_numeric($counterId) && filter_var($counterId, FILTER_VALIDATE_INT) > 0)
    <script type="module" async src="{{ Vite::asset('resources/js/yandex-metrika.js') }}"
            data-yandex-metrika-id="{{ $counterId }}"></script>
    <noscript><img src="https://mc.yandex.ru/watch/{{ $counterId }}" alt="" hidden></noscript>
@endif
