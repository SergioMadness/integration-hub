<section>
    <h2 class="mb-3 font-semibold">Использование за всё время</h2>
    <table class="w-full max-w-xl text-left text-sm">
        <thead><tr class="border-b border-slate-200"><th class="py-2">Источник</th><th>Запуски</th><th>Начатые шаги</th></tr></thead>
        <tbody>
            @foreach(['manual' => 'Ручные запуски', 'schedule' => 'По расписанию', 'webhook' => 'Вебхуки', 'mcp' => 'MCP', 'workflow' => 'Из других процессов', 'preview' => 'Предпросмотры'] as $key => $label)
                <tr class="border-b border-slate-100"><td class="py-2">{{ $label }}</td><td>{{ $usage->get($key)?->runs ?? 0 }}</td><td>{{ $usage->get($key)?->steps ?? 0 }}</td></tr>
            @endforeach
        </tbody>
    </table>
    <p class="mt-2 text-sm text-slate-600">Предпросмотры доступны отдельно от лимита. В рабочем процессе попытка выполнения шага учитывается и при ошибке.</p>
</section>
