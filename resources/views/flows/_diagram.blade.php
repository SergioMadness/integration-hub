<template id="workflow-diagram">
    <section class="wf-diagram" aria-label="Вложенная схема">
        <div class="wf-diagram-bar">
            <button type="button" data-action="enter" class="min-w-0 flex-1 cursor-pointer truncate text-left font-semibold text-indigo-900 hover:underline"></button>
            <span data-state class="shrink-0 text-slate-500" role="status"></span>
            <button type="button" data-action="save" class="wf-diagram-save" disabled>Сохранить</button>
        </div>
        <div class="wf-diagram-create" hidden>
            <p>Выберите подпроцесс в свойствах блока или создайте новый.</p>
            <div class="mt-2 flex items-center gap-2">
                <input class="wf-input" type="text" maxlength="255" placeholder="Название подпроцесса" aria-label="Название подпроцесса">
                <button type="button" data-action="create" class="wf-diagram-save shrink-0">Создать черновик</button>
            </div>
        </div>
        <div class="workflow-board wf-diagram-board" tabindex="0" aria-label="Схема подпроцесса" hidden>
            <div class="workflow-surface">
                <div class="wf-diagram-canvas absolute origin-top-left">
                    <svg class="pointer-events-none absolute inset-0 overflow-visible"></svg>
                </div>
            </div>
        </div>
        <div class="wf-diagram-tools wf-navigation" hidden>
            <button type="button" data-zoom="out" aria-label="Уменьшить подпроцесс">−</button>
            <button type="button" data-zoom="reset" class="tabular-nums" aria-label="Сбросить масштаб подпроцесса">100%</button>
            <button type="button" data-zoom="in" aria-label="Увеличить подпроцесс">+</button>
            <button type="button" data-zoom="fit" title="Показать подпроцесс целиком" aria-label="Показать подпроцесс целиком">
                <svg width="16" height="16" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><path d="M2 6V2h4m4 0h4v4m0 4v4h-4m-4 0H2v-4"/></svg>
            </button>
            <button type="button" data-action="arrange">Упорядочить</button>
            <button type="button" class="ml-auto text-indigo-700" data-action="add">+ Добавить блок</button>
        </div>
        <div class="wf-diagram-error" hidden>
            <span role="alert"></span>
            <button type="button" data-action="reload" class="cursor-pointer underline">Загрузить заново</button>
        </div>
    </section>
</template>
