<dialog x-ref="optionDialog" class="wf-dialog wf-data-dialog" aria-labelledby="option-heading" @field-error="optionError = $event.detail">
    <form class="space-y-4 p-5" autocomplete="off" @submit.prevent="applyFields()">
        <h2 id="option-heading" class="font-semibold" x-text="optionTitle"></h2>
        <p x-show="optionKey === null" class="text-sm text-slate-600">Этот пример сохраняется в схеме и заполняет форму запуска. При запуске значения можно изменить.</p>
        <workflow-fields x-ref="optionFields"></workflow-fields>
        <p x-show="optionError" role="alert" class="text-sm text-rose-700" x-text="optionError"></p>
        <div class="flex gap-2">
            <button type="submit" class="wf-primary">Применить</button>
            <button type="button" class="wf-secondary" @click="$refs.optionDialog.close()">Отмена</button>
        </div>
    </form>
</dialog>

<dialog x-ref="mappingDialog" class="wf-dialog wf-data-dialog" aria-labelledby="mapping-heading">
    <form class="space-y-4 p-5" autocomplete="off" @submit.prevent="applyMapping()">
        <h2 id="mapping-heading" class="font-semibold">Сопоставление входных полей</h2>
        <p x-show="!mappings.length" class="text-sm text-slate-600">Блок получает все данные предыдущего шага. Добавьте сопоставление, чтобы передать выбранные поля.</p>
        <template x-for="(row, index) in mappings" :key="row.key">
            <fieldset class="rounded-lg border border-slate-200 p-3">
                <legend class="px-1 text-xs text-slate-600" x-text="'Сопоставление ' + (index + 1)"></legend>
                <div class="grid gap-3 sm:grid-cols-2">
                    <label class="block text-xs font-medium">Источник
                        <select class="wf-input mt-1" x-model="row.source" @change="row.field = ''">
                            <template x-for="source in mappingSources" :key="source.id"><option :value="source.id" x-text="source.name"></option></template>
                        </select>
                    </label>
                    <label class="block text-xs font-medium">Куда записать
                        <select class="wf-input mt-1" x-model="row.mode">
                            <option value="field">В поле блока</option>
                            <option value="root">Объединить с входными данными</option>
                            <option value="skip" x-show="row.mode === 'skip'">Пропустить</option>
                        </select>
                    </label>
                    <label class="block text-xs font-medium">Поле источника
                        <input class="wf-input mt-1" x-model="row.field" :list="'source-fields-' + row.key" placeholder="Весь объект" autocomplete="off">
                        <datalist :id="'source-fields-' + row.key">
                            <template x-for="path in sourcePaths(row.source)" :key="path"><option :value="path"></option></template>
                        </datalist>
                    </label>
                    <label x-show="row.mode === 'field'" class="block text-xs font-medium">Поле блока
                        <input class="wf-input mt-1" x-model="row.target" list="target-fields" placeholder="Например, email" autocomplete="off">
                    </label>
                </div>
                <button type="button" class="mt-2 text-xs text-rose-700" @click="mappings.splice(index, 1)">Удалить сопоставление</button>
            </fieldset>
        </template>
        <datalist id="target-fields"><template x-for="path in targetPaths()" :key="path"><option :value="path"></option></template></datalist>
        <button type="button" class="wf-secondary" @click="addMapping()">+ Добавить сопоставление</button>
        <p x-show="mappingError" role="alert" class="text-sm text-rose-700" x-text="mappingError"></p>
        <div class="flex gap-2">
            <button type="submit" class="wf-primary">Применить</button>
            <button type="button" class="wf-secondary" @click="$refs.mappingDialog.close()">Отмена</button>
        </div>
    </form>
</dialog>

