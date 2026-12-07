import { FlowEditor } from './FlowEditor.js';

export async function initFlowEditor() {
    const form = document.getElementById('workflow-form');
    if (!form) { return; }
    const dataInput = document.getElementById('flow-data');
    const palette = document.getElementById('palette');
    const status = document.getElementById('editor-status');
    const editor = new FlowEditor(document.getElementById('flow-canvas'), document.getElementById('flow-svg'), {
        onSelectionChange: node => document.dispatchEvent(new CustomEvent('flow:node-selected', {detail: node})),
    });
    window.flowEditor = editor;
    if (!form.dataset.nodeStatistics) { editor.setNodeStatistics({}); }
    const save = document.getElementById('workflow-save');
    form.addEventListener('submit', (event) => {
        if (save.disabled) { event.preventDefault(); return; }
        dataInput.value = JSON.stringify(editor.exportData());
    });
    try {
        const response = await fetch(form.dataset.catalog, {headers: {Accept: 'application/json'}});
        if (!response.ok) { throw new Error(); }
        const operations = await response.json();
        editor.setSubsystems(operations);
        editor.importData(JSON.parse(dataInput.value));
        const picker = document.getElementById('workflow-template-picker');
        if (picker) {
            const initialGraph = JSON.stringify(editor.exportData());
            picker.addEventListener('click', event => {
                if (!event.target.closest('a') || event.ctrlKey || event.metaKey || event.shiftKey) { return; }
                const fields = form.querySelectorAll('input[name=name], input[type=checkbox]');
                const edited = [...fields].some(field => field.type === 'checkbox'
                    ? field.checked !== field.defaultChecked : field.value !== field.defaultValue);
                if ((edited || picker.dataset.restored === '1' || JSON.stringify(editor.exportData()) !== initialGraph)
                    && !window.confirm('Заменить текущую схему? Несохранённые изменения будут потеряны.')) {
                    event.preventDefault();
                }
            });
        }
        renderPalette(editor, palette, operations);
        save.disabled = false;
        const publish = document.getElementById('workflow-publish');
        if (publish) { publish.disabled = false; }
        const requestedId = new URLSearchParams(window.location.search).get('node');
        if (requestedId) {
            if (editor.nodes.has(requestedId)) {
                const element = editor.element(requestedId);
                editor.selectNode(requestedId);
                editor.navigation.centerOn({x: element.offsetLeft + element.offsetWidth / 2, y: element.offsetTop + element.offsetHeight / 2});
                element.focus({preventScroll: true});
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
    for (const operation of operations) {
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
            searchText: [module.name, module.id, operation.name, operation.id].join(' ').toLocaleLowerCase('ru'),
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
    item.addEventListener('click', () => editor.addNode(operation.id));
    return item;
}

