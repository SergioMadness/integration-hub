<dialog x-ref="edgeDialog" class="wf-dialog" @cancel="cancelEdge()" @close="cancelEdge()">
    <form class="space-y-4 p-5" autocomplete="off" @submit.prevent="saveEdge()">
        <h2 class="font-semibold">Настройка перехода</h2>
        <p class="text-sm text-slate-500" x-text="edge.from + ' → ' + edge.to"></p>
        <label class="flex items-center gap-2 text-sm"><input type="checkbox" x-model="edge.failure"> Перейти при ошибке шага</label>
        <label x-show="!edge.failure" class="flex items-center gap-2 text-sm"><input type="checkbox" x-model="edge.conditional"> Проверять условие</label>
        <p x-show="!edge.failure && !edge.conditional" class="text-xs text-slate-500">Этот переход сработает, если ни одно условие блока не выполнено.</p>
        <div x-show="!edge.failure && edge.conditional" class="space-y-3 text-sm">
            <label class="block">Поле<input class="wf-input mt-1" list="edge-fields" x-model="edge.field" :required="!edge.failure && edge.conditional" placeholder="original.type"></label>
            <datalist id="edge-fields"><template x-for="field in fields" :key="field"><option :value="field"></option></template></datalist>
            <label class="block">Операция
                <select class="wf-input mt-1" x-model="edge.operation">
                    <option value="=">Равно</option><option value="!=">Не равно</option>
                    <option value=">">Больше</option><option value="<">Меньше</option>
                    <option value=">=">Больше или равно</option><option value="<=">Меньше или равно</option>
                    <option value="in">Входит в список</option><option value="empty">Пусто</option><option value="!|empty">Заполнено</option>
                </select>
            </label>
            <label class="block" x-show="!['empty','!|empty'].includes(edge.operation)">
                <span x-text="edge.operation === 'in' ? 'Значения через запятую' : 'Значение'"></span>
                <input class="wf-input mt-1" x-model="edge.value">
            </label>
            <p class="text-xs text-slate-500">Условия проверяются сверху вниз в списке переходов. Выполняется первый подходящий переход.</p>
        </div>
        <p x-show="edgeError" role="alert" class="text-sm text-rose-700" x-text="edgeError"></p>
        <div class="flex flex-wrap items-center gap-2">
            <button type="submit" class="wf-primary">Применить</button>
            <button type="button" class="wf-secondary" @click="$refs.edgeDialog.close()">Отмена</button>
            <button x-show="!edge.isNew" type="button" class="ml-auto text-xs text-rose-700" @click="removeEdge()">Удалить связь</button>
        </div>
    </form>
</dialog>

