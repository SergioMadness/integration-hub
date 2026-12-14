<dialog x-ref="runDialog" class="wf-dialog wf-data-dialog" @field-error="runError = $event.detail" @cancel="if (busy && runMode === 'preview') $event.preventDefault()">
    <div class="flex items-center justify-between border-b border-slate-200 px-5 py-3">
        <h2 class="font-semibold" x-text="runMode === 'live' ? 'Запуск опубликованного процесса' : 'Тестовый прогон'"></h2>
        <button type="button" aria-label="Закрыть" class="wf-secondary" :disabled="busy && runMode === 'preview'" @click="$refs.runDialog.close()">✕</button>
    </div>
    <div class="space-y-4 p-5">
        <p class="text-sm text-slate-600" x-text="runMode === 'live' ? 'Будет выполнена опубликованная версия процесса. Действия интеграций выполняются в подключённых системах.' : 'Проверка использует текущую схему. Для вызовов интеграций и других процессов задайте тестовые ответы.'"></p>
        <fieldset class="space-y-2">
            <legend class="text-sm font-semibold">Входные параметры</legend>
            <workflow-fields x-ref="runInputs"></workflow-fields>
        </fieldset>
        <section x-ref="samples" x-show="runMode === 'preview' && sampleNodes.length" class="space-y-2">
            <h3 class="text-sm font-semibold">Тестовые ответы блоков</h3>
            <p class="text-xs text-slate-600">Для проверки ветки ошибки добавьте в ответ поле <code>_simulate_error</code> со значением <code>true</code> и поля <code>status_code</code>, <code>body</code>, <code>error_message</code>.</p>
            <template x-for="node in sampleNodes" :key="node.id">
                <div :data-sample="node.id" class="rounded border border-slate-200 p-3" x-data="{ enabled:false }">
                    <label class="flex items-center gap-2 text-sm"><input type="checkbox" autocomplete="off" x-model="enabled">
                        <span x-text="node.name"></span><span class="break-all text-xs text-slate-500" x-text="node.id"></span>
                    </label>
                    <workflow-fields class="mt-2" x-show="enabled" x-init="$el.setValue({}, {allowList:true})"></workflow-fields>
                </div>
            </template>
        </section>
        <button type="button" class="wf-primary" :disabled="busy" @click="executeRun()" x-text="busy ? 'Выполняется…' : runMode === 'live' ? 'Выполнить процесс' : 'Начать тестовый прогон'"></button>
        <p x-show="runError" role="alert" class="text-sm text-rose-700" x-text="runError"></p>
        <template x-if="result">
            <section class="space-y-2" aria-live="polite">
                <h3 class="font-semibold" x-text="result.status === 'success' ? 'Процесс завершён' : 'Выполнение остановлено'"></h3>
                <template x-for="step in result.steps" :key="step.id">
                    <details class="rounded-lg border border-slate-200 p-2 text-xs" :open="!!step.error">
                        <summary class="cursor-pointer font-medium">
                            <span x-text="step.id"></span>
                            <span class="text-slate-500" x-text="step.error ? '· Ошибка' : (step.simulated ? '· Тестовый ответ ' : '') + (step.next ? ' → ' + step.next : ' · Конец')"></span>
                        </summary>
                        <p class="mt-2 text-rose-700" x-show="step.error" x-text="step.error"></p>
                        <p class="mt-2 text-slate-500">Вход</p><pre class="overflow-x-auto" x-text="JSON.stringify(step.input, null, 2)"></pre>
                        <template x-if="!step.error"><div><p class="mt-2 text-slate-500">Выход</p><pre class="overflow-x-auto" x-text="JSON.stringify(step.output, null, 2)"></pre></div></template>
                    </details>
                </template>
            </section>
        </template>
    </div>
</dialog>

