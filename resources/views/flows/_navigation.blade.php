<div class="wf-navigation absolute right-4 bottom-4 w-36 overflow-hidden rounded-lg border border-slate-300 bg-white shadow-md sm:w-48" role="group" aria-label="Навигация по схеме">
    <svg id="workflow-minimap" class="block h-20 w-full touch-none select-none bg-slate-50 sm:h-24" tabindex="0"
         role="group" aria-label="Мини-карта схемы. Используйте стрелки для перемещения.">
        <title>Нажмите на карту или перетащите рамку</title>
        <g data-map-edges fill="none" stroke="#94a3b8"></g>
        <g data-map-nodes></g>
        <rect data-map-frame fill="#6366f1" fill-opacity=".09" stroke="#4f46e5" stroke-width="1.5" vector-effect="non-scaling-stroke"></rect>
    </svg>
    <div class="flex items-center justify-around border-t border-slate-200 p-1">
        <button type="button" data-zoom="out" aria-label="Уменьшить масштаб" title="Уменьшить масштаб">−</button>
        <button type="button" data-zoom="reset" class="text-xs tabular-nums" aria-label="Сбросить масштаб до 100%" title="Сбросить масштаб до 100%">100%</button>
        <button type="button" data-zoom="in" aria-label="Увеличить масштаб" title="Увеличить масштаб">+</button>
        <button type="button" data-zoom="fit" aria-label="Показать всю схему" title="Показать всю схему">
            <svg width="16" height="16" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true">
                <path d="M2 6V2h4m4 0h4v4m0 4v4h-4m-4 0H2v-4"/>
            </svg>
        </button>
    </div>
</div>
