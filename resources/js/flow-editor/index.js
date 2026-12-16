import { FlowEditor } from './FlowEditor.js';
import { Subflows } from './Subflows.js';

export async function initFlowEditor() {
    const form = document.getElementById('workflow-form');
    if (!form) { return; }
    const dataInput = document.getElementById('flow-data');
    const schedule = () => [form.elements.schedule_cron?.value, form.elements.schedule_timezone?.value].join('|');
    const initialSchedule = schedule();
    const palette = document.getElementById('palette');
    const status = document.getElementById('editor-status');
    const editor = new FlowEditor(document.getElementById('flow-canvas'), document.getElementById('flow-svg'), {
        onSelectionChange: node => document.dispatchEvent(new CustomEvent('flow:node-selected', {detail: node})),
    });
    window.flowEditor = editor;
    if (form.dataset.diagram) { editor.subflows = new Subflows(editor, form); }
    if (!form.dataset.nodeStatistics) { editor.setNodeStatistics({}); }
    const save = document.getElementById('workflow-save');
    const publish = document.getElementById('workflow-publish');
    const source = form.elements.source_version;
    const replace = form.elements.replace_draft;
    const restore = document.getElementById('workflow-restore');
    let initialGraph;
    function edited(graph) {
        const fields = form.querySelectorAll('input[name=name], input[type=checkbox][name]');
        return form.hasAttribute('data-unsaved') || graph !== initialGraph || schedule() !== initialSchedule
            || [...fields].some(field => field.type === 'checkbox'
                ? field.checked !== field.defaultChecked : field.value !== field.defaultValue);
    }
    form.addEventListener('submit', async (event) => {
        if (save.disabled) { event.preventDefault(); return; }
        const pending = editor.subflows?.pending();
        if (pending) {
            event.preventDefault();
            if (pending.creating || pending.draft.saving || pending.draft.loading) {
                editor.status('Дождитесь сохранения подпроцесса.');
                return;
            }
            if (event.submitter === publish) {
                pending.show();
                editor.status('Сохраните изменения в блоке подпроцесса. Его публикация выполняется отдельно.');
                return;
            }
            if (await editor.subflows.save(pending.draft)) { form.requestSubmit(save); }
            else { pending.show(); }
            return;
        }
        const graph = JSON.stringify(editor.exportData());
        const publishing = event.submitter === publish;
        if (source && publishing && !edited(graph)) {
            event.preventDefault();
            if (restore) { restore.requestSubmit(); }
            else { editor.status('Эта версия уже опубликована.'); }
            return;
        }
        if (replace) {
            const action = publishing ? 'Опубликовать изменения и удалить текущий черновик?'
                : 'Заменить текущий черновик изменениями из версии ' + source.value + '?';
            if (!window.confirm(action + ' Восстановить черновик будет нельзя.')) {
                event.preventDefault();
                return;
            }
            replace.value = '1';
        }
        dataInput.value = graph;
    });
    try {
        const response = await fetch(form.dataset.catalog, {headers: {Accept: 'application/json'}});
        if (!response.ok) { throw new Error(); }
        const operations = await response.json();
        editor.setSubsystems(operations);
        editor.importData(JSON.parse(dataInput.value));
        initialGraph = JSON.stringify(editor.exportData());
        for (const link of document.querySelectorAll('#workflow-template-picker a, [data-version-link]')) {
            link.addEventListener('click', event => {
                if (event.ctrlKey || event.metaKey || event.shiftKey) { return; }
                if (!editor.subflows?.pending() && edited(JSON.stringify(editor.exportData()))
                    && !window.confirm('Несохранённые изменения будут потеряны. Продолжить?')) {
                    event.preventDefault();
                }
            });
        }
        renderPalette(editor, palette, operations);
        save.disabled = false;
        if (publish) { publish.disabled = false; }
        const requestedId = new URLSearchParams(window.location.search).get('node');
        if (requestedId) {
            if (editor.nodes.has(requestedId)) {
                editor.focusNode(requestedId);
                editor.element(requestedId).focus({preventScroll: true});
            } else {
                editor.status('Этого узла уже нет в сохранённой схеме.');
            }
        }
        if (form.dataset.nodeStatistics) { watchNodeStatistics(editor, form.dataset.nodeStatistics); }
    } catch {
        palette.textContent = 'Не удалось открыть редактор.';
        status.textContent = 'Обновите страницу, чтобы повторно загрузить схему и доступные модули.';
    }
}

function watchNodeStatistics(editor, endpoint) {
    const url = new URL(endpoint, window.location.href);
    const timezone = Intl.DateTimeFormat().resolvedOptions().timeZone;
    if (timezone) { url.searchParams.set('timezone', timezone); }
    const error = document.getElementById('node-statistics-error');
    let loading = false;
    async function refresh() {
        if (loading || document.hidden) { return; }
        loading = true;
        try {
            const response = await fetch(url, {headers: {Accept: 'application/json'}});
            if (!response.ok) { throw new Error(); }
            editor.setNodeStatistics(await response.json());
            error.hidden = true;
        } catch {
            editor.setNodeStatistics(null);
            error.hidden = false;
        } finally {
            loading = false;
        }
    }
    refresh();
    window.setInterval(refresh, 5000);
    document.addEventListener('visibilitychange', refresh);
    document.addEventListener('flow:run-finished', refresh);
}

function renderPalette(editor, palette, operations) {
    palette.replaceChildren();
    const groups = new Map();
    const paletteItems = operations.flatMap(op => op.id === 'run-workflow'
        ? [{...op, keywords: 'Запустить процесс'}, {id: 'iteration', name: 'Итерация', keywords: 'список iteration для каждого', module: op.module}]
        : [op]);
    for (const operation of paletteItems) {
        const {module} = operation;
        if (!groups.has(module.id)) {
            const section = document.createElement('details');
            section.className = 'wf-module-group';
            section.open = module.id === 'workflow';
            const heading = document.createElement('summary');
            heading.textContent = module.name;
            section.append(heading);
            palette.append(section);
            groups.set(module.id, {section, items: [], wasOpen: section.open});
        }
        const group = groups.get(module.id);
        const button = paletteButton(editor, operation);
        group.section.append(button);
        group.items.push({
            button,
            searchText: [module.name, module.id, operation.name, operation.id, operation.keywords].join(' ').toLocaleLowerCase('ru'),
        });
    }

    const empty = document.createElement('p');
    empty.className = 'p-2 text-sm text-slate-500';
    empty.textContent = 'Модули и блоки не найдены.';
    empty.hidden = groups.size > 0;
    palette.append(empty);

    let searching = false;
    const search = document.getElementById('palette-search');
    function filterPalette() {
        const terms = search.value.trim().toLocaleLowerCase('ru').split(/\s+/).filter(Boolean);
        let hasResults = false;
        for (const group of groups.values()) {
            if (!searching) { group.wasOpen = group.section.open; }
            let matched = false;
            for (const {button, searchText} of group.items) {
                button.hidden = !terms.every(term => searchText.includes(term));
                if (!button.hidden) { matched = true; }
            }
            group.section.hidden = !matched;
            group.section.open = terms.length ? matched : group.wasOpen;
            if (matched) { hasResults = true; }
        }
        searching = terms.length > 0;
        empty.hidden = hasResults;
    }
    search.addEventListener('input', filterPalette);
    if (search.value) { filterPalette(); }
}

function paletteButton(editor, operation) {
    const item = document.createElement('button');
    item.type = 'button';
    item.className = 'wf-palette-item';
    item.draggable = true;
    item.textContent = operation.name;
    item.title = operation.id;
    item.addEventListener('dragstart', e => e.dataTransfer.setData('subsystem_id', operation.id));
    item.addEventListener('click', () => {
        const active = editor.activeEditor;
        const id = active.addNode(operation.id);
        if (id && active !== editor) { active.focusNode(id); }
    });
    return item;
}

