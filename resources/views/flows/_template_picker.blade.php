<dialog x-ref="templatePicker" id="workflow-template-picker" aria-labelledby="template-picker-title"
        class="wf-dialog">
    <div class="flex items-center justify-between border-b border-slate-200 px-5 py-3">
        <h2 id="template-picker-title" class="font-semibold">С чего начать процесс</h2>
        <button type="button" class="wf-secondary" @click="$refs.templatePicker.close()" aria-label="Закрыть">✕</button>
    </div>
    <div class="grid gap-2 p-4">
        <a href="{{ route('flows.create') }}" class="rounded-lg border border-slate-200 p-3 hover:border-indigo-400 focus-visible:outline-indigo-600">
            <span class="block font-semibold">Пустой процесс</span>
            <span class="text-sm text-slate-600">Начать с блока входных данных.</span>
        </a>
        <a href="{{ route('flows.import') }}" class="rounded-lg border border-slate-200 p-3 hover:border-indigo-400 focus-visible:outline-indigo-600">
            <span class="block font-semibold">Импортировать процесс</span>
            <span class="text-sm text-slate-600">Открыть экспорт Dify или n8n как новый черновик.</span>
        </a>
        @foreach($templates as $template)
            <a href="{{ route('flows.create', ['template' => $template->id]) }}" @if($template->id === $selectedTemplate?->id) aria-current="true" @endif
               class="rounded-lg border border-slate-200 p-3 hover:border-indigo-400 focus-visible:outline-indigo-600 aria-current:border-indigo-500 aria-current:bg-indigo-50">
                <span class="block font-semibold">{{ $template->name }}</span>
                <span class="text-sm text-slate-600">{{ $template->description }}</span>
            </a>
        @endforeach
    </div>
</dialog>
