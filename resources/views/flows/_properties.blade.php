<div class="p-4">
    <p x-show="!selectedNode" class="text-sm text-slate-500">Выберите блок, чтобы настроить его входные данные и выходы.</p>
    <template x-if="selectedNode">
        <div class="space-y-4">
            <div>
                <p class="mb-1 text-xs font-medium text-indigo-700" x-text="subsystem(selectedNode.subsystem)?.module.name ?? 'Модуль недоступен'"></p>
                <h2 class="font-semibold" x-text="subsystem(selectedNode.subsystem)?.name ?? selectedNode.subsystem"></h2>
                <p class="mt-1 break-all font-mono text-xs text-slate-500" x-text="selectedNode.id"></p>
                <label class="mt-3 block text-xs">Название на схеме<input class="wf-input mt-1" maxlength="80" :value="selectedNode._ui.label ?? ''" @input="setLabel($event.target.value)" :placeholder="subsystem(selectedNode.subsystem)?.name"></label>
            </div>
            <template x-if="selectedNode._ui.importReview">
                <div class="space-y-2 rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm">
                    <p class="font-semibold">Требует настройки</p>
                    <p x-text="selectedNode._ui.importReview"></p>
                    <template x-if="selectedNode.subsystem === 'import-step'">
                        <label class="block">Операция на замену
                            <select class="wf-input mt-1" @change="resolveImport($event.target.value)">
                                <option value="">Выберите операцию</option>
                                <template x-for="item in window.flowEditor.subsystems.filter(item => item.id !== 'start' || selectedNode.prev.length === 0)" :key="item.id">
                                    <option :value="item.id" x-text="item.module.name + ' · ' + item.name"></option>
                                </template>
                            </select>
                        </label>
                    </template>
                    <button x-show="selectedNode.subsystem !== 'import-step'" type="button" class="wf-secondary" @click="resolveImport(selectedNode.subsystem)">Настройки проверены</button>
                </div>
            </template>
            <template x-if="isInputNode(selectedNode.id)">
                <button type="button" class="wf-secondary" @click="openFields(null, 'Поля формы запуска')">Настроить поля запуска</button>
            </template>
            <template x-if="['read-context', 'save-context'].includes(selectedNode.subsystem)">
                <div class="space-y-1 text-xs text-slate-600">
                    <p>Передайте во входных данных процесса <code>chat_id</code>. Для Telegram также подойдёт <code>message.chat.id</code>. Если у процесса несколько ботов, передавайте и <code>bot_id</code>.</p>
                    <p x-show="selectedNode.subsystem === 'read-context'">Сохранённые поля доступны на выходе в <code>state</code>. При первом сообщении и в начале проверки схемы контекст пуст.</p>
                    <p x-show="selectedNode.subsystem === 'save-context'">Сопоставьте поля с <code>state</code>, например с <code>state.stage</code>. Успешный запуск обновит переданные поля верхнего уровня. В проверке схемы изменения действуют только до конца проверки.</p>
                </div>
            </template>
            <template x-for="[key, opt] in Object.entries(subsystem(selectedNode.subsystem)?.options ?? {})" :key="selectedNode.id + ':' + key">
                <div class="block text-xs font-medium"
                     x-show="selectedNode.subsystem !== 'send-data' || (key !== 'url' || !selectedNode._process_options.connection_id) && (key !== 'path' || @js(isset($managedTemplate)) || !!selectedNode._process_options.connection_id)"
                     x-data="{
                    get title() { return key === 'map' ? (selectedNode.subsystem === 'mapper' ? 'Замена значений' : 'Значения по умолчанию') : opt.name ?? key },
                    get inputType() { return opt.type === 'integer' ? 'number' : opt.type === 'password' || /token|hook|password/i.test(key) ? 'password' : 'text' }
                }">
                    <label :for="'option-' + key" x-text="title"></label>
                    <template x-if="opt.type === 'connection'">
                        <div>
                            <select class="wf-input mt-1" :id="'option-' + key" @change="setOption(key, $event.target.value)">
                                <option value="" :selected="!selectedNode._process_options[key]" x-text="opt.kind === 'http' ? 'Указать полный URL' : 'Выберите подключение'"></option>
                                <template x-for="[id, name] of Object.entries(connectionChoices[opt.kind] ?? opt.choices ?? {})" :key="id">
                                    <option :value="id" :selected="selectedNode._process_options[key] === id" x-text="name"></option>
                                </template>
                            </select>
                            <a class="mt-1 inline-block text-blue-700" target="_blank" rel="noopener" href="{{ route('connections.index') }}">Управление подключениями ↗</a>
                            <button type="button" class="mt-1 text-blue-700" @click="refreshConnections()">Обновить список</button>
                            <p class="text-rose-700" role="status" x-text="connectionError"></p>
                        </div>
                    </template>
                    <template x-if="opt.type === 'mcp-tool'">
                        <div class="space-y-2" x-data="{ get cid() { return selectedNode._process_options.connection_id }, get tools() { return toolCatalogs[this.cid] ?? [] } }">
                            <select class="wf-input mt-1" :id="'option-' + key" :disabled="!cid" @change="setOption(key, $event.target.value)">
                                <option value="" :selected="!selectedNode._process_options.tool">Выберите инструмент</option>
                                <template x-if="selectedNode._process_options.tool && !tools.some(t => t.name === selectedNode._process_options.tool)">
                                    <option :value="selectedNode._process_options.tool" selected x-text="selectedNode._process_options.tool"></option>
                                </template>
                                <template x-for="tool in tools" :key="tool.name">
                                    <option :value="tool.name" :selected="selectedNode._process_options.tool === tool.name" x-text="tool.name"></option>
                                </template>
                            </select>
                            <button type="button" class="wf-secondary" :disabled="!cid || toolLoading[cid]" @click="loadTools(cid)"
                                    x-text="toolLoading[cid] ? 'Загрузка…' : 'Загрузить инструменты'"></button>
                            <p role="status" class="text-rose-700" x-show="toolErrors[cid]" x-text="toolErrors[cid]"></p>
                            <p class="text-slate-600" x-text="selectedTool()?.description"></p>
                            <details x-show="selectedTool()">
                                <summary class="cursor-pointer">Схема входных аргументов</summary>
                                <pre class="mt-1 overflow-x-auto" x-text="JSON.stringify(selectedTool()?.inputSchema, null, 2)"></pre>
                            </details>
                        </div>
                    </template>
                    <template x-if="['amocrm-pipeline','amocrm-stage'].includes(opt.type)">
                        <div class="space-y-1" x-data="{ get cid() { return selectedNode._process_options.connection_id }, get choices() { return pipelineChoices(key) }, get saved() { return selectedNode._process_options[key] } }">
                            <template x-if="choices.length">
                                <select class="wf-input mt-1" :id="'option-' + key" @change="setOption(key, $event.target.value)">
                                    <option value="" :selected="!saved">Из входных данных</option>
                                    <template x-if="saved && !choices.some(item => String(item.id) === String(saved))">
                                        <option :value="saved" selected x-text="'Сохранённый ID ' + saved"></option>
                                    </template>
                                    <template x-for="item in choices" :key="item.id">
                                        <option :value="item.id" :selected="String(item.id) === String(saved)" x-text="item.name"></option>
                                    </template>
                                </select>
                            </template>
                            <template x-if="!choices.length">
                                <input class="wf-input mt-1" type="number" min="1" :id="'option-' + key" placeholder="ID из amoCRM"
                                       :value="saved ?? ''" @change="setOption(key, $event.target.value)">
                            </template>
                            <template x-if="key === 'pipeline_id' && cid">
                                <button type="button" class="wf-secondary" @click="loadPipelines(cid)" :disabled="pipelinesLoading[cid]"
                                    x-text="pipelinesLoading[cid] ? 'Загрузка…' : (pipelines[cid] ? 'Обновить воронки' : 'Загрузить воронки и этапы')"></button>
                            </template>
                            <p role="status" class="text-rose-700" x-show="key === 'pipeline_id'" x-text="pipelinesError[cid]"></p>
                        </div>
                    </template>
                    <template x-if="['list','array'].includes(opt.type)">
                        <div class="mt-1">
                            <p class="mb-1 break-words text-slate-500" x-text="Object.keys(selectedNode._process_options[key] ?? {}).join(', ')"></p>
                            <button type="button" :id="'option-' + key" class="wf-secondary" @click="openFields(key, title)">Редактировать поля</button>
                        </div>
                    </template>
                    <template x-if="['bool','boolean'].includes(opt.type)">
                        <input type="checkbox" :id="'option-' + key" :checked="!!selectedNode._process_options[key]" @change="setOption(key, $event.target.checked)">
                    </template>
                    <template x-if="opt.type === 'select'">
                        <select class="wf-input mt-1" :id="'option-' + key" @change="setOption(key, $event.target.value)">
                            <template x-if="opt.placeholder">
                                <option value="" disabled :selected="!Object.hasOwn(opt.choices, selectedNode._process_options[key])"
                                    x-text="selectedNode._process_options[key] && !Object.hasOwn(opt.choices, selectedNode._process_options[key]) ? 'Процесс недоступен' : opt.placeholder"></option>
                            </template>
                            <template x-for="[value, label] in Object.entries(opt.choices)" :key="value">
                                <option :value="value" :selected="value === (selectedNode._process_options[key] ?? opt.default)" x-text="label"></option>
                            </template>
                        </select>
                    </template>
                    <template x-if="selectedNode.subsystem === 'run-workflow'">
                        <p class="mt-1 text-slate-500" x-text="Object.keys(opt.choices).length ? 'Шаг передаст входные данные активному процессу и вернёт его результат.' : 'Создайте и сохраните другой процесс, чтобы выбрать его здесь.'"></p>
                    </template>
                    <template x-if="opt.type === 'code'">
                        <div>
                            <textarea class="wf-input mt-1 font-mono" rows="10" spellcheck="false" autocapitalize="off"
                                      :id="'option-' + key" :placeholder="opt.placeholder" :aria-describedby="'help-' + key"
                                      :value="selectedNode._process_options[key] ?? ''" @input="setOption(key, $event.target.value)"></textarea>
                            <p class="mt-1 text-slate-500" :id="'help-' + key" x-text="opt.help"></p>
                        </div>
                    </template>
                    <template x-if="key === 'message_template'">
                        <div x-init="messageEditor($el, selectedNode._process_options[key] ?? '', () => messagePaths(), value => setOption(key, value))">
                            <div class="wf-input mt-1 min-h-24 whitespace-pre-wrap break-words" contenteditable="plaintext-only"
                                 role="textbox" aria-multiline="true" :aria-label="title" :id="'option-' + key"></div>
                            <div popover="manual" class="fixed inset-auto m-0 max-w-[calc(100vw-1rem)] rounded-lg border border-slate-200 bg-white p-1 shadow-lg">
                                <select class="block max-w-full min-w-44 text-sm" aria-label="Параметры предыдущих шагов"></select>
                            </div>
                            <p class="mt-1 text-slate-500">Введите /, чтобы вставить параметр.</p>
                        </div>
                    </template>
                    <template x-if="opt.type === 'textarea' && key !== 'message_template'">
                        <textarea class="wf-input mt-1" rows="7" :id="'option-' + key" :placeholder="opt.placeholder"
                                  :value="selectedNode._process_options[key] ?? ''" @input="setOption(key, $event.target.value)"></textarea>
                    </template>
                    <template x-if="!['list','array','bool','boolean','select','code','textarea','connection','mcp-tool','amocrm-pipeline','amocrm-stage'].includes(opt.type)">
                        <input class="wf-input mt-1" :id="'option-' + key" :type="inputType" :autocomplete="inputType === 'password' ? 'new-password' : 'off'"
                               :value="selectedNode._process_options[key] ?? ''" @input="setOption(key, $event.target.value)">
                    </template>
                </div>
            </template>
            <section class="space-y-2 border-y border-slate-200 py-3 text-xs">
                <h3 class="font-semibold">Входные поля блока</h3>
                <p x-show="!Object.keys(selectedNode._mapping).length" class="text-slate-500">Передаются все данные предыдущего шага.</p>
                <template x-for="(row,i) in mappingRows(selectedNode._mapping)" :key="i">
                    <div class="break-words text-slate-600" x-text="[row.source, row.field].filter(Boolean).join('.') + ' → ' + (row.mode === 'root' ? 'В корень' : row.mode === 'skip' ? 'Пропустить' : row.target)"></div>
                </template>
                <button type="button" class="wf-secondary" @click="openMapping()">Сопоставить поля</button>
            </section>
            <div>
                <h3 class="mb-2 text-xs font-semibold">Переходы</h3>
                <p x-show="!selectedNode.next.length" class="text-xs text-slate-500">Здесь процесс завершится.</p>
                <template x-for="(to, index) in orderedTargets()" :key="to">
                    <div class="mb-1 flex items-center rounded border border-slate-200">
                    <button type="button" class="min-w-0 flex-1 p-2 text-left text-xs hover:bg-indigo-50" @click="openConnection(selectedNode.id, to)">
                        <span class="block font-medium" x-text="to"></span>
                        <span class="text-slate-600" x-text="edgeLabel(selectedNode.id, to)"></span>
                    </button>
                    <button type="button" x-show="index > 0 && index < selectedNode.condition.length" class="px-2 text-indigo-700" title="Повысить приоритет" aria-label="Повысить приоритет" @click="window.flowEditor.promoteCondition(selectedNode.id, to)">↑</button>
                    </div>
                </template>
            </div>
        </div>
    </template>
</div>

