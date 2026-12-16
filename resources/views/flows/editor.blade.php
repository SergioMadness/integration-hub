@extends('layouts.app')

@if(isset($managedTemplate))
    @section('title', $managedTemplate->name.' — Редактор шаблона')
@elseif(isset($sourceVersion))
    @section('title', $editing['name'].' — Версия '.$sourceVersion)
@elseif(isset($flow))
    @section('title', $editing['name'].' — Редактор процесса')
@else
    @section('title', isset($editing['name']) ? $editing['name'].' — Новый процесс' : 'Новый процесс')
@endif

@section('content')
<div x-data="propertiesPanel" class="workflow-editor flex h-dvh flex-col bg-white text-slate-800">
    <form id="workflow-form" method="POST" autocomplete="off" action="{{ isset($managedTemplate) ? route('templates.update', $managedTemplate) : (isset($flow) ? route('flows.update', $flow->id) : route('flows.store')) }}"
          data-catalog="{{ isset($managedTemplate) ? route('templates.catalog') : route('api.subsystems.index', ['current_flow' => $flow->id ?? null]) }}" data-preview="{{ route('flows.preview') }}"
          data-tools="{{ route('api.connections.tools', ['connection' => 'CONNECTION_ID']) }}"
          data-pipelines="{{ route('api.connections.pipelines', ['connection' => 'CONNECTION_ID']) }}"
          @unless(isset($managedTemplate))
              data-diagram="{{ route('flows.diagram.show', 'FLOW_ID') }}" data-new-diagram="{{ route('flows.diagram.store') }}"
          @endunless
          @isset($flow) data-node-statistics="{{ route('flows.node-statistics', [$flow->id, 'version' => $sourceVersion ?? null]) }}" @endisset
          data-has-token="{{ isset($flow) && $flow->webhook_token_hash ? 1 : 0 }}"
          @if(session()->hasOldInput('flow_data')) data-unsaved @endif
          data-run="{{ isset($flow) && $flow->is_active ? route('flows.run', $flow->id) : '' }}" class="flex min-h-0 flex-1 flex-col">
        @csrf
        @if(isset($flow) || isset($managedTemplate)) @method('PUT') @endif
        @isset($managedTemplate)
            <input type="hidden" name="revision" value="{{ old('revision', $managedTemplate->revision) }}">
        @else
            <input type="hidden" name="publication_action" value="draft">
        @endisset
        @isset($flow)<input type="hidden" name="editor_revision" value="{{ old('editor_revision', $flow->editor_revision) }}">@endisset
        @isset($sourceVersion)
            <input type="hidden" name="source_version" value="{{ $sourceVersion }}">
            @if($flow->draft_definition !== null)
                <input type="hidden" name="replace_draft" value="0">
            @endif
        @endisset
        <input type="hidden" id="flow-data" name="flow_data" value="{{ old('flow_data', json_encode($initial)) }}">
        <header class="flex flex-wrap items-center justify-between gap-3 border-b border-slate-200 px-4 py-3">
            <div class="flex min-w-0 items-center gap-3">
                @if(isset($flow) && $flow->is_active && data_get($flow->data, 'start._ui.operator_chat'))
                    <a class="wf-secondary" href="{{ route('flows.conversation', $flow->id) }}">Диалог оператора</a>
                @endif
                @isset($managedTemplate)
                    <a href="{{ route('templates.index') }}" class="text-sm text-slate-500 hover:text-indigo-700">← Шаблоны</a>
                @else
                    <a href="{{ route('flows.index') }}" class="text-sm text-slate-500 hover:text-indigo-700">← Процессы</a>
                @endisset
                <span aria-hidden="true" class="text-slate-300">/</span>
                <input name="name" aria-label="{{ isset($managedTemplate) ? 'Название шаблона' : 'Название процесса' }}" placeholder="Название" required maxlength="255"
                       value="{{ old('name', $editing['name'] ?? '') }}" class="w-44 rounded px-2 py-1 font-semibold hover:bg-slate-50 focus:bg-white sm:w-64">
            </div>
            <div class="flex flex-wrap items-center gap-2">
                @isset($templates)
                    <button type="button" class="wf-secondary" @click="$refs.templatePicker.showModal()">Выбрать шаблон</button>
                @endisset
                @isset($flow)
                    <a href="{{ route('flows.versions', $flow->id) }}" class="wf-secondary" data-version-link>Версии</a>
                    <button type="button" class="wf-secondary" @click="showHistory()">Журнал</button>
                @endisset
                <button x-ref="previewTrigger" type="button" class="wf-secondary" :disabled="busy" @click="openRun('preview')">Проверить схему</button>
                @if(isset($flow) && $flow->is_active)
                    <button type="button" class="wf-secondary" :disabled="busy" @click="openRun('live')">Запустить</button>
                @endif
                @isset($managedTemplate)
                    <button type="submit" disabled id="workflow-save" class="wf-primary">Сохранить шаблон</button>
                @else
                    <button type="submit" disabled id="workflow-save" class="wf-secondary">Сохранить черновик</button>
                    <button type="submit" disabled id="workflow-publish" name="publication_action" value="publish" class="wf-primary">Опубликовать</button>
                @endisset
            </div>
        </header>
        @isset($sourceVersion)
            <div class="flex flex-wrap items-center gap-x-3 gap-y-1 border-b border-slate-200 px-4 py-2 text-sm {{ $flow->draft_definition !== null ? 'bg-amber-50 text-amber-950' : 'bg-indigo-50 text-indigo-950' }}" role="status">
                <strong>Открыта версия {{ $sourceVersion }}.</strong>
                @if($sourceVersion < $flow->published_version)
                    <span>Сейчас опубликована версия {{ $flow->published_version }}.</span>
                @endif
                @if($flow->draft_definition !== null)
                    <span>При сохранении изменений текущий черновик будет заменён.</span>
                    <a class="font-medium underline" href="{{ route('flows.edit', $flow->id) }}" data-version-link>К черновику</a>
                @else
                    <span>Сохраните изменения в новом черновике.</span>
                @endif
            </div>
        @endisset
        @if($errors->any())
            <p class="border-b border-rose-200 bg-rose-50 px-5 py-2 text-sm text-rose-800" role="alert">{{ $errors->first() }}</p>
        @endif
        @if(session('success'))<p class="bg-emerald-50 px-5 py-1 text-sm text-emerald-800" role="status">{{ session('success') }}</p>@endif
        <div x-show="!testRun" class="flex items-center justify-between border-b border-slate-200 px-3 py-2 text-xs md:hidden">
            <button type="button" @click="mobilePanel = mobilePanel === 'palette' ? '' : 'palette'">Блоки</button>
            <button type="button" @click="mobilePanel = mobilePanel === 'properties' ? '' : 'properties'">Свойства</button>
        </div>
        <div class="relative flex min-h-0 flex-1 flex-col md:flex-row">
            <aside x-show="!testRun" class="workflow-panel left-0 w-52 border-r border-slate-200" :class="mobilePanel === 'palette' ? 'flex' : 'hidden md:flex'">
                <div class="space-y-3 p-4">
                    <h2 class="font-semibold" x-text="childName ? 'В подпроцесс' : 'Блоки'">Блоки</h2>
                    <p x-show="childName" x-cloak class="break-words text-xs text-indigo-700" x-text="childName"></p>
                    <input type="search" id="palette-search" aria-label="Найти модуль или блок" placeholder="Модуль или блок…" class="wf-input">
                </div>
                <div id="palette" class="flex-1 space-y-1 overflow-y-auto px-3 pb-4" aria-live="polite">Загрузка…</div>
                <p class="border-t border-slate-200 p-3 text-xs text-slate-500">Нажмите на блок или перетащите его на схему.</p>
            </aside>
            <div class="relative min-h-0 min-w-0 flex-1">
                <div class="workflow-board absolute inset-0 overflow-auto" aria-label="Схема процесса">
                    <div class="workflow-surface">
                        <div id="flow-canvas" class="absolute origin-top-left" style="width:800px;height:600px">
                            <svg id="flow-svg" class="pointer-events-none absolute inset-0 overflow-visible"></svg>
                        </div>
                    </div>
                </div>
                @include('flows._navigation')
                @include('flows._diagram')
            </div>
            <aside x-ref="properties" x-show="!testRun" class="workflow-panel right-0 w-64 overflow-y-auto border-l border-slate-200" :class="mobilePanel === 'properties' ? 'flex' : 'hidden md:flex'">
                <div x-show="!childName">
                    <div class="border-b border-slate-200 p-4">
                        <h2 class="mb-3 font-semibold">{{ isset($managedTemplate) ? 'Шаблон процесса' : 'Процесс' }}</h2>
                        <div class="space-y-2 text-sm">
                            @isset($managedTemplate)
                                <label class="block">Описание шаблона
                                    <textarea name="description" class="wf-input mt-1" required maxlength="1000" rows="4">{{ old('description', $managedTemplate->description) }}</textarea>
                                </label>
                                <p class="text-xs text-slate-600">Схема и примеры данных видны всем пользователям. Реквизиты интеграций указываются в созданном процессе.</p>
                            @endisset
                            @isset($selectedTemplate)
                                <p class="text-xs text-slate-600">{{ $selectedTemplate->description }}</p>
                            @endisset
                            @isset($flow)
                                <p class="text-emerald-800">{{ $flow->published_version ? "Опубликована версия {$flow->published_version}" : 'Публикаций пока нет' }}</p>
                                @if(! isset($sourceVersion) && $flow->draft_definition !== null)<p class="font-medium text-amber-800">Открыт сохранённый черновик.</p>@endif
                            @endisset
                            <input type="hidden" name="is_active" value="0">
                            <label class="flex items-center gap-2"><input type="checkbox" name="is_active" value="1" @checked(old('is_active', $editing['is_active'] ?? true))> Активен после публикации</label>
                            <input type="hidden" name="is_default" value="0">
                            <label class="flex items-center gap-2"><input type="checkbox" name="is_default" value="1" @checked(old('is_default', $editing['is_default'] ?? false))> По умолчанию после публикации</label>
                        </div>
                    </div>
                    @unless(isset($managedTemplate))
                        @include('flows._schedule')
                    @endunless
                    @isset($flow)
                        <details class="border-b border-slate-200 p-4 text-xs">
                            <summary class="cursor-pointer font-semibold">Входящий webhook</summary>
                            <div class="mt-3 space-y-2" data-token-url="{{ route('flows.webhook-token', $flow->id) }}">
                                <label class="block">POST · JSON <input readonly class="wf-input" value="{{ route('flows.webhook', $flow->id) }}" @focus="$event.target.select()"></label>
                                <p>Передайте объект JSON в теле запроса. Заголовок авторизации имеет формат <code>Authorization: Bearer &lt;ключ&gt;</code>.</p>
                                <p>Чтобы повторная доставка вернула тот же запуск, передайте идентификатор события в <code>Idempotency-Key</code> и сохраните тело запроса без изменений. Ответ 202 означает, что запуск ещё выполняется.</p>
                                <template x-if="webhookToken"><label class="block">Ключ показывается один раз<input readonly class="wf-input font-mono" :value="webhookToken" @focus="$event.target.select()"></label></template>
                                <button type="button" class="wf-secondary" :disabled="tokenBusy" @click="changeToken(false)" x-text="hasToken ? 'Заменить ключ' : 'Создать ключ'"></button>
                                <button type="button" x-show="hasToken" class="text-rose-700" :disabled="tokenBusy" @click="changeToken(true)">Отозвать</button>
                                <p role="status" x-text="tokenMessage"></p>
                            </div>
                        </details>
                    @endisset
                </div>
                @include('flows._properties')
            </aside>
            @include('flows._preview_trace')
        </div>
        <div class="flex items-center justify-between gap-2 border-t border-slate-200 px-4 py-2 text-xs text-slate-600">
            <span x-show="!testRun" role="status" id="editor-status">Выберите блок для настройки или нажмите на переход.</span>
            <span x-cloak x-show="testRun">Выберите блок на схеме, чтобы посмотреть результат этого прогона.</span>
            <span role="status" id="node-statistics-error" hidden>Статистика узлов временно недоступна.</span>
            <button x-show="!testRun" type="button" @click="window.flowEditor?.activeEditor.arrange()"
                    class="inline-flex shrink-0 cursor-pointer items-center gap-2 rounded-md border border-indigo-200 bg-indigo-50 px-3 py-1.5 font-medium text-indigo-700 hover:border-indigo-400 hover:bg-indigo-100"
                    title="Расположить блоки по ходу процесса и подобрать масштаб">
                <svg width="16" height="16" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true">
                    <rect x="1" y="7.5" width="6" height="5" rx="1"/>
                    <rect x="13" y="2" width="6" height="5" rx="1"/>
                    <rect x="13" y="13" width="6" height="5" rx="1"/>
                    <path d="M7 10h3m3-5.5h-3v11h3"/>
                </svg>
                Упорядочить блоки
            </button>
        </div>
    </form>
    @if(isset($sourceVersion) && $sourceVersion < $flow->published_version)
        <form id="workflow-restore" method="POST" action="{{ route('flows.versions.restore', [$flow->id, $sourceVersion]) }}">
            @csrf
            <input type="hidden" name="editor_revision" value="{{ old('editor_revision', $flow->editor_revision) }}">
        </form>
    @endif
    @isset($templates) @include('flows._template_picker') @endisset
    @include('flows._connection_modal')
    @include('flows._field_dialogs')
    @include('flows._run')
    @isset($flow)
        <dialog x-ref="historyDialog" data-history="{{ route('flows.runs', $flow->id) }}" class="wf-dialog">
            <div class="flex items-center justify-between border-b border-slate-200 px-5 py-3">
                <h2 class="font-semibold">Последние запуски</h2>
                <button type="button" class="wf-secondary" @click="$refs.historyDialog.close()" aria-label="Закрыть">✕</button>
            </div>
            <div class="space-y-2 p-5 text-sm">
                <p x-show="historyMessage" x-text="historyMessage"></p>
                <template x-for="run in history" :key="run.id">
                    <details class="rounded border border-slate-200 p-2">
                        <summary class="cursor-pointer"><span x-text="new Date(run.created_at).toLocaleString('ru')"></span>
                            · <span x-text="({manual:'Вручную', schedule:'По расписанию', webhook:'Webhook', workflow:'Из другого процесса', mcp:'MCP'})[run.source]"></span>
                            · <span x-text="({running:'Выполняется', success:'Завершён', failed:'Ошибка'})[run.status]"></span>
                            · <span x-text="run.flow_version ? 'Версия ' + run.flow_version : 'Версия не записана'"></span>
                        </summary>
                        <p class="mt-2 break-words font-mono text-xs" x-text="run.steps.map(s => s.child_run_ids ? s.id + ' × ' + s.child_run_ids.length : s.id).join(' → ')"></p>
                        <template x-for="step in run.steps.filter(s => s.failed_indices?.length)" :key="step.id">
                            <p class="mt-1 text-xs text-amber-800" x-text="step.id + ' · Ошибки на элементах ' + step.failed_indices.map(i => i + 1).join(', ')"></p>
                        </template>
                        <p class="mt-1 text-rose-700" x-text="run.steps.find(s => s.error)?.error"></p>
                    </details>
                </template>
            </div>
        </dialog>
    @endisset
</div>
@endsection

@push('scripts')
@vite('resources/js/flow-editor.js')
@endpush

