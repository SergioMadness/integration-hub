import './fields.js';
import {messageEditor} from './messageEditor.js';
import {previewPanel} from './preview.js';
import {buildMapping, mappingRows, objectPaths, schemaFields} from './mapping.js';

const activeEditor = () => window.flowEditor?.activeEditor;

export function propertiesPanel() {
    return {
        ...previewPanel,
        get inspectedStep() {
            return this.testRun?.steps.find(step => step.id === this.selectedNode?.id);
        },
        childName: '', selectedNode: null,
        mobilePanel: '',
        edge: {}, fields: [], edgeError: '',
        runMode: 'preview', runInputTemplate: null, sampleNodes: [], busy: false, runError: '', result: null,
        webhookToken: '', hasToken: false, tokenBusy: false, tokenMessage: '', history: [], historyMessage: '',
        mappings: [], mappingSources: [], mappingError: '', nextRow: 0,
        toolCatalogs: {}, toolLoading: {}, toolErrors: {},
        pipelines: {}, pipelinesLoading: {}, pipelinesError: {},
        connectionChoices: {}, connectionError: '',
        flowChoices: null, flowError: '',
        optionKey: null, optionTitle: '', optionError: '', lastPaths: {},

        init() {
            this.hasToken = document.getElementById('workflow-form').dataset.hasToken === '1';
            document.addEventListener('flow:node-selected', ({detail}) => {
                const child = activeEditor()?.childName ?? '';
                if (this.childName !== child) {
                    this.$refs.properties.scrollTop = 0;
                }
                this.selectedNode = detail ? structuredClone(detail) : null;
                this.childName = child;
                if (detail?.subsystem === 'run-workflow' || detail?.subsystem === 'jira-attach-files') {
                    this.flowChoices = {...this.subsystem('run-workflow')?.options.flow_id?.choices};
                }
            });
            for (const name of ['created', 'clicked']) {
                document.addEventListener('flow:connection-' + name, ({detail}) => {
                    this.openConnection(detail.from, detail.to, name === 'created');
                });
            }
            document.addEventListener('flow:choose-block', () => {
                if (window.matchMedia('(max-width: 767px)').matches) { this.mobilePanel = 'palette'; }
                this.$nextTick(() => document.getElementById('palette-search').focus());
            });
            document.addEventListener('flow:added', () => { this.mobilePanel = ''; });
        },

        subsystem(id) { return activeEditor()?.subsystems.find((item) => item.id === id); },
        get iterating() {
            return this.selectedNode?.subsystem === 'run-workflow' && !!this.selectedNode._process_options.for_each;
        },
        useAttachmentIteration(flowId) {
            const editor = activeEditor();
            const node = editor.nodes.get(this.selectedNode.id);
            if (!flowId || node.subsystem !== 'jira-attach-files') { return; }
            const mapping = mappingRows(node._mapping);
            for (const row of mapping) {
                if (row.target === 'files') { row.target = 'items'; }
            }
            node._mapping = buildMapping(mapping);
            node.subsystem = 'run-workflow';
            node._process_options = {flow_id:flowId, for_each:true, result_path:'results.0', on_item_error:'continue'};
            editor.updateNodeTitle(node);
            editor.selectNode(node.id);
            editor.renderConnections();
        },
        async refreshFlows() {
            this.flowError = '';
            try {
                const editor = activeEditor();
                const response = await fetch(document.getElementById('workflow-form').dataset.catalog, {headers:{Accept:'application/json'}});
                if (!response.ok) { throw new Error(); }
                const choices = (await response.json()).find(item => item.id === 'run-workflow').options.flow_id.choices;
                editor.subsystems.find(item => item.id === 'run-workflow').options.flow_id.choices = choices;
                if (editor.childId) { delete choices[editor.childId]; }
                if (editor === activeEditor()) { this.flowChoices = choices; }
                for (const node of editor.nodes.values()) {
                    if (node.subsystem === 'run-workflow') { editor.updateNodeTitle(node); }
                }
                editor.renderConnections();
            } catch { this.flowError = 'Не удалось обновить список процессов.'; }
        },
        resolveImport(type) {
            const editor = activeEditor();
            const node = editor.nodes.get(this.selectedNode.id);
            if (!this.subsystem(type) || !node._ui.importReview) { return; }
            if (node.subsystem !== type) {
                node.subsystem = type;
                node._process_options = {};
            }
            delete node._ui.importReview;
            editor.element(node.id).remove();
            editor.renderNode(node);
            editor.selectNode(node.id);
            editor.renderConnections();
        },
        edgeLabel(from, to) { return activeEditor()?.edgeLabel(from, to); },
        orderedTargets() {
            const rules = this.selectedNode.condition.map(rule => rule.result?.[0]).filter(Boolean);
            return [...rules, ...this.selectedNode.next.filter(id => !rules.includes(id))];
        },
        setOption(key, value) {
            const options = this.selectedNode._process_options;
            if (key === 'flow_id' && value !== options.flow_id && activeEditor().subflows?.canDetach(this.selectedNode.id) === false) {
                activeEditor().selectNode(this.selectedNode.id);
                return;
            }
            if (this.selectedNode.subsystem === 'run-workflow' && key === 'for_each' && !value) {
                delete options.result_path;
                delete options.on_item_error;
            }
            if (this.subsystem(this.selectedNode.subsystem)?.options?.pipeline_id?.type === 'amocrm-pipeline'
                && String(options[key] ?? '') !== String(value)) {
                if (key === 'connection_id') {
                    delete options.pipeline_id;
                    delete options.status_id;
                } else if (key === 'pipeline_id') {
                    delete options.status_id;
                }
            }
            if (key === 'connection_id' && value !== this.selectedNode._process_options[key]
                && this.selectedNode.subsystem === 'mcp-call-tool') {
                delete this.selectedNode._process_options.tool;
            }
            this.selectedNode._process_options[key] = value;
            activeEditor().updateNode(this.selectedNode.id, {_process_options: JSON.parse(JSON.stringify(this.selectedNode._process_options))});
        },
        async loadPipelines(id) {
            if (!id || this.pipelinesLoading[id]) { return; }
            this.pipelinesLoading[id] = true;
            this.pipelinesError[id] = '';
            try {
                const url = document.getElementById('workflow-form').dataset.pipelines.replace('CONNECTION_ID', encodeURIComponent(id));
                const response = await fetch(url, {headers: {Accept: 'application/json'}});
                const result = await response.json();
                if (!response.ok) { throw new Error(result.message || 'Не удалось загрузить воронки.'); }
                this.pipelines[id] = result;
                if (!result.length) { this.pipelinesError[id] = 'В аккаунте нет доступных воронок.'; }
            } catch (error) {
                this.pipelinesError[id] = error.message;
            } finally {
                this.pipelinesLoading[id] = false;
            }
        },
        pipelineChoices(key) {
            const options = this.selectedNode._process_options;
            const items = this.pipelines[options.connection_id] ?? [];
            if (key === 'pipeline_id') { return items; }
            return items.find(item => String(item.id) === String(options.pipeline_id))?.statuses ?? [];
        },
        async loadTools(id) {
            if (!id || this.toolLoading[id]) { return; }
            this.toolLoading[id] = true;
            this.toolErrors[id] = '';
            try {
                const form = document.getElementById('workflow-form');
                const response = await fetch(form.dataset.tools.replace('CONNECTION_ID', encodeURIComponent(id)), {
                    method: 'POST', headers: {Accept:'application/json', 'X-CSRF-TOKEN':form.elements._token.value},
                });
                const result = await response.json();
                if (!response.ok) { throw new Error(result.message || 'Не удалось получить инструменты.'); }
                this.toolCatalogs[id] = result;
                if (!result.length) { this.toolErrors[id] = 'Сервер не предоставил инструментов.'; }
            } catch (error) {
                this.toolErrors[id] = error.message;
            } finally {
                this.toolLoading[id] = false;
            }
        },
        async refreshConnections() {
            this.connectionError = '';
            try {
                const response = await fetch(document.getElementById('workflow-form').dataset.catalog, {headers: {Accept:'application/json'}});
                if (!response.ok) { throw new Error(); }
                for (const block of await response.json()) {
                    const option = block.options?.connection_id;
                    if (option?.kind) { this.connectionChoices[option.kind] = option.choices; }
                }
            } catch {
                this.connectionError = 'Не удалось обновить список подключений.';
            }
        },
        selectedTool() {
            const options = this.selectedNode?._process_options ?? {};
            return this.toolCatalogs[options.connection_id]?.find(tool => tool.name === options.tool);
        },
        setLabel(label) {
            const node = activeEditor().nodes.get(this.selectedNode.id);
            node._ui.label = label;
            activeEditor().updateNodeTitle(node);
            activeEditor().renderConnections();
        },
        templateValue(editor = activeEditor()) {
            const raw = editor?.inputNode()?._ui.inputTemplate;
            if (typeof raw === 'string') {
                try {
                    const value = JSON.parse(raw);
                    if (value && typeof value === 'object') { return value; }
                } catch { /* Older editor metadata may not contain a usable input example. */ }
            }
            return {};
        },
        openFields(key, title) {
            this.optionKey = key;
            this.optionTitle = title;
            this.optionError = '';
            const node = this.selectedNode;
            const isMap = key === 'map' && ['mapper','default-values'].includes(node.subsystem);
            const list = this.subsystem(node.subsystem)?.options?.[key]?.type === 'list';
            const value = key === null ? this.templateValue() : node._process_options[key] ?? (list && !isMap ? [] : {});
            this.$refs.optionFields.setValue(value, {
                allowList:!isMap,
                layout:isMap ? {keyLabel:'Путь поля', replacements:node.subsystem === 'mapper'} : {},
            });
            this.$refs.optionDialog.showModal();
        },
        applyFields() {
            try {
                const value = this.$refs.optionFields.readValue();
                if (this.optionKey === null) {
                    const ui = activeEditor().nodes.get(this.selectedNode.id)._ui;
                    ui.inputTemplate = JSON.stringify(value);
                    this.selectedNode._ui.inputTemplate = ui.inputTemplate;
                    activeEditor().onChange?.();
                } else { this.setOption(this.optionKey, value); }
                this.$refs.optionDialog.close();
            } catch (error) { this.optionError = error.message; }
        },
        messageEditor,
        messagePaths() {
            const sources = activeEditor().ancestors(this.selectedNode.id);
            sources.delete(this.selectedNode.id);
            sources.add('original');
            return [...sources].flatMap(source => this.sourcePaths(source).map(path => source + '.' + path))
                .filter(path => /^[\p{L}\p{N}_-]+(?:\.[\p{L}\p{N}_-]+)*$/u.test(path));
        },
        mappingRows,
        isInputNode(id) { return activeEditor()?.inputNode()?.id === id; },
        openMapping() {
            const editor = activeEditor();
            this.mappings = mappingRows(this.selectedNode._mapping).map(row => ({...row, key:++this.nextRow}));
            const upstream = editor.ancestors(this.selectedNode.id);
            upstream.delete(this.selectedNode.id);
            const sources = new Set(['original', ...upstream, ...this.mappings.map(row => row.source)]);
            this.mappingSources = [...sources].map(id => {
                const node = editor.nodes.get(id);
                const name = node && editor.nodeTitle(node);
                return {id, name:id === 'original' ? 'Входные данные процесса' : name ? name + ' · ' + id : id};
            });
            this.mappingError = '';
            this.$refs.mappingDialog.showModal();
        },
        addMapping() {
            this.mappings.push({key:++this.nextRow, source:'original', field:'', mode:'field', target:''});
        },
        sourcePaths(source) {
            const editor = activeEditor();
            const paths = new Set(!this.childName && Object.hasOwn(this.lastPaths, source) ? this.lastPaths[source] : []);
            if (source === 'original') {
                objectPaths(this.templateValue()).forEach(path => paths.add(path));
                for (const node of editor.nodes.values()) {
                    const used = [...Object.keys(node._mapping ?? {}), ...node.condition.map(rule => rule.field).filter(Boolean)];
                    used.filter(path => path?.startsWith('original.')).forEach(path => paths.add(path.slice(9)));
                }
            } else if (editor.nodes.has(source)) {
                const node = editor.nodes.get(source);
                if (['start','condition','mapper','default-values'].includes(node.subsystem)) {
                    for (const row of mappingRows(node._mapping)) {
                        if (row.target) { paths.add(row.target); }
                    }
                    if (this.isInputNode(source) && !Object.keys(node._mapping).length) {
                        this.sourcePaths('original').forEach(path => paths.add(path));
                    }
                }
                editor.availablePaths(source).filter(path => path.startsWith(source + '.')).forEach(path => paths.add(path.slice(source.length + 1)));
            }
            return [...paths];
        },
        targetPaths() {
            if (this.iterating) { return ['items']; }
            if (this.selectedNode?.subsystem === 'mcp-call-tool') {
                return Object.keys(this.selectedTool()?.inputSchema?.properties ?? {});
            }
            return schemaFields(this.subsystem(this.selectedNode?.subsystem)?.available_fields);
        },
        applyMapping() {
            try {
                const mapping = buildMapping(this.mappings);
                this.selectedNode._mapping = mapping;
                activeEditor().updateNode(this.selectedNode.id, {_mapping:mapping});
                this.$refs.mappingDialog.close();
            } catch (error) { this.mappingError = error.message; }
        },

        openConnection(from, to, isNew = false) {
            const editor = activeEditor();
            const rule = editor.getConnectionCondition(from, to);
            this.edge = { from, to, isNew, failure: rule?.operation === 'on-error', conditional: (!!rule && rule.operation !== 'on-error') || (isNew && editor.nodes.get(from).next.length > 1),
                field: rule?.field ?? '', operation: rule?.operation === 'on-error' ? '=' : rule?.operation ?? '=',
                value: Array.isArray(rule?.value1) ? rule.value1.join(', ') : rule?.value1 ?? '' };
            this.fields = [...new Set([...editor.availablePaths(from), ...this.sourcePaths('original').map(path => 'original.' + path)])];
            this.edgeError = '';
            this.$refs.edgeDialog.showModal();
        },
        saveEdge() {
            const {from, to, conditional, failure, field, operation, value} = this.edge;
            const editor = activeEditor();
            if (failure && editor.nodes.get(from).condition.some(rule => rule.operation === 'on-error' && rule.result[0] !== to)) {
                this.edgeError = 'У блока уже есть переход при ошибке.';
                return;
            }
            if (!failure && !conditional && editor.nodes.get(from).next.some(id => id !== to && !editor.getConnectionCondition(from, id))) {
                this.edgeError = 'У этого блока уже есть переход без условия.';
                return;
            }
            const rule = failure ? {operation:'on-error'} : conditional ? { field: field.trim(), operation } : null;
            if (!failure && conditional && !['empty','!|empty'].includes(operation)) {
                rule.value1 = operation === 'in' ? String(value).split(',').map(v => v.trim()) : value;
            }
            editor.setConnectionCondition(from, to, rule);
            this.edge.isNew = false;
            this.$refs.edgeDialog.close();
        },
        cancelEdge() {
            if (this.edge.isNew) {
                activeEditor().disconnectNodes(this.edge.from, this.edge.to);
                this.edge.isNew = false;
            }
        },
        removeEdge() {
            activeEditor().disconnectNodes(this.edge.from, this.edge.to);
            this.edge.isNew = false;
            this.$refs.edgeDialog.close();
        },

        async changeToken(revoke) {
            if (this.hasToken && !window.confirm('Действующий ключ перестанет принимать запросы. Продолжить?')) { return; }
            this.tokenBusy = true;
            this.tokenMessage = '';
            try {
                const response = await fetch(document.querySelector('[data-token-url]').dataset.tokenUrl, {
                    method: revoke ? 'DELETE' : 'POST',
                    headers: {Accept:'application/json', 'X-CSRF-TOKEN':document.getElementById('workflow-form').elements._token.value},
                });
                if (!response.ok) { throw new Error(); }
                this.webhookToken = (await response.json()).token ?? '';
                this.hasToken = !!this.webhookToken;
                this.tokenMessage = revoke ? 'Ключ отозван.' : '';
            } catch { this.tokenMessage = 'Не удалось изменить ключ.'; }
            finally { this.tokenBusy = false; }
        },
        async showHistory() {
            this.history = [];
            this.historyMessage = 'Загрузка…';
            this.$refs.historyDialog.showModal();
            try {
                const response = await fetch(this.$refs.historyDialog.dataset.history, {headers:{Accept:'application/json'}});
                if (!response.ok) { throw new Error(); }
                this.history = await response.json();
                this.historyMessage = this.history.length ? '' : 'Запусков пока нет.';
            } catch { this.historyMessage = 'Не удалось загрузить журнал.'; }
        },
        openRun(mode) {
            if (this.busy) { return; }
            const template = this.templateValue(window.flowEditor);
            const signature = JSON.stringify(template);
            if (this.runInputTemplate !== signature) {
                this.$refs.runInputs.setValue(template, {allowList:true});
                this.runInputTemplate = signature;
            }
            this.sampleNodes = [...window.flowEditor.nodes.values()]
                .filter(node => !['start','condition','default-values','mapper','execute-code','read-context','save-context','workflow-audit'].includes(node.subsystem))
                .map(node => ({id:node.id, name:window.flowEditor.nodeTitle(node)}));
            this.runMode = mode;
            this.runError = '';
            this.result = null;
            this.$refs.runDialog.showModal();
        },
        async executeRun() {
            if (this.busy) { return; }
            const form = document.getElementById('workflow-form');
            const preview = this.runMode === 'preview';
            this.busy = true;
            this.result = null;
            this.runError = '';
            try {
                const body = {input:this.$refs.runInputs.readValue()};
                if (preview) {
                    body.stream = true;
                    body.nodes = window.flowEditor.exportData();
                    const samples = [];
                    for (const item of this.$refs.samples.querySelectorAll('[data-sample]')) {
                        if (item.querySelector('input[type=checkbox]').checked) {
                            samples.push([item.dataset.sample, item.querySelector('workflow-fields').readValue()]);
                        }
                    }
                    body.samples = Object.fromEntries(samples);
                }
                this.closePreview();
                const response = await fetch(preview ? form.dataset.preview : form.dataset.run, {
                    method: 'POST', headers: { 'Accept': preview ? 'application/json, application/x-ndjson' : 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': form.elements._token.value },
                    body: JSON.stringify(body),
                });
                if (preview && response.ok && response.headers.get('content-type')?.includes('application/x-ndjson')) {
                    await this.watchPreview(response, body.input);
                    return;
                }
                if (!response.headers.get('content-type')?.includes('application/json')) { throw new Error('Сервер не вернул результат. Обновите страницу и проверьте вход в систему.'); }
                const data = await response.json();
                if (!response.ok) { throw new Error(Object.values(data.errors ?? {}).flat()[0] ?? data.message); }
                this.result = data;
                this.lastPaths = Object.fromEntries([['original', objectPaths(body.input)], ...data.steps.map(step => [step.id, objectPaths(step.output)])]);
                window.flowEditor.highlight(data.steps);
                if (!preview) { document.dispatchEvent(new Event('flow:run-finished')); }
            } catch (error) {
                this.runError = error.message;
            } finally { this.busy = false; }
        },
    };
}

