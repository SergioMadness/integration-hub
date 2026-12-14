<template x-if="testRun">
    <aside aria-label="Тестовый прогон" class="h-[40%] shrink-0 overflow-y-auto border-t border-slate-200 bg-white p-4 md:h-auto md:w-80 md:border-t-0 md:border-l">
        <div class="flex items-start justify-between gap-2">
            <div>
                <h2 x-ref="testHeading" tabindex="-1" class="font-semibold">Тестовый прогон</h2>
                <p role="status" class="mt-1 text-sm" :class="testRun.status === 'failed' || testRun.status === 'interrupted' ? 'text-rose-700' : 'text-slate-600'"
                   x-text="({running:'Выполняется…', success:'Процесс завершён', failed:'Процесс остановлен с ошибкой', interrupted:'Связь прервалась. Получены частичные результаты.'})[testRun.status]"></p>
            </div>
            <button x-show="!busy" type="button" class="wf-secondary" aria-label="Закрыть результаты прогона" @click="closePreview(); $refs.previewTrigger.focus()">✕</button>
        </div>
        <label x-show="busy" class="mt-2 flex items-center gap-2 text-xs text-slate-600">
            <input type="checkbox" x-model="pacePreview"> Замедлять показ быстрых шагов
        </label>
        <template x-if="testRun.steps.length">
            <div class="mt-4 space-y-3 border-t border-slate-200 pt-3">
                <label class="block text-sm font-semibold">Шаг прогона
                    <select class="wf-input mt-1" @change="window.flowEditor.focusNode($event.target.value)">
                        <option value="" disabled :selected="!inspectedStep">Выберите выполненный шаг</option>
                        <template x-for="(step, index) in testRun.steps" :key="step.id">
                            <option :value="step.id" :selected="selectedNode?.id === step.id"
                                    x-text="(index + 1) + '. ' + stepName(step.id) + ' · ' + step.id"></option>
                        </template>
                    </select>
                </label>
                <template x-if="inspectedStep">
                    <div class="space-y-3 text-sm">
                        <p class="font-medium" :class="inspectedStep.error ? 'text-rose-700' : 'text-slate-700'"
                           x-text="({running:'Блок выполняется…', success:inspectedStep.simulated ? 'Получен тестовый ответ' : 'Блок выполнен', failed:'Ошибка блока', interrupted:'Результат не получен'})[inspectedStep.status]"></p>
                        <template x-if="inspectedStep.error">
                            <p role="alert" class="rounded-md bg-rose-50 p-2 wrap-anywhere text-rose-800" x-text="inspectedStep.error"></p>
                        </template>
                        <template x-if="(inspectedStep.status === 'success' || inspectedStep.handled)">
                            <div>
                                <h3 class="font-semibold">Результат блока</h3>
                                <pre class="mt-1 rounded-md bg-slate-50 p-2 font-mono text-xs wrap-anywhere whitespace-pre-wrap" x-text="JSON.stringify(inspectedStep.output, null, 2)"></pre>
                            </div>
                        </template>
                        <details>
                            <summary class="cursor-pointer font-medium">Вход блока</summary>
                            <pre class="mt-1 rounded-md bg-slate-50 p-2 font-mono text-xs wrap-anywhere whitespace-pre-wrap" x-text="JSON.stringify(inspectedStep.input, null, 2)"></pre>
                        </details>
                    </div>
                </template>
                <p x-show="selectedNode && !inspectedStep" class="text-sm text-slate-600">Блок не выполнялся в этом прогоне.</p>
            </div>
        </template>
    </aside>
</template>
